<?php

declare(strict_types=1);

use CCS\Recovery\SignedBundle;

require '/app/bootstrap.php';

// The caller mounts only the disposable archives and the backup writer's credentials.
$dir = sys_get_temp_dir().'/schedule-'.bin2hex(random_bytes(12));
$root = '/backups/scheduler-fixture';
if (!mkdir($dir,0700) || !mkdir($root,0700) || !putenv("CCS_SCHEDULE_DIR=$dir") || !putenv("CCS_BACKUP_DIR=$root")) {
    throw new RuntimeException('Could not prepare the test schedule.');
}
$run = static function (): string {
    $proc = proc_open([PHP_BINARY,'bin/schedule-backup.php','backup','--once'],
        [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>STDERR],$pipes);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($proc) !== 0 || !is_string($out)) {
        throw new RuntimeException('Scheduled backup failed.');
    }
    return $out;
};
$archives = static fn()=>glob("$root/*",GLOB_ONLYDIR);
$before = $archives();
// A database export can fail after producing bytes. Require the scheduler to retain the
// previous checkpoint and remove the unpublished ciphertext before a successful retry.
$bin = "$dir/bin";
mkdir($bin,0700);
$originalPath = getenv('PATH');
file_put_contents("$bin/pg_dump","#!/bin/sh\nprintf 'incomplete synthetic export'\nexit 1\n");
chmod("$bin/pg_dump",0700);
try {
    putenv("PATH=$bin:$originalPath");
    $proc = proc_open([PHP_BINARY,'bin/schedule-backup.php','backup','--once'],
        [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($proc) !== 1 || $out !== '' || !str_contains($err,'Backup command failed') ||
        !is_file("$dir/backup.failed") || is_file("$dir/backup") ||
        array_diff(scandir($root),['.','..'])) {
        throw new RuntimeException('An incomplete PostgreSQL export changed backup state.');
    }
    unlink("$dir/backup.failed");
    putenv("CCS_HEALTHY_PATH=$originalPath");
    $proc = proc_open([PHP_BINARY,'-d','disable_functions=sleep',__DIR__.'/scheduler-loop.php'],
        [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($proc) !== 0 || !str_contains($err,'"status":"failed"')) {
        throw new RuntimeException('Scheduled retry failed.');
    }
    echo "PASS scheduler recovered on the following iteration\n";
} finally {
    putenv("PATH=$originalPath");
    unlink("$bin/pg_dump");
    rmdir($bin);
}
$completed = json_decode($out,true,flags:JSON_THROW_ON_ERROR);
$id = $completed['backupId'] ?? '';
$after = $archives();
if (array_values(array_diff($after,$before)) !== ["$root/$id"] ||
    ($completed['job'] ?? null) !== 'backup' || ($completed['status'] ?? null) !== 'completed' ||
    !is_int($completed['completedAt'] ?? null)) {
    throw new RuntimeException('Expected one newly completed scheduled backup.');
}
$identity = SignedBundle::inspect("$root/$id",'backup','fixture','/writer/cert');
$state = "$dir/backup";
if ($identity['artifact'] !== $id || $completed !== json_decode(file_get_contents($state),true,flags:JSON_THROW_ON_ERROR)) {
    throw new RuntimeException('Scheduled checkpoint and signed archive disagree.');
}
// Re-create the durable state between local archive creation and retention.
file_put_contents($state,json_encode(['pendingId'=>$id,'completedAt'=>0],JSON_THROW_ON_ERROR));
$resumed = json_decode($run(),true,flags:JSON_THROW_ON_ERROR);
if (($resumed['backupId'] ?? null) !== $id || ($resumed['status'] ?? null) !== 'completed' ||
    $resumed !== json_decode(file_get_contents($state),true,flags:JSON_THROW_ON_ERROR) ||
    array_key_exists('pendingId',$resumed) || $run() !== '' || $archives() !== $after ||
    SignedBundle::inspect("$root/$id",'backup','fixture','/writer/cert') !== $identity) {
    throw new RuntimeException('Restart failed to preserve the signed archive and completed checkpoint.');
}
echo "PASS scheduled backup, pending archive recovery and duplicate suppression\n";
