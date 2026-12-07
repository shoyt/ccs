<?php

declare(strict_types=1);

namespace CCS\Tests\Security;

use CCS\Api\Input;
use CCS\Api\Problem;
use CCS\Auth\Tokens;
use CCS\Crypto\Envelope;
use CCS\Crypto\MlDsa65;
use CCS\Notifications\Delivery;
use PHPUnit\Framework\TestCase;

final class CriticalBoundariesTest extends TestCase
{
    public function testSignedTokenWorksThroughoutItsValidityInterval(): void
    {
        [$secret,$public] = MlDsa65::generate();
        $tokens = new Tokens('current',$secret,['current'=>$public],30);
        $identity = ['appId'=>Input::uuid(),'sub'=>Input::uuid(),'credentialId'=>Input::uuid(),'type'=>'owner'];
        $signed = $tokens->issue($identity,100);
        foreach ([100,129] as $valid) {
            try {
                $claims = $tokens->verify($signed,$valid);
            } catch (Problem) {
                self::fail('Valid token rejected inside its lifetime.');
            }
            self::assertSame($identity['credentialId'],$claims['credentialId']);
        }
        foreach ([99,130] as $invalid) {
            try {
                $tokens->verify($signed,$invalid);
            } catch (Problem $failure) {
                self::assertSame(401,$failure->status);
                continue;
            }
            self::fail('Token accepted outside its validity interval.');
        }
    }

    public function testDecryptUsesNoReservationsAndRewrapUsesOne(): void
    {
        $spent = 0;
        $budget = static function () use (&$spent): void {++$spent;};
        $envelope = new Envelope('one',['one'=>random_bytes(32)],$budget);
        $record = $envelope->seal((object)['x'=>null],'fixture');
        self::assertSame(1,$spent);
        self::assertSame(['x'=>null],(array)$envelope->open($record,'fixture'));
        self::assertSame(1,$spent);
        $changed = $envelope->rewrap($record,'fixture');
        self::assertSame(2,$spent);
        self::assertSame($record['data'],$changed['data']);
    }

    public function testCallbackSignatureMatchesReceiverBytes(): void
    {
        $key = random_bytes(32);
        $body = '{"version":3}';
        $id = 'fixture';
        self::assertSame(hash_hmac('sha256',"125\nfixture\n".$body,$key),Delivery::signature($key,125,$id,$body));
    }
}
