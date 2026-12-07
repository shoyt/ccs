<?php

declare(strict_types=1);

namespace CCS\Auth;

use CCS\Api\Input;
use CCS\Api\Problem;
use CCS\Crypto\Envelope;
use CCS\Persistence\Database;
use stdClass;

/**
 * @phpstan-type Actor array{id:string,secret_hash:string,configuration_id:int,app_id:string,state:string,config_revoked:bool,client_revoked:?bool,client_pk:?int,type:'owner'|'client',subject:string}
 */
final class Credentials
{
    public function __construct(private Database $db, private Tokens $tokens, private Envelope $crypto)
    {
    }

    /** @return ($type is 'owner' ? array{ownerCredential:string} : array{resultId:string}) */
    public function create(string $type, int $principal, ?string $operation = null): array
    {
        $column = match ($type) {
            'owner' => 'owner_id',
            'client' => 'client_id',
            default => throw new \InvalidArgumentException('Unknown credential principal.'),
        };
        $id = Input::uuid();
        $secret = $id . '.' . bin2hex(random_bytes(32));
        $this->db->query("INSERT INTO credentials(id,$column,secret_hash) VALUES (?,?,?)", [$id,$principal,password_hash(hash('sha256', $secret), PASSWORD_DEFAULT)]);
        if ($type === 'owner') {
            return ['ownerCredential' => $secret];
        }
        $resultId = Input::uuid();
        $record = $this->crypto->seal($secret, 'credential:' . $resultId);
        $this->db->query('INSERT INTO credential_results(id,operation_id,credential_id,document) VALUES (?,?,?,?)', [$resultId,$operation,$id,json_encode($record, JSON_THROW_ON_ERROR)]);
        return ['resultId' => $resultId];
    }

    /** @return Actor */
    private function identity(string $id, bool $pending = false): array
    {
        $row = $this->db->row("SELECT c.id, c.secret_hash, a.id AS configuration_id, a.app_id,
            a.state, a.revoked AS config_revoked, p.revoked AS client_revoked, p.id AS client_pk,
            CASE WHEN c.owner_id IS NULL THEN 'client' ELSE 'owner' END AS type,
            COALESCE(o.owner_id::text,p.client_id) AS subject
            FROM credentials c LEFT JOIN owners o ON o.id=c.owner_id
            LEFT JOIN clients p ON p.id=c.client_id
            JOIN configurations a ON a.owner_id=o.id OR a.id=p.configuration_id
            WHERE c.id=? AND NOT c.revoked AND (c.valid_until IS NULL OR c.valid_until>clock_timestamp())", [$id]);
        if (!$row || !is_string($row['id'] ?? null) || !is_string($row['secret_hash'] ?? null) ||
            !is_int($row['configuration_id'] ?? null) || !is_string($row['app_id'] ?? null) ||
            !is_string($row['state'] ?? null) || !is_bool($row['config_revoked'] ?? null) ||
            !array_key_exists('client_revoked',$row) || ($row['client_revoked'] !== null && !is_bool($row['client_revoked'])) ||
            !array_key_exists('client_pk',$row) || ($row['client_pk'] !== null && !is_int($row['client_pk'])) ||
            !in_array($row['type'] ?? null,['owner','client'],true) || !is_string($row['subject'] ?? null) ||
            (!$pending && $row['state'] !== 'active') ||
            ($row['type'] === 'client' && ($row['client_revoked'] || $row['config_revoked']))) {
            throw self::unauthorized();
        }
        return $row;
    }

    private static function unauthorized(): Problem
    {
        return new Problem(401, 'UNAUTHORIZED', 'Authentication required.');
    }

    /** @return Actor */
    public function authenticate(stdClass $body, bool $pending = false): array
    {
        $secret = $body->credential ?? null;
        if (property_exists($body,'ownerId') === property_exists($body,'clientId') ||
            !is_string($secret) || !preg_match('/^([0-9a-f-]{36})\.[0-9a-f]{64}$/D', $secret, $parts)) {
            throw self::unauthorized();
        }
        try {
            $id = Input::identifier($parts[1], 'credential');
        } catch (Problem) {
            throw self::unauthorized();
        }
        $row = $this->identity($id, $pending);
        $field = $row['type'] === 'owner' ? 'ownerId' : 'clientId';
        if ($row['app_id'] !== ($body->appId ?? null) || $row['subject'] !== ($body->{$field} ?? null) ||
            !password_verify(hash('sha256', $secret), $row['secret_hash']) && !$this->verifyOriginal($secret, $row)) {
            throw self::unauthorized();
        }
        if ($row['type'] === 'owner') {
            // Serialize first use with recovery replacement, then re-read credential liveness.
            $this->db->atomic(function () use ($row) {
                self::lockAccess($this->db,$row);
                $this->db->query("UPDATE registration_recovery r SET commitment=NULL FROM operations o
                    WHERE o.configuration_id=? AND o.type='create' AND o.id=r.id AND r.commitment IS NOT NULL", [$row['configuration_id']]);
            });
        }
        return $row;
    }

    /** @param Actor $row */
    private function verifyOriginal(#[\SensitiveParameter] string $secret, array $row): bool
    {
        // The initial development format used bcrypt directly. Migrate it on successful login.
        if (!password_verify($secret, $row['secret_hash'])) {
            return false;
        }
        $this->db->query('UPDATE credentials SET secret_hash=? WHERE id=? AND secret_hash=?', [
            password_hash(hash('sha256', $secret), PASSWORD_DEFAULT), $row['id'], $row['secret_hash'],
        ]);
        return true;
    }

    /** @return array{accessToken:string,tokenType:string,expiresIn:int,errors:array{}} */
    public function exchange(stdClass $body): array
    {
        $row = $this->authenticate($body);
        $jwt = $this->tokens->issue(['sub' => $row['subject'], 'type' => $row['type'], 'credentialId' => $row['id'], 'appId' => $row['app_id']], time());
        return ['accessToken' => $jwt, 'tokenType' => 'Bearer', 'expiresIn' => $this->tokens->ttl, 'errors' => []];
    }

    /** @return Actor */
    public function principal(string $token, ?string $resultId = null): array
    {
        $claims = $this->tokens->verify($token, time());
        if (isset($claims['scope']) && ($claims['scope'] !== 'credential-result' ||
            $resultId === null || $resultId !== ($claims['resultId'] ?? null))) {
            throw self::unauthorized();
        }
        if (!is_string($claims['credentialId'] ?? null)) {throw self::unauthorized();}
        $row = $this->identity($claims['credentialId']);
        if ($row['app_id'] !== $claims['appId'] || $row['subject'] !== $claims['sub'] || $row['type'] !== $claims['type']) {
            throw self::unauthorized();
        }
        return $row;
    }

    /** @param Actor $actor */
    public function resultToken(array $actor, string $resultId): string
    {
        $result = $this->db->row('SELECT credential_id FROM credential_results WHERE id=?', [$resultId]);
        if (!is_string($result['credential_id'] ?? null)) {
            throw new Problem(404,'RESULT_UNAVAILABLE','Credential result is unavailable.');
        }
        return $this->tokens->issue([
            'sub'=>$actor['subject'], 'type'=>'client', 'credentialId'=>$result['credential_id'],
            'appId'=>$actor['app_id'], 'scope'=>'credential-result', 'resultId'=>$resultId,
        ], time());
    }

    /** Recheck live access in the transaction that uses it.
     * @param Actor $actor
     * @return array{version:int,revoked:bool}
     */
    public static function lockAccess(Database $db, array $actor, bool $write = false): array
    {
        $lock = $write ? 'UPDATE' : 'SHARE';
        $config = $db->row("SELECT version,revoked FROM configurations WHERE id=? FOR $lock", [$actor['configuration_id']]);
        if (!is_int($config['version'] ?? null) || !is_bool($config['revoked'] ?? null)) {
            throw self::unauthorized();
        }
        if ($actor['type'] === 'owner' && !$db->row('SELECT k.id FROM credentials k JOIN configurations a ON a.owner_id=k.owner_id
            WHERE k.id=? AND a.id=? AND NOT k.revoked AND (k.valid_until IS NULL OR k.valid_until>clock_timestamp())',
            [$actor['id'],$actor['configuration_id']])) {
            throw self::unauthorized();
        }
        if ($actor['type'] === 'client') {
            $live = $db->row('SELECT k.id FROM credentials k JOIN clients c ON c.id=k.client_id
                WHERE k.id=? AND c.configuration_id=? AND NOT k.revoked AND NOT c.revoked
                AND (k.valid_until IS NULL OR k.valid_until>clock_timestamp()) FOR SHARE OF c,k',
                [$actor['id'],$actor['configuration_id']]);
            if (!$live || $config['revoked']) {
                throw new Problem(403, 'FORBIDDEN', 'Configuration unavailable.');
            }
        }
        return $config;
    }

    /** @param Actor $actor
     * @return array<array-key,mixed>
     */
    public function consume(string $id, array $actor): array
    {
        return $this->db->atomic(function () use ($id, $actor) {
            self::lockAccess($this->db,$actor);
            $result = $this->db->row('SELECT r.document FROM credential_results r
                JOIN credentials k ON k.id=r.credential_id JOIN clients c ON c.id=k.client_id
                JOIN configurations a ON a.id=c.configuration_id
                WHERE r.id=? AND c.configuration_id=? AND (?::text IS NULL OR c.id=?)
                AND (?::boolean OR NOT a.revoked) AND NOT c.revoked AND NOT k.revoked
                AND (k.valid_until IS NULL OR k.valid_until>clock_timestamp())
                AND r.consumed_at IS NULL AND r.expires_at>clock_timestamp()
                FOR UPDATE OF r', [$id,$actor['configuration_id'],$actor['client_pk'],$actor['client_pk'],$actor['type'] === 'owner' ? 'true':'false']);
            if (!$result) {
                throw new Problem(404, 'RESULT_UNAVAILABLE', 'Credential result is unavailable.');
            }
            $secret = $this->crypto->open(Envelope::fromJson($result['document'] ?? null), 'credential:' . $id);
            $this->db->query('UPDATE credential_results SET document=NULL, consumed_at=clock_timestamp() WHERE id=?', [$id]);
            return ['credential' => $secret, 'errors' => []];
        });
    }
}
