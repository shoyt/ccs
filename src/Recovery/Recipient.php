<?php

declare(strict_types=1);

namespace CCS\Recovery;

use RuntimeException;
use SensitiveParameter;

final class Recipient
{
    public static function generate(string $directory): void
    {
        if (!mkdir($directory, 0700)) {
            throw new RuntimeException('Use a new recovery key directory.');
        }
        $pair = sodium_crypto_kem_mlkem768_keypair();
        foreach (['private'=>sodium_crypto_kem_mlkem768_secretkey($pair), 'public'=>sodium_crypto_kem_mlkem768_publickey($pair)] as $name=>$key) {
            if (file_put_contents("$directory/$name", base64_encode($key)) === false) {
                throw new RuntimeException('Recipient key write failed.');
            }
        }
    }

    private static function decode(#[SensitiveParameter] string $input, int $length): string
    {
        $bytes = base64_decode(trim($input),true);
        if ($bytes === false || strlen($bytes) !== $length) {
            throw new RuntimeException('Invalid backup recipient material.');
        }
        return $bytes;
    }

    /** @return array{string,string} */
    public static function encapsulate(string $publicKey, string $id): array
    {
        [$ciphertext,$shared] = sodium_crypto_kem_mlkem768_enc(self::decode($publicKey,SODIUM_CRYPTO_KEM_MLKEM768_PUBLICKEYBYTES));
        if (!is_string($ciphertext) || !is_string($shared)) {
            throw new RuntimeException('Backup encapsulation failed.');
        }
        return [base64_encode($ciphertext), hash_hkdf('sha256', $shared, 32, 'ccs:backup:ml-kem-768:' . $id)];
    }

    public static function recover(#[SensitiveParameter] string $privateKey, string $capsule, string $id): string
    {
        $shared = sodium_crypto_kem_mlkem768_dec(self::decode($capsule,SODIUM_CRYPTO_KEM_MLKEM768_CIPHERTEXTBYTES),
            self::decode($privateKey,SODIUM_CRYPTO_KEM_MLKEM768_SECRETKEYBYTES));
        return hash_hkdf('sha256', $shared, 32, 'ccs:backup:ml-kem-768:' . $id);
    }
}
