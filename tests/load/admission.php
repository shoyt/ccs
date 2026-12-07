<?php

declare(strict_types=1);

use CCS\Api\Admission;
use CCS\Persistence\Migrations;
use CCS\Runtime;

require dirname(__DIR__,2).'/bootstrap.php';

// Exercise the packaged admission query directly, without including network latency to a web client.
$db = Runtime::db();
if (getenv('CCS_FAULT_FIXTURE') !== 'disposable' || $db->row('SELECT current_database() AS name')['name'] !== 'ccs_test') {
    throw new RuntimeException('Use a new disposable ccs_test database.');
}
$requests = 250;
if (($argv[1] ?? '') === 'worker') {
    $db->query("SELECT set_config('application_name',?,false)",[$argv[2]]);
    echo "ready\n";
    fflush(STDOUT);
    if (trim((string)fgets(STDIN)) !== 'start') {
        exit(1);
    }
    $times = [];
    for ($i=0; $i<$requests; ++$i) {
        $start = hrtime(true);
        Admission::check($db,$argv[3],'/api/v1/get');
        $times[] = (int)((hrtime(true)-$start)/1000);
    }
    echo json_encode($times,JSON_THROW_ON_ERROR);
    return;
}

Migrations::apply($db);
if ($db->row('SELECT 1 FROM request_limits LIMIT 1')) {
    throw new RuntimeException('The admission benchmark requires an empty request-limit table.');
}
$workers = 4;
$report = [];
foreach (['sharedAddress','separateAddresses'] as $scenario) {
    $jobs = [];
    $latencies = [];
    $samples = 0;
    $blockedSamples = 0;
    $before = $db->row('SELECT count(*) AS n FROM request_limits')['n'];
    try {
        for ($index=0; $index<$workers; ++$index) {
            $address = $scenario === 'sharedAddress' ? '192.0.2.100' : '192.0.2.'.($index+1);
            $process = proc_open([PHP_BINARY,__FILE__,'worker',$scenario,$address],
                [0=>['pipe','r'],1=>['pipe','w'],2=>STDERR],$pipes);
            if (!is_resource($process)) {
                throw new RuntimeException('Could not start an admission worker.');
            }
            $jobs[] = [$process,$pipes];
            if (trim((string)fgets($pipes[1])) !== 'ready') {
                throw new RuntimeException('Admission worker failed to initialize.');
            }
        }
        $start = hrtime(true);
        foreach ($jobs as [, $pipes]) {
            fwrite($pipes[0],"start\n");
            fflush($pipes[0]);
        }
        do {
            $state = $db->row("SELECT count(*) AS sessions, count(*) FILTER (WHERE wait_event_type='Lock') AS waiting
                FROM pg_stat_activity WHERE application_name=?",[$scenario]);
            ++$samples;
            $blockedSamples += (int)($state['waiting'] > 0);
            usleep(2000);
        } while ($state['sessions'] > 0 && hrtime(true)-$start < 30_000_000_000);
        $elapsed = (hrtime(true)-$start)/1e9;
        if ($state['sessions'] > 0) {
            throw new RuntimeException('Admission workers exceeded the observation window.');
        }
        foreach ($jobs as $index=>[$process,$pipes]) {
            $values = json_decode(stream_get_contents($pipes[1]),true,flags:JSON_THROW_ON_ERROR);
            fclose($pipes[0]);
            fclose($pipes[1]);
            $exit = proc_close($process);
            unset($jobs[$index]);
            if ($exit !== 0 || count($values) !== $requests) {
                throw new RuntimeException('Incomplete admission worker result.');
            }
            array_push($latencies,...$values);
        }
    } finally {
        foreach ($jobs as [$process,$pipes]) {
            fclose($pipes[0]);
            fclose($pipes[1]);
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            proc_close($process);
        }
    }
    sort($latencies,SORT_NUMERIC);
    $total = count($latencies);
    $rows = $db->row('SELECT count(*) AS n FROM request_limits')['n'] - $before;
    if ($rows !== ($scenario === 'sharedAddress' ? 1 : $workers)) {
        throw new RuntimeException('Unexpected admission table growth.');
    }
    $report[$scenario] = ['workers'=>$workers,'admitted'=>$total,'requestsPerSecond'=>round($total/$elapsed,1),
        'p50Us'=>$latencies[(int)ceil($total*.50)-1], 'p95Us'=>$latencies[(int)ceil($total*.95)-1],
        'p99Us'=>$latencies[(int)ceil($total*.99)-1], 'addedRows'=>$rows,'observations'=>$samples,'observationsWithLockWait'=>$blockedSamples];
}
echo json_encode($report,JSON_THROW_ON_ERROR).PHP_EOL;
