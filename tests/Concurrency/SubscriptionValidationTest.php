<?php

declare(strict_types=1);

namespace CCS\Tests\Concurrency;

use CCS\Api\Problem;
use CCS\Operations\Operations;
use CCS\Runtime;
use PHPUnit\Framework\TestCase;

final class SubscriptionValidationTest extends TestCase
{
    public function testEarlierValidationCannotFinalizeANewRegistrationAttempt(): void
    {
        $api = Runtime::service();
        $peer = Runtime::service();
        self::assertSame('ccs_test',$api->db->row('SELECT current_database() AS db')['db']);
        $registry = (object)['client'=>(object)['$callbackUri'=>'https://fixture.example/notify']];
        $reg = $api->ops->accept((object)['configuration'=>(object)['clientIds'=>$registry]],null);
        $identity = (object)['appId'=>$reg['appId'],'ownerId'=>$reg['ownerId'],'credential'=>$reg['ownerCredential'],
            'idempotencyKey'=>$reg['idempotencyKey']];
        $id = $reg['operationId'];
        $crypto = Runtime::keys()->load()[0];
        $reject = static fn () => throw new Problem(400,'INVALID_CALLBACK','Fixture validation rejected.');
        $later = new Operations($peer->db,$crypto,$peer->auth,'unused-for-processing',$reject);
        $slow = function () use ($later,$peer,$identity,$id,$reject): void {
            $later->process($id);
            [$code] = $peer->handle('POST','/api/v1/operations/'.$id.'/retry',$identity,null);
            self::assertSame(202,$code);
            $reject();
        };
        (new Operations($api->db,$crypto,$api->auth,'unused-for-processing',$slow))->process($id);
        $row = $api->db->row('SELECT o.status,count(e.id) AS pending FROM operations o
            LEFT JOIN outbox_events e ON e.operation_id=o.id WHERE o.id=? GROUP BY o.id',[$id]);
        self::assertSame(['status'=>'accepted','pending'=>1],$row);
        $ready = new Operations($peer->db,$crypto,$peer->auth,'unused-for-processing',static fn () => true);
        $ready->process($id);
        $ready->process($id);
        self::assertSame(1,$api->db->row('SELECT version FROM configurations WHERE app_id=?',[$reg['appId']])['version']);
        // This fixture verifies commit fencing. Its synthetic callback must never be sent by other tests.
        $api->db->query("UPDATE notification_deliveries SET status='undelivered',terminal_at=now() WHERE operation_id=?",[$id]);
    }

    public function testConcurrentCommitDuringDestinationValidation(): void
    {
        $api = Runtime::service();
        $peer = Runtime::service();
        self::assertSame('ccs_test',$api->db->row('SELECT current_database() AS db')['db']);
        $created = $api->ops->accept((object)['configuration'=>(object)['v'=>1]],null);
        $api->ops->process($created['operationId']);
        $identity = (object)['appId'=>$created['appId'],'ownerId'=>$created['ownerId'],'credential'=>$created['ownerCredential']];
        $actor = $api->auth->principal($api->auth->exchange($identity)['accessToken']);
        $write = ['appId'=>$created['appId'],'expectedVersion'=>1,'writeMode'=>'partial'];
        $winner = $peer->ops->accept((object)($write+['configuration'=>(object)['v'=>2]]),$actor);
        $registry = (object)['client'=>(object)['$callbackUri'=>'https://fixture.example/notify']];
        $pending = $api->ops->accept((object)($write+['configuration'=>(object)['clientIds'=>$registry]]),$actor);
        $calls = 0;
        $resolve = function (string $uri) use ($api,$peer,$winner,$pending,&$calls): void {
            ++$calls;
            self::assertSame('https://fixture.example/notify',$uri);
            self::assertFalse($api->db->pdo->inTransaction());
            $peer->db->atomic(fn () => $peer->db->row('SELECT o.id FROM operations o JOIN configurations c ON c.id=o.configuration_id
                WHERE o.id=? FOR UPDATE OF o,c NOWAIT',[$pending['operationId']]));
            $peer->ops->process($winner['operationId']);
            throw new Problem(400,'INVALID_CALLBACK','Fixture validation rejected.');
        };
        $processor = new Operations($api->db,Runtime::keys()->load()[0],$api->auth,'unused-for-processing',$resolve);
        $processor->process($pending['operationId']);
        $processor->process($pending['operationId']);
        self::assertSame(1,$calls);
        self::assertSame('conflict',$api->db->row('SELECT status FROM operations WHERE id=?',[$pending['operationId']])['status']);
        self::assertSame(2,$api->db->row('SELECT version FROM configurations WHERE app_id=?',[$created['appId']])['version']);
    }
}
