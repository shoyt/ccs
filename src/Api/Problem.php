<?php

declare(strict_types=1);

namespace CCS\Api;

use RuntimeException;

final class Problem extends RuntimeException
{
    /** @var array<array-key,mixed> */
    public readonly array $errors;

    /** @param array<array-key,mixed> $errors
     * @param array<string,mixed> $metadata
     */
    public function __construct(public readonly int $status, string $code, string $message, array $errors = [], public readonly array $metadata = [])
    {
        parent::__construct($message);
        $this->errors = $errors ?: [['code' => $code, 'message' => $message]];
    }
}
