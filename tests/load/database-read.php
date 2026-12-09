<?php

declare(strict_types=1);

use CCS\Api\Admission;
use CCS\Configuration\DocumentJson;
use CCS\Persistence\Migrations;
use CCS\Runtime;

require dirname(__DIR__,2).'/bootstrap.php';

$db = Runtime::db();
if (getenv('CCS_FAULT_FIXTURE') !== 'disposable') {
    throw new RuntimeException('Use a disposable read fixture.');
}
if (($argv[1] ?? null) === '--certificate-fixture') {
    if (!Runtime::certificateDatabaseLogin() || getenv('PGHOST') !== 'postgres' ||
        $db->row("SELECT current_user AS role,current_database() AS name,current_setting('server_version_num')::int AS version")
            !== ['role'=>'ccs_runtime','name'=>'ccs','version'=>180007]) {
        throw new RuntimeException('Use the provisioned PostgreSQL 18.7 certificate fixture.');
    }
} else {
    if ($db->row('SELECT current_database() AS name')['name'] !== 'ccs_test') {
        throw new RuntimeException('Use a disposable ccs_test database.');
    }
    Migrations::apply($db);
    if (!is_dir(getenv('CCS_KEY_DIR'))) {
        Runtime::keys()->initialize();
    }
}
$service = Runtime::service();
$payload = str_repeat('s',10240);
$configuration = (object)['fixture'=>$payload,'clientIds'=>(object)['probe'=>(object)['slot'=>1]]];
$registration = $service->ops->accept((object)['configuration'=>$configuration],null);
$service->ops->process($registration['operationId']);
$token = $service->auth->exchange((object)['appId'=>$registration['appId'],'ownerId'=>$registration['ownerId'],
    'credential'=>$registration['ownerCredential']])['accessToken'];
$samples = [];
for ($i = 0; $i < 210; ++$i) {
    $resolved = $i % 2 === 1;
    $query = (object)['appId'=>$registration['appId']];
    if ($resolved) {
        $query->mode = 'resolved';
        $query->clientId = 'probe';
    }
    $start = hrtime(true);
    $api = Runtime::service();
    Admission::check($api->db,'127.0.0.1','/api/v1/get');
    [$status,$response] = $api->handle('POST','/api/v1/get',$query,$token);
    $body = DocumentJson::encode($response);
    unset($api);
    $elapsed = (hrtime(true)-$start)/1e6;
    $view = json_decode($body,true,flags:JSON_THROW_ON_ERROR);
    if ($status !== 200 || $view['version'] !== 1 || $view['configuration']['fixture'] !== $payload ||
        ($view['configuration']['slot'] ?? null) !== ($resolved ? 1 : null) || isset($view['configuration']['clientIds'])) {
        throw new RuntimeException('Unexpected authenticated view.');
    }
    if ($i >= 10) {$samples[] = $elapsed;}
}
sort($samples,SORT_NUMERIC);
echo json_encode(['reads'=>count($samples),'p50Ms'=>$samples[99],'p95Ms'=>$samples[189],
    'p99Ms'=>$samples[197]],JSON_THROW_ON_ERROR),PHP_EOL;
