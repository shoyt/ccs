<?php

declare(strict_types=1);

namespace CCS\Tests\Security;

use CCS\Runtime;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SecretFileTest extends TestCase
{
    public function testInvalidDepthFailsInitialization(): void
    {
        putenv('CCS_MAX_DEPTH=257');
        try {
            $this->expectException(RuntimeException::class);
            Runtime::validateSettings();
        } finally {
            putenv('CCS_MAX_DEPTH');
        }
    }

    public function testMissingMountedSecretFailsClosed(): void
    {
        putenv('CCS_SYNTHETIC_SECRET=disposable-fixture');
        putenv('CCS_SYNTHETIC_SECRET_FILE=/nonexistent/ccs-secret-fixture');
        try {
            $this->expectException(RuntimeException::class);
            Runtime::secret('CCS_SYNTHETIC_SECRET');
        } finally {
            putenv('CCS_SYNTHETIC_SECRET_FILE');
            putenv('CCS_SYNTHETIC_SECRET');
        }
    }
}
