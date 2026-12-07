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
