<?php

declare(strict_types=1);

namespace CCS\Configuration;

use CCS\Api\Problem;
use stdClass;

final class Pointer
{
    /** @return list<string> */
    public static function tokens(string $pointer): array
    {
        if ($pointer === '') {
            return [];
        }
        if ($pointer[0] !== '/' || preg_match('/~(?![01])/', $pointer)) {
            throw new Problem(400, 'INVALID_PATH', 'Invalid JSON Pointer.');
        }
        return array_map(static fn ($s) => str_replace(['~1', '~0'], ['/', '~'], $s), explode('/', substr($pointer, 1)));
    }

    /** @phpstan-assert-if-true array<array-key,mixed>|stdClass $node */
    private static function contains(mixed $node, string $key): bool
    {
        if ($node instanceof stdClass) {
            return property_exists($node, $key);
        }
        return is_array($node) && preg_match('/^(?:0|[1-9][0-9]*)$/D', $key) && array_key_exists($key, $node);
    }

    public static function read(mixed $document, string $pointer): mixed
    {
        foreach (self::tokens($pointer) as $key) {
            if ($document instanceof stdClass) {
                $key = DocumentJson::propertyName($key);
            }
            if (!self::contains($document, $key)) {
                throw new Problem(404, 'PATH_NOT_FOUND', 'Requested path does not exist.');
            }
            $document = is_array($document) ? $document[$key] : $document->{$key};
        }
        return $document;
    }

    /** @param list<string> $tokens */
    public static function exclude(mixed $node, array $tokens): mixed
    {
        if ($tokens === []) {
            return null;
        }
        $key = array_shift($tokens);
        if ($node instanceof stdClass) {
            $key = DocumentJson::propertyName($key);
        }
        if (!self::contains($node, $key)) {
            return $node;
        }
        if ($node instanceof stdClass) {
            $node = clone $node;
            if ($tokens === []) {
                unset($node->{$key});
            } else {
                $node->{$key} = self::exclude($node->{$key}, $tokens);
            }
        } elseif ($tokens === []) {
            array_splice($node, (int) $key, 1);
        } else {
            $node[$key] = self::exclude($node[$key], $tokens);
        }
        return $node;
    }

    public static function select(mixed $document, stdClass $request): mixed
    {
        $single = property_exists($request, 'path');
        $multi = property_exists($request, 'paths');
        if (!$single && !$multi) {
            return $document;
        }
        $paths = $single ? [$request->path] : $request->paths;
        if (($single && $multi) || !is_array($paths) || !$paths) {
            throw new Problem(400, 'INVALID_PATHS', 'Supply one path or a nonempty list of paths.');
        }
        $result = new stdClass();
        $errors = [];
        $status = 404;
        foreach ($paths as $path) {
            if (!is_string($path)) {
                $errors[] = ['code' => 'INVALID_PATH', 'message' => 'A path must be a string.'];
                $status = 400;
                continue;
            }
            try {
                $result->{$path} = self::read($document, $path);
            } catch (Problem $e) {
                $status = min($status, $e->status);
                $detail = $e->errors[0] ?? null;
                if (!is_array($detail)) {throw $e;}
                $errors[] = $detail + ['path' => $path];
            }
        }
        if ($errors) {
            throw new Problem($status, 'PATH_SELECTION_FAILED', 'Path selection failed.', $errors);
        }
        return $single ? $result->{$request->path} : $result;
    }
}
