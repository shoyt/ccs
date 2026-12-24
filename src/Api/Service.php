<?php

declare(strict_types=1);

namespace CCS\Api;

use CCS\Auth\Credentials;
use CCS\Auth\RegistrationRecovery;
use CCS\Auth\OwnerRecovery;
use CCS\Configuration\Pointer;
use CCS\Configuration\Template;
use CCS\Operations\Operations;
use CCS\Persistence\Database;
use stdClass;

/** @phpstan-import-type Actor from Credentials */
final class Service
{
    public function __construct(public Database $db, public Credentials $auth, public Operations $ops, #[\SensitiveParameter] private string $callbackRoot)
    {
    }

    /** @return array{int,array<array-key,mixed>} */
    public function handle(string $method, string $path, stdClass $body, ?string $token, ?string $correlation = null): array
    {
        if ($method === 'POST' && $path === '/api/v1/auth/token') {
            return [200,$this->auth->exchange($body)];
        }
        if ($method === 'POST' && $path === '/api/v1/auth/recovery/enroll') {
            return [200,OwnerRecovery::enroll($this->db,$this->auth,$body,$correlation)];
        }
        if ($method === 'POST' && $path === '/api/v1/auth/recovery/redeem') {
            return [200,OwnerRecovery::redeem($this->db,$this->auth,$body,$correlation)];
        }
        if ($method === 'POST' && $path === '/api/v1/put') {
            return [202,$this->ops->accept($body, $token === null ? null : $this->auth->principal($token), $correlation)];
        }
        if ($method === 'POST' && preg_match('!^/api/v1/operations/([^/]+)/recovery/(status|replace)$!D', $path, $m)) {
            return [200,RegistrationRecovery::handle($this->db,$this->auth,Input::identifier($m[1],'operationId'),
                $m[2] === 'replace',$body,$correlation)];
        }
        if ($method === 'POST' && preg_match('!^/api/v1/operations/([^/]+)/(retry|lookup)$!D', $path, $m)) {
            $id = Input::identifier($m[1], 'operationId');
            $actor = $this->auth->authenticate($body, true);
            return $this->db->atomic(function () use ($id,$actor,$m,$body) {
                Credentials::lockAccess($this->db,$actor,$m[2] === 'retry');
                $op = $this->operation($id,$actor);
                if ($m[2] === 'lookup') {return [200,$op];}
                $key = Input::identifier($body->idempotencyKey ?? null,'idempotencyKey');
                $row = $this->db->row("UPDATE operations SET status='accepted',errors='[]',terminal_at=NULL,processing_attempts=0,retry_after=NULL
                    WHERE id=? AND idempotency_key=? AND status='failed' AND type='create'
                    AND errors->0->>'code' IS DISTINCT FROM 'OPERATION_EXPIRED' RETURNING configuration_id", [$id,$key]);
                if (!$row) {
                    throw new Problem(409, 'RETRY_UNAVAILABLE', 'Operation cannot be retried.');
                }
                $this->db->query("UPDATE configurations SET state='pending' WHERE id=?", [$row['configuration_id']]);
                $this->db->query('INSERT INTO outbox_events(operation_id) VALUES (?)', [$id]);
                return [202,$this->operation($id,$actor)];
            });
        }
        if ($method === 'GET' && preg_match('!^/api/v1/credential-results/([^/]+)$!D', $path, $m)) {
            $id = Input::identifier($m[1], 'resultId');
            return [200,$this->auth->consume($id, $this->auth->principal($token ?? '', $id))];
        }
        $actor = $this->auth->principal($token ?? '');
        if ($method === 'POST' && $path === '/api/v1/client-overlay') {
            return [202,$this->ops->accept($body,$actor,$correlation,true)];
        }
        if ($method === 'POST' && $path === '/api/v1/history') {
            if ($actor['type'] !== 'owner') {throw new Problem(403,'FORBIDDEN','Owner authentication required.');}
            $before = $body->beforeVersion ?? PHP_INT_MAX;
            $query = $body->query ?? '';
            if (!is_int($before) || $before < 1 || !is_string($query) || strlen($query) > 128) {
                throw new Problem(400,'INVALID_SEARCH','Invalid version cursor or search text.');
            }
            return $this->db->atomic(function () use ($actor,$before,$query) {
                Credentials::lockAccess($this->db,$actor);
                $rows = $this->db->query("SELECT version,committed_at FROM configuration_versions
                    WHERE configuration_id=? AND version<? AND (strpos(version::text,?)>0 OR strpos(committed_at::text,?)>0 OR strpos(?,?)>0)
                    ORDER BY version DESC LIMIT 50",[$actor['configuration_id'],$before,$query,$query,$actor['app_id'],$query])->fetchAll();
                return [200,['appId'=>$actor['app_id'],'versions'=>$rows,'errors'=>[]]];
            });
        }
        if ($method === 'POST' && $path === '/api/v1/callback-keys') {
            return [200,\CCS\Notifications\CallbackKeys::retrieve($this->db, $this->callbackRoot, $actor, $body)];
        }
        if ($method === 'POST' && $path === '/api/v1/get') {
            return [200,$this->read($body, $actor)];
        }
        if ($method === 'GET' && preg_match('!^/api/v1/operations/([^/]+)$!D', $path, $m)) {
            $id = Input::identifier($m[1],'operationId');
            return $this->db->atomic(function () use ($actor,$id) {
                Credentials::lockAccess($this->db,$actor);
                return [200,$this->operation($id,$actor)];
            });
        }
        if ($method === 'POST' && preg_match('!^/api/v1/credentials(?:/(rotate|revoke))?$!D', $path, $m)) {
            return [200,$this->manage($body, $actor, $m[1] ?? 'provision', $correlation)];
        }
        throw new Problem(404, 'NOT_FOUND', 'Route unavailable.');
    }

    /** @param Actor $actor
     * @return array<array-key,mixed>
     */
    private function read(stdClass $body, array $actor): array
    {
        $appId = Input::identifier($body->appId ?? null, 'appId');
        if ($appId !== $actor['app_id']) {
            throw new Problem(404, 'NOT_FOUND', 'Configuration unavailable.');
        }
        $owner = $actor['type'] === 'owner';
        $mode = $body->mode ?? ($owner ? 'base' : 'resolved');
        $client = $body->clientId ?? ($owner ? null : $actor['subject']);
        if (!$owner && ($mode !== 'resolved' || $client !== $actor['subject'] || property_exists($body,'version'))) {
            throw new Problem(403, 'FORBIDDEN', 'View unavailable.');
        }
        if (!is_string($mode) || ($client !== null && !is_string($client))) {
            throw new Problem(400, 'INVALID_MODE', 'Invalid view selection.');
        }
        // Hold the same configuration lock used by commit while checking live access and reading the snapshot.
        return $this->db->atomic(function () use ($body,$actor,$appId,$mode,$client) {
            $config = Credentials::lockAccess($this->db,$actor);
            $version = $body->version ?? $config['version'];
            if (!is_int($version) || $version < 1) {
                throw new Problem(400, 'INVALID_VERSION', 'Invalid configuration version.');
            }
            [$document,$updated,$inheritance] = $this->ops->snapshot($actor['configuration_id'], $appId, $version);
            $meta = ['appId'=>$appId,'version'=>$version,'lastUpdate'=>$updated];
            $resolved = Template::view($document, $mode, $client, $inheritance);
            try {
                $selection = Pointer::select($resolved, $body);
            } catch (Problem $e) {
                throw new Problem($e->status, 'PATH_SELECTION_FAILED', $e->getMessage(), $e->errors, $meta);
            }
            return $meta + ['configuration'=>$selection,'errors'=>[]];
        });
    }

    /** @param Actor $actor
     * @return array<array-key,mixed>
     */
    private function operation(string $id, array $actor): array
    {
        $op = $this->db->row('SELECT * FROM operations WHERE id=? AND configuration_id=?', [$id,$actor['configuration_id']]);
        if (!$op || ($actor['type'] !== 'owner' && $op['client_credential'] !== $actor['id'])) {
            throw new Problem(404, 'NOT_FOUND', 'Operation unavailable.');
        }
        if (!is_string($op['errors'] ?? null)) {
            throw new \RuntimeException('Stored operation errors unavailable.');
        }
        if ($actor['type'] === 'client') {
            return ['operationId'=>$id,'appId'=>$actor['app_id'],'status'=>$op['status'],'version'=>$op['result_version'],
                'errors'=>json_decode($op['errors'],true,flags:JSON_THROW_ON_ERROR)];
        }
        $results = $this->db->query('SELECT r.id AS "resultId", c.client_id AS "clientId" FROM credential_results r JOIN credentials k ON k.id=r.credential_id JOIN clients c ON c.id=k.client_id WHERE r.operation_id=?', [$id])->fetchAll();
        $deliveries = $this->db->query("SELECT id AS \"deliveryId\",status,attempts,last_http_status AS \"lastHttpStatus\",
            to_char(delivered_at AT TIME ZONE 'UTC','YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS \"deliveredAt\",
            to_char(terminal_at AT TIME ZONE 'UTC','YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS \"terminalAt\"
            FROM notification_deliveries WHERE operation_id=?", [$id])->fetchAll();
        return ['operationId'=>$id,'appId'=>$actor['app_id'],'status'=>$op['status'],'version'=>$op['result_version'],
            'acceptedAt'=>$op['accepted_at'],'terminalAt'=>$op['terminal_at'],'credentialResults'=>$results,'deliveries'=>$deliveries,
            'errors'=>json_decode($op['errors'], true, flags: JSON_THROW_ON_ERROR)];
    }

    /** @param Actor $actor
     * @return array<array-key,mixed>
     */
    private function manage(stdClass $body, array $actor, string $action, ?string $correlation): array
    {
        if (($body->appId ?? null) !== $actor['app_id'] || !is_string($body->clientId ?? null) ||
            ($actor['type'] !== 'owner' && ($action !== 'rotate' || $body->clientId !== $actor['subject']))) {
            throw new Problem(403, 'FORBIDDEN', 'Credential management unavailable.');
        }
        return $this->db->atomic(function () use ($body,$actor,$action,$correlation) {
            Credentials::lockAccess($this->db,$actor,true);
            $client = $this->db->row('SELECT id FROM clients WHERE configuration_id=? AND client_id=? AND NOT revoked FOR UPDATE', [$actor['configuration_id'],$body->clientId]);
            if (!is_int($client['id'] ?? null)) {
                throw new Problem(404, 'NOT_FOUND', 'Client unavailable.');
            }
            $this->db->query('INSERT INTO audit_events(configuration_id,actor_type,actor_id,action,outcome,correlation_id) VALUES (?,?,?,?,?,?)', [
                $actor['configuration_id'],$actor['type'],$actor['subject'],'credential_'.$action,'completed',$correlation ?? Input::uuid(),
            ]);
            if ($action === 'revoke') {
                $this->db->query('UPDATE credentials SET revoked=true WHERE client_id=? AND NOT revoked', [$client['id']]);
                return ['errors'=>[]];
            }
            if ($action === 'rotate') {
                $overlap = max(0, (int) getenv('CCS_CREDENTIAL_OVERLAP_SECONDS'));
                $this->db->query("UPDATE credentials SET valid_until=least(coalesce(valid_until,'infinity'),clock_timestamp()+?::int*interval '1 second') WHERE client_id=? AND NOT revoked", [$overlap,$client['id']]);
            }
            $result = $this->auth->create('client', $client['id']);
            if ($actor['type'] === 'client') {
                $result['resultToken'] = $this->auth->resultToken($actor, $result['resultId']);
            }
            return $result + ['errors'=>[]];
        });
    }
}
