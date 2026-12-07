#!/bin/sh
# Run inside the candidate with a private /tmp tmpfs and disposable keys.
set -eu
umask 077
work=$(mktemp -d /tmp/ccs-kem.XXXXXXXX)
trap 'rm -rf -- "$work"' EXIT
cd "$work"
openssl genpkey -algorithm ML-KEM-768 -out openssl.key
openssl pkey -in openssl.key -pubout -outform DER -out openssl.der
php <<'PHP'
<?php
require '/app/src/Recovery/Recipient.php';
use CCS\Recovery\Recipient;

// RFC 9935 SubjectPublicKeyInfo for a raw 1,184-byte ML-KEM-768 public key.
$prefix = hex2bin('308204b2300b0609608648016503040402038204a100');
$der = file_get_contents('openssl.der');
if (!str_starts_with($der, $prefix) || strlen($der) !== strlen($prefix) + 1184) {
    throw new RuntimeException('Unexpected OpenSSL public key encoding.');
}
[$capsule,$key] = Recipient::encapsulate(base64_encode(substr($der, strlen($prefix))), 'interop');
file_put_contents('sodium.capsule', base64_decode($capsule, true));
file_put_contents('sodium.derived', $key);
Recipient::generate('recipient');
file_put_contents('sodium.der', $prefix.base64_decode(file_get_contents('recipient/public'), true));
PHP
openssl pkeyutl -decap -inkey openssl.key -in sodium.capsule -secret openssl.dec
openssl pkeyutl -encap -pubin -keyform DER -inkey sodium.der -out openssl.capsule -secret openssl.enc
php <<'PHP'
<?php
require '/app/src/Recovery/Recipient.php';
use CCS\Recovery\Recipient;

function expectedArchiveKey(string $source): string
{
    $shared = file_get_contents($source);
    if (strlen($shared) !== 32) {
        throw new RuntimeException('Unexpected ML-KEM shared secret length.');
    }
    return hash_hkdf('sha256', $shared, 32, 'ccs:backup:ml-kem-768:interop');
}
if (!hash_equals(expectedArchiveKey('openssl.dec'), file_get_contents('sodium.derived'))) {
    throw new RuntimeException('OpenSSL could not recover the CCS archive key.');
}
$private = file_get_contents('recipient/private');
$capsule = file_get_contents('openssl.capsule');
$expected = expectedArchiveKey('openssl.enc');
if (!hash_equals($expected, Recipient::recover($private, base64_encode($capsule), 'interop'))) {
    throw new RuntimeException('CCS could not recover the OpenSSL archive key.');
}
$capsule[0] = chr(ord($capsule[0]) ^ 1);
if (hash_equals($expected, Recipient::recover($private, base64_encode($capsule), 'interop'))) {
    throw new RuntimeException('Changed capsule recovered the original archive key.');
}
echo "Verified CCS and OpenSSL ML-KEM-768 archive keys in both directions and rejected a changed capsule.\n";
PHP
