<?php

declare(strict_types=1);

namespace CCS\Configuration;

use CCS\Api\Problem;
use stdClass;

final class ConfigurationLayers
{
    /** @phpstan-assert stdClass $graph */
    public static function validate(mixed $graph, mixed $document): void
    {
        if (!$graph instanceof stdClass || !($graph->layers ?? null) instanceof stdClass ||
            !($graph->assignments ?? null) instanceof stdClass || array_diff(array_keys((array)$graph), ['layers','assignments','clientParents']) ||
            count((array)$graph->layers) > 256 || !$document instanceof stdClass) {
            throw self::invalid('Supply an object template, up to 256 named layers and a client assignment map.');
        }
        $layers = get_object_vars($graph->layers);
        foreach ($layers as $name => $layer) {
            if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', (string)$name) || !$layer instanceof stdClass ||
                !($layer->values ?? null) instanceof stdClass || array_diff(array_keys((array)$layer), ['values','parent']) ||
                (property_exists($layer, 'parent') && !is_string($layer->parent))) {
                throw self::invalid('Each named layer requires a values object and may name one parent.');
            }
            if (array_intersect(array_keys((array)$layer->values), ['clientIds','$exclude','$callbackUri'])) {
                throw self::invalid('Client directives belong in the client registry.');
            }
        }
        // Validate unused branches too. A later client assignment must never activate an invalid chain.
        foreach (array_keys($layers) as $name) {
            self::ancestors($graph->layers, (string)$name);
        }
        $registry = $document->clientIds ?? new stdClass();
        foreach (get_object_vars($graph->assignments) as $client => $name) {
            if (!$registry instanceof stdClass || !property_exists($registry, (string)$client) ||
                !is_string($name) || !property_exists($graph->layers, $name)) {
                throw self::invalid('Each assignment must name a registered client and an existing layer.');
            }
        }
        if (property_exists($graph,'clientParents')) {
            if (!$graph->clientParents instanceof stdClass || !$registry instanceof stdClass) {
                throw self::invalid('Client parents require a registered client map.');
            }
            foreach (get_object_vars($graph->clientParents) as $child => $parent) {
                if (!is_string($parent) || !property_exists($registry,(string)$child) ||
                    !property_exists($registry,DocumentJson::propertyName($parent)) ||
                    property_exists($graph->assignments,(string)$child)) {
                    throw self::invalid('Attach a registered client to one existing client or layer.');
                }
                self::clientChain($graph,DocumentJson::wireName((string)$child));
            }
        }
    }

    /** @return non-empty-list<string> Client identities in inheritance order. */
    public static function clientChain(stdClass $graph, string $client): array
    {
        $chain = [];
        $parents = $graph->clientParents ?? null;
        while (true) {
            if (isset($chain[$client]) || count($chain) >= 32) {
                throw self::invalid('A client chain must be acyclic and contain at most 32 clients.');
            }
            $chain[$client] = $client;
            $parent = $parents instanceof stdClass ? ($parents->{DocumentJson::propertyName($client)} ?? null) : null;
            if (!is_string($parent)) {
                return array_reverse(array_values($chain));
            }
            $client = $parent;
        }
    }

    /** @return list<stdClass> Ordered from the assigned layer up to the root. */
    private static function ancestors(stdClass $layers, string $name): array
    {
        $chain = [];
        $seen = [];
        while (true) {
            $layer = $layers->{$name} ?? null;
            if (!$layer instanceof stdClass || !($layer->values ?? null) instanceof stdClass ||
                isset($seen[$name]) || count($chain) >= 32) {
                throw self::invalid('Layer chains must have existing parents, be acyclic and contain at most 32 layers.');
            }
            $chain[] = $layer->values;
            $seen[$name] = true;
            if (!property_exists($layer, 'parent')) {
                return $chain;
            }
            if (!is_string($layer->parent)) {
                throw self::invalid('Expected a named parent.');
            }
            $name = $layer->parent;
        }
    }

    public static function apply(mixed $base, stdClass $graph, string $client): mixed
    {
        if (!($graph->assignments ?? null) instanceof stdClass) {
            throw self::invalid('Invalid stored assignments.');
        }
        $name = $graph->assignments->{DocumentJson::propertyName($client)} ?? null;
        if ($name === null) {
            return $base;
        }
        if (!is_string($name) || !$graph->layers instanceof stdClass) {
            throw self::invalid('Invalid stored assignment.');
        }
        foreach (array_reverse(self::ancestors($graph->layers, $name)) as $values) {
            $base = ConfigurationWrite::Partial->apply($base, $values);
        }
        return $base;
    }

    private static function invalid(string $message): Problem
    {
        return new Problem(400, 'INVALID_INHERITANCE', $message);
    }
}
