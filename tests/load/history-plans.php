<?php

declare(strict_types=1);

use CCS\Persistence\Migrations;
use CCS\Runtime;

require dirname(__DIR__,2).'/bootstrap.php';

$db = Runtime::db();
$database = $db->row("SELECT current_database() AS db,current_setting('server_version_num') AS version");
if (getenv('CCS_FAULT_FIXTURE') !== 'disposable' || $database !== ['db'=>'ccs_test','version'=>'180007']) {
    throw new RuntimeException('Use a disposable PostgreSQL 18.7 test database.');
}
Migrations::apply($db);
if (!is_dir(getenv('CCS_KEY_DIR'))) {Runtime::keys()->initialize();}
if ($db->row('SELECT count(*) AS n FROM configurations')['n'] !== 0) {
    throw new RuntimeException('The history fixture needs a fresh database.');
}
$service = Runtime::service();
$sample = [];
$queries = [
    'history'=>'SELECT document FROM configuration_versions WHERE configuration_id=? AND version=?',
    'registry'=>'SELECT client_id FROM clients WHERE configuration_id=? AND NOT revoked ORDER BY client_id',
    'queue'=>'SELECT id FROM outbox_events WHERE next_attempt_at<=clock_timestamp() ORDER BY next_attempt_at,id LIMIT 1',
];
foreach ([4,16,64] as $depth) {
    $clients = new stdClass();
    for ($i=0;$i<$depth;++$i) {$clients->{'reader'.$i} = (object)['slot'=>$i];}
    $started = hrtime(true);
    $registered = $service->ops->accept((object)['configuration'=>(object)['generation'=>1,'clientIds'=>$clients]],null);
    $service->ops->process($registered['operationId']);
    $app = $registered['appId'];
    $token = $service->auth->exchange((object)['appId'=>$app,'ownerId'=>$registered['ownerId'],'credential'=>$registered['ownerCredential']])['accessToken'];
    $actor = $service->auth->principal($token);
    for ($version=2;$version<=$depth;++$version) {
        $accepted = $service->ops->accept((object)['appId'=>$app,'expectedVersion'=>$version-1,'writeMode'=>'partial',
            'configuration'=>(object)['generation'=>$version]],$actor);
        $service->ops->process($accepted['operationId']);
    }
    foreach ([1,$depth] as $version) {
        [, $view] = $service->handle('POST','/api/v1/get',(object)['appId'=>$app,'version'=>$version],$token);
        if ($view['version'] !== $version || $view['configuration']->generation !== $version) {
            throw new RuntimeException('History readback failed.');
        }
    }
    // Keep one accepted write pending during the queue lookup, then drain it before the next sample.
    $pending = $service->ops->accept((object)['appId'=>$app,'expectedVersion'=>$depth,'writeMode'=>'partial',
        'configuration'=>(object)['generation'=>$depth+1]],$actor);
    $populationMs = (hrtime(true)-$started)/1e6;
    foreach (['configuration_versions','clients','outbox_events'] as $table) {$db->query('ANALYZE '.$table);}
    $plans = [];
    foreach ($queries as $name=>$sql) {
        $params = match ($name) {'history'=>[$actor['configuration_id'],$depth],'registry'=>[$actor['configuration_id']],default=>[]};
        $plan = json_decode($db->row('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$sql,$params)['QUERY PLAN'],true,flags:JSON_THROW_ON_ERROR)[0];
        $plans[$name] = ['executionMs'=>$plan['Execution Time'],'root'=>$plan['Plan']['Node Type'],'rows'=>$plan['Plan']['Actual Rows'],
            'sharedHits'=>$plan['Plan']['Shared Hit Blocks'],'sharedReads'=>$plan['Plan']['Shared Read Blocks']];
        $expectedRows = $name === 'registry' ? $depth : 1;
        if (!is_numeric($plans[$name]['rows']) || (float)$plans[$name]['rows'] !== (float)$expectedRows) {
            throw new RuntimeException("Unexpected $name result cardinality: ".$plans[$name]['rows']." (expected $expectedRows).");
        }
    }
    $sample[] = ['clientCount'=>$depth,'versionCount'=>$depth,'populationMs'=>$populationMs,'plans'=>$plans,
        'databaseBytes'=>$db->row('SELECT pg_database_size(current_database()) AS size')['size']];
    $service->ops->process($pending['operationId']);
}
echo json_encode(['database'=>$database['version'],'samples'=>$sample],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),PHP_EOL;
