<?php

declare(strict_types=1);

namespace CCS\Tests\Integration;

use CCS\Api\Input;
use CCS\Api\Problem;
use CCS\Runtime;
use PHPUnit\Framework\TestCase;

final class OwnerRecoveryTest extends TestCase
{
    private function denied(callable $action): void
    {
        try {
            $action();
            self::fail('Expected authentication failure.');
        } catch (Problem $e) {
            self::assertSame(401,$e->status);
        }
    }

    public function testFailedRecoveryLeavesCodeAndOwnerCredentialUsable(): void
    {
        $s = Runtime::service();
        self::assertSame('ccs_test',$s->db->row('SELECT current_database() AS name')['name']);
        $op = $s->ops->accept((object)['configuration'=>null],null);
        $s->ops->process($op['operationId']);
        $ids = ['appId'=>$op['appId'],'ownerId'=>$op['ownerId']];
        $login = (object)($ids+['credential'=>$op['ownerCredential']]);
        [, $enrolled] = $s->handle('POST','/api/v1/auth/recovery/enroll',$login,null);
        $body = (object)($ids+['recoveryCode'=>$enrolled['recoveryCodes'][0]]);
        $constraint = 'test_owner_reset_'.bin2hex(random_bytes(6));
        $s->db->pdo->exec("ALTER TABLE audit_events ADD CONSTRAINT $constraint CHECK
            (action <> 'ownerRecovery' OR outcome <> 'redeemed' OR actor_id <> ".$s->db->pdo->quote($op['ownerId']).")");
        try {
            $s->handle('POST','/api/v1/auth/recovery/redeem',$body,null);
            self::fail('Expected recovery audit constraint to reject the transaction.');
        } catch (\PDOException $e) {
            self::assertSame('23514',$e->getCode());
        } finally {
            $s->db->pdo->exec("ALTER TABLE audit_events DROP CONSTRAINT $constraint");
        }
        self::assertNotEmpty($s->auth->exchange($login)['accessToken']);
        self::assertNotEmpty($s->handle('POST','/api/v1/auth/recovery/redeem',$body,null)[1]['ownerCredential']);
    }

    public function testEnrollmentReplacementAndReplay(): void
    {
        $s = Runtime::service();
        $op = $s->ops->accept((object)['configuration'=>(object)[]],null);
        $s->ops->process($op['operationId']);
        $ids = ['appId'=>$op['appId'],'ownerId'=>$op['ownerId']];
        $call = static fn(string $action,array $fields) => $s->handle('POST','/api/v1/auth/recovery/'.$action,(object)$fields,null)[1];
        $login = $ids + ['credential'=>$op['ownerCredential']];
        $oldToken = $s->auth->exchange((object)$login)['accessToken'];
        $this->denied(fn() => $call('enroll',['appId'=>$op['appId'],'credential'=>$op['ownerCredential']]));
        foreach ([[], ['recoveryCode'=>false], ['recoveryCode'=>'truncated']] as $invalidProof) {
            $this->denied(fn() => $call('redeem',$ids+$invalidProof));
        }
        foreach ([['appId'=>$op['appId']], ['ownerId'=>$op['ownerId']]] as $partialIdentity) {
            try {
                $call('redeem',$partialIdentity+['recoveryCode'=>str_repeat('0',64)]);
                self::fail('An incomplete identity was accepted for redemption.');
            } catch (Problem $error) {
                self::assertSame(400,$error->status);
                self::assertSame(isset($partialIdentity['appId']) ? 'INVALID_ID' : 'INVALID_APP_ID',$error->errors[0]['code']);
            }
        }
        $this->denied(fn() => $call('enroll',$ids));
        $this->denied(fn() => $call('enroll',['clientId'=>'demo']+$login));
        $this->denied(fn() => $call('redeem',$ids+['recoveryCode'=>str_repeat('0',64)]));
        $prior = $call('enroll',$login)['recoveryCodes'];
        $codes = $call('enroll',$login)['recoveryCodes'];
        self::assertCount(2,$codes);
        self::assertNotSame($codes[0],$codes[1]);
        $redeem = static fn(string $code) => $call('redeem',$ids+['recoveryCode'=>$code]);
        $this->denied(fn() => $redeem($prior[0]));
        $this->denied(fn() => $call('redeem',['ownerId'=>Input::uuid(),'recoveryCode'=>$codes[0]]+$ids));
        $this->denied(fn() => $call('redeem',['appId'=>Input::uuid(),'recoveryCode'=>$codes[0]]+$ids));
        $reset = $redeem($codes[0]);
        $first = $reset['ownerCredential'];
        $this->denied(fn() => $s->auth->exchange((object)$login));
        $this->denied(fn() => $s->auth->principal($oldToken));
        $this->denied(fn() => $redeem($codes[0]));
        $second = $redeem($codes[1])['ownerCredential'];
        $this->denied(fn() => $s->auth->exchange((object)($ids+['credential'=>$first])));
        self::assertNotEmpty($s->auth->exchange((object)($ids+['credential'=>$second]))['accessToken']);
        $this->denied(fn() => $redeem($codes[1]));
        self::assertNotEmpty($redeem($reset['replacementRecoveryCode'])['ownerCredential']);
    }
}
