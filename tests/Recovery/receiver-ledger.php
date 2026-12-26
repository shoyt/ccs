<?php

declare(strict_types=1);

use CCS\Api\Input;
use CCS\Notifications\Delivery;
use CCS\Persistence\Database;
use CCS\Runtime;

require dirname(__DIR__, 2).'/bootstrap.php';
require dirname(__DIR__).'/php-cli.php';

if (getenv('CCS_FAULT_FIXTURE') !== 'disposable' || !Runtime::certificateDatabaseLogin()) {
    throw new RuntimeException('Expected the disposable certificate-authenticated fixture.');
}
function verifyReceipt(Database $database, array $receipt): void
{
    $id = Input::identifier($receipt['deliveryId'] ?? null, 'deliveryId');
    $row = $database->row("SELECT status,attempts,last_http_status,
        encode(sha256(convert_to(event::text,'UTF8')),'hex') AS digest
        FROM notification_deliveries WHERE id=?", [$id]);
    if (($row['status'] ?? null) !== 'delivered' || $row['last_http_status'] !== 200 || $row['attempts'] !== 1 ||
        !hash_equals($row['digest'], $receipt['eventSha256'] ?? '')) {
        throw new RuntimeException('Receiver acknowledgement differs from the database.');
    }
}

if (($argv[1] ?? '') === 'reconcile') {
    verifyReceipt(Runtime::db(), json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR));
    echo "{\"deliveredAcknowledgementReconciled\":true}\n";
    exit;
}
if (($argv[1] ?? '') !== 'capture' || getenv('PGHOST') !== 'postgres' || getenv('PGDATABASE') !== 'ccs') {
    throw new RuntimeException('Expected a disposable source.');
}
umask(0077);
$service = Runtime::service();
$dir = sys_get_temp_dir().'/ccs-receiver-'.Input::uuid();
mkdir($dir, 0700);
$ip = gethostbyname(gethostname());
$issue = proc_open(['openssl','req','-x509','-newkey','ML-DSA-65','-noenc','-days','1',
    '-subj','/CN=DisposableReceiver','-addext',"subjectAltName=IP:$ip",
    '-addext','basicConstraints=critical,CA:TRUE','-addext','keyUsage=critical,digitalSignature,keyCertSign',
    '-keyout',"$dir/key.pem",'-out',"$dir/cert.pem"], [0=>STDIN,1=>STDERR,2=>STDERR], $unused);
if (proc_close($issue) !== 0) {
    throw new RuntimeException('Receiver certificate generation failed.');
}
$listener = proc_open([\CCS\Tests\phpCliBinary(), dirname(__DIR__).'/Integration/callback-server.php',
    $ip, $dir, '--recovery-receipt'], [0=>['pipe','r'], 1=>['pipe','w'], 2=>STDERR], $pipes,
    env_vars: ['OPENSSL_CONF'=>'/etc/ccs-transport/openssl.cnf']);
try {
    stream_set_timeout($pipes[1], 10);
    $port = trim((string) fgets($pipes[1]));
    if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
        throw new RuntimeException('Fixture receiver did not bind.');
    }
    $authority = "$ip:$port";
    $uri = "https://$authority/recovery-drill";
    putenv('CCS_CALLBACK_PRIVATE_ALLOWLIST='.json_encode([$authority=>[$ip]], JSON_THROW_ON_ERROR));
    putenv("CCS_CALLBACK_CA_FILE=$dir/cert.pem");
    $registration = $service->ops->accept((object)['configuration'=>(object)[
        'clientIds'=>(object)['observer'=>(object)['$callbackUri'=>$uri]]]], null);
    $service->ops->process($registration['operationId']);
    $owner = $service->auth->exchange((object)['appId'=>$registration['appId'],
        'ownerId'=>$registration['ownerId'], 'credential'=>$registration['ownerCredential']])['accessToken'];
    [, $reply] = $service->handle('POST', '/api/v1/callback-keys', (object)[
        'appId'=>$registration['appId'], 'clientId'=>'observer', 'callbackUri'=>$uri], $owner);
    file_put_contents("$dir/receiver.key", base64_decode($reply['signingKey'], true));
    if (!Delivery::once($service->db) || !is_file("$dir/events")) {
        throw new RuntimeException('Expected the first pending delivery to reach the receiver.');
    }
    $receipt = file_get_contents("$dir/events");
    verifyReceipt($service->db, json_decode($receipt, true, flags: JSON_THROW_ON_ERROR));
    echo $receipt;
} finally {
    fclose($pipes[0]);
    fclose($pipes[1]);
    $status = proc_close($listener);
    foreach (glob("$dir/*") as $file) {
        unlink($file);
    }
    rmdir($dir);
    if ($status !== 0) {
        throw new RuntimeException('Fixture receiver failed.');
    }
}
