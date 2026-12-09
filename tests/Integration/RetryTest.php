<?php

declare(strict_types=1);

namespace CCS\Tests\Integration;

use CCS\Runtime;
use PHPUnit\Framework\TestCase;

final class RetryTest extends TestCase
{
    public function testLegacyRegistrationReplayRecognizesTheCanonicalDocument(): void
    {
        $service = Runtime::service();
        self::assertSame('ccs_test',$service->db->row('SELECT current_database() AS name')['name']);
        $key = \CCS\Api\Input::uuid();
        $request = (object)['configuration'=>(object)['b'=>null,'a'=>2],'idempotencyKey'=>$key];
        $first = $service->ops->accept($request,null);
        $id = $first['operationId'];
        $service->ops->process($id);
        // A pre-HMAC row contained the SHA-256 of the canonical request without its key.
        $digest = hash('sha256','{"configuration":{"a":2,"b":null}}');
        $service->db->query('UPDATE operations SET request_digest=? WHERE id=?',[$digest,$id]);
        $request->configuration = (object)['a'=>2,'b'=>null];
        $replay = $service->ops->accept($request,null);
        self::assertSame($id,$replay['operationId']);
        self::assertSame('completed',$replay['status']);
        self::assertArrayNotHasKey('ownerCredential',$replay);
        unset($request->configuration->b);
        try {
            $service->ops->accept($request,null);
            self::fail('Removing an explicit null changed the registered document.');
        } catch (\CCS\Api\Problem $error) {
            self::assertSame('IDEMPOTENCY_CONFLICT',$error->errors[0]['code']);
        }
        self::assertSame(1,$service->db->row('SELECT version FROM configurations WHERE app_id=?',[$first['appId']])['version']);
    }

    public function testUnreadableRevertsCannotDamageAnActiveConfigurationAndCanRecoverBeforeExhaustion(): void
    {
        $service = Runtime::service();
        $db = $service->db;
        self::assertSame('ccs_test',$db->row('SELECT current_database() AS name')['name']);
        $first = $service->ops->accept((object)['configuration'=>(object)['name'=>'original']],null);
        $service->ops->process($first['operationId']);
        $app = $first['appId'];
        $token = $service->auth->exchange((object)['appId'=>$app,'ownerId'=>$first['ownerId'],
            'credential'=>$first['ownerCredential']])['accessToken'];
        $actor = $service->auth->principal($token);
        [$crypto] = Runtime::keys()->load(budgetReader:$db);
        $previous = getenv('CCS_WORKER_ATTEMPTS');
        try {
            foreach ([null,(object)['expiresAt'=>123],(object)[],(object)['revertToVersion'=>'1']] as $index=>$badBody) {
                $repair = $index === 3;
                putenv('CCS_WORKER_ATTEMPTS='.($repair ? '2' : '1'));
                $op = $service->ops->accept((object)['appId'=>$app,'expectedVersion'=>1,'revertToVersion'=>1],$actor);
                $id = $op['operationId'];
                $original = $db->row('SELECT document FROM operation_payloads WHERE operation_id=?',[$id])['document'];
                $invalid = $crypto->seal($badBody,"operation:$app:$id");
                $db->query('UPDATE operation_payloads SET document=? WHERE operation_id=?',[json_encode($invalid,JSON_THROW_ON_ERROR),$id]);
                $service->ops->process($id);
                self::assertSame($repair ? 'queued' : 'failed',$db->row('SELECT status FROM operations WHERE id=?',[$id])['status']);
                self::assertSame(1,$db->row('SELECT version FROM configurations WHERE app_id=?',[$app])['version']);
                if ($repair) {
                    self::assertNotNull($db->row('SELECT id FROM outbox_events WHERE operation_id=?',[$id]));
                    $db->query('UPDATE operation_payloads SET document=? WHERE operation_id=?',[$original,$id]);
                    $db->query('UPDATE operations SET retry_after=now() WHERE id=?',[$id]);
                }
                $service->ops->process($id);
                $service->ops->process($id);
                self::assertSame($repair ? 'completed' : 'failed',$db->row('SELECT status FROM operations WHERE id=?',[$id])['status']);
                self::assertSame($repair ? 0 : 1,$db->row('SELECT count(*) AS n FROM dead_letters WHERE operation_id=?',[$id])['n']);
            }
            self::assertSame(2,$db->row('SELECT version FROM configurations WHERE app_id=?',[$app])['version']);
            [$snapshot] = $service->ops->snapshot($actor['configuration_id'],$app,2);
            self::assertSame('original',$snapshot->name);
        } finally {
            putenv($previous === false ? 'CCS_WORKER_ATTEMPTS' : "CCS_WORKER_ATTEMPTS=$previous");
        }
    }

    public function testCorruptPayloadNeverCommitsAndEndsInDeadLetter(): void
    {
        $service = Runtime::service();
        self::assertSame('ccs_test',$service->db->row('SELECT current_database() AS name')['name']);
        $op = $service->ops->accept((object)['configuration'=>(object)['fixture'=>1]],null);
        $service->db->query("UPDATE operation_payloads SET document='{}' WHERE operation_id=?",[$op['operationId']]);
        putenv('CCS_WORKER_ATTEMPTS=2');
        try {
            $service->ops->process($op['operationId']);
            $row = $service->db->row('SELECT status,processing_attempts FROM operations WHERE id=?',[$op['operationId']]);
            self::assertSame(['status'=>'queued','processing_attempts'=>1],$row);
            $service->db->query('UPDATE operations SET retry_after=now() WHERE id=?',[$op['operationId']]);
            $service->ops->process($op['operationId']);
            $service->ops->process($op['operationId']);
            self::assertSame('failed',$service->db->row('SELECT status FROM operations WHERE id=?',[$op['operationId']])['status']);
            self::assertSame(1,$service->db->row('SELECT count(*) AS n FROM dead_letters WHERE operation_id=?',[$op['operationId']])['n']);
            self::assertSame(0,$service->db->row('SELECT version FROM configurations WHERE app_id=?',[$op['appId']])['version']);
        } finally {
            putenv('CCS_WORKER_ATTEMPTS');
        }
    }
}
