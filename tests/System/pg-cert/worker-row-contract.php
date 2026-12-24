<?php

declare(strict_types=1);

use CCS\Api\Input;
use CCS\Notifications\Delivery;
use CCS\Runtime;
use CCS\Workers\Maintenance;

require '/app/bootstrap.php';
require __DIR__.'/callback-options.php';

require __DIR__.'/projection-statement.php';

$service = Runtime::service();
$observer = Runtime::db();
if (!Runtime::certificateDatabaseLogin() || getenv('CCS_FAULT_FIXTURE') !== 'disposable' ||
    $observer->row('SELECT current_user AS role,current_database() AS db') !== ['role'=>'ccs_runtime','db'=>'ccs']) {
    throw new LogicException('Expected the disposable certificate-only runtime role.');
}
$fault = new stdClass();
$service->db->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[FixtureStatement::class,[$fault]]);

function expectRefusal(stdClass $fault, string $prefix, string $field, mixed $value, string $message, callable $operation): void
{
    $fault->prefix = $prefix;
    $fault->field = $field;
    $fault->value = $value;
    try {
        $operation();
    } catch (RuntimeException $error) {
        if ($error->getMessage() === $message && !isset($fault->prefix)) {return;}
        throw $error;
    }
    throw new LogicException("Unexpected success with invalid $field.");
}

putenv('CCS_CALLBACK_PRIVATE_ALLOWLIST={"callback.fixture.test:443":["10.9.8.7","fd00::7"]}');
foreach ([[['ip'=>123]],[['ip'=>'invalid address']]] as $callbackAnswers) {
    try {
        \CCS\Notifications\Destination::resolve('https://callback.fixture.test/events');
    } catch (\CCS\Api\Problem $problem) {
        if ($problem->status !== 400) {throw $problem;}
        continue;
    }
    throw new LogicException('Malformed DNS answer accepted.');
}
$callbackAnswers = [['ip'=>'10.9.8.7']];
$input = (object)['idempotencyKey'=>Input::uuid(),'configuration'=>(object)['revision'=>1],
    'callbackUri'=>'https://callback.fixture.test/events'];
$accept = static fn() => $service->ops->accept($input,null);
$counts = static fn() => $observer->row('SELECT (SELECT count(*) FROM owners) AS owners,
    (SELECT count(*) FROM configurations) AS configurations,(SELECT count(*) FROM operations) AS operations');
$before = $counts();
foreach (['owners'=>'Owner creation failed.','configurations'=>'Configuration creation failed.'] as $table=>$reason) {
    expectRefusal($fault,"INSERT INTO $table(",'id','1',$reason,$accept);
    if ($counts() !== $before) {throw new LogicException('Registration transaction was partially committed.');}
}
$registration = $accept();
$id = $registration['operationId'];
expectRefusal($fault,'SELECT o.*, a.app_id','request_digest',null,'Missing idempotency digest.',$accept);
$process = static fn() => $service->ops->process($id);
$state = static fn() => $observer->row('SELECT o.status,a.version,o.processing_attempts,
    EXISTS(SELECT 1 FROM outbox_events e WHERE e.operation_id=o.id) AS pending
    FROM operations o JOIN configurations a ON a.id=o.configuration_id WHERE o.id=?',[$id]);
$initial = $state();
if ($initial !== ['status'=>'accepted','version'=>0,'processing_attempts'=>0,'pending'=>true]) {
    throw new LogicException('Unexpected registration baseline.');
}
// A malformed claimed identity must stop before publishing. The outbox lease remains durable.
$unconnectedBroker = (new ReflectionClass(\CCS\Messaging\Broker::class))->newInstanceWithoutConstructor();
$observer->query("UPDATE outbox_events SET next_attempt_at=clock_timestamp()-interval '1 day' WHERE operation_id=?",[$id]);
expectRefusal($fault,'WITH due AS (','operation_id',false,'Invalid outbox operation identity.',
    fn()=>\CCS\Workers\Dispatcher::once($service->db,$unconnectedBroker));
if ($observer->row('SELECT attempts,next_attempt_at>clock_timestamp() AS leased FROM outbox_events WHERE operation_id=?',[$id])
    !== ['attempts'=>1,'leased'=>true]) {throw new LogicException('Dispatcher lost its retry lease.');}
$expectedTypes = [
    ['SELECT o.*,o.xmin','Invalid stored operation.',[
        'id'=>1,'app_id'=>1,'type'=>1,'revision'=>1,'public_owner'=>1,'base_version'=>'0',
        'configuration_id'=>'1','expected_version'=>'0','processing_attempts'=>'0','correlation_id'=>1,'callback_uri'=>1]],
    ['SELECT * FROM configurations WHERE id=? FOR UPDATE','Invalid stored configuration.',[
        'id'=>'1','app_id'=>1,'version'=>'0','revoked'=>'f']],
];
foreach ($expectedTypes as [$prefix,$reason,$fields]) {
    foreach ($fields as $field=>$value) {
        expectRefusal($fault,$prefix,$field,$value,$reason,$process);
        if ($service->db->pdo->inTransaction() || $state() !== $initial) {
            throw new LogicException("Operation or queue changed after rejection of $field.");
        }
    }
}
$process();
$process();
if ($state() !== ['status'=>'completed','version'=>1,'processing_attempts'=>0,'pending'=>false] ||
    $accept()['operationId'] !== $id) {
    throw new LogicException('Worker retry or admission replay failed.');
}
echo "PASS registration rollback, projection failures, durable retry and one committed version\n";

$login = (object)['appId'=>$registration['appId'],'ownerId'=>$registration['ownerId'],'credential'=>$registration['ownerCredential']];
$exchange = static fn() => $service->auth->exchange($login);
foreach ([
    ['id',1],['secret_hash',null],['configuration_id','1'],['app_id',1],['state',null],
    ['config_revoked','f'],['client_revoked',MissingColumn::Field],['client_revoked','f'],
    ['client_pk',MissingColumn::Field],['client_pk','1'],['type','unknown'],['subject',null],
] as [$field,$value]) {
    expectRefusal($fault,'SELECT c.id, c.secret_hash',$field,$value,'Authentication required.',$exchange);
}
$token = $exchange()['accessToken'];
$read = static fn() => $service->handle('POST','/api/v1/get',(object)['appId'=>$login->appId],$token);
$status = static fn() => $service->handle('GET',"/api/v1/operations/$id",new stdClass(),$token);
foreach (['version'=>'1','revoked'=>'f'] as $field=>$value) {
    expectRefusal($fault,'SELECT version,revoked',$field,$value,'Authentication required.',$read);
}
expectRefusal($fault,'SELECT document,snapshot_kind','updated',null,'Version timestamp unavailable.',$read);
expectRefusal($fault,'SELECT document,snapshot_kind','snapshot_kind',null,'Missing snapshot kind.',$read);
expectRefusal($fault,'SELECT * FROM operations WHERE id=? AND configuration_id=?','errors',null,
    'Stored operation errors unavailable.',$status);
if ($read()[1]['version'] !== 1 || $status()[1]['status'] !== 'completed') {
    throw new LogicException('Clean reads failed after projection errors.');
}

// Isolate the clock for this delivery. Each iteration models reclaiming an expired lease.
$delivery = $observer->row('SELECT id FROM notification_deliveries WHERE operation_id=?',[$id]);
if (!$delivery) {throw new LogicException('Missing operation callback.');}
$send = static fn() => Delivery::once($service->db);
foreach ([['id',null],['app_id',null],['event',null],['callback_uri',null],['key_generation','1'],
    ['attempts','0'],['attempts',-1],['client_id','1']] as [$field,$value]) {
    $observer->query("UPDATE notification_deliveries SET next_attempt_at=clock_timestamp()-interval '1 day' WHERE id=?",[$delivery['id']]);
    expectRefusal($fault,'WITH due AS (',$field,$value,'Invalid claimed delivery record.',$send);
    if ($observer->row('SELECT status,attempts,claim_token IS NOT NULL AS claimed,
        next_attempt_at>clock_timestamp() AS leased FROM notification_deliveries WHERE id=?',[$delivery['id']])
        !== ['status'=>'pending','attempts'=>0,'claimed'=>true,'leased'=>true]) {
        throw new LogicException("Delivery attempt consumed after invalid $field.");
    }
}
echo "PASS credential, snapshot, status and delivery projection checks\n";

putenv('CCS_CALLBACK_CA_FILE=/run/ccs-tls/ca.crt');
foreach (['options','ca'] as $index=>$callbackFault) {
    $callbackAnswers = $index ? [['ipv6'=>'fd00::7']] : [['ip'=>'10.9.8.7']];
    $callbackPin = 'callback.fixture.test:443:'.($index ? '[fd00::7]' : '10.9.8.7');
    $callbackSetup = [];
    $observer->query("UPDATE notification_deliveries SET next_attempt_at=clock_timestamp()-interval '1 day' WHERE id=?",[$delivery['id']]);
    $send();
    $queued = $observer->row('SELECT status, attempts, last_http_status, claim_token,
        delivered_at, terminal_at, next_attempt_at>clock_timestamp() AS delayed FROM notification_deliveries WHERE id=?',[$delivery['id']]);
    if ($callbackSetup !== ($index ? ['options','ca'] : ['options']) ||
        $queued !== ['status'=>'pending','attempts'=>$index+1,'last_http_status'=>null,'claim_token'=>null,
            'delivered_at'=>null,'terminal_at'=>null,'delayed'=>true]) {
        throw new LogicException("Callback retry state incorrect after $callbackFault failure.");
    }
}
echo "PASS callback TLS option failures retained for retry without network I/O\n";

$actor = $service->auth->principal($token);
$configuration = $actor['configuration_id'];
$recipient = (object)['appId'=>$login->appId,'callbackUri'=>$input->callbackUri,'rotate'=>true];
$rotate = static fn() => $service->handle('POST','/api/v1/callback-keys',$recipient,$token);
foreach (['SELECT generation FROM callback_keys'=>'Callback key generation unavailable.',
    'UPDATE callback_keys SET generation'=>'Invalid callback key generation.'] as $prefix=>$message) {
    expectRefusal($fault,$prefix,'generation','1',$message,$rotate);
    if ($observer->row('SELECT generation,retrieved_at FROM callback_keys WHERE configuration_id=?',[$configuration])
        !== ['generation'=>1,'retrieved_at'=>null]) {
        throw new LogicException('Refused callback key rotation changed the persisted generation.');
    }
}
if ($rotate()[1]['keyId'] !== 'v2') {throw new LogicException('Callback key rotation retry failed.');}

// Each accepted write keeps its durable retry after a failed commit. Expire that delay
// in the isolated database and check that a clean redelivery advances exactly one version.
$registry = (object)['reader'=>(object)['$callbackUri'=>$input->callbackUri]];
$version = 1;
$cases = [
    ['INSERT INTO clients(','id','1'],
    ['SELECT * FROM clients WHERE configuration_id=?','client_id',null],
    ['SELECT * FROM clients WHERE configuration_id=?','row',MissingColumn::Row],
    ['SELECT * FROM clients WHERE configuration_id=?','id','1'],
    ['SELECT * FROM clients WHERE configuration_id=?','revoked','f'],
    ['SELECT * FROM clients WHERE configuration_id=?','callback_uri',MissingColumn::Field],
    ['SELECT * FROM clients WHERE configuration_id=?','callback_uri',1],
    ['INSERT INTO configuration_versions(','id',null],
    ['SELECT id,callback_uri FROM clients','row',MissingColumn::Row],
    ['SELECT id,callback_uri FROM clients','id','1'],
    ['SELECT id,callback_uri FROM clients','callback_uri',false],
];
foreach ($cases as [$prefix,$field,$value]) {
    $change = (object)['appId'=>$login->appId,'expectedVersion'=>$version,'idempotencyKey'=>Input::uuid(),
        'configuration'=>(object)['revision'=>$version+1,'clientIds'=>$registry]];
    $write = $service->ops->accept($change,$actor)['operationId'];
    $fault->prefix = $prefix;
    $fault->field = $field;
    $fault->value = $value;
    $service->ops->process($write);
    $persisted = $observer->row('SELECT o.processing_attempts,o.retry_after IS NOT NULL AS delayed,
        a.version,(SELECT count(*) FROM configuration_versions v WHERE v.configuration_id=a.id) AS snapshots,
        EXISTS(SELECT 1 FROM outbox_events e WHERE e.operation_id=o.id) AS pending,
        EXISTS(SELECT 1 FROM notification_deliveries d WHERE d.operation_id=o.id) AS notified
        FROM operations o JOIN configurations a ON a.id=o.configuration_id WHERE o.id=?',[$write]);
    if (isset($fault->prefix) || $persisted !== ['processing_attempts'=>1,'delayed'=>true,'version'=>$version,
        'snapshots'=>$version,'pending'=>true,'notified'=>false]) {throw new LogicException("Incomplete rollback for $field.");}
    $observer->query('UPDATE operations SET retry_after=NULL WHERE id=?',[$write]);
    $service->ops->process($write);
    $service->ops->process($write);
    ++$version;
    if ($observer->row('SELECT status,result_version FROM operations WHERE id=?',[$write])
        !== ['status'=>'completed','result_version'=>$version]) {throw new LogicException('Retry failed to commit.');}
}
if ($observer->row('SELECT count(*) AS clients,count(k.id) AS credentials FROM clients c JOIN credentials k
    ON k.client_id=c.id WHERE c.configuration_id=?',[$configuration]) !== ['clients'=>1,'credentials'=>1]) {
    throw new LogicException('Recovered writes created duplicate client credentials.');
}
echo "PASS callback key rollback, client reconciliation and version publication after redelivery\n";

// Confirm that the maintenance transaction never replaces ciphertext from an ambiguous row.
[$crypto] = Runtime::keys()->load(budgetReader:$service->db);
$beforeVersions = static fn() => $observer->query('SELECT id,document FROM configuration_versions ORDER BY id')->fetchAll();
$ciphertext = $beforeVersions();
$rewrap = static fn() => Maintenance::rewrap($service->db,$crypto,'fixture-retired-generation');
foreach (['row'=>MissingColumn::Row,'context'=>null,'id'=>false] as $field=>$value) {
    expectRefusal($fault,'SELECT v.id,v.document',$field,$value,'Invalid encrypted record identity.',$rewrap);
    if ($service->db->pdo->inTransaction() || $beforeVersions() !== $ciphertext) {
        throw new LogicException('Rejected maintenance row changed stored ciphertext.');
    }
}

$proof = random_bytes(32);
$pending = $service->ops->accept((object)['idempotencyKey'=>Input::uuid(),'configuration'=>null,
    'recoveryCommitment'=>hash('sha256',$proof)],null);
$replaceBody = (object)['appId'=>$pending['appId'],'ownerId'=>$pending['ownerId'],'recoveryProof'=>bin2hex($proof),
    'requestId'=>Input::uuid(),'expectedGeneration'=>0];
$recover = static fn() => $service->handle('POST','/api/v1/operations/'.$pending['operationId'].'/recovery/replace',$replaceBody,null);
foreach ([
    'SELECT a.id,a.owner_id,r.commitment'=>['id'=>'1','owner_id'=>'1','generation'=>'0','commitment'=>false],
    'SELECT commitment,generation'=>['generation'=>'0','commitment'=>false],
] as $prefix=>$fields) {
    foreach ($fields as $field=>$value) {
        expectRefusal($fault,$prefix,$field,$value,'Authentication required.',$recover);
        $saved = $observer->row('SELECT generation,
            EXISTS(SELECT 1 FROM recovery_receipts WHERE operation_id=r.id) AS issued FROM registration_recovery r WHERE id=?',
            [$pending['operationId']]);
        if ($saved !== ['generation'=>0,'issued'=>false]) {throw new LogicException('Rejected recovery changed credential generation.');}
    }
}
$replaced = $recover()[1];
if (!isset($replaced['ownerCredential']) || $recover()[1] !== ['generation'=>1,'errors'=>[]]) {
    throw new LogicException('Recovery redelivery changed the credential generation.');
}
echo "PASS maintenance rollback and single-issue registration recovery\n";

// A restored queue may contain an authenticated document written with a different schema.
// Keep the operation and its existing version intact until the saved payload is recovered.
$revert = $service->ops->accept((object)['appId'=>$login->appId,'expectedVersion'=>$version,
    'revertToVersion'=>1,'idempotencyKey'=>Input::uuid()],$actor)['operationId'];
$original = $observer->row('SELECT document FROM operation_payloads WHERE operation_id=?',[$revert])['document'];
foreach ([null,(object)['revertToVersion'=>1,'expiresAt'=>true],new stdClass(),(object)['revertToVersion'=>'1']] as $index=>$shape) {
    $sealed = $crypto->seal($shape,"operation:{$login->appId}:$revert");
    $observer->query('UPDATE operation_payloads SET document=? WHERE operation_id=?',[json_encode($sealed,JSON_THROW_ON_ERROR),$revert]);
    $observer->query('UPDATE operations SET retry_after=NULL WHERE id=?',[$revert]);
    $service->ops->process($revert);
    if ($observer->row('SELECT a.version,o.status,o.processing_attempts,
        EXISTS(SELECT 1 FROM outbox_events e WHERE e.operation_id=o.id) AS pending
        FROM operations o JOIN configurations a ON o.configuration_id=a.id WHERE o.id=?',[$revert])
        !== ['version'=>$version,'status'=>'queued','processing_attempts'=>$index+1,'pending'=>true]) {
        throw new LogicException('Invalid queued revert changed the configuration or lost its retry.');
    }
}
$observer->query('UPDATE operation_payloads SET document=? WHERE operation_id=?',[$original,$revert]);
$observer->query('UPDATE operations SET retry_after=NULL WHERE id=?',[$revert]);
$service->ops->process($revert);
$service->ops->process($revert);
if ($observer->row('SELECT o.status,v.version,v.source_version FROM operations o JOIN configuration_versions v
    ON v.configuration_id=o.configuration_id AND v.version=o.result_version WHERE o.id=?',[$revert])
    !== ['status'=>'completed','version'=>$version+1,'source_version'=>1]) {
    throw new LogicException('Restoring the original revert payload did not publish its requested snapshot.');
}
echo "PASS incompatible queued documents retained for repair and idempotent revert\n";
