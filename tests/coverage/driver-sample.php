<?php

declare(strict_types=1);

namespace CCS\Tests\Coverage\Sample;

function sum(array $values): int
{
    $sum = 0;
    foreach ($values as $value) {
        $sum += $value;
    }
    return $sum;
}

function guarded(bool $raise, int &$cleanups): string
{
    try {
        if ($raise) {
            throw new \RuntimeException();
        }
        return 'ok';
    } catch (\Throwable) {
        return 'caught';
    } finally {
        ++$cleanups;
    }
}

function lowercase(string $value): string
{
    return strtolower($value);
}

function lookup(bool $found): ?array
{
    return $found ? ['value'=>1] : null;
}

function requireResult(bool $found): int
{
    $row = lookup($found);
    if (!$row) {
        throw new \UnderflowException();
    }
    return $row['value'];
}

function choose(string $name): int
{
    switch ($name) {
        case 'alpha': return 1;
        case 'beta': return 2;
        case 'gamma': return 3;
        case 'delta': return 4;
        case 'epsilon': return 5;
        default: return 0;
    }
}

function catchOne(\Throwable $failure): string
{
    try {
        throw $failure;
    } catch (\UnderflowException) {
        return 'handled';
    }
}
