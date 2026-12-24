<?php

declare(strict_types=1);

namespace CCS\Tests\Integration;

use CCS\Api\Input;
use CCS\Api\Problem;
use CCS\Api\Service;
use CCS\Configuration\DocumentJson;
use CCS\Runtime;
use PHPUnit\Framework\TestCase;

final class LifecycleTest extends TestCase
{
    private Service $api;

    protected function setUp(): void
    {
        $this->api = Runtime::service();
        self::assertSame('ccs_test', $this->api->db->row('SELECT current_database() AS name')['name']);
    }

    private function call(string $route, array $body = [], ?string $token = null, string $method = 'POST'): array
    {
        [, $result] = $this->api->handle($method, '/api/v1/' . $route, (object) $body, $token);
        return $result;
    }

    private function apply(array $body, ?string $token = null): array
    {
        $result = $this->call('put', $body, $token);
        $this->api->ops->process($result['operationId']);
        return $result;
    }

    private function denied(callable $run, int $expected): void
    {
        try {
            $run();
            self::fail('Expected request to fail.');
        } catch (Problem $e) {
            self::assertSame($expected, $e->status);
        }
    }

    public function testClientEditIsScopedToOneOverlayAndUsesLiveCredentialsAtCommit(): void
    {
        $template = json_decode('{"internal":"private","x":{"a":1,"b":2},"clientIds":{"dev":{"$exclude":["/internal"],"stage":"dev"},"alice":null,"bob":""}}');
        $graph = json_decode('{"layers":{},"assignments":{},"clientParents":{"alice":"dev","bob":"dev"}}');
        $registration = $this->apply(['configuration'=>$template,'inheritance'=>$graph]);
        $app = ['appId'=>$registration['appId']];
        $owner = $this->call('auth/token',$app+['ownerId'=>$registration['ownerId'],'credential'=>$registration['ownerCredential']])['accessToken'];
        $status = $this->call('operations/'.$registration['operationId'],[],$owner,'GET');
        $clients = [];
        foreach ($status['credentialResults'] as $result) {
            $secret = $this->call('credential-results/'.$result['resultId'],[],$owner,'GET')['credential'];
            $clients[$result['clientId']] = $this->call('auth/token',$app+['clientId'=>$result['clientId'],'credential'=>$secret])['accessToken'];
        }
        $alice = $clients['alice'];
        $read = fn(string $who) => $this->call('get',$app,$clients[$who])['configuration'];
        $initial = json_decode('{"x":{"a":1,"b":2},"stage":"dev"}');
        self::assertEquals($initial,$read('alice'));
        $desired = json_decode('{"x":{"a":1,"b":3},"stage":"dev","nullable":null,"ports":[2,1]}');
        $body = $app+['expectedVersion'=>1,'configuration'=>$desired,'idempotencyKey'=>Input::uuid()];
        foreach (['inheritance'=>$graph,'clientId'=>'bob','action'=>'revoke','callbackUri'=>'invalid'] as $field=>$value) {
            $this->denied(fn() => $this->call('client-overlay',$body+[$field=>$value],$alice),403);
        }
        $this->denied(fn() => $this->call('client-overlay',$body,$owner),403);
        $this->denied(fn() => $this->call('client-overlay',['configuration'=>null],$alice),403);
        $this->denied(fn() => $this->call('client-overlay',$app+['expectedVersion'=>1],$alice),403);
        $this->denied(fn() => $this->call('history',[],$alice),403);
        foreach ([['beforeVersion'=>'2'], ['beforeVersion'=>0], ['query'=>[]], ['query'=>str_repeat('x',129)]] as $invalid) {
            $this->denied(fn() => $this->call('history',$invalid,$owner),400);
        }
        self::assertSame([1],array_column($this->call('history',[],$owner)['versions'],'version'));
        self::assertSame([],$this->call('history',['query'=>str_repeat('x',128)],$owner)['versions']);
        $this->denied(fn() => $this->call('get',$app+['clientId'=>'dev'],$alice),403);
        $op = $this->call('client-overlay',$body,$alice)['operationId'];
        self::assertSame($op,$this->call('client-overlay',$body,$alice)['operationId']);
        $this->denied(fn() => $this->call('operations/'.$op,[],$clients['bob'],'GET'),404);
        $this->api->ops->process($op);
        self::assertSame('completed',$this->call('operations/'.$op,[],$alice,'GET')['status']);
        self::assertEquals($desired,$read('alice'));
        self::assertEquals($initial,$read('bob'));
        $stored = $this->call('get',$app+['mode'=>'template'],$owner)['configuration'];
        self::assertEquals(json_decode('{"x":{"b":3},"ports":[2,1],"nullable":null}'),$stored->clientIds->alice);
        self::assertSame('alice',$this->api->db->row("SELECT actor_id FROM audit_events WHERE operation_id=? AND actor_type='client'",[$op])['actor_id']);
        $this->apply($app+['expectedVersion'=>2,'writeMode'=>'partial','configuration'=>json_decode('{"x":{"a":7}}')],$owner);
        self::assertSame(7,$read('alice')->x->a);
        $reset = $this->call('client-overlay',$app+['expectedVersion'=>3,'configuration'=>null],$alice);
        $this->api->ops->process($reset['operationId']);
        self::assertEquals($read('bob'),$read('alice'));
        self::assertSame(4,$this->call('history',['query'=>'4','beforeVersion'=>5],$owner)['versions'][0]['version']);
        $pending = $this->call('client-overlay',$app+['expectedVersion'=>4,'configuration'=>(object)[]],$alice);
        $this->call('credentials/revoke',$app+['clientId'=>'alice'],$owner);
        $this->api->ops->process($pending['operationId']);
        self::assertSame('failed',$this->call('operations/'.$pending['operationId'],[],$owner,'GET')['status']);
        self::assertSame(4,$this->call('get',$app,$owner)['version']);
        $queued = $this->call('client-overlay',$app+['expectedVersion'=>4,'configuration'=>null],$clients['bob']);
        $this->apply($app+['expectedVersion'=>4,'action'=>'revoke'],$owner);
        $this->api->ops->process($queued['operationId']);
        $status = $this->call('operations/'.$queued['operationId'],[],$owner,'GET');
        self::assertSame('failed',$status['status']);
        self::assertSame('FORBIDDEN',$status['errors'][0]['code']);
        self::assertSame(5,$this->call('history',[],$owner)['versions'][0]['version']);
    }

    public function testAssignedLayersFollowParentEditsAndRevertTogether(): void
    {
        $template = json_decode('{"db":{"timeout":5},"clientIds":{"reader":{"db":{"user":"reader"},"$exclude":["/internal"]},"other":{}}}');
        $graph = json_decode('{"layers":{"prod":{"values":{"db":{"timeout":15},"ports":[1,2],"internal":true}},"west":{"parent":"prod","values":{"db":{"host":"west"}}},"blue":{"parent":"west","values":{"ports":[3],"optional":null}},"private":{"values":{"siblingSecret":"fixture"}}},"assignments":{"reader":"blue"}}');
        $registration = $this->apply(['configuration'=>$template,'inheritance'=>$graph]);
        $app = ['appId'=>$registration['appId']];
        $owner = $this->call('auth/token',$app+['ownerId'=>$registration['ownerId'],'credential'=>$registration['ownerCredential']])['accessToken'];
        $status = $this->call('operations/'.$registration['operationId'],[],$owner,'GET');
        $ids = array_column($status['credentialResults'],'resultId','clientId');
        $reader = $this->call('auth/token',$app+['clientId'=>'reader','credential'=>$this->call('credential-results/'.$ids['reader'],[],$owner,'GET')['credential']])['accessToken'];
        $read = fn () => $this->call('get',$app,$reader)['configuration'];
        $expected = json_decode('{"db":{"timeout":15,"host":"west","user":"reader"},"ports":[3],"optional":null}');
        self::assertEquals($expected,$read());
        self::assertEquals($graph,$this->call('get',$app+['mode'=>'inheritance'],$owner)['configuration']);
        self::assertEquals($template,$this->call('get',$app+['mode'=>'template'],$owner)['configuration']);
        self::assertEquals(json_decode('{"db":{"timeout":5}}'),$this->call('get',$app+['mode'=>'resolved','clientId'=>'other'],$owner)['configuration']);
        $this->denied(fn () => $this->call('get',$app+['mode'=>'inheritance'],$reader),403);
        $this->denied(fn () => $this->call('put',$app+['expectedVersion'=>1,'configuration'=>$template,'inheritance'=>$graph],$reader),403);
        $graph->layers->prod->values->db->timeout = 30;
        $patch = ['configuration'=>(object)[],'writeMode'=>'partial'];
        $this->apply($app+$patch+['expectedVersion'=>1,'inheritance'=>$graph],$owner);
        self::assertSame(30,$read()->db->timeout);
        $this->apply($app+['configuration'=>(object)['revision'=>2],'writeMode'=>'partial','expectedVersion'=>2],$owner);
        self::assertSame(30,$read()->db->timeout);
        self::assertSame(2,$read()->revision);
        $graph->layers->west->parent = 'blue';
        $invalid = $this->apply($app+$patch+['expectedVersion'=>3,'inheritance'=>$graph],$owner);
        self::assertSame('INVALID_INHERITANCE',$this->call('operations/'.$invalid['operationId'],[],$owner,'GET')['errors'][0]['code']);
        self::assertSame(3,$this->call('get',$app,$reader)['version']);
        $this->apply($app+['expectedVersion'=>3,'configuration'=>$template],$owner);
        self::assertSame(5,$read()->db->timeout);
        self::assertNull($this->call('get',$app+['mode'=>'inheritance'],$owner)['configuration']);
        $this->apply($app+['expectedVersion'=>4,'revertToVersion'=>1],$owner);
        self::assertEquals($expected,$read());
        self::assertSame(30,$this->call('get',$app+['mode'=>'resolved','clientId'=>'reader','version'=>2],$owner)['configuration']->db->timeout);
        $stale = $this->apply($app+$patch+['expectedVersion'=>4,'inheritance'=>null],$owner);
        self::assertSame('conflict',$this->call('operations/'.$stale['operationId'],[],$owner,'GET')['status']);
        self::assertEquals($expected,$read());
        $this->apply($app+$patch+['expectedVersion'=>5,'inheritance'=>null],$owner);
        self::assertSame(5,$read()->db->timeout);
    }

    public function testWorkerRefusesBorrowedTransactionAndOperationRemainsProcessable(): void
    {
        $registration = $this->call('put',['configuration'=>(object)['example'=>1]]);
        $id = $registration['operationId'];
        $state = fn()=>$this->api->db->row('SELECT status,terminal_at FROM operations WHERE id=?',[$id]);
        $before = $state();
        self::assertNotNull($before);
        $pdo = $this->api->db->pdo;
        $pdo->beginTransaction();
        try {
            try {
                $this->api->ops->process($id);
                self::fail('Worker joined the caller transaction.');
            } catch (\LogicException $failure) {
                self::assertSame('Operation processing requires an independent transaction.', $failure->getMessage());
            }
            self::assertTrue($pdo->inTransaction());
            self::assertSame($before, $state());
        } finally {
            $pdo->rollBack();
        }
        $this->api->ops->process($id);
        $completed = $state();
        self::assertSame('completed', $completed['status']);
        self::assertNotNull($completed['terminal_at']);
        $this->api->ops->process($id);
        self::assertSame($completed, $state());
    }

    public function testRejectedMergeAndMissingRevertPreserveThePriorSnapshot(): void
    {
        $registration = $this->apply(['configuration'=>(object)['a'=>str_repeat('a',32)]]);
        $app = ['appId'=>$registration['appId']];
        $owner = $this->call('auth/token',$app+['ownerId'=>$registration['ownerId'],'credential'=>$registration['ownerCredential']])['accessToken'];
        $original = $this->call('get',$app,$owner);
        $previousLimit = getenv('CCS_MAX_DOCUMENT');
        try {
            putenv('CCS_MAX_DOCUMENT=50');
            foreach ([
                [['configuration'=>(object)['b'=>str_repeat('b',32)],'writeMode'=>'partial'],'DOCUMENT_TOO_LARGE'],
                [['revertToVersion'=>8],'VERSION_NOT_FOUND'],
            ] as [$body,$code]) {
                $operation = $this->apply($app+['expectedVersion'=>1]+$body,$owner);
                $status = $this->call('operations/'.$operation['operationId'],[],$owner,'GET');
                self::assertSame('failed',$status['status']);
                self::assertSame($code,$status['errors'][0]['code']);
                self::assertNull($status['version']);
                self::assertEquals($original,$this->call('get',$app,$owner));
            }
        } finally {
            putenv($previousLimit === false ? 'CCS_MAX_DOCUMENT' : 'CCS_MAX_DOCUMENT='.$previousLimit);
        }
    }

    public function testDatabaseFailureDuringRegistryReplacementLeavesReplayableWork(): void
    {
        $registration = $this->apply(['configuration'=>(object)['clientIds'=>(object)['first'=>(object)[]]]]);
        $app = ['appId'=>$registration['appId']];
        $owner = $this->call('auth/token',$app+['ownerId'=>$registration['ownerId'],'credential'=>$registration['ownerCredential']])['accessToken'];
        $change = $this->call('put',$app+['expectedVersion'=>1,'configuration'=>(object)['clientIds'=>(object)['next'=>(object)[]]]],$owner);
        $id = $change['operationId'];
        $db = $this->api->db;
        $configuration = $db->row('SELECT configuration_id FROM operations WHERE id=?',[$id])['configuration_id'];
        $locker = Runtime::db();
        $locker->pdo->beginTransaction();
        try {
            $locker->row('SELECT id FROM clients WHERE configuration_id=? AND client_id=? FOR UPDATE',[$configuration,'first']);
            $db->query("SET lock_timeout='100ms'");
            try {
                $this->api->ops->process($id);
                self::fail('Expected a retryable database lock failure.');
            } catch (\PDOException $error) {
                self::assertSame('55P03',$error->getCode());
            }
            self::assertSame(1,$db->row('SELECT version FROM configurations WHERE id=?',[$configuration])['version']);
            self::assertNull($db->row('SELECT id FROM clients WHERE configuration_id=? AND client_id=?',[$configuration,'next']));
            self::assertSame('accepted',$this->call('operations/'.$id,[],$owner,'GET')['status']);
            self::assertSame($id,$db->row('SELECT operation_id FROM outbox_events WHERE operation_id=?',[$id])['operation_id']);
        } finally {
            $locker->pdo->rollBack();
            $db->query('RESET lock_timeout');
        }
        $this->api->ops->process($id);
        $this->api->ops->process($id);
        $status = $this->call('operations/'.$id,[],$owner,'GET');
        self::assertSame('completed',$status['status']);
        self::assertSame(2,$status['version']);
        self::assertCount(1,$status['credentialResults']);
        self::assertSame(2,$db->row('SELECT count(*) AS n FROM configuration_versions WHERE configuration_id=?',[$configuration])['n']);
    }

    public function testRejectedWritesDoNotAdmitWorkOrChangeTheCurrentSnapshot(): void
    {
        $op = $this->apply(['configuration'=>(object)['marker'=>1]]);
        $app = ['appId'=>$op['appId']];
        $token = $this->call('auth/token',$app+['ownerId'=>$op['ownerId'],'credential'=>$op['ownerCredential']])['accessToken'];
        $current = $app+['expectedVersion'=>1];
        $view = $this->call('get',$app,$token);
        $state = fn () => $this->api->db->row('SELECT (SELECT count(*) FROM operations) AS ops,
            (SELECT count(*) FROM outbox_events) AS events,(SELECT count(*) FROM configurations) AS configs,
            (SELECT count(*) FROM configuration_versions) AS versions');
        $before = $state();
        foreach ([
            [[],null,400,'INVALID_OPERATION'],
            [['configuration'=>null,'typo'=>true],null,400,'INVALID_OPERATION'],
            [['action'=>'revoke'],null,400,'INVALID_OPERATION'],
            [['configuration'=>null,'writeMode'=>'partial'],null,400,'INVALID_WRITE_MODE'],
            [['configuration'=>null,'expectedVersion'=>1],null,403,'FORBIDDEN'],
            [['configuration'=>null],$token,403,'FORBIDDEN'],
            [$current+['configuration'=>null],null,401,'UNAUTHORIZED'],
            [$app+['configuration'=>null],$token,400,'INVALID_VERSION'],
            [$app+['configuration'=>null,'expectedVersion'=>'1'],$token,400,'INVALID_VERSION'],
            [$app+['configuration'=>null,'expectedVersion'=>0],$token,400,'INVALID_VERSION'],
            [$current+['configuration'=>null,'action'=>'revoke'],$token,400,'INVALID_OPERATION'],
            [$current+['action'=>'revoke','inheritance'=>(object)[]],$token,400,'INVALID_OPERATION'],
            [$current+['action'=>'reinstate','writeMode'=>'full'],$token,400,'INVALID_OPERATION'],
            [$current+['configuration'=>null,'writeMode'=>null],$token,400,'INVALID_WRITE_MODE'],
            [$current+['revertToVersion'=>0],$token,400,'INVALID_OPERATION'],
            [$current+['action'=>'other'],$token,400,'INVALID_OPERATION'],
            [$current+['configuration'=>null,'expiresAt'=>null],$token,400,'INVALID_EXPIRY'],
            [$current+['configuration'=>null,'expiresAt'=>'2030-02-30T00:00:00Z'],$token,400,'INVALID_EXPIRY'],
            [$current+['configuration'=>null,'expiresAt'=>'2030-12-01T00:00:00+00:00'],$token,400,'INVALID_EXPIRY'],
            [$current+['configuration'=>null,'recoveryCommitment'=>str_repeat('a',64)],$token,400,'INVALID_OPERATION'],
            [['configuration'=>null,'recoveryCommitment'=>str_repeat('a',64)],null,400,'INVALID_OPERATION'],
            [['configuration'=>null,'idempotencyKey'=>Input::uuid(),'recoveryCommitment'=>false],null,400,'INVALID_OPERATION'],
            [['configuration'=>null,'idempotencyKey'=>Input::uuid(),'recoveryCommitment'=>'short'],null,400,'INVALID_OPERATION'],
        ] as [$body,$actor,$status,$code]) {
            try {
                $this->call('put',$body,$actor);
                self::fail('Invalid write was accepted.');
            } catch (Problem $error) {
                self::assertSame($status,$error->status);
                self::assertSame($code,$error->errors[0]['code']);
            }
            self::assertSame($before,$state());
        }
        self::assertEquals($view,$this->call('get',$app,$token));
    }

    public function testIncompleteLayeredHistoryIsRefusedWithoutChangingCurrentConfiguration(): void
    {
        $registration = $this->apply(['configuration'=>(object)['keep'=>true]]);
        $app = ['appId'=>$registration['appId']];
        $token = $this->call('auth/token',$app+[
            'ownerId'=>$registration['ownerId'], 'credential'=>$registration['ownerCredential'],
        ])['accessToken'];
        $actor = $this->api->auth->principal($token);
        [$crypto] = Runtime::keys()->load(budgetReader: $this->api->db);
        foreach ([null, (object)['inheritance'=>(object)[]], (object)['configuration'=>null],
            (object)['configuration'=>(object)[], 'inheritance'=>[]]] as $index=>$payload) {
            $version = $index + 2;
            $document = $crypto->seal($payload, "layered-version:{$app['appId']}:$version");
            try {
                $this->api->db->atomic(function () use ($actor,$version,$document,$app) {
                    $this->api->db->query("INSERT INTO configuration_versions(configuration_id,version,document,snapshot_kind)
                        VALUES(?,?,?,'layered-version')", [$actor['configuration_id'],$version,json_encode($document,JSON_THROW_ON_ERROR)]);
                    $this->api->ops->snapshot($actor['configuration_id'],$app['appId'],$version);
                    self::fail('An incomplete historical snapshot was returned.');
                });
            } catch (\RuntimeException $error) {
                self::assertSame('Invalid layered snapshot.', $error->getMessage());
            }
        }
        self::assertEquals((object)['keep'=>true], $this->call('get',$app,$token)['configuration']);
    }

    public function testInvalidStoredRevertPayloadIsDeadLetteredOnce(): void
    {
        $registration = $this->apply(['configuration'=>(object)['keep'=>true]]);
        $app = ['appId'=>$registration['appId']];
        $owner = $this->call('auth/token',$app+['ownerId'=>$registration['ownerId'],
            'credential'=>$registration['ownerCredential']])['accessToken'];
        [$crypto] = Runtime::keys()->load(budgetReader: $this->api->db);
        $attempts = getenv('CCS_WORKER_ATTEMPTS');
        putenv('CCS_WORKER_ATTEMPTS=1');
        try {
            foreach ([[], (object)[], (object)['revertToVersion'=>'1'], (object)['revertToVersion'=>1,'expiresAt'=>42]] as $payload) {
                $id = $this->call('put',$app+['expectedVersion'=>1,'revertToVersion'=>1],$owner)['operationId'];
                $document = $crypto->seal($payload,"operation:{$app['appId']}:$id");
                $this->api->db->query('UPDATE operation_payloads SET document=? WHERE operation_id=?',
                    [json_encode($document,JSON_THROW_ON_ERROR),$id]);
                $this->api->ops->process($id);
                $this->api->ops->process($id);
                $status = $this->call('operations/'.$id,[],$owner,'GET');
                self::assertSame('failed',$status['status']);
                self::assertSame('PROCESSING_FAILED',$status['errors'][0]['code']);
                self::assertSame(1,$this->api->db->row('SELECT count(*) AS n FROM dead_letters WHERE operation_id=?',[$id])['n']);
            }
            self::assertSame(1,$this->call('get',$app,$owner)['version']);
        } finally {
            putenv($attempts === false ? 'CCS_WORKER_ATTEMPTS' : 'CCS_WORKER_ATTEMPTS='.$attempts);
        }
    }

    public function testReadValidationAndPointerErrorsIdentifyTheRequestedVersion(): void
    {
        $op = $this->apply(['configuration'=>(object)['marker'=>1]]);
        $app = ['appId'=>$op['appId']];
        $token = $this->call('auth/token',$app+['ownerId'=>$op['ownerId'],'credential'=>$op['ownerCredential']])['accessToken'];
        $original = $this->call('get',$app,$token);
        $this->apply($app+['expectedVersion'=>1,'configuration'=>(object)['marker'=>2]],$token);
        foreach ([['mode',false,'INVALID_MODE'],['clientId',1,'INVALID_MODE'],['version','2','INVALID_VERSION'],
            ['version',0,'INVALID_VERSION']] as [$field,$value,$code]) {
            try {
                $this->call('get',$app+[$field=>$value],$token);
                self::fail('Invalid view was accepted.');
            } catch (Problem $error) {
                self::assertSame(400,$error->status);
                self::assertSame($code,$error->errors[0]['code']);
            }
        }
        try {
            $this->call('get',$app+['version'=>1,'paths'=>['/marker','/absent']],$token);
            self::fail('Expected an error for the missing path.');
        } catch (Problem $error) {
            self::assertSame(404,$error->status);
            self::assertSame('PATH_NOT_FOUND',$error->errors[0]['code']);
            self::assertSame('/absent',$error->errors[0]['path']);
            self::assertSame($app+['version'=>1,'lastUpdate'=>$original['lastUpdate']],$error->metadata);
        }
        self::assertSame(2,$this->call('get',$app+['path'=>'/marker'],$token)['configuration']);
    }

    public function testValidPrincipalsCannotAccessAnotherRegisteredApplication(): void
    {
        $registrations = [];
        $owners = [];
        $resultRoutes = [];
        foreach (['first','second'] as $label) {
            $op = $this->apply(['configuration'=>(object)['marker'=>$label,'clientIds'=>(object)['reader'=>(object)[]]]]);
            $registrations[$label] = $op;
            $owners[$label] = $this->call('auth/token', [
                'appId'=>$op['appId'],'ownerId'=>$op['ownerId'],'credential'=>$op['ownerCredential'],
            ])['accessToken'];
            $status = $this->call('operations/'.$op['operationId'], [], $owners[$label], 'GET');
            $resultRoutes[$label] = 'credential-results/'.$status['credentialResults'][0]['resultId'];
        }
        $first = ['appId'=>$registrations['first']['appId']];
        $second = ['appId'=>$registrations['second']['appId']];
        $credential = $this->call($resultRoutes['first'], [], $owners['first'], 'GET')['credential'];
        $reader = $this->call('auth/token', $first+['clientId'=>'reader','credential'=>$credential])['accessToken'];
        self::assertSame('first', $this->call('get', $first, $reader)['configuration']->marker);
        foreach ([$owners['first'], $reader] as $principal) {
            foreach ([[], ['version'=>1], ['mode'=>'resolved','clientId'=>'reader']] as $selection) {
                $this->denied(fn () => $this->call('get', $second+$selection, $principal), 404);
            }
            $this->denied(fn () => $this->call('put', $second+['expectedVersion'=>1,'action'=>'revoke'], $principal), 403);
            foreach (['credentials','credentials/rotate','credentials/revoke'] as $route) {
                $this->denied(fn () => $this->call($route, $second+['clientId'=>'reader'], $principal), 403);
            }
            $this->denied(fn () => $this->call('callback-keys', $second+['callbackUri'=>'https://example.invalid/cb','rotate'=>true], $principal), 400);
            $this->denied(fn () => $this->call('operations/'.$registrations['second']['operationId'], [], $principal, 'GET'), 404);
            $this->denied(fn () => $this->call($resultRoutes['second'], [], $principal, 'GET'), 404);
        }
        // The rightful owner can still consume the original result. Its client can still read version one.
        $credential = $this->call($resultRoutes['second'], [], $owners['second'], 'GET')['credential'];
        $reader = $this->call('auth/token', $second+['clientId'=>'reader','credential'=>$credential])['accessToken'];
        $view = $this->call('get', $second, $reader);
        self::assertSame(1, $view['version']);
        self::assertSame('second', $view['configuration']->marker);
    }

    public function testOriginalRequestCorrelationSurvivesReplayAndCredentialAuditUsesItsOwnRequest(): void
    {
        $origin = Input::uuid();
        $body = (object)['idempotencyKey'=>Input::uuid(),'configuration'=>json_decode('{"clientIds":{"qa":{}}}')];
        [, $op] = $this->api->handle('POST','/api/v1/put',$body,null,$origin);
        [, $replay] = $this->api->handle('POST','/api/v1/put',$body,null,Input::uuid());
        self::assertSame($op['operationId'],$replay['operationId']);
        $this->api->ops->process($op['operationId']);
        $this->api->ops->process($op['operationId']);
        $events = $this->api->db->query('SELECT correlation_id FROM audit_events WHERE operation_id=?',[$op['operationId']])->fetchAll();
        self::assertSame([['correlation_id'=>$origin]],$events);
        $token = $this->call('auth/token',['appId'=>$op['appId'],'ownerId'=>$op['ownerId'],'credential'=>$op['ownerCredential']])['accessToken'];
        $second = Input::uuid();
        $this->api->handle('POST','/api/v1/credentials/rotate',(object)['appId'=>$op['appId'],'clientId'=>'qa'],$token,$second);
        self::assertSame('credential_rotate',$this->api->db->row('SELECT action FROM audit_events WHERE correlation_id=?',[$second])['action']);
    }

    public function testRegistrationAccessRevertAndCredentialLifecycle(): void
    {
        $key = Input::uuid();
        $body = ['idempotencyKey'=>$key,'configuration'=>json_decode('{"db":{"host":"base","port":5432},"clientIds":{"qa":{"db":{"host":"qa"},"$exclude":["/db/port"]},"other":{"secret":"synthetic-other"}}}')];
        $initial = $this->apply($body);
        $app = ['appId'=>$initial['appId']];
        $ownerLogin = $app + ['ownerId'=>$initial['ownerId'],'credential'=>$initial['ownerCredential']];
        $owner = $this->call('auth/token', $ownerLogin)['accessToken'];
        $dup = $this->apply($body);
        self::assertSame($initial['operationId'], $dup['operationId']);
        self::assertArrayNotHasKey('ownerCredential', $dup);
        $this->denied(fn () => $this->call('put', ['idempotencyKey'=>$key,'configuration'=>null]), 409);
        $status = $this->call('operations/' . $initial['operationId'], [], $owner, 'GET');
        self::assertSame('completed', $status['status']);
        self::assertSame([], $status['deliveries']);
        $ids = array_column($status['credentialResults'], 'resultId', 'clientId');
        $route = 'credential-results/' . $ids['qa'];
        $qaLogin = $app + ['clientId'=>'qa','credential'=>$this->call($route, [], $owner, 'GET')['credential']];
        $this->denied(fn () => $this->call($route, [], $owner, 'GET'), 404);
        $qa = $this->call('auth/token', $qaLogin)['accessToken'];
        self::assertSame('{"db":{"host":"qa"}}', json_encode($this->call('get', $app, $qa)['configuration']));
        $this->denied(fn () => $this->call('get', $app + ['version'=>1], $qa), 403);
        $this->denied(fn () => $this->call('get', $app + ['clientId'=>'other'], $qa), 403);
        $this->denied(fn () => $this->call('get', ['appId'=>Input::uuid()], $owner), 404);
        $updated = $this->apply($app + ['expectedVersion'=>1,'writeMode'=>'partial','configuration'=>json_decode('{"db":{"host":null,"new":null}}')], $owner);
        self::assertSame('completed', $this->call('operations/' . $updated['operationId'], [], $owner, 'GET')['status']);
        $paths = $this->call('get', $app + ['paths'=>['/db/host','/db/new','/db/port']], $owner);
        self::assertSame('{"/db/host":null,"/db/new":null,"/db/port":5432}', json_encode($paths['configuration'], JSON_UNESCAPED_SLASHES));
        $stale = $this->apply($app + ['expectedVersion'=>1,'action'=>'revoke'], $owner);
        self::assertSame('conflict', $this->call('operations/' . $stale['operationId'], [], $owner, 'GET')['status']);
        $this->apply($app + ['expectedVersion'=>2,'action'=>'revoke'], $owner);
        $this->denied(fn () => $this->call('get', $app, $qa), 401);
        self::assertSame(1, $this->call('get', $app + ['version'=>1], $owner)['version']);
        $this->apply($app + ['expectedVersion'=>3,'action'=>'reinstate'], $owner);
        self::assertSame(4, $this->call('get', $app, $qa)['version']);
        $this->apply($app + ['expectedVersion'=>4,'configuration'=>null], $owner);
        $this->denied(fn () => $this->call('get', $app, $qa), 401);
        self::assertNull($this->call('get', $app, $owner)['configuration']);
        $restored = $this->apply($app + ['expectedVersion'=>5,'revertToVersion'=>1], $owner);
        $this->denied(fn () => $this->call('auth/token', $qaLogin), 401);
        self::assertCount(2, $this->call('operations/' . $restored['operationId'], [], $owner, 'GET')['credentialResults']);
        self::assertSame('base', $this->call('get', $app + ['path'=>'/db/host'], $owner)['configuration']);
        $raw = $this->api->db->row('SELECT string_agg(document::text,?) AS archive FROM configuration_versions', [' ']);
        self::assertStringNotContainsString('synthetic-other', $raw['archive']);
    }

    public function testExactNumbersSurviveEncryptedPartialUpdatesAndIdempotency(): void
    {
        $key = Input::uuid();
        $body = ['idempotencyKey'=>$key, 'configuration'=>DocumentJson::decode('{"id":92233720368547758080,"n":1e999}')];
        $registration = $this->apply($body);
        $app = ['appId'=>$registration['appId']];
        $owner = $this->call('auth/token', $app + ['ownerId'=>$registration['ownerId'], 'credential'=>$registration['ownerCredential']])['accessToken'];
        self::assertSame($registration['operationId'], $this->call('put', $body)['operationId']);
        $body['configuration'] = DocumentJson::decode('{"id":92233720368547758081,"n":1e999}');
        $this->denied(fn () => $this->call('put', $body), 409);
        $this->apply($app + ['expectedVersion'=>1, 'writeMode'=>'partial', 'configuration'=>DocumentJson::decode('{"n":null,"decimal":0.123456789012345678901}')], $owner);
        $current = $this->call('get', $app, $owner);
        self::assertSame('{"id":92233720368547758080,"n":null,"decimal":0.123456789012345678901}', DocumentJson::encode($current['configuration']));
        self::assertSame('1e999', DocumentJson::encode($this->call('get', $app + ['version'=>1, 'path'=>'/n'], $owner)['configuration']));
    }

    public function testDeadlinePreservesStateAndIdempotencyAfterRedelivery(): void
    {
        $initial = $this->apply(['configuration'=>(object)['value'=>1]]);
        $app = ['appId'=>$initial['appId']];
        $owner = $this->call('auth/token', $app + ['ownerId'=>$initial['ownerId'],'credential'=>$initial['ownerCredential']])['accessToken'];
        $body = $app + ['expectedVersion'=>1,'configuration'=>json_decode('{"clientIds":{"waiting":{}}}'),'idempotencyKey'=>Input::uuid()];
        foreach ([null,'2027-02-29T12:00:00Z','2027-01-01T24:00:00Z',1234] as $invalid) {
            $this->denied(fn () => $this->call('put',$body + ['expiresAt'=>$invalid],$owner),400);
        }
        $expired = $body + ['expiresAt'=>'2000-01-01T00:00:00Z'];
        $operation = $this->apply($expired,$owner);
        $id = $operation['operationId'];
        $this->api->ops->process($id);
        $status = $this->call("operations/$id",[],$owner,'GET');
        self::assertSame('OPERATION_EXPIRED',$status['errors'][0]['code']);
        self::assertSame('failed',$status['status']);
        self::assertSame([],$status['credentialResults']);
        self::assertSame(1,$this->call('get',$app,$owner)['version']);
        self::assertSame(1,$this->api->db->row('SELECT count(*) AS n FROM audit_events WHERE operation_id=?',[$id])['n']);
        self::assertSame($id,$this->call('put',$expired,$owner)['operationId']);
        $future = $body + ['expiresAt'=>'2099-01-01T00:00:00Z'];
        $this->denied(fn () => $this->call('put',$future,$owner),409);
        $future['idempotencyKey'] = Input::uuid();
        $this->apply($future,$owner);
        self::assertSame(2,$this->call('get',$app,$owner)['version']);
        $lateCreate = $this->apply(['configuration'=>null,'expiresAt'=>'2000-01-01T00:00:00Z']);
        $proof = ['appId'=>$lateCreate['appId'],'ownerId'=>$lateCreate['ownerId'],'credential'=>$lateCreate['ownerCredential'],'idempotencyKey'=>$lateCreate['idempotencyKey']];
        $this->denied(fn () => $this->call('operations/'.$lateCreate['operationId'].'/retry',$proof),409);
    }

    public function testFailedBootstrapRetriesOriginalOperation(): void
    {
        $op = $this->apply(['configuration'=>(object)['clientIds'=>null]]);
        $pending = ['appId'=>$op['appId'],'ownerId'=>$op['ownerId'],'credential'=>$op['ownerCredential'],'idempotencyKey'=>$op['idempotencyKey']];
        $route = 'operations/' . $op['operationId'];
        self::assertSame('failed', $this->call("$route/lookup", $pending)['status']);
        $this->denied(fn () => $this->call('auth/token', $pending), 401);
        self::assertSame('accepted', $this->call("$route/retry", $pending)['status']);
        $this->api->ops->process($op['operationId']);
        self::assertSame('failed', $this->call("$route/lookup", $pending)['status']);
    }
}
