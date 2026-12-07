<?php

declare(strict_types=1);

namespace CCS\Tests\Concurrency;

use CCS\Runtime;
use PHPUnit\Framework\TestCase;

use function CCS\Tests\phpCliBinary;

require_once dirname(__DIR__).'/php-cli.php';

final class RevocationTest extends TestCase
{
    public function testAcceptedWritesRecheckOwnerLiveness(): void
    {
        $api = Runtime::service();
        $reg = $api->ops->accept((object)['configuration'=>(object)['n'=>1]],null);
        $api->ops->process($reg['operationId']);
        $login = $api->auth->exchange((object)['appId'=>$reg['appId'],'ownerId'=>$reg['ownerId'],'credential'=>$reg['ownerCredential']]);
        $actor = $api->auth->principal($login['accessToken']);
        $request = (object)['appId'=>$reg['appId'],'expectedVersion'=>1,'configuration'=>(object)['n'=>2],
            'idempotencyKey'=>\CCS\Api\Input::uuid()];
        $accepted = $api->ops->accept($request,$actor);
        $api->db->query('UPDATE credentials SET revoked=true WHERE id=?',[$actor['id']]);
        foreach ([$request,clone $request] as $index=>$write) {
            if ($index === 1) {$write->idempotencyKey = \CCS\Api\Input::uuid();}
            try {
                $api->ops->accept($write,$actor);
                self::fail('Revoked owner admitted to the transaction.');
            } catch (\CCS\Api\Problem $failure) {
                self::assertSame(401,$failure->status);
            }
        }
        self::assertSame(1,$api->db->row('SELECT count(*) AS n FROM operations WHERE configuration_id=? AND type<>?',[$actor['configuration_id'],'create'])['n']);
        self::assertSame($accepted['operationId'],$api->db->row('SELECT id FROM operations WHERE idempotency_key=?',[$request->idempotencyKey])['id']);
    }

    public function testInFlightRequestsObserveRevocationWhenTheLockIsReleased(): void
    {
        $api = Runtime::service();
        $db = $api->db;
        self::assertSame('ccs_test',$db->row('SELECT current_database() AS n')['n']);
        $reg = $api->ops->accept((object)['configuration'=>(object)['clientIds'=>(object)['x'=>(object)[]]]],null);
        $api->ops->process($reg['operationId']);
        $owner = $api->auth->exchange((object)['appId'=>$reg['appId'],'ownerId'=>$reg['ownerId'],'credential'=>$reg['ownerCredential']])['accessToken'];
        $ownerIdentity = $api->auth->principal($owner);
        [, $op] = $api->handle('GET','/api/v1/operations/'.$reg['operationId'],(object)[],$owner);
        $initial = $api->auth->consume($op['credentialResults'][0]['resultId'],$ownerIdentity);
        $token = $api->auth->exchange((object)['appId'=>$reg['appId'],'clientId'=>'x','credential'=>$initial['credential']])['accessToken'];
        $client = $api->auth->principal($token);
        [, $new] = $api->handle('POST','/api/v1/credentials',(object)['appId'=>$reg['appId'],'clientId'=>'x'],$owner);
        foreach (['get','credential-result'] as $step) {
            $db->pdo->beginTransaction();
            try {
                $db->row('SELECT id FROM configurations WHERE id=? FOR UPDATE',[$ownerIdentity['configuration_id']]);
                $read = $step === 'get';
                $proc = proc_open([phpCliBinary(),__DIR__.'/reader.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>STDERR],$pipes);
                fwrite($pipes[0],json_encode(['method'=>$read ? 'POST':'GET',
                    'route'=>$read ? '/api/v1/get':'/api/v1/credential-results/'.$new['resultId'],
                    'body'=>(object)['appId'=>$reg['appId']],'token'=>$token],JSON_THROW_ON_ERROR));
                fclose($pipes[0]);
                $pid = (int)fgets($pipes[1]);
                for ($i=0;$i<200;++$i) {
                    if ($db->row('SELECT pg_backend_pid()=ANY(pg_blocking_pids(?)) AS waiting',[$pid])['waiting']) {
                        break;
                    }
                    usleep(10000);
                }
                self::assertLessThan(200,$i,'Reader must be waiting at the authorization lock.');
                if ($read) {
                    $db->query('UPDATE configurations SET revoked=true WHERE id=?',[$ownerIdentity['configuration_id']]);
                } else {
                    $db->query('UPDATE credentials SET revoked=true WHERE id=?',[$client['id']]);
                }
                $db->pdo->commit();
                self::assertSame('403',trim(fgets($pipes[1])));
            } finally {
                if ($db->pdo->inTransaction()) {
                    $db->pdo->rollBack();
                }
                if (isset($pipes[1]) && is_resource($pipes[1])) {
                    fclose($pipes[1]);
                    proc_close($proc);
                }
            }
            if ($read) {
                $db->query('UPDATE configurations SET revoked=false WHERE id=?',[$ownerIdentity['configuration_id']]);
            }
        }
        self::assertArrayHasKey('credential',$api->auth->consume($new['resultId'],$ownerIdentity));
    }
}
