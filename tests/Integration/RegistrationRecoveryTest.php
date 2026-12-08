<?php

declare(strict_types=1);

namespace CCS\Tests\Integration;

use CCS\Api\Input;
use CCS\Api\Problem;
use CCS\Runtime;
use PHPUnit\Framework\TestCase;

final class RegistrationRecoveryTest extends TestCase
{
    private function rejected(int $status, callable $action): void
    {
        try {
            $action();
            self::fail('Expected rejection.');
        } catch (Problem $problem) {
            self::assertSame($status,$problem->status);
        }
    }

    public function testLostResponsesAndScopedOneTimeReplacement(): void
    {
        $s = Runtime::service();
        $proof = random_bytes(32);
        $request = (object)['configuration'=>(object)[], 'idempotencyKey'=>Input::uuid(), 'recoveryCommitment'=>hash('sha256',$proof)];
        $first = $s->ops->accept($request,null);
        $replay = $s->ops->accept($request,null);
        self::assertSame($first['operationId'],$replay['operationId']);
        self::assertArrayNotHasKey('ownerCredential',$replay);
        $id = $replay['operationId'];
        $root = "/api/v1/operations/$id/recovery/";
        $body = ['appId'=>$replay['appId'],'ownerId'=>$replay['ownerId'],'recoveryProof'=>bin2hex($proof)];
        $call = static fn ($verb,$data) => $s->handle('POST',$root.$verb,(object)$data,null)[1];
        foreach (['appId'=>Input::uuid(),'ownerId'=>Input::uuid(),'recoveryProof'=>str_repeat('0',64)] as $field=>$wrong) {
            $this->rejected(401,fn () => $call('status',[$field=>$wrong]+$body));
        }
        self::assertSame(0,$call('status',$body)['generation']);
        $replace = ['requestId'=>Input::uuid(),'expectedGeneration'=>0]+$body;
        foreach ([-1, null, '0', false] as $generation) {
            $this->rejected(400,fn() => $call('replace',['expectedGeneration'=>$generation]+$replace));
        }
        $this->rejected(400,fn() => $call('status',['requestId'=>Input::uuid()]+$body));
        foreach ([null, false, str_repeat('G',64), str_repeat('a',63)] as $proofValue) {
            $this->rejected(401,fn() => $call('replace',['recoveryProof'=>$proofValue]+$replace));
        }
        self::assertSame(0,$call('status',$body)['generation']);
        self::assertSame(0,$s->db->row('SELECT count(*) AS n FROM recovery_receipts WHERE operation_id=?',[$id])['n']);
        $one = $call('replace',$replace);
        self::assertSame(1,$one['generation']);
        self::assertArrayNotHasKey('ownerCredential',$call('replace',$replace));
        $this->rejected(409,fn () => $call('replace',['requestId'=>Input::uuid()]+$replace));
        $this->rejected(409,fn () => $call('replace',['expectedGeneration'=>1]+$replace));
        $two = $call('replace',['requestId'=>Input::uuid(),'expectedGeneration'=>1]+$body);
        self::assertSame(2,$two['generation']);
        $login = static fn ($secret) => (object)['appId'=>$body['appId'],'ownerId'=>$body['ownerId'],'credential'=>$secret];
        foreach ([$first['ownerCredential'],$one['ownerCredential']] as $retired) {
            $this->rejected(401,fn () => $s->auth->authenticate($login($retired),true));
        }
        $s->handle('POST',"/api/v1/operations/$id/lookup",$login($two['ownerCredential']),null);
        $this->rejected(401,fn () => $call('replace',$replace));
        self::assertNull($s->db->row('SELECT commitment FROM registration_recovery WHERE id=?',[$id])['commitment']);
        $s->ops->process($id);
        $s->ops->process($id);
        self::assertNotEmpty($s->auth->exchange($login($two['ownerCredential']))['accessToken']);
        self::assertSame(1,$s->db->row('SELECT version FROM configurations WHERE app_id=?',[$body['appId']])['version']);
        self::assertSame(2,$s->db->row("SELECT count(*) AS n FROM audit_events WHERE operation_id=? AND action='registrationRecovery'",[$id])['n']);
    }

    public function testEnrollmentIsOptionalImmutableAndTimeLimited(): void
    {
        $s = Runtime::service();
        $proof = random_bytes(32);
        $request = (object)['configuration'=>null,'recoveryCommitment'=>hash('sha256',$proof)];
        $this->rejected(400,fn () => $s->ops->accept($request,null));
        $request->idempotencyKey = Input::uuid();
        $first = $s->ops->accept($request,null);
        $request->recoveryCommitment = hash('sha256',random_bytes(32));
        $this->rejected(409,fn () => $s->ops->accept($request,null));
        $s->db->query("UPDATE registration_recovery SET expires_at=clock_timestamp() WHERE id=?",[$first['operationId']]);
        $body = (object)['appId'=>$first['appId'],'ownerId'=>$first['ownerId'],'recoveryProof'=>bin2hex($proof)];
        $this->rejected(401,fn () => $s->handle('POST','/api/v1/operations/'.$first['operationId'].'/recovery/status',$body,null));
        $legacy = $s->ops->accept((object)['configuration'=>null],null);
        self::assertNull($s->db->row('SELECT 1 FROM registration_recovery WHERE id=?',[$legacy['operationId']]));
    }

    public function testFailureBeforeCommitPreservesOriginalCredentialAndRecoveryGeneration(): void
    {
        $s = Runtime::service();
        self::assertSame('ccs_test',$s->db->row('SELECT current_database() AS name')['name']);
        $proof = random_bytes(32);
        $op = $s->ops->accept((object)['configuration'=>null,'idempotencyKey'=>Input::uuid(),'recoveryCommitment'=>hash('sha256',$proof)],null);
        $id = $op['operationId'];
        $body = ['appId'=>$op['appId'],'ownerId'=>$op['ownerId'],'recoveryProof'=>bin2hex($proof)];
        // This fixture constraint rejects just this operation's receipt, after rotation was staged.
        $name = 'test_receipt_'.bin2hex(random_bytes(6));
        $s->db->pdo->exec("ALTER TABLE recovery_receipts ADD CONSTRAINT $name CHECK (operation_id <> ".$s->db->pdo->quote($id)."::uuid)");
        try {
            $s->handle('POST',"/api/v1/operations/$id/recovery/replace",(object)($body+['requestId'=>Input::uuid(),'expectedGeneration'=>0]),null);
            self::fail('The fixture should reject the receipt.');
        } catch (\PDOException $failure) {
            self::assertSame('23514',$failure->getCode());
        } finally {
            $s->db->pdo->exec("ALTER TABLE recovery_receipts DROP CONSTRAINT $name");
        }
        self::assertSame(0,$s->handle('POST',"/api/v1/operations/$id/recovery/status",(object)$body,null)[1]['generation']);
        $s->ops->process($id);
        $login = (object)['appId'=>$op['appId'],'ownerId'=>$op['ownerId'],'credential'=>$op['ownerCredential']];
        self::assertNotEmpty($s->auth->exchange($login)['accessToken']);
        $this->rejected(401,fn () => $s->handle('POST',"/api/v1/operations/$id/recovery/status",(object)$body,null));
    }
}
