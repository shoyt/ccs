<?php

declare(strict_types=1);

// Report readiness only after binding the disposable TLS receiver.
[$script,$ip,$dir] = $argv;
$context = stream_context_create(['ssl'=>[
    'local_cert'=>"$dir/cert.pem",'local_pk'=>"$dir/key.pem",'verify_peer'=>false,
]]);
$server = stream_socket_server("tcp://$ip:0", $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if (!$server) {
    exit(1);
}
echo explode(':',stream_socket_get_name($server,false))[1], "\n";
fflush(STDOUT);
while (true) {
    // EOF on the parent's control pipe ends the receiver between requests.
    $ready = [$server, STDIN];
    $write = $except = null;
    if (stream_select($ready,$write,$except,null) === false) {exit(2);}
    if (in_array(STDIN,$ready,true)) {break;}
    $conn = stream_socket_accept($server,5);
    if ($conn === false) {exit(3);}
    if (@stream_socket_enable_crypto($conn,true,STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
        fclose($conn);
        continue;
    }
    $line = fgets($conn);
    if ($line === false) {
        fclose($conn);
        continue;
    }
    $route = explode(' ', $line)[1];
    $headers = [];
    while (($line = fgets($conn)) !== false && trim($line) !== '') {
        [$name,$value] = explode(':',$line,2);
        $headers[strtolower($name)] = trim($value);
    }
    $length = (int) ($headers['content-length'] ?? 0);
    $body = $length ? stream_get_contents($conn, $length) : '';
    if (($argv[3] ?? '') === '--recovery-receipt') {
        $key = file_get_contents("$dir/receiver.key");
        $id = $headers['x-ccs-delivery-id'] ?? '';
        $time = $headers['x-ccs-timestamp'] ?? '';
        if ($route !== '/recovery-drill' || !is_string($key) || strlen($key) !== 32 ||
            !preg_match('/^[a-f0-9-]{36}$/D', $id) || !ctype_digit($time) ||
            !hash_equals(hash_hmac('sha256', "$time\n$id\n$body", $key), $headers['x-ccs-signature'] ?? '')) {
            exit(4);
        }
        $receipt = json_encode(['deliveryId'=>$id, 'eventSha256'=>hash('sha256', $body)], JSON_THROW_ON_ERROR)."\n";
        $ledger = fopen("$dir/events", 'xb');
        if (!$ledger || fwrite($ledger, $receipt) !== strlen($receipt) || !fflush($ledger) || !fsync($ledger)) {
            exit(5);
        }
        fclose($ledger);
    } else {
        file_put_contents("$dir/events", json_encode(['path'=>$route,'headers'=>$headers,'body'=>$body])."\n", FILE_APPEND);
    }
    if (in_array($route,['/worker-stop','/database-disconnect'],true) && !is_file($dir.$route.'.accepted')) {
        // Let the test interrupt finalization after this receiver has durably recorded the event.
        touch($dir.$route.'.accepted');
        $deadline = hrtime(true) + 3_000_000_000;
        while (!is_file($dir.$route.'.release') && hrtime(true) < $deadline) {
            usleep(10000);
        }
    }
    if ($route === '/lease' || $route === '/fenced') {
        require_once dirname(__DIR__, 2).'/bootstrap.php';
        $db = \CCS\Runtime::db();
        if ($db->row('SELECT current_database() AS name')['name'] !== 'ccs_test') {
            exit(2);
        }
        $id = $headers['x-ccs-delivery-id'];
        // A separate connection must be able to acquire this row while the notifier awaits HTTPS.
        $db->atomic(static function () use ($db,$id,$dir,$route) {
            $delivery = $db->row('SELECT claim_token FROM notification_deliveries WHERE id=? FOR UPDATE NOWAIT',[$id]);
            if (!is_string($delivery['claim_token'] ?? null)) {
                throw new RuntimeException('Missing delivery claim.');
            }
            if ($route === '/fenced' && !file_exists("$dir/superseded")) {
                $db->query("UPDATE notification_deliveries SET claim_token=gen_random_uuid(),next_attempt_at=clock_timestamp()+interval '1 minute' WHERE id=?",[$id]);
                file_put_contents("$dir/superseded",'1');
            } elseif ($route === '/lease' && !file_exists("$dir/abandoned")) {
                $db->query("UPDATE notification_deliveries SET next_attempt_at=clock_timestamp()-interval '1 second' WHERE id=?",[$id]);
                file_put_contents("$dir/abandoned",'1');
            }
        });
    }
    $status = match ($route) { '/redirect'=>302, '/fail'=>503, '/gone'=>410, default=>200 };
    if ($route === '/timeout') {
        sleep(4);
    }
    @fwrite($conn, "HTTP/1.1 $status Test\r\nLocation: /redirect-target\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    fclose($conn);
}
