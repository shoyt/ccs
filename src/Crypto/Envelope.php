<?php

declare(strict_types=1);

namespace CCS\Crypto;

use CCS\Configuration\DocumentJson;
use RuntimeException;
use SensitiveParameter;

final class Envelope
{
    /** @var array<array-key,string> */
    private readonly array $keys;

    /** @param array<array-key,mixed> $keys */
    public function __construct(private readonly string $activeKeyId, #[SensitiveParameter] array $keys,
        private readonly ?\Closure $reserveWrap = null)
    {
        if (!isset($keys[$activeKeyId])) {
            throw new RuntimeException('Active wrapping key unavailable.');
        }
        $validated = [];
        foreach ($keys as $id => $key) {
            if (!is_string($key) || strlen($key) !== 32) {
                throw new RuntimeException('Invalid wrapping key.');
            }
            $validated[$id] = $key;
        }
        $this->keys = $validated;
    }

    /** @return array{format:1,data:string,wrap:array{kid:string,box:string}} */
    public function seal(#[SensitiveParameter] mixed $value, string $context): array
    {
        $dek = random_bytes(32);
        $data = self::encrypt(DocumentJson::encode($value), $dek, "data\0" . $context);
        return ['format' => 1, 'data' => $data, 'wrap' => $this->wrap($dek, $context)];
    }

    /** @return array<array-key,mixed> */
    public static function fromJson(#[SensitiveParameter] mixed $json): array
    {
        $record = is_string($json) ? json_decode($json,true,flags:JSON_THROW_ON_ERROR) : null;
        if (!is_array($record)) {
            throw new RuntimeException('Invalid encrypted record.');
        }
        return $record;
    }

    /** @param array<array-key,mixed> $record */
    public function open(#[SensitiveParameter] array $record, string $context): mixed
    {
        $dek = $this->unwrap($record, $context);
        return DocumentJson::decode(self::decrypt($record['data'], $dek, "data\0" . $context));
    }

    /** @param array<array-key,mixed> $record
     * @return array<array-key,mixed>
     */
    public function rewrap(#[SensitiveParameter] array $record, string $context): array
    {
        $dek = $this->unwrap($record, $context);
        $record['wrap'] = $this->wrap($dek, $context);
        if (!hash_equals($dek, $this->unwrap($record, $context))) {
            throw new RuntimeException('Key verification failed.');
        }
        return $record;
    }

    /** @return array{kid:string,box:string} */
    private function wrap(#[SensitiveParameter] string $dek, string $context): array
    {
        if ($this->reserveWrap !== null) {
            ($this->reserveWrap)();
        }
        return ['kid' => $this->activeKeyId, 'box' => self::encrypt($dek, $this->keys[$this->activeKeyId], "key\0" . $this->activeKeyId . "\0" . $context)];
    }

    /** @param array<array-key,mixed> $record
     * @phpstan-assert array{data:string, ...} $record
     */
    private function unwrap(array $record, string $context): string
    {
        $wrap = $record['wrap'] ?? null;
        if (($record['format'] ?? null) !== 1 || !is_array($wrap) || !is_string($kid = $wrap['kid'] ?? null) || !isset($this->keys[$kid])) {
            throw new RuntimeException('Record key unavailable.');
        }
        if (!is_string($record['data'] ?? null) || !is_string($wrap['box'] ?? null)) {
            throw new RuntimeException('Invalid encrypted record.');
        }
        $key = self::decrypt($wrap['box'], $this->keys[$kid], "key\0" . $kid . "\0" . $context);
        if (strlen($key) !== 32) {
            throw new RuntimeException('Invalid data key.');
        }
        return $key;
    }

    private static function encrypt(#[SensitiveParameter] string $plain, #[SensitiveParameter] string $key, string $aad): string
    {
        $iv = random_bytes(12);
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
        if ($cipher === false) {
            throw new RuntimeException('Encryption failed.');
        }
        return base64_encode($iv . $tag . $cipher);
    }

    private static function decrypt(string $box, #[SensitiveParameter] string $key, string $aad): string
    {
        $bytes = base64_decode($box, true);
        if ($bytes === false || strlen($bytes) < 28) {
            throw new RuntimeException('Invalid encrypted record.');
        }
        $plain = openssl_decrypt(substr($bytes, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($bytes, 0, 12), substr($bytes, 12, 16), $aad);
        if ($plain === false) {
            throw new RuntimeException('Record authentication failed.');
        }
        return $plain;
    }
}
