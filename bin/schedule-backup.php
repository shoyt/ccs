<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
umask(0077);
$certificateLogin = \CCS\Runtime::certificateDatabaseLogin();
if (!$certificateLogin && getenv('PGPASSWORD_FILE')) {
    putenv('PGPASSWORD='.\CCS\Runtime::secret('PGPASSWORD'));
}
$role = $argv[1] ?? '';
if (!in_array($role, ['backup','verify'], true)) {
    exit(2);
}
$interval = $role === 'backup' ? \CCS\Recovery\BackupSchedule::interval() : 604800;
$state = (getenv('CCS_SCHEDULE_DIR') ?: '/schedule') . '/' . $role;
if (!is_dir(dirname($state))) {
    throw new RuntimeException('Scheduler state volume is required.');
}
$lock = fopen($state . '.lock','c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(1);
}

/** @param list<string> $args
 * @return array<array-key,mixed>
 */
function runBackup(array $args): array
{
    $proc = proc_open([PHP_BINARY,__DIR__.'/backup.php',...$args], [0=>STDIN,1=>['pipe','w'],2=>STDERR], $pipes);
    if (!is_resource($proc)) {throw new RuntimeException('Backup subprocess unavailable.');}
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($proc) !== 0) {
        throw new RuntimeException('Backup child process failed.');
    }
    if ($out === false) {throw new RuntimeException('Backup subprocess output unavailable.');}
    $result = trim($out) === '' ? [] : json_decode($out,true,flags:JSON_THROW_ON_ERROR);
    if (!is_array($result)) {throw new RuntimeException('Invalid backup subprocess result.');}
    return $result;
}

/** @return array<array-key,mixed> */
function verifyLatest(): array
{
    $checkpoint = json_decode(\CCS\Runtime::secret('CCS_BACKUP_CHECKPOINT'),true,8,JSON_THROW_ON_ERROR);
    if (!is_array($checkpoint) || !is_string($checkpoint['artifact'] ?? null)) {
        throw new RuntimeException('Invalid recovery checkpoint.');
    }
    $id = $checkpoint['artifact'];
    \CCS\Recovery\ObjectStore::checkId($id);
    $host = getenv('PGHOST');
    if ($host !== 'restore-db' || getenv('CCS_RESTORE_ISOLATED') !== '1') {
        throw new RuntimeException('Use the dedicated restore network.');
    }
    $admin = new PDO('pgsql:host=restore-db;dbname=postgres',getenv('PGUSER') ?: null,
        \CCS\Runtime::certificateDatabaseLogin() ? null : (getenv('PGPASSWORD') ?: null));
    $dbName = 'ccs_restore_' . bin2hex(random_bytes(12));
    $keyDir = '/tmp/' . $dbName;
    $admin->exec("CREATE DATABASE $dbName");
    try {
        putenv("PGDATABASE=$dbName");
        putenv("CCS_DSN=pgsql:host=restore-db;dbname=$dbName");
        putenv("CCS_KEY_DIR=$keyDir");
        return runBackup(['verify',$id]);
    } finally {
        $admin->exec("DROP DATABASE $dbName");
        foreach (['root','ring','lock'] as $file) {
            if (is_file("$keyDir/$file")) {
                unlink("$keyDir/$file");
            }
        }
        if (is_dir($keyDir)) {
            rmdir($keyDir);
        }
    }
}

/** @param array<array-key,mixed> $result */
function checkpoint(string $state, array $result): void
{
    \CCS\Crypto\DurableFile::write($state,json_encode($result, JSON_THROW_ON_ERROR));
}

$once = in_array('--once',$argv ?? [],true);
do {
    $bytes = is_file($state) ? file_get_contents($state) : '{}';
    $previous = is_string($bytes) ? json_decode($bytes,true,flags:JSON_THROW_ON_ERROR) : null;
    if (!is_array($previous) || !is_int($previous['completedAt'] ?? 0) ||
        (isset($previous['pendingId']) && !is_string($previous['pendingId']))) {
        throw new RuntimeException('Invalid schedule checkpoint.');
    }
    if (time() >= ($previous['completedAt'] ?? 0) + $interval) {
        try {
            if ($role === 'backup') {
                if (isset($previous['pendingId'])) {
                    $result = ['backupId'=>$previous['pendingId'], 'status'=>'completed'];
                } else {
                    $result = runBackup(['create','--local-only']);
                    if (!is_string($result['backupId'] ?? null)) {throw new RuntimeException('New backup identity unavailable.');}
                    checkpoint($state, ['pendingId'=>$result['backupId'], 'completedAt'=>$previous['completedAt'] ?? 0]);
                }
                if (getenv('CCS_S3_ENDPOINT')) {
                    $id = $result['backupId'] ?? null;
                    if (!is_string($id)) {throw new RuntimeException('Pending backup identity unavailable.');}
                    \CCS\Recovery\ObjectStore::checkId($id);
                    runBackup(['upload',$id]);
                }
                runBackup(['retain']);
            } else {
                $result = verifyLatest();
            }
            $result += ['job'=>$role,'completedAt'=>time()];
            checkpoint($state, $result);
            echo json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
        } catch (Throwable $e) {
            file_put_contents($state.'.failed', (string)time(), LOCK_EX);
            error_log(json_encode(['severity'=>'alert','job'=>$role,'status'=>'failed','category'=>get_class($e)],JSON_THROW_ON_ERROR));
            if ($once) {
                exit(1);
            }
        }
    }
    if (!$once) {
        sleep(60);
    }
} while (!$once);
