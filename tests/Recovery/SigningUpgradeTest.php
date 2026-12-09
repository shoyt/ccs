<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Api\Input;
use CCS\Api\Problem;
use CCS\Crypto\Envelope;
use CCS\Crypto\KeyStore;
use PHPUnit\Framework\TestCase;

final class SigningUpgradeTest extends TestCase
{
    public function testIncompleteLegacySignerCannotAdvanceTheKeyRing(): void
    {
        $dir = sys_get_temp_dir().'/ccs-legacy-'.bin2hex(random_bytes(12));
        mkdir($dir,0700);
        try {
            $store = new KeyStore($dir);
            $root = random_bytes(32);
            $box = new Envelope('root',['root'=>$root]);
            $id = Input::uuid();
            $pair = sodium_crypto_sign_keypair();
            $legacy = ['active'=>$id,'wrap'=>[$id=>base64_encode(random_bytes(32))],
                'public'=>[$id=>base64_encode(sodium_crypto_sign_publickey($pair))],
                'signing'=>base64_encode(sodium_crypto_sign_secretkey($pair)),'callback'=>base64_encode(random_bytes(32))];
            file_put_contents("$dir/root",base64_encode($root));
            foreach ([
                ['active'=>null,'wrap'=>[]],
                ['signing'=>'!'],
                ['signing'=>base64_encode('short')],
                ['public'=>[]],
                ['public'=>[$id=>base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()))]],
            ] as $invalid) {
                $raw = json_encode($box->seal(array_replace($legacy,$invalid),'ccs:keyring:v1'),JSON_THROW_ON_ERROR);
                file_put_contents("$dir/ring",$raw);
                try {
                    $store->upgradeSigning();
                    self::fail('Invalid historical signer was promoted.');
                } catch (\RuntimeException $error) {
                    self::assertSame('Invalid legacy signing key ring.',$error->getMessage());
                }
                self::assertSame($raw,file_get_contents("$dir/ring"));
                self::assertSame(base64_encode($root),file_get_contents("$dir/root"));
            }
        } finally {
            foreach (['lock','ring','root'] as $file) {
                if (is_file("$dir/$file")) {unlink("$dir/$file");}
            }
            rmdir($dir);
        }
    }

    public function testFencedLegacyMigrationPreservesDataAndRejectsDowngrade(): void
    {
        $dir = sys_get_temp_dir().'/ccs-signing-'.bin2hex(random_bytes(12));
        self::assertTrue(mkdir($dir,0700));
        try {
            $store = new KeyStore($dir);
            $rootKey = random_bytes(32);
            $root = new Envelope('root',['root'=>$rootKey]);
            $oldId = Input::uuid();
            $pair = sodium_crypto_sign_keypair();
            $wrap = random_bytes(32);
            $callback = random_bytes(32);
            $value = (new Envelope($oldId,[$oldId=>$wrap]))->seal('historical','test-context');
            $oldRing = ['wrap'=>[$oldId=>base64_encode($wrap)],'public'=>[$oldId=>base64_encode(sodium_crypto_sign_publickey($pair))],
                'signing'=>base64_encode(sodium_crypto_sign_secretkey($pair)),'callback'=>base64_encode($callback),
                'active'=>$oldId,'created'=>time(),'maxTtl'=>900,'retire'=>[]];
            $original = json_encode($root->seal($oldRing,'ccs:keyring:v1'),JSON_THROW_ON_ERROR);
            file_put_contents("$dir/root",base64_encode($rootKey));
            file_put_contents("$dir/ring",$original);
            try {
                $store->load(true);
                self::fail('Normal rotation accepted a legacy key ring.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('upgrade',$error->getMessage());
            }
            self::assertSame($original,file_get_contents("$dir/ring"));
            $store->upgradeSigning();
            [$envelope,$tokens,$callbackAfter,$wrapId] = $store->load();
            self::assertNotSame($oldId,$wrapId,'Historical wrapping keys must become decrypt-only at cutover.');
            self::assertSame($callback,$callbackAfter);
            self::assertSame('historical',$envelope->open($value,'test-context'));
            $converted = file_get_contents("$dir/ring");
            $store->upgradeSigning();
            self::assertSame($converted,file_get_contents("$dir/ring"));
            $identity = ['appId'=>Input::uuid(),'credentialId'=>Input::uuid(),'type'=>'owner','sub'=>Input::uuid()];
            $jwt = $tokens->issue($identity,100);
            [$h,$payload,$signature] = explode('.',$jwt);
            $header = json_decode(sodium_base642bin($h,SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),true,flags:JSON_THROW_ON_ERROR);
            self::assertSame('ML-DSA-65',$header['alg']);
            self::assertNotSame($oldId,$header['kid']);
            self::assertSame(4412,strlen($signature));
            self::assertSame($identity['sub'],$tokens->verify($jwt,101)['sub']);
            $encode = static fn(string $s): string => sodium_bin2base64($s,SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
            $oldInput = $encode(json_encode(['alg'=>'EdDSA','typ'=>'JWT','kid'=>$oldId],JSON_THROW_ON_ERROR)).'.'.$payload;
            try {
                $tokens->verify($oldInput.'.'.$encode(sodium_crypto_sign_detached($oldInput,sodium_crypto_sign_secretkey($pair))),101);
                self::fail('Classical token accepted.');
            } catch (Problem $problem) {
                self::assertSame(401,$problem->status);
            }
            $record = json_decode($converted,true,flags:JSON_THROW_ON_ERROR);
            unset($record['keyringVersion']);
            file_put_contents("$dir/ring",json_encode($record,JSON_THROW_ON_ERROR));
            $this->expectException(\RuntimeException::class);
            $store->upgradeSigning();
        } finally {
            foreach (['lock','ring','root'] as $file) {
                if (is_file("$dir/$file")) {
                    unlink("$dir/$file");
                }
            }
            rmdir($dir);
        }
    }
}
