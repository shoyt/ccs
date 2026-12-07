<?php

declare(strict_types=1);

use CCS\Api\Input;
use CCS\Persistence\Migrations;
use CCS\Runtime;

require dirname(__DIR__, 2).'/bootstrap.php';

// Populate a disposable planner fixture through the real acceptance and commit paths.
$db = Runtime::db();
if (getenv('CCS_FAULT_FIXTURE') !== 'disposable' || $db->row('SELECT current_database() AS name')['name'] !== 'ccs_test') {
    throw new RuntimeException('Storage history requires a disposable ccs_test database.');
}
Migrations::apply($db);
if ($db->row('SELECT 1 FROM configurations LIMIT 1') || file_exists(getenv('CCS_KEY_DIR'))) {
    throw new RuntimeException('Use a fresh database and key directory.');
}
Runtime::keys()->initialize();
$service = Runtime::service();
$applications = 64;
$versions = 80;
$payload = str_repeat('x',1024);
// No notifier runs in this fixture. The numeric receiver address avoids DNS and no request is sent.
putenv('CCS_CALLBACK_PRIVATE_ALLOWLIST={"10.0.0.2:443":["10.0.0.2"]}');
for ($app=0; $app<$applications; ++$app) {
    $op = $service->ops->accept((object)['idempotencyKey'=>Input::uuid(),'configuration'=>(object)['version'=>1,'payload'=>$payload]],null);
    $service->ops->process($op['operationId']);
    $token = $service->auth->exchange((object)['appId'=>$op['appId'],'ownerId'=>$op['ownerId'],'credential'=>$op['ownerCredential']]);
    $actor = $service->auth->principal($token['accessToken']);
    for ($version=2; $version<=$versions+1; ++$version) {
        $body = (object)['appId'=>$op['appId'],'idempotencyKey'=>Input::uuid(),'expectedVersion'=>$version-1,
            'writeMode'=>'partial','configuration'=>(object)['version'=>$version]];
        if ($version % 8 === 0) {
            $body->callbackUri = 'https://10.0.0.2/fixture';
        }
        $next = $service->ops->accept($body,$actor);
        if ($version <= $versions) {
            $service->ops->process($next['operationId']);
        }
    }
}
$counts = $db->row('SELECT (SELECT count(*) FROM configurations) AS applications,
    (SELECT count(*) FROM configuration_versions) AS versions,
    (SELECT count(*) FROM operations) AS operations,
    (SELECT count(*) FROM outbox_events) AS pending,
    (SELECT count(*) FROM notification_deliveries) AS notifications');
$expected = ['applications'=>$applications,'versions'=>$applications*$versions,
    'operations'=>$applications*($versions+1),'pending'=>$applications,'notifications'=>$applications*intdiv($versions,8)];
if ($counts !== $expected) {
    throw new RuntimeException('Incomplete synthetic storage history.');
}
$db->query('ANALYZE configurations,configuration_versions,operations,outbox_events,notification_deliveries');
echo json_encode($counts, JSON_THROW_ON_ERROR), PHP_EOL;
