<?php

declare(strict_types=1);

namespace CCS\Crypto;

use OpenSSLAsymmetricKey;
use RuntimeException;
use SensitiveParameter;

final class MlDsa65
{
    public const ALGORITHM = 'ML-DSA-65';
    public const SIGNATURE_BYTES = 3309;

    /** @return array{string,string} PKCS#8 private key and SubjectPublicKeyInfo, both PEM. */
    public static function generate(): array
    {
        // PHP can sign with provider keys but has no ML-DSA key-generation constant.
        $process = proc_open(['/usr/bin/openssl','genpkey','-algorithm',self::ALGORITHM],
            [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Signing key generation unavailable.');
        }
        try {
            $private = stream_get_contents($pipes[1]);
        } finally {
            fclose($pipes[1]);
            $exit = proc_close($process);
        }
        if ($exit !== 0 || !is_string($private)) {
            throw new RuntimeException('Signing key generation failed.');
        }
        return [$private, self::publicPem(self::privateKey($private))];
    }

    public static function privateKey(#[SensitiveParameter] string $pem): OpenSSLAsymmetricKey
    {
        $key = str_starts_with($pem, "-----BEGIN PRIVATE KEY-----\n") ? @openssl_pkey_get_private($pem) : false;
        if (!$key) {
            throw new RuntimeException('Invalid signing key.');
        }
        return $key;
    }

    public static function publicPem(OpenSSLAsymmetricKey $key): string
    {
        $details = openssl_pkey_get_details($key);
        $pem = $details['key'] ?? '';
        if (!is_string($pem) || !self::validPublicKey($pem)) {
            throw new RuntimeException('Incorrect signing key algorithm.');
        }
        return $pem;
    }

    public static function validPublicKey(string $pem): bool
    {
        if (!preg_match('~\A-----BEGIN PUBLIC KEY-----\n([A-Za-z0-9+/=\n]+)\n-----END PUBLIC KEY-----\n\z~', $pem, $match)) {
            return false;
        }
        $spki = base64_decode($match[1], true);
        // RFC 9881 id-ml-dsa-65, absent parameters, 1952-byte byte-aligned BIT STRING.
        $prefix = "\x30\x82\x07\xb2\x30\x0b\x06\x09\x60\x86\x48\x01\x65\x03\x04\x03\x12\x03\x82\x07\xa1\x00";
        return is_string($spki) && strlen($spki) === 1952 + strlen($prefix) && str_starts_with($spki, $prefix);
    }

    public static function sign(string $message, #[SensitiveParameter] OpenSSLAsymmetricKey $key): string
    {
        // Digest 0 selects pure ML-DSA over the full JWS signing input, with empty context.
        if (!openssl_sign($message, $signature, $key, 0) || !is_string($signature) || strlen($signature) !== self::SIGNATURE_BYTES) {
            throw new RuntimeException('Token signing failed.');
        }
        return $signature;
    }
}
