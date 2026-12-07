#!/bin/sh
# Compatibility probe for the providers in the staging image. No application keys.
set -eu
umask 077
cd "$(mktemp -d /tmp/ccs-sign.XXXXXXXX)"
# RFC 9964 Appendix A.1 specifies this public all-zero seed and JWK thumbprint.
openssl genpkey -algorithm ML-DSA-65 -pkeyopt "hexseed:$(printf '%064d' 0)" -out vector.pem
openssl pkey -in vector.pem -pubout -outform DER -out vector.der
php <<'PHP'
<?php
$spki = file_get_contents('vector.der');
// RFC 9881 SubjectPublicKeyInfo prefix for id-ml-dsa-65 and a 1,952-byte public key.
$prefix = hex2bin('308207b2300b0609608648016503040312038207a100');
if (!str_starts_with($spki, $prefix) || strlen($spki) !== strlen($prefix) + 1952) {
    throw new RuntimeException('Unexpected public key encoding.');
}
$encode = static fn(string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
$jwk = ['alg'=>'ML-DSA-65','kty'=>'AKP','pub'=>$encode(substr($spki, strlen($prefix)))];
$thumbprint = $encode(hash('sha256', json_encode($jwk, JSON_THROW_ON_ERROR), true));
if ($thumbprint !== 'Suiu29qbfuaBaR4Ats-c6XQBePB_OpAxAwcTR_0KXVM') {
    throw new RuntimeException('RFC 9964 public key vector mismatch.');
}
PHP
openssl genpkey -algorithm ML-DSA-65 -out private.pem
openssl pkey -in private.pem -pubout -out public.pem
php <<'PHP'
<?php
function b64url(string $input): string
{
    return rtrim(strtr(base64_encode($input), '+/', '-_'), '=');
}
$input = b64url('{"alg":"ML-DSA-65","kid":"synthetic","typ":"JWT"}') . '.' . b64url('{"sub":"provider-fixture"}');
$key = openssl_pkey_get_private(file_get_contents('private.pem'));
if (!$key || !openssl_sign($input, $signature, $key, 0) || strlen($signature) !== 3309) {
    throw new RuntimeException('PHP ML-DSA-65 signing failed.');
}
file_put_contents('input', $input);
file_put_contents('php.sig', $signature);
PHP
openssl pkeyutl -verify -pubin -inkey public.pem -rawin -in input -sigfile php.sig >/dev/null
openssl pkeyutl -sign -inkey private.pem -rawin -in input -out cli.sig
php <<'PHP'
<?php
$key = openssl_pkey_get_public(file_get_contents('public.pem'));
$signature = file_get_contents('cli.sig');
$input = file_get_contents('input');
if (!$key || strlen($signature) !== 3309 || openssl_verify($input, $signature, $key, 0) !== 1
    || openssl_verify($input . 'x', $signature, $key, 0) !== 0) {
    throw new RuntimeException('ML-DSA-65 signature verification failed.');
}
PHP
echo 'Verified PHP and OpenSSL CLI ML-DSA-65 signatures in both directions and rejected changed input.'
