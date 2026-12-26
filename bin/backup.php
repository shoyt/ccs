<?php

declare(strict_types=1);

use CCS\Api\Input;
use CCS\Crypto\KeyStore;
use CCS\Crypto\DurableFile;
use CCS\Recovery\Archive;
use CCS\Recovery\Recipient;
use CCS\Recovery\ObjectStore;
use CCS\Recovery\Retention;
use CCS\Recovery\SignedBundle;
use CCS\Runtime;

require dirname(__DIR__) . '/bootstrap.php';
umask(0077);

/** @return resource */
function backupStream(string $path, string $mode)
{
    $stream = fopen($path,$mode);
    if ($stream === false) {
        throw new RuntimeException('Backup stream unavailable.');
    }
    return $stream;
}

/** @param list<string> $command
 * @param callable(resource):void $transfer
 */
function pg(array $command, callable $transfer, bool $writing): void
{
    $pipe = $writing ? 0 : 1;
    $handles = [0=>STDIN,1=>STDOUT,2=>STDERR];
    $handles[$pipe] = ['pipe', $writing ? 'r' : 'w'];
    $proc = proc_open($command, $handles, $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('PostgreSQL client unavailable.');
    }
    try {
        if (!is_resource($pipes[$pipe] ?? null)) {
            throw new RuntimeException('PostgreSQL transfer pipe unavailable.');
        }
        $transfer($pipes[$pipe]);
    } finally {
        if (is_resource($pipes[$pipe] ?? null)) {fclose($pipes[$pipe]);}
        $exit = proc_close($proc);
    }
    if ($exit !== 0) {
        throw new RuntimeException('PostgreSQL client failed.');
    }
}

try {
    if (($argv[1] ?? '') === 'recipient:init') {
        Recipient::generate($argv[2] ?? throw new RuntimeException('Specify a new private directory.'));
        exit(0);
    }
    $base = getenv('CCS_BACKUP_DIR') ?: '/backups';
    $certificateLogin = Runtime::certificateDatabaseLogin();
    if (!$certificateLogin && getenv('PGPASSWORD_FILE')) {
        putenv('PGPASSWORD='.Runtime::secret('PGPASSWORD'));
    }
    $dir = getenv('CCS_KEY_DIR') ?: '/run/ccs/keys';
    if (($argv[1] ?? '') === 'create') {
        $scope = Runtime::secret('CCS_BACKUP_SCOPE');
        $cert = getenv('CCS_BACKUP_CERT_FILE') ?: throw new RuntimeException('Backup verification certificate required.');
        $signer = getenv('CCS_BACKUP_SIGNER_FILE') ?: throw new RuntimeException('Backup signer required.');
        $source = new PDO('pgsql:host='.getenv('PGHOST').';dbname='.getenv('PGDATABASE'),getenv('PGUSER') ?: null,
            $certificateLogin ? null : Runtime::secret('PGPASSWORD'));
        // Allocate in snapshot order. Automatically release the session lock on writer death.
        $source->query('SELECT pg_advisory_lock(9941803)');
        $statement = $source->query("SELECT nextval('ccs.backup_manifest_sequence')");
        if (!$statement) {throw new RuntimeException('Backup sequence unavailable.');}
        $sequence = (int)$statement->fetchColumn();
        $id = gmdate('Ymd\THis\Z') . '-' . Input::uuid();
        $stage = "$base/.$id";
        if (!is_dir($base) || !mkdir($stage, 0700)) {
            throw new RuntimeException('Backup destination unavailable.');
        }
        $ownsStage = true;
        $recipient = Runtime::secret('CCS_BACKUP_PUBLIC');
        [$capsule,$key] = Recipient::encapsulate($recipient, $id);
        DurableFile::write("$stage/recipient",$capsule);
        $out = backupStream("$stage/database",'xb');
        try {
            pg(['pg_dump','--format=custom','--no-owner','--no-acl'], static fn ($in) => Archive::seal($in, $out, $key, "$id:database"), false);
            if (!fsync($out)) {throw new RuntimeException('Backup database synchronization failed.');}
        } finally {
            fclose($out);
        }
        // Keys are append-retained and captured after the database snapshot.
        $lock = fopen("$dir/lock", 'r');
        if (!$lock || !flock($lock, LOCK_SH)) {
            throw new RuntimeException('Key store unavailable.');
        }
        try {
            $material = [];
            foreach (['root','ring'] as $name) {
                $content = file_get_contents("$dir/$name");
                if ($content === false || $content === '') {
                    throw new RuntimeException('Incomplete key store.');
                }
                $material[$name] = $content;
            }
        } finally {
            fclose($lock);
        }
        $in = backupStream('php://memory','w+b');
        try {
            $bytes = json_encode($material, JSON_THROW_ON_ERROR);
            if (fwrite($in,$bytes) !== strlen($bytes) || !rewind($in)) {
                throw new RuntimeException('Key staging failed.');
            }
            $out = backupStream("$stage/keys",'xb');
            try {
                Archive::seal($in,$out,$key,"$id:keys");
                if (!fsync($out)) {throw new RuntimeException('Backup key synchronization failed.');}
            } finally {
                fclose($out);
            }
        } finally {
            fclose($in);
        }
        $recipientBytes = base64_decode(trim($recipient),true);
        if ($recipientBytes === false) {throw new RuntimeException('Invalid backup recipient.');}
        SignedBundle::sign($stage,'backup',$scope,$sequence,['backupId'=>$id,'schema'=>'010_wrap_usage',
            'recipientSha256'=>hash('sha256',$recipientBytes),
            'encryption'=>'ML-KEM-768/HKDF-SHA256/XChaCha20-Poly1305'],$cert,$signer);
        if (!rename($stage, "$base/$id")) {
            throw new RuntimeException('Backup publication failed.');
        }
        $ownsStage = false;
        DurableFile::syncDirectory($base);
        $source = null;
        if (getenv('CCS_S3_ENDPOINT') && !in_array('--local-only', $argv, true)) {
            (new ObjectStore())->upload($base, $id);
        }
        echo json_encode(['backupId'=>$id,'status'=>'completed'], JSON_THROW_ON_ERROR) . PHP_EOL;
    } elseif (($argv[1] ?? '') === 'fetch' || ($argv[1] ?? '') === 'upload') {
        $id = $argv[2] ?? '';
        $store = new ObjectStore();
        $store->{$argv[1]}($base, $id);
    } elseif (($argv[1] ?? '') === 'retain') {
        $ids = array_values(array_filter(scandir($base), static fn ($id) => preg_match('/^\d{8}T\d{6}Z-[a-f0-9-]{36}$/D', $id)
            && !is_link("$base/$id") && is_dir("$base/$id")));
        $expired = Retention::expired($ids, new DateTimeImmutable(), (int)(getenv('CCS_KEEP_DAYS') ?: 30),
            (int)(getenv('CCS_KEEP_WEEKS') ?: 12), (int)(getenv('CCS_KEEP_MONTHS') ?: 12),
            keepIntraday: \CCS\Recovery\BackupSchedule::interval() < 86400);
        foreach ($expired as $id) {
            if (getenv('CCS_S3_ENDPOINT')) {
                (new ObjectStore())->remove($id);
            }
            foreach ([...SignedBundle::BACKUP,SignedBundle::MANIFEST,SignedBundle::SIGNATURE] as $part) {
                if (is_file("$base/$id/$part") && !unlink("$base/$id/$part")) {
                    throw new RuntimeException('Retention removal failed.');
                }
            }
            if (!rmdir("$base/$id")) {
                throw new RuntimeException('Unexpected backup directory contents.');
            }
        }
    } elseif (($argv[1] ?? '') === 'verify') {
        $id = $argv[2] ?? '';
        if (!preg_match('/^\d{8}T\d{6}Z-[a-f0-9-]{36}$/D', $id) || !preg_match('/^ccs_restore_[a-z0-9_]+$/D', getenv('PGDATABASE') ?: '') ||
            file_exists($dir) || getenv('CCS_RESTORE_ISOLATED') !== '1') {
            throw new RuntimeException('Verification requires a fresh isolated restore target.');
        }
        $legacyRestore = in_array('--legacy-isolated',$argv,true);
        $historical = in_array('--historical-signed',$argv,true);
        if ($legacyRestore && $historical) {throw new RuntimeException('Conflicting historical recovery modes.');}
        $privateCopy = sys_get_temp_dir().'/.ccs-restore-'.bin2hex(random_bytes(16));
        $trust = getenv('CCS_BACKUP_CERT_FILE') ?: null;
        SignedBundle::copy("$base/$id",$privateCopy,'backup',$trust,$legacyRestore);
        register_shutdown_function(static fn () => SignedBundle::discard($privateCopy));
        if ($legacyRestore) {
            // Only an explicitly selected archive with independently retained hashes is eligible.
            $inventory = json_decode(Runtime::secret('CCS_HISTORICAL_INVENTORY'),true,8,JSON_THROW_ON_ERROR);
            $parts = is_file("$privateCopy/recipient") ? SignedBundle::BACKUP : ['database','keys'];
            if (!is_array($inventory) || ($inventory['backupId'] ?? null) !== $id ||
                !is_array($inventory['files'] ?? null) || array_keys($inventory['files']) !== $parts) {
                throw new RuntimeException('Historical recovery inventory mismatch.');
            }
            foreach ($parts as $part) {
                $expected = $inventory['files'][$part];
                $actual = hash_file('sha512',"$privateCopy/$part");
                if (!is_string($expected) || $actual === false || !hash_equals($expected,$actual)) {
                    throw new RuntimeException('Historical recovery checksum mismatch.');
                }
            }
            error_log(json_encode(['event'=>'authorizedHistoricalRestore','backupId'=>$id],JSON_THROW_ON_ERROR));
        } else {
            $identity = SignedBundle::inspect($privateCopy,'backup',Runtime::secret('CCS_BACKUP_SCOPE'),
                getenv('CCS_BACKUP_CERT_FILE') ?: throw new RuntimeException('Missing backup trust.'));
            if ($identity['artifact'] !== $id) {
                throw new RuntimeException('Archive identity mismatch.');
            }
            $latest = getenv('CCS_BACKUP_CHECKPOINT_FILE') ?: throw new RuntimeException('Missing recovery checkpoint.');
            if ($historical) {
                $approval = getenv('CCS_HISTORICAL_CHECKPOINT_FILE') ?: throw new RuntimeException('Missing authorized historical checkpoint.');
                $latestSequence = SignedBundle::historicalBackup($latest,$approval,$identity);
                $audit = ['event'=>'authorizedHistoricalRestore','backupId'=>$id,'selectedSequence'=>$identity['sequence'],
                    'currentSequence'=>$latestSequence,'manifestSha512'=>$identity['manifestSha512']];
                error_log(json_encode($audit,JSON_THROW_ON_ERROR));
            } else {
                SignedBundle::checkpoint($latest,$identity,'verify');
            }
        }
        $db = Runtime::db();
        $target = $db->row("SELECT current_database() AS name,to_regnamespace('ccs') AS existing");
        $database = getenv('PGDATABASE');
        if (!$database || ($target['name'] ?? null) !== $database || $target['existing']) {
            throw new RuntimeException('Restore target is not empty.');
        }
        $key = $legacyRestore && !is_file("$privateCopy/recipient")
            ? base64_decode(Runtime::secret('CCS_BACKUP_KEY'),true)
            : Recipient::recover(Runtime::secret('CCS_BACKUP_PRIVATE'),file_get_contents("$privateCopy/recipient") ?: throw new RuntimeException('Missing recovery capsule.'),$id);
        if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
            throw new RuntimeException('Invalid archive recovery key.');
        }
        $in = backupStream("$privateCopy/database",'rb');
        try {
            pg(['pg_restore','--exit-on-error','--single-transaction','--no-owner','--no-acl','--dbname',$database], static fn ($out) => Archive::open($in, $out, $key, "$id:database"), true);
        } finally {
            fclose($in);
        }
        \CCS\Persistence\Migrations::apply($db);
        if (in_array('--tier1',$argv,true)) {
            if ($legacyRestore) {throw new RuntimeException('Tier 1 restore requires a signed recovery point.');}
            $preReplay = [
                'tables'=>\CCS\Recovery\RecoveryWitness::verify($db,getenv('CCS_RECOVERY_WITNESS_FILE') ?: throw new RuntimeException('Missing independent recovery witness.')),
                'pending'=>$db->row("SELECT (SELECT count(*) FROM configurations WHERE state='pending') AS registrations,
                    (SELECT count(*) FROM notification_deliveries WHERE status='pending') AS callbacks"),
            ];
        }
        $db->query('UPDATE registration_recovery SET commitment=NULL WHERE commitment IS NOT NULL');
        $db->query("UPDATE configurations SET recovery_codes='{}' WHERE cardinality(recovery_codes)>0");
        $keys = backupStream('php://memory','w+b');
        try {
            $in = backupStream("$privateCopy/keys",'rb');
            try {
                Archive::open($in,$keys,$key,"$id:keys");
            } finally {
                fclose($in);
            }
            if (!rewind($keys) || ($bytes = stream_get_contents($keys)) === false) {
                throw new RuntimeException('Cannot read restored key material.');
            }
            $material = json_decode($bytes,true,flags:JSON_THROW_ON_ERROR);
        } finally {
            fclose($keys);
        }
        if (!is_array($material) || !is_string($material['root'] ?? null) || !is_string($material['ring'] ?? null)) {
            throw new RuntimeException('Invalid restored key material.');
        }
        $ring = json_decode($material['ring'],true,flags:JSON_THROW_ON_ERROR);
        if (!is_array($ring)) {throw new RuntimeException('Invalid restored key ring.');}
        if (!mkdir($dir, 0700)) {
            throw new RuntimeException('Restore key directory unavailable.');
        }
        DurableFile::write("$dir/root",$material['root']);
        DurableFile::write("$dir/ring",$material['ring']);
        $restored = new KeyStore($dir);
        $legacySigning = !array_key_exists('keyringVersion',$ring);
        // Fresh encryption generations must precede migration, signing changes and worker replay.
        $restored->prepareRestoredKeys();
        [$crypto] = $restored->load();
        $count = 0;
        $cursor = 0;
        do {
            $versions = $db->query('SELECT v.id,a.app_id,v.version,v.snapshot_kind,v.document FROM configuration_versions v
                JOIN configurations a ON a.id=v.configuration_id WHERE v.id>? ORDER BY v.id LIMIT 4', [$cursor])->fetchAll();
            foreach ($versions as $row) {
                if (!is_array($row) || !is_string($row['document'] ?? null) || !is_string($row['app_id'] ?? null) ||
                    !is_string($row['snapshot_kind'] ?? null) || !is_int($row['version'] ?? null) || !is_int($row['id'] ?? null)) {throw new RuntimeException('Invalid restored version.');}
                $record = json_decode($row['document'], true, flags: JSON_THROW_ON_ERROR);
                if (!is_array($record)) {throw new RuntimeException('Invalid restored envelope.');}
                $crypto->open($record, "{$row['snapshot_kind']}:{$row['app_id']}:{$row['version']}");
                $cursor = $row['id'];
                ++$count;
            }
        } while ($versions);
        $ops = Runtime::service()->ops;
        $cursor = 0;
        $replayed = 0;
        $deferred = 0;
        do {
            $pending = $db->query('SELECT e.id,e.operation_id,o.retry_after>now() AS deferred,a.app_id,p.document
                FROM outbox_events e JOIN operations o ON o.id=e.operation_id JOIN configurations a ON a.id=o.configuration_id
                LEFT JOIN operation_payloads p ON p.operation_id=o.id WHERE e.id>? ORDER BY e.id LIMIT 4', [$cursor])->fetchAll();
            foreach ($pending as $event) {
                if (!is_array($event) || !is_string($event['document'] ?? null) || !is_string($event['app_id'] ?? null) ||
                    !is_string($event['operation_id'] ?? null) || !is_int($event['id'] ?? null) ||
                    !is_bool($event['deferred'] ?? false)) {throw new RuntimeException('Invalid restored operation.');}
                $cursor = $event['id'];
                $operationId = $event['operation_id'];
                $record = json_decode($event['document'],true,flags:JSON_THROW_ON_ERROR);
                if (!is_array($record)) {throw new RuntimeException('Invalid restored operation envelope.');}
                $crypto->open($record, "operation:{$event['app_id']}:$operationId");
                if ($event['deferred'] ?? false) {
                    ++$deferred;
                    continue;
                }
                $ops->process($operationId);
                if ($db->row('SELECT id FROM outbox_events WHERE operation_id=?', [$operationId])) {
                    throw new RuntimeException('Restored work did not reach a terminal state.');
                }
                ++$replayed;
            }
        } while ($pending);
        if ($historical) {
            $db->query("INSERT INTO audit_events(action,outcome,actor_type,actor_id) VALUES ('historicalRestore','verified','system',?)",[$id]);
        }
        echo json_encode(['backupId'=>$id,'status'=>'verified','versionsDecrypted'=>$count,'operationsReplayed'=>$replayed,
            'deferredOperationsVerified'=>$deferred,'legacySigningMigrated'=>$legacySigning] +
            (isset($preReplay) ? ['preReplay'=>$preReplay] : []), JSON_THROW_ON_ERROR) . PHP_EOL;
    } else {
        throw new RuntimeException('Specify create or verify.');
    }
} catch (Throwable $failure) {
    if (($ownsStage ?? false) && is_string($stage ?? null) && is_dir($stage)) {
        foreach ([...SignedBundle::BACKUP,SignedBundle::MANIFEST,SignedBundle::SIGNATURE] as $part) {
            if (is_file("$stage/$part")) {
                unlink("$stage/$part");
            }
        }
        rmdir($stage);
    }
    fwrite(STDERR, 'Backup command failed (' . get_class($failure) . ").\n");
    exit(1);
}
