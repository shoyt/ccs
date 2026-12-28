<?php

declare(strict_types=1);

// Each process is a synthetic caller against the loopback-only staging terminator.
function exchange(string $route, ?array $body, ?string $token, string $metric): array
{
    global $policy,$hist;
    $host = $policy['host'];
    $port = $policy['port'];
    $curl = curl_init("https://$host:$port/api/v1/$route");
    $headers = ['Content-Type: application/json'];
    if ($token !== null) {$headers[] = 'Authorization: Bearer '.$token;}
    $options = [
        CURLOPT_PROXY=>'', CURLOPT_RESOLVE=>["$host:$port:127.0.0.1"], CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CAINFO=>'/trust/ca.crt',
        CURLOPT_CRLFILE=>'/trust/current.crl',CURLOPT_PINNEDPUBLICKEY=>'/trust/leaf-public.pem',
        CURLOPT_SSLVERSION=>CURL_SSLVERSION_TLSv1_3|CURL_SSLVERSION_MAX_TLSv1_3,
        CURLOPT_SSL_EC_CURVES=>'X25519MLKEM768',CURLOPT_SSL_SIGNATURE_ALGORITHMS=>'mldsa65',
        CURLOPT_SSL_SESSIONID_CACHE=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>3,
        CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,
    ];
    if ($body !== null) {$options[CURLOPT_POSTFIELDS] = json_encode($body,JSON_THROW_ON_ERROR);}
    if (!$curl || !curl_setopt_array($curl,$options)) {throw new RuntimeException('Strict client configuration failed.');}
    $start = hrtime(true);
    $response = curl_exec($curl);
    if (!is_string($response)) {throw new RuntimeException("TLS or network failure on $metric (".curl_errno($curl).').');}
    observe($hist,$metric,$start);
    if ($metric === 'read') {
        // Differences use timestamps from the same transfer, in microseconds.
        $connected = curl_getinfo($curl, CURLINFO_CONNECT_TIME_T);
        $tlsReady = curl_getinfo($curl, CURLINFO_APPCONNECT_TIME_T);
        $firstByte = curl_getinfo($curl, CURLINFO_STARTTRANSFER_TIME_T);
        $finished = curl_getinfo($curl, CURLINFO_TOTAL_TIME_T);
        $phases = ['readConnect'=>$connected, 'readTls'=>$tlsReady-$connected,
            'readTlsToFirstByte'=>$firstByte-$tlsReady, 'readBody'=>$finished-$firstByte];
        foreach ($phases as $phase => $microseconds) {
            recordDuration($hist, $phase, $microseconds * 1000);
        }
    }
    $status = curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
    $decoded = json_decode($response,true,flags:JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {throw new RuntimeException("Invalid JSON response on $metric.");}
    return [$status,$decoded];
}

function observe(array &$hist, string $metric, int $start): void
{
    recordDuration($hist, $metric, hrtime(true)-$start);
}

function recordDuration(array &$hist, string $metric, int $nanoseconds): void
{
    // Fixed two-millisecond bins. The last bucket records the bounded poll timeout.
    $bucket = min(30001,(int)ceil($nanoseconds/2000000));
    $hist[$metric][$bucket] = ($hist[$metric][$bucket] ?? 0)+1;
}

function requireHttp(array $result, int $expected): array
{
    [$code,$data] = $result;
    if ($code !== $expected) {throw new RuntimeException("Expected HTTP $expected, received $code.");}
    return $data;
}

function client(int $slot, string $out): void
{
    global $hist,$policy;
    $hist = [];
    $accepted = $committed = $reads = 0;
    $slowestWrite = null;
    $begin = hrtime(true);
    try {
        $claim = requireHttp(exchange('put',['configuration'=>['n'=>1,'fixture'=>str_repeat('s',$policy['bytes']),
            'clientIds'=>['probe'=>['slot'=>$slot]]]],null,'registration'),202);
        $identity = ['ownerId'=>$claim['ownerId'],'appId'=>$claim['appId'],'credential'=>$claim['ownerCredential']];
        $deadline = hrtime(true)+60000000000;
        do {
            $result = exchange('auth/token',$identity,null,'token');
            if ($result[0] !== 401 || hrtime(true) >= $deadline) {break;}
            usleep(250000);
        } while (true);
        $login = requireHttp($result,200);
        $version = 1;
        $iteration = 0;
        $nextProgress = 0;
        $expires = time()+max(1,$login['expiresIn']-5);
        $end = hrtime(true)+$policy['seconds']*1000000000;
        do {
            $tick = hrtime(true);
            if (time() >= $expires) {
                $login = requireHttp(exchange('auth/token',$identity,null,'token'),200);
                $expires = time()+max(1,$login['expiresIn']-5);
            }
            $query = ['appId'=>$claim['appId']];
            $resolved = ($iteration % 2 === 1);
            if ($resolved) {$query += ['mode'=>'resolved','clientId'=>'probe'];}
            $view = requireHttp(exchange('get',$query,$login['accessToken'],'read'),200);
            if ($view['version'] !== $version || $view['configuration']['n'] !== $version ||
                ($resolved && ($view['configuration']['slot'] ?? null) !== $slot)) {
                throw new RuntimeException('Read integrity check failed.');
            }
            ++$reads;
            if ($iteration % $policy['writeEvery'] === 0) {
                $writeStart = hrtime(true);
                $op = requireHttp(exchange('put',['appId'=>$claim['appId'],'version'=>$version,
                    'writeMode'=>'partial','configuration'=>['n'=>$version+1]],$login['accessToken'],'accept'),202);
                ++$accepted;
                $acceptDone = hrtime(true);
                $polls = 0;
                do {
                    ++$polls;
                    $state = requireHttp(exchange('operations/'.$op['operationId'],null,$login['accessToken'],'status'),200);
                    if ($state['status'] === 'completed') {break;}
                    if (!in_array($state['status'],['accepted','queued','processing'],true) || hrtime(true)-$writeStart >= 60000000000) {
                        throw new RuntimeException('Accepted write failed to complete.');
                    }
                    usleep(100000);
                } while (true);
                ++$version;
                if ($state['operationId'] !== $op['operationId'] || $state['version'] !== $version) {
                    throw new RuntimeException('Unexpected completed operation or version.');
                }
                $done = hrtime(true);
                $elapsed = $done - $writeStart;
                recordDuration($hist,'completion',$elapsed);
                if ($slowestWrite === null || $elapsed > $slowestWrite['totalNs']) {
                    $startTime = new DateTimeImmutable($state['acceptedAt']);
                    $terminalTime = new DateTimeImmutable($state['terminalAt']);
                    $slowestWrite = [
                        'totalNs'=>$elapsed,
                        'submitMs'=>round(($acceptDone-$writeStart)/1e6, 2),
                        'observeAfterSubmitMs'=>round(($done-$acceptDone)/1e6, 2),
                        'statusRequests'=>$polls,
                        'databaseMs'=>round(((float)$terminalTime->format('U.u')-(float)$startTime->format('U.u'))*1000, 2),
                    ];
                }
                ++$committed;
            }
            ++$iteration;
            if (hrtime(true) >= $nextProgress) {
                $progress = "client=$slot reads=$reads committed=$committed\n";
                $path = "$out/progress-$slot";
                if (file_put_contents("$path.tmp", $progress) !== strlen($progress) || !rename("$path.tmp", $path)) {
                    throw new RuntimeException('Could not persist client progress.');
                }
                $nextProgress = hrtime(true) + 30000000000;
            }
            $wait = (int)($policy['intervalMs']*1000-(hrtime(true)-$tick)/1000);
            if ($wait > 0) {usleep($wait);}
        } while (hrtime(true)<$end);
        $last = requireHttp(exchange('get',['appId'=>$claim['appId']],$login['accessToken'],'read'),200);
        if ($last['version'] !== $version || $last['configuration']['n'] !== $version || $accepted !== $committed) {
            throw new RuntimeException('Final committed state mismatch.');
        }
        $passed = true;
    } catch (Throwable $failure) {
        // Errors and outputs can contain caller data. Publish only the failed exception class.
        fwrite(STDERR,"Synthetic caller $slot failed (".get_class($failure).").\n");
        $passed = false;
    }
    $data = ['passed'=>$passed,'durationMs'=>(int)((hrtime(true)-$begin)/1000000),'reads'=>$reads,
        'accepted'=>$accepted,'committed'=>$committed,'histograms'=>$hist,'slowestWrite'=>$slowestWrite];
    if (file_put_contents("$out/client-$slot.json",json_encode($data,JSON_THROW_ON_ERROR)) === false || !$passed) {exit(1);}
}

function failedWorkloadChecks(bool $callersPassed, array $counts, float $throughput, array $percentiles, array $policy): array
{
    $checks = [
        'callersCompletedDuration' => $callersPassed,
        'allAcceptedWritesCommitted' => $counts['accepted'] > 0 && $counts['accepted'] === $counts['committed'],
        'minReadsPerSecond' => $throughput >= $policy['minReadsPerSecond'],
        'readP95Ms' => ($percentiles['read']['p95'] ?? INF) <= $policy['readP95Ms'],
        'completionP99Ms' => ($percentiles['completion']['p99'] ?? INF) <= $policy['completionP99Ms'],
    ];
    return array_keys($checks, false, true);
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {return;}
try {
    if (count($argv) !== 3 || !is_dir('/trust') || !is_dir($argv[2])) {throw new RuntimeException('Supply staging policy, fresh result directory and mounted trust.');}
    $policy = json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR);
    $out = $argv[2];
    foreach (['port'=>[1024,65535],'clients'=>[1,16],'seconds'=>[5,86400],'bytes'=>[1024,1048576],
        'writeEvery'=>[1,100],'intervalMs'=>[100,10000],'readP95Ms'=>[1,10000],'completionP99Ms'=>[1,60000]] as $field=>[$min,$max]) {
        if (!is_int($policy[$field] ?? null) || $policy[$field]<$min || $policy[$field]>$max) {throw new RuntimeException("Invalid staging policy $field.");}
    }
    if (!is_string($policy['host'] ?? null) || !filter_var($policy['host'],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) ||
        !is_numeric($policy['minReadsPerSecond'] ?? null) || $policy['minReadsPerSecond'] <= 0 ||
        !is_string($policy['objectiveBasis'] ?? null) || trim($policy['objectiveBasis']) === '' ||
        (glob("$out/client-*.json") ?: []) || is_file("$out/summary.json")) {
        throw new RuntimeException('Supply a reviewed capacity objective and a fresh output directory.');
    }
    $children = [];
    $start = hrtime(true);
    for ($i=0;$i<$policy['clients'];++$i) {
        $child = pcntl_fork();
        if ($child < 0) {throw new RuntimeException('Cannot start caller.');}
        if ($child === 0) {client($i,$out);exit(0);}
        $children[] = $child;
    }
    $ok = true;
    foreach ($children as $child) {
        $waited = pcntl_waitpid($child,$status);
        $ok = $waited === $child && pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0 && $ok;
    }
    $elapsed = (hrtime(true)-$start)/1000000000;
    $hist = [];
    $counts = ['reads'=>0,'accepted'=>0,'committed'=>0];
    $slowestWrite = null;
    foreach (array_keys($children) as $i) {
        $data = json_decode(file_get_contents("$out/client-$i.json"),true,flags:JSON_THROW_ON_ERROR);
        $ok = $ok && $data['passed'] === true && $data['durationMs'] >= $policy['seconds']*1000;
        foreach ($counts as $key=>$unused) {$counts[$key] += $data[$key];}
        $candidate = $data['slowestWrite'];
        if ($candidate !== null && ($slowestWrite === null || $candidate['totalNs'] > $slowestWrite['totalNs'])) {
            $slowestWrite = $candidate;
        }
        foreach ($data['histograms'] as $key=>$groups) {
            foreach ($groups as $bin=>$n) {$hist[$key][$bin] = ($hist[$key][$bin] ?? 0)+$n;}
        }
    }
    $percentiles = [];
    foreach ($hist as $metric=>$groups) {
        ksort($groups,SORT_NUMERIC);
        foreach ([50,95,99] as $p) {
            $threshold = (int)ceil(array_sum($groups)*$p/100);
            $seen = 0;
            foreach ($groups as $bin=>$n) {
                $seen += $n;
                if ($seen >= $threshold) {$percentiles[$metric]["p$p"] = (int)$bin*2;break;}
            }
        }
    }
    $throughput = $counts['reads']/$elapsed;
    $failed = failedWorkloadChecks($ok, $counts, $throughput, $percentiles, $policy);
    $ok = $failed === [];
    $summary = ['passedWorkload'=>$ok,'kind'=>$policy['seconds'] === 86400 ? '24-hour-workload':'preflight',
        'policySha256'=>hash_file('sha256',$argv[1]),'elapsedSeconds'=>$elapsed,'readsPerSecond'=>$throughput,
        'counts'=>$counts,'latencyUpperBoundMs'=>$percentiles,'failedChecks'=>$failed];
    if ($slowestWrite !== null) {
        $slowestWrite['totalMs'] = round($slowestWrite['totalNs']/1e6, 2);
        unset($slowestWrite['totalNs']);
        $summary['slowestWrite'] = $slowestWrite;
    }
    $json = json_encode($summary,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
    if (file_put_contents("$out/summary.json",$json) !== strlen($json)) {
        throw new RuntimeException('Could not save workload summary.');
    }
    echo json_encode($summary,JSON_THROW_ON_ERROR).PHP_EOL;
    exit($ok ? 0 : 1);
} catch (Throwable $failure) {
    fwrite(STDERR,'Strict workload incomplete ('.get_class($failure).").\n");
    exit(2);
}
