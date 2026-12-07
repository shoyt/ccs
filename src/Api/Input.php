<?php

declare(strict_types=1);

namespace CCS\Api;

use stdClass;

final class Input
{
    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
        $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public static function identifier(mixed $value, string $field): string
    {
        if (!is_string($value) || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $value)) {
            throw new Problem(400, $field === 'appId' ? 'INVALID_APP_ID' : 'INVALID_ID', "$field must be a UUID.");
        }
        return strtolower($value);
    }

    public static function canonical(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $fields = get_object_vars($value);
            ksort($fields, SORT_STRING);
            return (object) array_map(self::canonical(...), $fields);
        }
        return is_array($value) ? array_map(self::canonical(...), $value) : $value;
    }
}
