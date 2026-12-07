<?php

declare(strict_types=1);

namespace CCS\Configuration;

use InvalidArgumentException;

/** JSON number whose spelling cannot be round-tripped through a native PHP number. */
final readonly class JsonNumber
{
    public function __construct(public string $literal)
    {
        if (!preg_match('/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?$/D', $literal)) {
            throw new InvalidArgumentException('Invalid JSON number.');
        }
    }
}
