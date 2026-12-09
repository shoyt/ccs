<?php

declare(strict_types=1);

namespace CCS\Tests\Integration;

use CCS\Api\Problem;
use CCS\Runtime;
use PHPUnit\Framework\TestCase;

final class CredentialRotationTest extends TestCase
{
    public function testAuthenticatedPrincipalStillRequiresTheLiveCredentialBinding(): void
    {
        $service = Runtime::service();
        self::assertSame('ccs_test', $service->db->row('SELECT current_database() AS db')['db']);
        $registration = $service->ops->accept((object)['configuration'=>null], null);
        $service->ops->process($registration['operationId']);
        [, $issuer] = Runtime::keys()->load();
        $claims = ['credentialId'=>explode('.', $registration['ownerCredential'], 2)[0],
            'appId'=>$registration['appId'], 'sub'=>$registration['ownerId'], 'type'=>'owner'];
        foreach ([['appId'=>\CCS\Api\Input::uuid()], ['sub'=>\CCS\Api\Input::uuid()], ['type'=>'client']] as $changed) {
            $token = $issuer->issue(array_replace($claims, $changed), time());
            try {
                $service->auth->principal($token);
                self::fail('Accepted a claim inconsistent with the stored identity.');
            } catch (Problem $failure) {
                self::assertSame(401, $failure->status);
                self::assertSame('UNAUTHORIZED', $failure->errors[0]['code']);
            }
        }
        $actor = $service->auth->principal($issuer->issue($claims, time()));
        self::assertSame($registration['appId'], $actor['app_id']);
        self::assertSame($registration['ownerId'], $actor['subject']);
    }

    public function testUnknownClientManagementRequestsLeaveRegistryAndAuditIntact(): void
    {
        $api = Runtime::service();
        self::assertSame('ccs_test',$api->db->row('SELECT current_database() AS db')['db']);
        $op = $api->ops->accept((object)['configuration'=>null],null);
        $api->ops->process($op['operationId']);
        $token = $api->auth->exchange((object)['appId'=>$op['appId'],'ownerId'=>$op['ownerId'],
            'credential'=>$op['ownerCredential']])['accessToken'];
        $actor = $api->auth->principal($token);
        $snapshot = fn() => $api->db->row('SELECT
            (SELECT count(*) FROM clients WHERE configuration_id=?) AS clients,
            (SELECT count(*) FROM audit_events WHERE configuration_id=?) AS audit',
            [$actor['configuration_id'],$actor['configuration_id']]);
        $before = $snapshot();
        foreach (['/api/v1/credentials','/api/v1/credentials/rotate','/api/v1/credentials/revoke','/api/v1/unknown'] as $route) {
            try {
                $api->handle('POST',$route,(object)['appId'=>$op['appId'],'clientId'=>'absent'],$token);
                self::fail('Accepted unavailable client management action.');
            } catch (Problem $failure) {
                self::assertSame(404,$failure->status);
                self::assertSame('NOT_FOUND',$failure->errors[0]['code']);
            }
        }
        self::assertSame($before,$snapshot());
        try {
            $api->auth->resultToken($actor,\CCS\Api\Input::uuid());
            self::fail('Issued a token for a missing result.');
        } catch (Problem $failure) {
            self::assertSame('RESULT_UNAVAILABLE',$failure->errors[0]['code']);
        }
    }

    public function testLegacyOwnerHashMigratesOnlyAfterSuccessfulLogin(): void
    {
        $api = Runtime::service();
        self::assertSame('ccs_test',$api->db->row('SELECT current_database() AS n')['n']);
        $op = $api->ops->accept((object)['configuration'=>(object)[]],null);
        $api->ops->process($op['operationId']);
        $secret = $op['ownerCredential'];
        [$id] = explode('.',$secret,2);
        $login = (object)['appId'=>$op['appId'],'ownerId'=>$op['ownerId'],'credential'=>$secret];
        $legacy = crypt($secret,'$2y$05$'.substr(bin2hex(random_bytes(16)),0,22));
        self::assertSame(60,strlen($legacy));
        $api->db->query('UPDATE credentials SET secret_hash=? WHERE id=?',[$legacy,$id]);
        $stored = fn() => $api->db->row('SELECT secret_hash FROM credentials WHERE id=?',[$id])['secret_hash'];
        foreach ([
            ['credential'=>$id.'.'.str_repeat('f',64)], ['ownerId'=>null], ['clientId'=>'unexpected'],
            ['appId'=>\CCS\Api\Input::uuid()], ['credential'=>str_repeat('-',36).'.'.str_repeat('a',64)],
        ] as $change) {
            try {
                $api->auth->exchange((object)array_replace((array)$login,$change));
                self::fail('Invalid identity accepted.');
            } catch (Problem $error) {
                self::assertSame(401,$error->status);
                self::assertSame('UNAUTHORIZED',$error->errors[0]['code']);
            }
            self::assertTrue(hash_equals($legacy,$stored()));
        }
        $actor = $api->auth->principal($api->auth->exchange($login)['accessToken']);
        self::assertSame($op['ownerId'],$actor['subject']);
        $migrated = $stored();
        self::assertTrue(password_verify(hash('sha256',$secret),$migrated));
        $api->auth->exchange($login);
        self::assertTrue(hash_equals($migrated,$stored()));
    }

    public function testClientSelfRotationAndImmediateRevocation(): void
    {
        $service = Runtime::service();
        self::assertSame('ccs_test',$service->db->row('SELECT current_database() AS name')['name']);
        $reg = $service->ops->accept((object)['configuration'=>(object)['clientIds'=>(object)['x'=>(object)[]]]],null);
        $service->ops->process($reg['operationId']);
        $ownerLogin = (object)['appId'=>$reg['appId'],'ownerId'=>$reg['ownerId'],'credential'=>$reg['ownerCredential']];
        $owner = $service->auth->exchange($ownerLogin)['accessToken'];
        [, $status] = $service->handle('GET','/api/v1/operations/'.$reg['operationId'],(object)[],$owner);
        [, $original] = $service->handle('GET','/api/v1/credential-results/'.$status['credentialResults'][0]['resultId'],(object)[],$owner);
        $body = (object)['appId'=>$reg['appId'],'clientId'=>'x'];
        $login = clone $body;
        $login->credential = $original['credential'];
        $client = $service->auth->exchange($login)['accessToken'];
        [, $rotation] = $service->handle('POST','/api/v1/credentials/rotate',$body,$client);
        // With zero overlap the client can still claim exactly its own new credential.
        [, $secret] = $service->handle('GET','/api/v1/credential-results/'.$rotation['resultId'],(object)[],$rotation['resultToken']);
        try {
            $service->handle('POST','/api/v1/get',$body,$rotation['resultToken']);
            self::fail('Result-only token authorized a configuration read.');
        } catch (Problem $e) {
            self::assertSame(401,$e->status);
        }
        try {
            $service->auth->principal($client);
            self::fail('Retired credential generation authorized.');
        } catch (Problem $e) {
            self::assertSame(401,$e->status);
        }
        $login->credential = $secret['credential'];
        $fresh = $service->auth->exchange($login)['accessToken'];
        $service->handle('POST','/api/v1/credentials/revoke',$body,$owner);
        $this->expectException(Problem::class);
        $service->auth->principal($fresh);
    }
}
