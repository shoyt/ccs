<?php

declare(strict_types=1);

namespace CCS\Operations;

use CCS\Api\Input;
use CCS\Api\Problem;
use CCS\Auth\Credentials;
use CCS\Configuration\ClientEdit;
use CCS\Configuration\ConfigurationLayers;
use CCS\Configuration\ConfigurationWrite;
use CCS\Configuration\DocumentJson;
use CCS\Configuration\Template;
use CCS\Crypto\Envelope;
use CCS\Notifications\Destination;
use CCS\Persistence\Database;
use stdClass;

/**
 * @phpstan-import-type Actor from Credentials
 * @phpstan-type Work array{id:string,app_id:string,type:string,revision:string,public_owner:string,base_version:int,configuration_id:int,expected_version:?int,processing_attempts:int,correlation_id:?string,callback_uri:?string,client_credential:?string,editing_client:?string}
 * @phpstan-type ConfigurationRow array{id:int,app_id:string,version:int,revoked:bool}
 */
final class Operations
{
    public function __construct(private Database $db, private Envelope $crypto, private Credentials $credentials,
        #[\SensitiveParameter] private string $digestKey, private ?\Closure $validateDestination = null)
    {
    }

    /** @param Actor|null $actor
     * @return array<string,mixed>
     */
    public function accept(stdClass $request, ?array $actor, ?string $correlation = null,bool $clientEdit = false): array
    {
        $initial = !property_exists($request, 'appId');
        if ($clientEdit && ($initial || ($actor['type'] ?? null) !== 'client' || !property_exists($request,'configuration') ||
            array_diff(array_keys((array)$request),['appId','version','configuration','idempotencyKey']))) {
            throw new Problem(403,'FORBIDDEN','A client may edit only its own resolved configuration.');
        }
        if (property_exists($request, 'recoveryCommitment') && (!$initial || !isset($request->idempotencyKey)
            || !is_string($request->recoveryCommitment) || !preg_match('/^[0-9a-f]{64}$/D', $request->recoveryCommitment))) {
            throw new Problem(400, 'INVALID_OPERATION', 'Recovery requires an initial registration, an idempotency key and a SHA-256 commitment.');
        }
        if (array_diff(array_keys((array) $request), ['appId','version','configuration','inheritance','writeMode','action','revertToVersion','idempotencyKey','callbackUri','expiresAt','recoveryCommitment']) ||
            ((property_exists($request, 'writeMode') || property_exists($request, 'inheritance')) && !property_exists($request, 'configuration'))) {
            throw new Problem(400, 'INVALID_OPERATION', 'Unexpected operation field.');
        }
        $appId = $initial ? Input::uuid() : Input::identifier($request->appId, 'appId');
        if (!$initial && !$actor) {
            throw new Problem(401, 'UNAUTHORIZED', 'Owner authentication required.');
        }
        if (($initial && ($actor !== null || property_exists($request, 'version'))) ||
            (!$initial && ((!$clientEdit && $actor['type'] !== 'owner') || $actor['app_id'] !== $appId))) {
            throw new Problem(403, 'FORBIDDEN', 'Operation is unavailable for this identity.');
        }
        $version = $request->version ?? null;
        if (!$initial && (!is_int($version) || $version < 1)) {
            throw new Problem(400, 'INVALID_VERSION', 'Supply a positive version.');
        }
        $fields = array_intersect(array_keys((array) $request), ['configuration','revertToVersion','action']);
        if (count($fields) !== 1 || ($initial && !in_array('configuration', $fields, true))) {
            throw new Problem(400, 'INVALID_OPERATION', 'Supply exactly one configuration operation.');
        }
        $type = $request->action ?? null;
        if (property_exists($request, 'configuration')) {
            $mode = property_exists($request, 'writeMode') ? $request->writeMode : 'full';
            if (!in_array($mode, ['full','partial'], true) || ($initial && $mode !== 'full')) {
                throw new Problem(400, 'INVALID_WRITE_MODE', 'Invalid configuration write mode.');
            }
            $type = $clientEdit ? 'partial' : ($initial ? 'create' : $mode);
        } elseif (is_int($request->revertToVersion ?? null) && $request->revertToVersion > 0) {
            $type = 'revert';
        } elseif (!in_array($type, ['revoke','reinstate'], true)) {
            throw new Problem(400, 'INVALID_OPERATION', 'Invalid configuration operation.');
        }
        if (property_exists($request, 'callbackUri')) {
            Destination::resolve($request->callbackUri);
        }
        if (property_exists($request,'expiresAt')) {
            $stamp = $request->expiresAt;
            $format = 'Y-m-d\TH:i:s\Z';
            $date = is_string($stamp) && preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D',$stamp)
                ? \DateTimeImmutable::createFromFormat('!'.$format,$stamp,new \DateTimeZone('UTC')) : false;
            if (!$date || $date->format($format) !== $stamp) {
                throw new Problem(400,'INVALID_EXPIRY','expiresAt must be a UTC timestamp such as 2030-06-01T12:00:00Z.');
            }
        }
        $key = property_exists($request, 'idempotencyKey') ? Input::identifier($request->idempotencyKey, 'idempotencyKey') : Input::uuid();
        $canonical = clone $request;
        unset($canonical->idempotencyKey);
        // Preserve the stored request digest for retries across the public field rename.
        if (!$initial) {
            $canonical->expectedVersion = $version;
            unset($canonical->version);
        }
        $canonicalJson = DocumentJson::encode(Input::canonical($canonical));
        $editor = $clientEdit ? ($actor['id'] ?? throw new Problem(401,'UNAUTHORIZED','Client authentication required.')) : null;
        if ($editor !== null) {$canonicalJson = "client-edit:$editor:".$canonicalJson;}
        $digest = 'h1:' . hash_hmac('sha256', $canonicalJson, $this->digestKey);
        return $this->db->atomic(function () use ($request,$appId,$initial,$actor,$type,$version,$key,$digest,$canonicalJson,$correlation,$editor) {
            $this->db->query('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', [$key]);
            if ($actor !== null) {
                Credentials::lockAccess($this->db,$actor);
            }
            $existing = $this->db->row('SELECT o.*, a.app_id, p.owner_id AS public_owner FROM operations o JOIN configurations a ON a.id=o.configuration_id JOIN owners p ON p.id=a.owner_id WHERE idempotency_key=?', [$key]);
            if ($existing) {
                if (!is_string($existing['request_digest'] ?? null)) {throw new \RuntimeException('Missing idempotency digest.');}
                $expected = str_starts_with($existing['request_digest'], 'h1:') ? $digest : hash('sha256', $canonicalJson);
                if (!hash_equals($expected, $existing['request_digest']) || (!$initial && $existing['app_id'] !== $appId)) {
                    throw new Problem(409, 'IDEMPOTENCY_CONFLICT', 'Key was already used for a different request.');
                }
                $identity = $editor === null ? ['ownerId'=>$existing['public_owner']] : [];
                return $identity + ['appId'=>$existing['app_id'],'operationId'=>$existing['id'],'idempotencyKey'=>$key,'status'=>$existing['status'],'errors'=>[]];
            }
            $bootstrap = [];
            if ($initial) {
                $ownerId = Input::uuid();
                $owner = $this->db->row('INSERT INTO owners(owner_id) VALUES (?) RETURNING id', [$ownerId]);
                if (!is_int($owner['id'] ?? null)) {throw new \RuntimeException('Owner creation failed.');}
                $app = $this->db->row('INSERT INTO configurations(app_id,owner_id) VALUES (?,?) RETURNING id', [$appId,$owner['id']]);
                if (!is_int($app['id'] ?? null)) {throw new \RuntimeException('Configuration creation failed.');}
                $configuration = $app['id'];
                $bootstrap = ['ownerId'=>$ownerId] + $this->credentials->create('owner', $owner['id']);
            } else {
                $configuration = $actor['configuration_id'] ?? throw new Problem(401,'UNAUTHORIZED','Owner authentication required.');
            }
            $op = Input::uuid();
            $payload = $this->crypto->seal($request, "operation:$appId:$op");
            // Serialize the short admission check across API replicas, after hashing and encryption.
            $this->db->query('SELECT pg_advisory_xact_lock(1128485633,1)');
            $capacity = max(1, (int) (getenv('CCS_MAX_PENDING') ?: 10000));
            if ($this->db->row('SELECT id FROM outbox_events LIMIT 1 OFFSET ?::int', [$capacity - 1])) {
                throw new Problem(503, 'OVERLOADED', 'Pending work exceeds the configured limit.');
            }
            $this->db->query('INSERT INTO operations(id,configuration_id,idempotency_key,request_digest,type,expected_version,callback_uri,correlation_id,client_credential) VALUES (?,?,?,?,?,?,?,?,?)', [$op,$configuration,$key,$digest,$type,$version,$request->callbackUri ?? null,$correlation ?? Input::uuid(),$editor]);
            $this->db->query('INSERT INTO operation_payloads(operation_id,document) VALUES (?,?)', [$op,json_encode($payload, JSON_THROW_ON_ERROR)]);
            if (isset($request->recoveryCommitment)) {
                $this->db->query("INSERT INTO registration_recovery(id,commitment,expires_at)
                    SELECT id,?,accepted_at + interval '24 hours' FROM operations WHERE id=?", [$request->recoveryCommitment,$op]);
            }
            $this->db->query('INSERT INTO outbox_events(operation_id) VALUES (?)', [$op]);
            return $bootstrap + ['appId'=>$appId,'operationId'=>$op,'idempotencyKey'=>$key,'status'=>'accepted','errors'=>[]];
        });
    }

    /** @return array{mixed,string,?stdClass} */
    public function snapshot(int $configuration, string $appId, int $version): array
    {
        $row = $this->db->row("SELECT document,snapshot_kind, to_char(committed_at AT TIME ZONE 'UTC','YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS updated FROM configuration_versions WHERE configuration_id=? AND version=?", [$configuration,$version]);
        if (!$row) {
            throw new Problem(404, 'VERSION_NOT_FOUND', 'Configuration version is unavailable.');
        }
        if (!is_string($row['updated'] ?? null)) {throw new \RuntimeException('Version timestamp unavailable.');}
        $kind = $row['snapshot_kind'] ?? null;
        if (!is_string($kind)) {throw new \RuntimeException('Missing snapshot kind.');}
        $stored = $this->crypto->open(Envelope::fromJson($row['document'] ?? null), "$kind:$appId:$version");
        if ($kind === 'version') {
            return [$stored,$row['updated'],null];
        }
        if ($kind !== 'layered-version' || !$stored instanceof stdClass || !property_exists($stored,'configuration') ||
            !($stored->inheritance ?? null) instanceof stdClass) {
            throw new \RuntimeException('Invalid layered snapshot.');
        }
        return [$stored->configuration,$row['updated'],$stored->inheritance];
    }

    public function process(string $id): void
    {
        if ($this->db->pdo->inTransaction()) {
            throw new \LogicException('Operation processing requires an independent transaction.');
        }
        $op = $this->db->row("SELECT o.*,o.xmin::text AS revision,a.app_id,a.version AS base_version,p.owner_id AS public_owner,c.client_id AS editing_client
            FROM operations o JOIN configurations a ON a.id=o.configuration_id JOIN owners p ON p.id=a.owner_id
            LEFT JOIN credentials k ON k.id=o.client_credential LEFT JOIN clients c ON c.id=k.client_id AND c.configuration_id=a.id
            WHERE o.id=? AND o.status IN ('accepted','queued','processing') AND (o.retry_after IS NULL OR o.retry_after<=clock_timestamp())", [$id]);
        if (!$op) {
            return;
        }
        if (!is_string($op['id']) || !is_string($op['app_id']) || !is_string($op['type']) ||
            !is_string($op['revision']) || !is_string($op['public_owner']) || !is_int($op['base_version']) ||
            !is_int($op['configuration_id']) || ($op['expected_version'] !== null && !is_int($op['expected_version'])) ||
            !is_int($op['processing_attempts']) || ($op['correlation_id'] !== null && !is_string($op['correlation_id'])) ||
            ($op['callback_uri'] !== null && !is_string($op['callback_uri'])) ||
            ($op['client_credential'] !== null && !is_string($op['client_credential'])) ||
            ($op['editing_client'] !== null && !is_string($op['editing_client'])) ||
            (($op['client_credential'] === null) !== ($op['editing_client'] === null))) {
            throw new \RuntimeException('Invalid stored operation.');
        }
        $failure = null;
        $prepared = null;
        if ($op['expected_version'] === null || $op['expected_version'] === $op['base_version']) {
            try {
                $prepared = $this->prepare($op);
            } catch (\Throwable $error) {
                $failure = $error;
            }
        }
        $this->db->atomic(function () use ($id,$op,$prepared,$failure) {
            // A duplicate delivery or an initial-registration retry may have superseded this attempt.
            if (!$this->db->row('SELECT id FROM operations WHERE id=? AND xmin::text=? FOR UPDATE', [$id,$op['revision']])) {
                return;
            }
            $config = $this->db->row('SELECT * FROM configurations WHERE id=? FOR UPDATE', [$op['configuration_id']]);
            if (!is_int($config['id'] ?? null) || !is_string($config['app_id'] ?? null) ||
                !is_int($config['version'] ?? null) || !is_bool($config['revoked'] ?? null)) {
                throw new \RuntimeException('Invalid stored configuration.');
            }
            $this->db->query('SAVEPOINT apply_change');
            try {
                if ($op['client_credential'] !== null && ($config['revoked'] ||
                    !$this->db->row('SELECT k.id FROM credentials k JOIN clients c ON c.id=k.client_id WHERE k.id=?
                        AND c.configuration_id=? AND NOT c.revoked AND NOT k.revoked
                        AND (k.valid_until IS NULL OR k.valid_until>clock_timestamp()) FOR SHARE OF k,c',
                    [$op['client_credential'],$config['id']]))) {
                    throw new Problem(403,'FORBIDDEN','Client access is unavailable.');
                }
                if ($op['expected_version'] !== null && $op['expected_version'] !== $config['version']) {
                    throw new Problem(409, 'VERSION_CONFLICT', 'Configuration version changed.');
                }
                if ($op['base_version'] !== $config['version']) {
                    // A prerequisite version became available during preparation. The durable outbox will retry.
                    return;
                }
                if ($failure !== null) {
                    throw $failure;
                }
                if ($prepared === null) {throw new \RuntimeException('Prepared snapshot unavailable.');}
                $this->commit($op, $config, ...$prepared);
            } catch (Problem $failure) {
                $this->db->query('ROLLBACK TO SAVEPOINT apply_change');
                $status = $failure->status === 409 ? 'conflict' : 'failed';
                if ($op['type'] === 'create') {
                    $this->db->query("UPDATE configurations SET state='failed' WHERE id=?", [$config['id']]);
                }
                $this->finish($op, $status, $failure->errors);
            } catch (\Throwable $failure) {
                // Roll back the whole transaction on database/connection errors. The broker redelivers.
                if ($failure instanceof \PDOException) {
                    throw $failure;
                }
                $this->db->query('ROLLBACK TO SAVEPOINT apply_change');
                $attempt = $op['processing_attempts'] + 1;
                if ($attempt >= max(1, (int)(getenv('CCS_WORKER_ATTEMPTS') ?: 8))) {
                    $this->db->query('INSERT INTO dead_letters(operation_id,reason) VALUES (?,?)', [$id,'PROCESSING_FAILED']);
                    if ($op['type'] === 'create') {
                        $this->db->query("UPDATE configurations SET state='failed' WHERE id=?", [$config['id']]);
                    }
                    $this->finish($op, 'failed', [['code'=>'PROCESSING_FAILED','message'=>'Operation exhausted processing attempts.']]);
                } else {
                    $delay = min(300, 2 ** min(9,$attempt));
                    $this->db->query("UPDATE operations SET processing_attempts=?,status='queued',retry_after=now()+?::int*interval '1 second' WHERE id=?", [$attempt,$delay,$id]);
                    $this->db->query("UPDATE outbox_events SET next_attempt_at=now()+?::int*interval '1 second' WHERE operation_id=?", [$delay,$id]);
                }
            }
        });
    }

    /** @param Work $op
     * @return array{mixed,?int,?string,?stdClass}
     */
    private function prepare(array $op): array
    {
        $type = $op['type'];
        $row = $this->db->row('SELECT document FROM operation_payloads WHERE operation_id=?', [$op['id']]);
        $body = $this->crypto->open(Envelope::fromJson($row['document'] ?? null), "operation:{$op['app_id']}:{$op['id']}");
        if (!$body instanceof \stdClass) {throw new \RuntimeException('Invalid stored operation payload.');}
        $source = $type === 'revert' ? ($body->revertToVersion ?? null) : null;
        $deadline = $body->expiresAt ?? null;
        if (($deadline !== null && !is_string($deadline)) || ($type === 'revert' && $source === null) ||
            ($source !== null && !is_int($source))) {
            throw new \RuntimeException('Invalid stored operation payload.');
        }
        $previous = null;
        $inheritance = null;
        if (in_array($type, ['revert','partial','revoke','reinstate'], true)) {
            [$previous,,$inheritance] = $this->snapshot($op['configuration_id'], $op['app_id'], $source ?? $op['base_version']);
        }
        $document = match ($type) {
            'create','full' => $body->configuration,
            'partial' => $op['editing_client'] === null ? ConfigurationWrite::Partial->apply($previous, $body->configuration)
                : ClientEdit::update($previous,$inheritance,$op['editing_client'],$body->configuration),
            default => $previous
        };
        if (!in_array($type, ['revoke','reinstate'], true)) {
            $document = Template::normalize($document, $op['public_owner'], $this->validateDestination ?? Destination::resolve(...), (int)(getenv('CCS_MAX_CLIENTS') ?: 10000));
            if (property_exists($body,'inheritance')) {
                $inheritance = $body->inheritance;
            }
            if ($inheritance !== null) {
                ConfigurationLayers::validate($inheritance, $document);
            }
            if (strlen(DocumentJson::encode(self::snapshotPayload($document, $inheritance))) > (int)(getenv('CCS_MAX_DOCUMENT') ?: 2097152)) {
                throw new Problem(413, 'DOCUMENT_TOO_LARGE', 'Resolved template exceeds the configured size limit.');
            }
        }
        return [$document,$source,$deadline,$inheritance];
    }

    private static function snapshotPayload(mixed $document, ?stdClass $inheritance): mixed
    {
        return $inheritance === null ? $document : (object)['configuration'=>$document,'inheritance'=>$inheritance];
    }

    /** @param Work $op
     * @param ConfigurationRow $config
     */
    private function commit(array $op, array $config, mixed $document, ?int $source, ?string $deadline, ?stdClass $inheritance): void
    {
        $version = $config['version'] + 1;
        $type = $op['type'];
        if ($type !== 'revoke' && $type !== 'reinstate') {
            $registry = $document instanceof stdClass ? ($document->clientIds ?? new stdClass()) : new stdClass();
            if (!$registry instanceof stdClass) {throw new \RuntimeException('Invalid stored client registry.');}
            $this->syncClients($config['id'],$op['id'],$registry);
        }
        $kind = $inheritance === null ? 'version' : 'layered-version';
        $sealed = $this->crypto->seal(self::snapshotPayload($document, $inheritance), "$kind:{$config['app_id']}:$version");
        $row = $this->db->row('INSERT INTO configuration_versions(configuration_id,version,source_version,document,snapshot_kind) VALUES (?,?,?,?,?) RETURNING id', [$config['id'],$version,$source,json_encode($sealed, JSON_THROW_ON_ERROR),$kind]);
        $revoked = match ($type) { 'revoke' => true, 'reinstate' => false, default => $config['revoked'] };
        if (!is_int($row['id'] ?? null)) {throw new \RuntimeException('Version creation failed.');}
        $changed = $this->db->query("UPDATE configurations SET current_version_id=?,version=?,revoked=?,state='active'
            WHERE id=? AND (?::timestamptz IS NULL OR clock_timestamp() < ?::timestamptz)",
            [$row['id'],$version,$revoked ? 'true':'false',$config['id'],$deadline,$deadline]);
        if ($changed->rowCount() !== 1) {
            // The savepoint also rolls back the staged snapshot, registry and credential changes.
            throw new Problem(422,'OPERATION_EXPIRED','The write deadline passed before the version could advance.');
        }
        $this->finish($op, 'completed', [], $version);
        if (!$revoked) {
            $clients = $this->db->query('SELECT id,callback_uri FROM clients WHERE configuration_id=? AND NOT revoked AND callback_uri IS NOT NULL', [$config['id']]);
            foreach ($clients as $client) {
                if (!is_array($client) || !is_int($client['id'] ?? null) || !is_string($client['callback_uri'] ?? null)) {
                    throw new \RuntimeException('Invalid client subscription.');
                }
                $this->notify($op, $client['callback_uri'], 'versionChanged', 'completed', [], $version, $client['id']);
            }
        }
    }

    private function syncClients(int $configuration, string $op, stdClass $registry): void
    {
        $rows = $this->db->query('SELECT * FROM clients WHERE configuration_id=?', [$configuration])->fetchAll();
        $old = [];
        foreach ($rows as $client) {
            if (!is_array($client) || !is_string($client['client_id'] ?? null) || !is_int($client['id'] ?? null) ||
                !is_bool($client['revoked'] ?? null) || !array_key_exists('callback_uri',$client) ||
                ($client['callback_uri'] !== null && !is_string($client['callback_uri']))) {
                throw new \RuntimeException('Invalid stored client record.');
            }
            $old[$client['client_id']] = $client;
        }
        foreach (get_object_vars($registry) as $external => $overlay) {
            $external = DocumentJson::wireName((string)$external);
            if (str_contains($external,"\0")) {
                throw new Problem(400,'INVALID_CLIENTS','Client identifiers must be PostgreSQL text.');
            }
            $client = $old[$external] ?? null;
            if (!$overlay instanceof stdClass) {throw new \RuntimeException('Invalid stored client override.');}
            $uri = $overlay->{'$callbackUri'} ?? null;
            if (!$client) {
                $client = $this->db->row('INSERT INTO clients(configuration_id,client_id,callback_uri) VALUES (?,?,?) RETURNING id', [$configuration,$external,$uri]);
                if (!is_int($client['id'] ?? null)) {throw new \RuntimeException('Client creation failed.');}
                $this->credentials->create('client', $client['id'], $op);
            } else {
                if ($client['revoked'] || $uri !== $client['callback_uri']) {
                    $this->db->query('UPDATE clients SET revoked=false,callback_uri=? WHERE id=?', [$uri,$client['id']]);
                }
                if ($client['revoked']) {
                    $this->credentials->create('client', $client['id'], $op);
                }
            }
            unset($old[$external]);
        }
        foreach ($old as $client) {
            if (!$client['revoked']) {
                $this->db->query('UPDATE clients SET revoked=true WHERE id=?', [$client['id']]);
                $this->db->query('UPDATE credentials SET revoked=true WHERE client_id=? AND NOT revoked', [$client['id']]);
            }
        }
    }

    /** @param Work $op
     * @param array<array-key,mixed> $errors
     */
    private function finish(array $op, string $status, array $errors, ?int $version = null): void
    {
        $this->db->query('UPDATE operations SET status=?, errors=?, result_version=?,terminal_at=clock_timestamp() WHERE id=?', [$status,json_encode($errors, JSON_THROW_ON_ERROR),$version,$op['id']]);
        $this->db->query('DELETE FROM outbox_events WHERE operation_id=?', [$op['id']]);
        $this->db->query("INSERT INTO audit_events(configuration_id,operation_id,action,outcome,actor_type,actor_id,correlation_id)
            SELECT a.id,?,?,?,?,coalesce(?::text,p.owner_id::text),?::uuid FROM configurations a JOIN owners p ON p.id=a.owner_id WHERE a.id=?", [$op['id'],$op['type'],$status,$op['editing_client'] === null ? 'owner' : 'client',$op['editing_client'],$op['correlation_id'],$op['configuration_id']]);
        if ($op['callback_uri'] !== null) {
            $this->notify($op, $op['callback_uri'], 'operationFinished', $status, $errors, $version, null);
        }
    }

    /** @param Work $op
     * @param array<array-key,mixed> $errors
     */
    private function notify(array $op, string $uri, string $event, string $status, array $errors, ?int $version, ?int $client): void
    {
        $id = Input::uuid();
        $payload = ['deliveryId'=>$id,'operationId'=>$op['id'],'appId'=>$op['app_id'],'eventType'=>$event,'status'=>$status,'version'=>$version,'errors'=>$errors];
        if ($version !== null) {
            $payload['lastUpdate'] = $this->db->row("SELECT to_char(committed_at AT TIME ZONE 'UTC','YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS time FROM configuration_versions WHERE configuration_id=? AND version=?", [$op['configuration_id'],$version])['time'] ?? throw new \RuntimeException('Missing committed version timestamp.');
        }
        $generation = \CCS\Notifications\CallbackKeys::generation($this->db, $op['configuration_id'], $client, $uri);
        $this->db->query('INSERT INTO notification_deliveries(id,operation_id,client_id,callback_uri,event,key_generation) VALUES (?,?,?,?,?,?)', [$id,$op['id'],$client,$uri,json_encode($payload, JSON_THROW_ON_ERROR),$generation]);
    }
}
