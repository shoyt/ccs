<?php

declare(strict_types=1);

use CCS\Api\Input;
use CCS\Messaging\Broker;
use CCS\Runtime;
use CCS\Workers\Dispatcher;

require dirname(__DIR__,2).'/bootstrap.php';
if (getenv('CCS_FAULT_FIXTURE') !== 'disposable') {
    throw new RuntimeException('A dedicated queue with dispatcher and consumers stopped is required.');
}
$service = Runtime::service();
$operation = $service->ops->accept((object)['configuration'=>json_decode('{"clientIds":{"reader":{}}}')],null);
$id = $operation['operationId'];
$broker = new Broker();
if (!Dispatcher::once($service->db,$broker) || Dispatcher::once($service->db,$broker)) {
    throw new RuntimeException('Expected one outstanding publication lease.');
}
$unsent = $service->ops->accept((object)['configuration'=>'disconnected publisher'],null)['operationId'];
$disconnected = new Broker();
$socket = (new ReflectionProperty(Broker::class,'socket'))->getValue($disconnected);
stream_socket_shutdown($socket, STREAM_SHUT_RDWR);
try {
    @Dispatcher::once($service->db,$disconnected);
    throw new LogicException('A closed publisher reported success.');
} catch (RuntimeException $expected) {
    $claim = $service->db->row('SELECT attempts,next_attempt_at>clock_timestamp() AS leased FROM outbox_events WHERE operation_id=?',[$unsent]);
    if ($claim !== ['attempts'=>1,'leased'=>true]) {
        throw new LogicException('A failed SEND lost its durable lease.');
    }
}
sleep(Broker::REPLAY_SECONDS + 2);
$broker = new Broker();
$marker = Input::uuid();
$broker->publish($marker);
$consumer = new Broker();
$consumer->subscribe();
$consumer->next(static function ($reference) use ($marker) {
    if ($reference !== $marker) {
        throw new RuntimeException('Original unconsumed reference survived its lifetime.');
    }
});
if (!Dispatcher::once($service->db,$broker) || !Dispatcher::once($service->db,$broker)) {
    throw new RuntimeException('Durable outbox did not reissue both due references.');
}
$broker->publish($id);
for ($i = 0; $i < 3; ++$i) {
    $consumer->next(static function ($reference) use ($service,$id,$unsent) {
        if ($reference !== $id && $reference !== $unsent) {
            throw new RuntimeException('Unexpected replay reference.');
        }
        $service->ops->process($reference);
    });
}
$row = $service->db->row('SELECT status,result_version AS version,
    (SELECT count(*) FROM audit_events WHERE operation_id=o.id) AS audits,
    (SELECT count(*) FROM credential_results WHERE operation_id=o.id) AS credentials,
    (SELECT count(*) FROM outbox_events WHERE operation_id=o.id) AS pending
    FROM operations o WHERE id=?',[$id]);
if ($row !== ['status'=>'completed','version'=>1,'audits'=>1,'credentials'=>1,'pending'=>0]) {
    throw new RuntimeException('Replayed reference did not produce exactly one committed result.');
}
$recovered = $service->db->row('SELECT status,result_version FROM operations WHERE id=?',[$unsent]);
if ($recovered !== ['status'=>'completed','result_version'=>1]) {
    throw new RuntimeException('Operation with the failed first SEND did not recover.');
}
echo json_encode(['referenceExpired'=>true,'failedSendRecovered'=>true,'reissued'=>true,'duplicateAcked'=>true]+$row,JSON_THROW_ON_ERROR).PHP_EOL;
