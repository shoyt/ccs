<?php

declare(strict_types=1);

namespace CCS\Tests\Security;

use CCS\Crypto\Envelope;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EncryptionTest extends TestCase
{
    public function testRewrapAndTenantBinding(): void
    {
        $keys = ['one'=>random_bytes(32),'two'=>random_bytes(32)];
        $old = new Envelope('one', $keys);
        $new = new Envelope('two', $keys);
        $a = $old->seal('synthetic-secret', 'app1:1');
        self::assertNotSame($a['data'], $old->seal('synthetic-secret', 'app1:1')['data']);
        $b = $new->rewrap($a, 'app1:1');
        self::assertSame($a['data'], $b['data']);
        self::assertSame('two', $b['wrap']['kid']);
        self::assertSame('synthetic-secret', $new->open($b, 'app1:1'));
        $this->expectException(RuntimeException::class);
        $new->open($b, 'app2:1');
    }

    public function testModifiedCiphertextRejected(): void
    {
        $crypto = new Envelope('one', ['one'=>random_bytes(32)]);
        $a = $crypto->seal(42, 'app:1');
        $bytes = base64_decode($a['data']);
        $bytes[28] = chr(ord($bytes[28]) ^ 1);
        $a['data'] = base64_encode($bytes);
        $this->expectException(RuntimeException::class);
        $crypto->open($a, 'app:1');
    }

    public function testAuthenticatedWrappedKeyMustHaveTheExpectedLength(): void
    {
        $root = random_bytes(32);
        $crypto = new Envelope('one',['one'=>$root]);
        $record = $crypto->seal('fixture','version:app:1');
        $nonce = random_bytes(12);
        $short = openssl_encrypt(random_bytes(31),'aes-256-gcm',$root,OPENSSL_RAW_DATA,$nonce,$tag,
            "key\0one\0version:app:1",16);
        self::assertIsString($short);
        $record['wrap']['box'] = base64_encode($nonce.$tag.$short);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid data key.');
        $crypto->open($record,'version:app:1');
    }

    public function testStoredEnvelopesMustDecodeToRecords(): void
    {
        foreach ([null, false, 'null', '1', '"incomplete"'] as $value) {
            try {
                Envelope::fromJson($value);
                self::fail('Accepted scalar storage as an encrypted record.');
            } catch (RuntimeException $error) {
                self::assertSame('Invalid encrypted record.',$error->getMessage());
            }
        }
        $crypto = new Envelope('one',['one'=>random_bytes(32)]);
        $record = $crypto->seal(null,'version:fixture:1');
        self::assertNull($crypto->open(Envelope::fromJson(json_encode($record,JSON_THROW_ON_ERROR)),'version:fixture:1'));
    }

    public function testUnusableWrappingKeysAndMalformedRecordsAreRejected(): void
    {
        foreach ([[],['one'=>random_bytes(31)],['one'=>random_bytes(32),'old'=>false]] as $keys) {
            try {
                new Envelope('one',$keys);
                self::fail('Accepted an unusable wrapping key ring.');
            } catch (RuntimeException $error) {
                self::assertContains($error->getMessage(),['Active wrapping key unavailable.','Invalid wrapping key.']);
            }
        }
        $crypto = new Envelope('one',['one'=>random_bytes(32)]);
        $record = $crypto->seal('fixture','version:app:1');
        foreach ([['format'=>2],['wrap'=>['kid'=>'retired']],['wrap'=>['kid'=>[]]],['wrap'=>false],
            ['wrap'=>['kid'=>'one','box'=>null]],['data'=>false],['data'=>'!'],['data'=>base64_encode(str_repeat('x',27))]] as $invalid) {
            try {
                $crypto->open($invalid+$record,'version:app:1');
                self::fail('Accepted an invalid encrypted record.');
            } catch (RuntimeException $error) {
                self::assertContains($error->getMessage(),['Record key unavailable.','Invalid encrypted record.']);
            }
        }
    }
}
