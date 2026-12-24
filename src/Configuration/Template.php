<?php

declare(strict_types=1);

namespace CCS\Configuration;

use CCS\Api\Problem;
use stdClass;

final class Template
{
    public static function normalize(mixed $document, string $owner, callable $validateCallback, int $maxClients = 10000): mixed
    {
        if (!$document instanceof stdClass || !property_exists($document, 'clientIds')) {
            return $document;
        }
        $registry = $document->clientIds;
        if (!$registry instanceof stdClass || count((array)$registry) > $maxClients) {
            throw new Problem(400, 'INVALID_CLIENTS', 'Expected a bounded registry of clients.');
        }
        $document = clone $document;
        $registry = clone $registry;
        unset($registry->{$owner});
        $document->clientIds = $registry;
        foreach (get_object_vars($registry) as $identity=>$overlay) {
            if ($overlay === null || $overlay === '') {
                $registry->{$identity} = new stdClass();
                continue;
            }
            if (!$overlay instanceof stdClass) {
                throw new Problem(400, 'INVALID_OVERLAY', 'Expected an object for each client.');
            }
            if (property_exists($overlay, '$callbackUri')) {
                $validateCallback($overlay->{'$callbackUri'});
            }
            if (property_exists($overlay, '$exclude')) {
                if (!is_array($overlay->{'$exclude'})) {
                    throw new Problem(400, 'INVALID_EXCLUSION', 'Expected an array of JSON Pointers.');
                }
                foreach ($overlay->{'$exclude'} as $pointer) {
                    if (!is_string($pointer)) {
                        throw new Problem(400, 'INVALID_EXCLUSION', 'Expected a JSON Pointer string.');
                    }
                    Pointer::tokens($pointer);
                }
            }
        }
        return $document;
    }

    public static function view(mixed $document, string $mode, ?string $client, ?stdClass $inheritance = null): mixed
    {
        if ($mode === 'inheritance') {
            return $inheritance;
        }
        if ($mode === 'template') {
            return $document;
        }
        $base = $document;
        if ($base instanceof stdClass) {
            $base = clone $base;
            unset($base->clientIds);
        }
        if ($mode === 'base') {
            return $base;
        }
        if ($mode !== 'resolved' || $client === null) {
            throw new Problem(400, 'INVALID_MODE', 'Resolved views require a client identity.');
        }
        $registry = $document instanceof stdClass ? ($document->clientIds ?? null) : null;
        $chain = $inheritance === null ? [$client] : ConfigurationLayers::clientChain($inheritance,$client);
        if ($inheritance !== null) {
            $base = ConfigurationLayers::apply($base, $inheritance, $chain[0]);
        }
        foreach ($chain as $identity) {
            $overlay = $registry instanceof stdClass ? ($registry->{DocumentJson::propertyName($identity)} ?? null) : null;
            if (!$overlay instanceof stdClass) {
                throw new Problem(404, 'CLIENT_NOT_FOUND', 'Client is unavailable.');
            }
            $base = self::applyOverlay($base,$overlay);
        }
        return $base;
    }

    private static function applyOverlay(mixed $base,stdClass $overlay): mixed
    {
        $overlay = clone $overlay;
        $exclusions = $overlay->{'$exclude'} ?? [];
        unset($overlay->{'$exclude'}, $overlay->{'$callbackUri'}, $overlay->clientIds);
        $merged = ConfigurationWrite::Partial->apply($base, $overlay);
        if (!is_array($exclusions)) {throw new Problem(400,'INVALID_EXCLUSION','Expected an array of JSON Pointers.');}
        foreach ($exclusions as $path) {
            if (!is_string($path)) {throw new Problem(400,'INVALID_EXCLUSION','Expected a JSON Pointer string.');}
            $merged = Pointer::exclude($merged, Pointer::tokens($path));
        }
        return $merged;
    }
}
