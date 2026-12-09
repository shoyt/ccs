<?php

declare(strict_types=1);

namespace CCS\Tests\Security;

use CCS\Runtime;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SecretFileTest extends TestCase
{
    public function testStartupLimitsAcceptDocumentedBoundariesAndRejectOutOfRangeValues(): void
    {
        foreach (['CCS_MAX_DEPTH'=>[4,256],'CCS_CREDENTIAL_OVERLAP_SECONDS'=>[0,2147483647],
            'CCS_MAX_BODY'=>[1,2147483647]] as $name=>[$min,$max]) {
            $previous = getenv($name);
            try {
                foreach ([$min,$max] as $value) {
                    putenv("$name=$value");
                    Runtime::validateSettings();
                }
                foreach ([$min-1,$max+1] as $value) {
                    putenv("$name=$value");
                    try {
                        Runtime::validateSettings();
                        self::fail("Accepted out-of-range $name.");
                    } catch (RuntimeException $failure) {
                        self::assertSame("Invalid setting $name.",$failure->getMessage());
                    }
                }
            } finally {
                putenv($previous === false ? $name : "$name=$previous");
            }
        }
    }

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
