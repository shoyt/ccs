<?php

declare(strict_types=1);

use CCS\Crypto\MlDsa65;

require dirname(__DIR__, 2).'/src/Crypto/MlDsa65.php';

// Read the RFC Editor's original text. Only the public key and compact JWS are used.
$path = $argv[1] ?? throw new RuntimeException('Supply the path to rfc9964.txt.');
$rfc = file_get_contents($path);
if ($rfc === false || hash('sha256', $rfc) !== '8c42035b948301b197d431de8b3f40019bdaa3bb40150dc523306923948f34cf') {
    throw new RuntimeException('Unexpected RFC 9964 text digest.');
}
$kid = 'Suiu29qbfuaBaR4Ats-c6XQBePB_OpAxAwcTR_0KXVM';
$offset = strpos($rfc, '"kid": "'.$kid.'"');
if ($offset === false) {
    throw new RuntimeException('ML-DSA-65 example missing.');
}
$example = str_replace(["\r", "\n"], '', substr($rfc, $offset, 10000));
if (!preg_match('/"pub": "([\w-]+)"/', $example, $public) ||
    !preg_match('/"jws": "([\w-]+)\.([\w-]+)\.([\w-]+)"/', $example, $jws)) {
    throw new RuntimeException('Cannot read Appendix A.1 example.');
}
function decodePart(string $part): string
{
    $bytes = base64_decode(strtr($part, '-_', '+/'), true);
    if ($bytes === false) {
        throw new RuntimeException('Invalid example encoding.');
    }
    return $bytes;
}
$header = json_decode(decodePart($jws[1]), true, flags: JSON_THROW_ON_ERROR);
if ($header !== ['alg'=>MlDsa65::ALGORITHM, 'kid'=>$kid]) {
    throw new RuntimeException('Unexpected protected header.');
}
$der = hex2bin('308207b2300b0609608648016503040312038207a100').decodePart($public[1]);
$pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
$message = $jws[1].'.'.$jws[2];
$signature = decodePart($jws[3]);
if (!MlDsa65::validPublicKey($pem) || strlen($signature) !== MlDsa65::SIGNATURE_BYTES ||
    openssl_verify($message, $signature, $pem, 0) !== 1) {
    throw new RuntimeException('RFC 9964 signature rejected.');
}
$changed = $signature;
$changed[0] = chr(ord($changed[0]) ^ 1);
if (openssl_verify($message.'x', $signature, $pem, 0) !== 0 ||
    openssl_verify($message, $changed, $pem, 0) !== 0) {
    throw new RuntimeException('Modified RFC 9964 example accepted or provider error.');
}
echo "Verified RFC 9964 ML-DSA-65 JWS and rejected modified input and signature.\n";
