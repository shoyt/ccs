<?php

declare(strict_types=1);

namespace CCS\Configuration;

use stdClass;

enum ConfigurationWrite: string
{
    case Full = 'full';
    case Partial = 'partial';

    /** JSON objects are decoded as stdClass and JSON arrays as PHP lists. */
    public function apply(mixed $stored, mixed $incoming): mixed
    {
        if ($this === self::Full || !$stored instanceof stdClass || !$incoming instanceof stdClass) {
            return $incoming;
        }

        $merged = clone $stored;
        foreach (get_object_vars($incoming) as $key => $value) {
            $merged->{$key} = $this->apply($stored->{$key} ?? null, $value);
        }

        return $merged;
    }
}
