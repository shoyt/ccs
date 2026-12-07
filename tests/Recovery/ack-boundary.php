<?php

declare(strict_types=1);

use CCS\Messaging\Broker;
use CCS\Runtime;
use CCS\Workers\Dispatcher;

require dirname(__DIR__,2).'/bootstrap.php';
if (getenv('CCS_FAULT_FIXTURE') !== 'disposable') {
    throw new RuntimeException('Dedicated disposable system required.');
}
$service = Runtime::service();
$phase = $argv[1] ?? 'parent';
if ($phase !== 'parent') {
    $target = $argv[2];
    $broker = new Broker();
    $broker->subscribe();
    echo $service->db->row('SELECT pg_backend_pid() AS pid')['pid'].PHP_EOL;
    fflush(STDOUT);
    $seen = false;
    while (!$seen) {
        $broker->next(static function ($id) use ($target,$phase,$service,&$seen) {
            $service->ops->process($id);
            if ($id === $target) {
                $seen = true;
                if ($phase === 'after-commit') {
                    exit(23); // Simulate abrupt loss after PostgreSQL commit and before STOMP ACK.
                }
            }
        });
    }
    exit(0);
}

function child(string $phase,string $id): array
{
    $proc = proc_open([PHP_BINARY,__FILE__,$phase,$id],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>STDERR],$pipes);
    stream_set_timeout($pipes[1],10);
    $pid = (int) fgets($pipes[1]);
    if ($pid <= 0) {
        proc_terminate($proc,9);
        throw new RuntimeException('Consumer failed to subscribe.');
    }
    fclose($pipes[1]);
    return [$proc,$pid];
}
$op = $service->ops->accept((object)['configuration'=>(object)['fixture'=>'commit-boundaries']],null);
$broker = new Broker();
Dispatcher::once($service->db,$broker);
$service->db->atomic(static function () use ($service,$op) {
    $service->db->row('SELECT id FROM configurations WHERE app_id=? FOR UPDATE',[$op['appId']]);
    [$proc,$pid] = child('before-commit',$op['operationId']);
    try {
        for ($n=0;$n<100;++$n) {
            $service->db->query('SELECT pg_stat_clear_snapshot()');
            $row = $service->db->row('SELECT wait_event_type FROM pg_stat_activity WHERE pid=?',[$pid]);
            if (($row['wait_event_type'] ?? '') === 'Lock') {
                return;
            }
            usleep(50000);
        }
        throw new RuntimeException('Consumer did not reach the pre-commit lock.');
    } finally {
        proc_terminate($proc,9);
        proc_close($proc);
    }
});
[$proc] = child('after-commit',$op['operationId']);
if (proc_close($proc) !== 23) {
    throw new RuntimeException('Consumer did not reach the post-commit boundary.');
}
[$proc] = child('ack',$op['operationId']);
if (proc_close($proc) !== 0) {
    throw new RuntimeException('Redelivery acknowledgement failed.');
}
$app = $service->db->row('SELECT version FROM configurations WHERE app_id=?',[$op['appId']]);
$audit = $service->db->row('SELECT count(*) AS n FROM audit_events WHERE operation_id=?',[$op['operationId']]);
if ($app['version'] !== 1 || $audit['n'] !== 1) {
    throw new RuntimeException('Duplicate or missing commit.');
}
echo json_encode(['beforeCommitKilled'=>true,'afterCommitBeforeAckKilled'=>true,'redeliveryAcked'=>true,'version'=>1,'auditEvents'=>1]).PHP_EOL;
