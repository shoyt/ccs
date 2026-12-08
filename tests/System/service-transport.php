<?php

declare(strict_types=1);

require '/app/bootstrap.php';

use CCS\Api\Input;
use CCS\Messaging\Broker;
use CCS\Runtime;

$service = $argv[1] ?? 'both';
$case = $argv[2] ?? null;
if ($service !== 'rabbitmq' && getenv('PGCHANNELBINDING') !== 'require') {
    throw new RuntimeException('Strict PostgreSQL tests require SCRAM channel binding.');
}
if ($case !== null) {
    foreach (['postgres'=>Runtime::db(...), 'rabbitmq'=>static fn()=>new Broker()] as $name=>$connect) {
        if ($service !== 'both' && $service !== $name) { continue; }
        try { $connect(); } catch (RuntimeException $failure) {
            if ($name === 'rabbitmq') {
                $reason = match ($case) {
                    'missing-crl','missing-client'=>'Service TLS material unavailable.',
                    'revoked-servers'=>'Untrusted broker certificate.',
                    'revoked'=>'Broker connection interrupted.',
                };
                if ($failure->getMessage() !== $reason) { throw $failure; }
            } else {
                $reason = match ($case) {
                    'revoked'=>'/certificate revoked/i',
                    'revoked-servers','missing-crl'=>'/certificate verify failed|certificate revoked|unable to get certificate CRL/i',
                    'missing-client'=>'/requires a valid client certificate|client certificate .*does not exist|certificate required/i',
                };
                if (!$failure instanceof PDOException || preg_match($reason, $failure->getMessage()) !== 1) {
                    throw $failure;
                }
            }
            echo "PASS rejected $name connection ($case)\n";
            continue;
        }
        throw new RuntimeException("Unexpected $name connection.");
    }
    exit;
}
if ($service !== 'rabbitmq') {
    $row = Runtime::db()->row('SELECT ssl,version,client_dn FROM pg_stat_ssl WHERE pid=pg_backend_pid()');
    if ($row !== ['ssl'=>true,'version'=>'TLSv1.3','client_dn'=>'CN=worker']) {
        throw new RuntimeException('Expected authenticated PostgreSQL TLS 1.3.');
    }
    echo "PASS PostgreSQL TLS query with worker certificate\n";
}
if ($service === 'postgres') { exit; }
foreach ([61613,5672] as $port) {
    $plaintext = @stream_socket_client("tcp://rabbitmq:$port", $errno, $message, 2);
    if ($plaintext !== false) { fclose($plaintext); throw new RuntimeException('Unexpected broker plaintext listener.'); }
}
echo "PASS plaintext STOMP and AMQP ports closed\n";
$broker = new Broker();
$expected = Input::uuid();
$broker->publish($expected);
$broker->subscribe();
$broker->next(static function (string $id) use ($expected): void {
    if ($id !== $expected) { throw new RuntimeException('Unexpected operation reference.'); }
});
echo "PASS authenticated STOMP publish, receipt and delivery\n";
