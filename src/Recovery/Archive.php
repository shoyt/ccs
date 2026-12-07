<?php

declare(strict_types=1);

namespace CCS\Recovery;

use RuntimeException;
use SensitiveParameter;

final class Archive
{
    private const MAGIC = "CCSBK01\n";
    private const BLOCK = 1048576;

    /** @param resource $out */
    private static function write($out, string $data): void
    {
        for ($offset = 0; $offset < strlen($data); $offset += $n) {
            $n = fwrite($out, substr($data, $offset));
            if (!$n) {
                throw new RuntimeException('Backup write failed.');
            }
        }
    }

    /** @param resource $in */
    private static function read($in, int $length): string
    {
        $data = '';
        while (($remaining = $length - strlen($data)) > 0) {
            $part = fread($in, $remaining);
            if ($part === false || $part === '') {
                throw new RuntimeException('Backup truncated.');
            }
            $data .= $part;
        }
        return $data;
    }

    /** @param resource $in
     * @param resource $out
     */
    public static function seal($in, $out, #[SensitiveParameter] string $key, string $kind): void
    {
        [$state,$header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        if (!is_string($state) || !is_string($header)) {
            throw new RuntimeException('Backup encryption unavailable.');
        }
        self::write($out, self::MAGIC . $header);
        while (!feof($in)) {
            $plain = fread($in, self::BLOCK);
            if ($plain === false || ($plain === '' && !feof($in))) {
                throw new RuntimeException('Backup source unavailable.');
            }
            if ($plain !== '') {
                $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($state, $plain, $kind);
                self::write($out, pack('N', strlen($cipher)) . $cipher);
            }
        }
        $final = sodium_crypto_secretstream_xchacha20poly1305_push($state, '', $kind, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        self::write($out, pack('N', strlen($final)) . $final);
    }

    /** @param resource $in
     * @param resource $out
     */
    public static function open($in, $out, #[SensitiveParameter] string $key, string $kind): void
    {
        if (self::read($in, strlen(self::MAGIC)) !== self::MAGIC) {
            throw new RuntimeException('Unknown backup format.');
        }
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(self::read($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), $key);
        do {
            $length = unpack('Nlength', self::read($in, 4))['length'] ?? null;
            if (!is_int($length) || $length < 17 || $length > self::BLOCK + 17) {
                throw new RuntimeException('Invalid backup frame.');
            }
            $frame = sodium_crypto_secretstream_xchacha20poly1305_pull($state, self::read($in, $length), $kind);
            if ($frame === false) {
                throw new RuntimeException('Backup authentication failed.');
            }
            [$plain,$tag] = $frame;
            if (!is_string($plain) || !is_int($tag)) {
                throw new RuntimeException('Invalid authenticated frame.');
            }
            self::write($out, $plain);
        } while ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        if (fread($in, 1) !== '') {
            throw new RuntimeException('Unexpected trailing backup content.');
        }
    }
}
