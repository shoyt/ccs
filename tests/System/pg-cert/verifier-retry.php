<?php

declare(strict_types=1);

require '/app/bootstrap.php';

if (!\CCS\Runtime::certificateDatabaseLogin() || getenv('PGHOST') !== 'restore-db' ||
    getenv('CCS_RESTORE_ISOLATED') !== '1' || getenv('CCS_FAULT_FIXTURE') !== 'disposable') {
    throw new RuntimeException('Use the isolated certificate-only recovery fixture.');
}
$db = \CCS\Runtime::db();
if ($db->row('SELECT current_database() AS db, current_user AS principal') !== ['db'=>'postgres','principal'=>'verify']) {
    throw new RuntimeException('Expected the disposable verifier database and role.');
}
$schedule = sys_get_temp_dir().'/verify-job-'.bin2hex(random_bytes(8));
mkdir($schedule,0700);
putenv("CCS_SCHEDULE_DIR=$schedule");
$databases = static fn () => $db->query("SELECT datname FROM pg_database ORDER BY datname")->fetchAll();
$before = $databases();
$run = static function (): array {
    $process = proc_open([PHP_BINARY,'bin/schedule-backup.php','verify','--once'],
        [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process),$output,$errors];
};
if (($argv[1] ?? '') === 'invalid-record') {
    $keyDirectories = glob('/tmp/ccs_restore_*',GLOB_ONLYDIR);
    $checkpoint = file_get_contents(getenv('CCS_BACKUP_CHECKPOINT_FILE'));
    [$code,$out,$err] = $run();
    if ($code !== 1 || $out !== '' || !str_contains($err,'Backup command failed (RuntimeException)') ||
        !str_contains($err,'"status":"failed"') || !is_file("$schedule/verify.failed") || is_file("$schedule/verify") ||
        $before !== $databases() || $keyDirectories !== glob('/tmp/ccs_restore_*',GLOB_ONLYDIR) ||
        $checkpoint !== file_get_contents(getenv('CCS_BACKUP_CHECKPOINT_FILE'))) {
        throw new RuntimeException('Invalid signed contents did not fail cleanly.');
    }
    echo "PASS recovery refusal, checkpoint preservation and isolated database and key cleanup\n";
    exit;
}
$lock = fopen("$schedule/verify.lock",'c');
if (!$lock || !flock($lock,LOCK_EX | LOCK_NB)) {throw new RuntimeException('Fixture lock unavailable.');}
try {
    if ($run() !== [1,'',''] || is_file("$schedule/verify.failed") || is_file("$schedule/verify")) {
        throw new RuntimeException('A competing verifier changed schedule state.');
    }
} finally {
    fclose($lock);
}
// Fail after CREATE DATABASE, before key recovery. Verify the scheduler releases
// the database and records the failure so the same checkpoint can be retried.
$archives = getenv('CCS_BACKUP_DIR');
putenv("CCS_BACKUP_DIR=$schedule/offline");
try {
    [$code,$out,$err] = $run();
    if ($code !== 1 || $out !== '' || !str_contains($err,'"status":"failed"') || !is_file("$schedule/verify.failed") ||
        is_file("$schedule/verify") || $before !== $databases()) {
        throw new RuntimeException('An unavailable archive left invalid verifier state.');
    }
} finally {
    putenv($archives === false ? 'CCS_BACKUP_DIR' : "CCS_BACKUP_DIR=$archives");
}
[$code,$out,$err] = $run();
$result = json_decode($out,true,flags:JSON_THROW_ON_ERROR);
if ($code !== 0 || $err !== '' || ($result['status'] ?? null) !== 'verified' || $result['job'] !== 'verify' ||
    $result !== json_decode(file_get_contents("$schedule/verify"),true,flags:JSON_THROW_ON_ERROR) ||
    $before !== $databases() || $run() !== [0,'','']) {
    throw new RuntimeException('Scheduled recovery failed its retry or ran twice.');
}
echo $out, "PASS competing verifier exclusion, failed restore cleanup and checkpoint retry\n";
