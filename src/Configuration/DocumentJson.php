<?php

declare(strict_types=1);

namespace CCS\Configuration;

use stdClass;

final class DocumentJson
{
    private const FLAGS = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;

    public static function decode(string $text, int $depth = 512, bool $uniqueMembers = false): mixed
    {
        if ($depth < 1) {throw new \ValueError('JSON depth must be positive.');}
        if (str_contains($text, '"\u0000') || str_contains($text, '"\u0001')) {
            // PHP objects reserve a leading NUL. Preserve these legal JSON member names on the wire.
            if (!json_validate($text,$depth)) {
                throw new \JsonException(json_last_error_msg(), json_last_error());
            }
            $text = self::protectNames($text);
        }
        $native = json_decode($text, false, $depth, JSON_THROW_ON_ERROR);
        if ($uniqueMembers) {
            self::checkMemberNames($text);
        }
        if (!self::contains($native, is_float(...))) {
            return $native;
        }

        // Choose placeholders absent from every original decoded string, including escaped spellings.
        do {
            $prefix = 'ccs-number-' . bin2hex(random_bytes(16)) . ':';
        } while (self::contains($native, static fn ($v) => is_string($v) && str_starts_with($v, $prefix)));

        $parts = [];
        $numbers = [];
        $start = 0;
        $length = strlen($text);
        for ($pos = 0; $pos < $length;) {
            $pos += strcspn($text, '"-0123456789', $pos);
            if ($pos >= $length) {
                break;
            }
            if ($text[$pos] === '"') {
                $pos = self::endOfString($text,$pos);
                continue;
            }
            $end = $pos + strspn($text, '-+0123456789.eE', $pos);
            $literal = substr($text, $pos, $end - $pos);
            $number = json_decode($literal, flags: JSON_THROW_ON_ERROR);
            if (is_float($number) && (!is_finite($number) || json_encode($number, self::FLAGS) !== $literal)) {
                $marker = $prefix . count($numbers);
                $parts[] = substr($text, $start, $pos - $start);
                $parts[] = json_encode($marker, JSON_THROW_ON_ERROR);
                $numbers[$marker] = new JsonNumber($literal);
                $start = $end;
            }
            $pos = $end;
        }
        if (!$numbers) {
            return $native;
        }
        $parts[] = substr($text, $start);
        $result = json_decode(implode('', $parts), false, $depth, JSON_THROW_ON_ERROR);
        return self::restore($result, $numbers);
    }

    private static function endOfString(string $validated, int $quote): int
    {
        $pos = $quote+1;
        while (true) {
            $pos += strcspn($validated, '"\\', $pos);
            if ($validated[$pos] === '"') {
                return $pos+1;
            }
            $pos += 2;
        }
    }

    private static function checkMemberNames(string $validated): void
    {
        // Grammar and depth have already been checked. Compare decoded keys within their own object.
        $objects = [];
        $length = strlen($validated);
        for ($pos = 0; $pos < $length;) {
            $pos += strcspn($validated, '"{}', $pos);
            if ($pos === $length) {
                break;
            }
            $character = $validated[$pos++];
            if ($character === '{') {
                $objects[] = [];
            } elseif ($character === '}') {
                array_pop($objects);
            } else {
                $start = $pos - 1;
                $pos = self::endOfString($validated, $start);
                if (($validated[$pos + strspn($validated, " \r\n\t", $pos)] ?? '') === ':') {
                    $name = json_decode(substr($validated, $start, $pos - $start), flags: JSON_THROW_ON_ERROR);
                    $object = array_key_last($objects);
                    if ($object === null || !is_string($name)) {throw new \JsonException('Invalid object member.');}
                    if (isset($objects[$object][$name])) {
                        throw new \JsonException('Duplicate JSON member.');
                    }
                    $objects[$object][$name] = true;
                }
            }
        }
    }

    private static function protectNames(string $validated): string
    {
        $parts = [];
        $start = $pos = 0;
        while (($quote = strpos($validated,'"', $pos)) !== false) {
            $pos = self::endOfString($validated,$quote);
            $prefix = substr($validated,$quote+1,6);
            if (($prefix === '\u0000' || $prefix === '\u0001') &&
                ($validated[$pos+strspn($validated," \r\n\t",$pos)] ?? '') === ':') {
                $parts[] = substr($validated,$start,$quote+1-$start).'\u0001';
                $start = $quote+1;
            }
        }
        $parts[] = substr($validated,$start);
        return implode('',$parts);
    }

    public static function propertyName(string $wire): string
    {
        return str_starts_with($wire,"\0") || str_starts_with($wire,"\x01") ? "\x01".$wire : $wire;
    }

    public static function wireName(string $property): string
    {
        return str_starts_with($property,"\x01") ? substr($property,1) : $property;
    }

    /** @param array<string,JsonNumber> $numbers */
    private static function restore(mixed $value, array $numbers): mixed
    {
        if (is_string($value)) {
            return $numbers[$value] ?? $value;
        }
        if ($value instanceof stdClass) {
            foreach (get_object_vars($value) as $key=>$member) {
                $value->{$key} = self::restore($member, $numbers);
            }
        } elseif (is_array($value)) {
            foreach ($value as $key=>$member) {
                $value[$key] = self::restore($member, $numbers);
            }
        }
        return $value;
    }

    private static function contains(mixed $value, callable $match, bool $checkNames = false): bool
    {
        if ($match($value)) {
            return true;
        }
        if (is_array($value) || $value instanceof stdClass) {
            foreach ((array)$value as $key=>$member) {
                if (($checkNames && $value instanceof stdClass && is_string($key) && str_starts_with($key,"\x01")) ||
                    self::contains($member, $match, $checkNames)) {
                    return true;
                }
            }
        }
        return false;
    }

    public static function encode(mixed $value): string
    {
        if (!self::contains($value, static fn ($v) => $v instanceof JsonNumber, true)) {
            return json_encode($value, self::FLAGS);
        }
        return self::encodeExact($value);
    }

    private static function encodeExact(mixed $value): string
    {
        if ($value instanceof JsonNumber) {
            return $value->literal;
        }
        if (!is_array($value) && !$value instanceof stdClass) {
            return json_encode($value, self::FLAGS);
        }
        $object = $value instanceof stdClass || !array_is_list($value);
        $members = [];
        foreach ((array)$value as $key=>$member) {
            $encoded = self::encodeExact($member);
            $key = $value instanceof stdClass ? self::wireName((string)$key) : (string)$key;
            $members[] = $object ? json_encode($key, JSON_THROW_ON_ERROR).':'.$encoded : $encoded;
        }
        return $object ? '{'.implode(',', $members).'}' : '['.implode(',', $members).']';
    }
}
