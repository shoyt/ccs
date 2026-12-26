<?php

declare(strict_types=1);

use CCS\Api\Problem;
use CCS\Runtime;

require getcwd().'/bootstrap.php';

if (getenv('CCS_FAULT_FIXTURE') !== 'disposable' || getenv('PGHOST') !== 'postgres' ||
    !Runtime::certificateDatabaseLogin()) {
    throw new RuntimeException('Expected the isolated operational database.');
}
$service = Runtime::service();
if ($service->db->row('SELECT current_database() AS db,current_user AS role') !== ['db'=>'ccs','role'=>'ccs_runtime']) {
    throw new RuntimeException('Unexpected operational database or role.');
}
[$crypto] = Runtime::keys()->load();
$fixture = $crypto->open(json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR),'ccs:test:restored-access');
$owner = $service->auth->exchange($fixture->identity)['accessToken'];
$client = $fixture->client;
$scope = (object)['appId'=>$client->appId,'clientId'=>$client->clientId];
[, $before] = $service->handle('POST','/api/v1/get',(object)['appId'=>$client->appId,'clientId'=>$client->clientId,'mode'=>'resolved'],$owner);
[, $rotation] = $service->handle('POST','/api/v1/credentials/rotate',$scope,$owner);
$path = '/api/v1/credential-results/'.$rotation['resultId'];
[, $issued] = $service->handle('GET',$path,(object)[],$owner);
try {
    $service->handle('GET',$path,(object)[],$owner);
    throw new RuntimeException('Replacement credential result was available twice.');
} catch (Problem $error) {
    if ($error->status !== 404 || $error->errors[0]['code'] !== 'RESULT_UNAVAILABLE') {throw $error;}
}
$client->credential = $issued['credential'];
$token = $service->auth->exchange($client)['accessToken'];
[, $after] = $service->handle('POST','/api/v1/get',(object)['appId'=>$client->appId],$token);
if ($before['version'] !== $after['version'] || $before['configuration'] != $after['configuration']) {
    throw new RuntimeException('Resolved client view changed during credential rotation.');
}
echo json_encode(['credentialRotated'=>true,'oneTimeResultConsumed'=>true,'authenticatedClientRead'=>true,
    'unchangedVersion'=>$after['version']],JSON_THROW_ON_ERROR),PHP_EOL;
