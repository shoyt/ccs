<?php

declare(strict_types=1);

namespace CCS\Tests\Integration;

use CCS\Api\Problem;
use CCS\Runtime;
use PHPUnit\Framework\TestCase;

final class CredentialRotationTest extends TestCase
{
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
