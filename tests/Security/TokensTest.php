<?php

declare(strict_types=1);

namespace CCS\Tests\Security;

use CCS\Api\Problem;
use CCS\Api\Input;
use CCS\Auth\Tokens;
use CCS\Crypto\MlDsa65;
use PHPUnit\Framework\TestCase;

final class TokensTest extends TestCase
{
    public function testVerifierMaterialCannotSignAndMalformedPublicEncodingsAreRefused(): void
    {
        [$private, $public] = MlDsa65::generate();
        self::assertTrue(MlDsa65::validPublicKey($public));
        self::assertFalse(MlDsa65::validPublicKey($private));
        $encode = static fn(string $der): string => "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $der = base64_decode(implode('', array_slice(explode("\n", trim($public)), 1, -1)), true);
        self::assertIsString($der);
        self::assertFalse(MlDsa65::validPublicKey(str_replace(base64_encode(substr($der,0,3)), '=AAA', $public)));
        self::assertFalse(MlDsa65::validPublicKey($encode(substr($der, 0, -1))));
        $der[0] = "\0";
        self::assertFalse(MlDsa65::validPublicKey($encode($der)));
        $verifier = openssl_pkey_get_public($public);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $verifier);
        try {
            @MlDsa65::sign('verification only', $verifier);
            self::fail('A verifier key produced a signature.');
        } catch (\RuntimeException $failure) {
            self::assertSame('Token signing failed.', $failure->getMessage());
        }
        $signature = MlDsa65::sign('round trip', MlDsa65::privateKey($private));
        self::assertSame(1, openssl_verify('round trip', $signature, $verifier, 0));
    }

    public function testIssuerRequiresMatchingActiveKeyAndPositiveLifetime(): void
    {
        [$private,$public] = MlDsa65::generate();
        [, $other] = MlDsa65::generate();
        foreach ([[0,['a'=>$public]], [10,[]], [10,['a'=>$other]]] as [$ttl,$ring]) {
            try {
                new Tokens('a',$private,$ring,$ttl);
                self::fail('Invalid issuer configuration accepted.');
            } catch (\RuntimeException $error) {
                self::assertSame('Invalid JWT configuration.',$error->getMessage());
            }
        }
        foreach (['invalid', "-----BEGIN PRIVATE KEY-----\ninvalid\n-----END PRIVATE KEY-----\n"] as $pem) {
            try {
                new Tokens('a',$pem,['a'=>$public]);
                self::fail('Invalid signing material accepted.');
            } catch (\RuntimeException $error) {
                self::assertSame('Invalid signing key.',$error->getMessage());
            }
        }
        $classical = openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1']);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class,$classical);
        $this->expectExceptionMessage('Incorrect signing key algorithm.');
        MlDsa65::publicPem($classical);
    }

    public function testExpirySignatureAndRotation(): void
    {
        [$first,$oldPublic] = MlDsa65::generate();
        [$second,$newPublic] = MlDsa65::generate();
        $keys = ['old'=>$oldPublic,'next'=>$newPublic];
        $old = new Tokens('old', $first, $keys, 12);
        $next = new Tokens('next', $second, $keys, 12);
        $claims = ['appId'=>Input::uuid(),'type'=>'owner','credentialId'=>Input::uuid(),'sub'=>Input::uuid()];
        $token = $old->issue($claims, 100);
        self::assertSame($claims['sub'], $next->verify($token, 111)['sub']);
        $retired = new Tokens('next',$second,['next'=>$keys['next']],12);
        try {
            $retired->verify($token,110);
            self::fail('Retired key accepted.');
        } catch (Problem $error) {
            self::assertSame(401,$error->status);
        }
        foreach ([[$token,112],[$token,99],[$token.'x',110],['',110]] as [$candidate,$time]) {
            try {
                $next->verify($candidate, $time);
                self::fail('Invalid token accepted.');
            } catch (Problem $e) {
                self::assertSame(401, $e->status);
            }
        }
    }

    public function testSignedLocalProfile(): void
    {
        [$secret,$public] = MlDsa65::generate();
        $tokens = new Tokens('current',$secret,['current'=>$public],60);
        $header = '{"typ":"JWT","kid":"current","alg":"ML-DSA-65"}';
        $claims = ['iss'=>'ccs','aud'=>'ccs-api','iat'=>100,'nbf'=>100,'exp'=>160,'type'=>'client',
            'appId'=>Input::uuid(),'sub'=>'opaque-client','credentialId'=>Input::uuid(),'jti'=>Input::uuid()];
        $encode = static fn (string $v) => sodium_bin2base64($v,SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $sign = static function (string $h, string $p) use ($encode,$secret): string {
            $body = $encode($h).'.'.$encode($p);
            return $body.'.'.$encode(MlDsa65::sign($body,MlDsa65::privateKey($secret)));
        };
        $payload = json_encode($claims,JSON_THROW_ON_ERROR);
        self::assertSame($claims,$tokens->verify($sign($header,$payload),100));
        $scoped = $claims+['scope'=>'credential-result','resultId'=>Input::uuid()];
        self::assertSame($scoped,$tokens->verify($sign($header,json_encode($scoped,JSON_THROW_ON_ERROR)),159));
        $signed = $sign($header,$payload);
        [$head,$body] = explode('.',$signed);
        $invalid = [str_repeat('a',16385),"$head.$body.", "$head.$body.".$encode('short'),
            "$head.$body.!bad", $head.'=.'.$body.'.'.$encode(str_repeat('x',64)),
            $sign(str_replace('ML-DSA-65','EdDSA',$header),$payload),$sign(str_replace('current','retired',$header),$payload),
            $sign(str_replace('"JWT"','"other"',$header),$payload),$sign('[]',$payload),$sign($header,'[]')];
        foreach (['"crit":[]','"kid":"current"','"extra":true'] as $extra) {
            $invalid[] = $sign(substr($header,0,-1).','.$extra.'}',$payload);
        }
        $invalid[] = $sign($header,substr($payload,0,-1).',"i\u0061t":100}');
        foreach ([['exp'=>161],['exp'=>101],['iat'=>102,'nbf'=>102],['iat'=>-1,'nbf'=>-1],['nbf'=>99],['iat'=>'100'],
            ['iss'=>'other'],['aud'=>['ccs-api']],['type'=>'other'],['type'=>'owner','sub'=>'invalid'],['sub'=>null],['credentialId'=>'invalid'],
            ['scope'=>null],['resultId'=>Input::uuid()],['scope'=>'credential-result','resultId'=>false]] as $change) {
            $invalid[] = $sign($header,json_encode($change+$claims,JSON_THROW_ON_ERROR));
        }
        foreach ($invalid as $candidate) {
            try {
                $tokens->verify($candidate,101);
                self::fail('Expected profile rejection.');
            } catch (Problem $error) {
                self::assertSame(401,$error->status);
            }
        }
    }

    public function testClassicalKeyCannotBeConfiguredForStrictSigning(): void
    {
        $key = openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_ED25519]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $private));
        $this->expectException(\RuntimeException::class);
        new Tokens('wrong',$private,['wrong'=>openssl_pkey_get_details($key)['key']]);
    }
}
