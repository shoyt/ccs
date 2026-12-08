<?php
declare(strict_types=1);

namespace CCS\Tests\Unit;

use CCS\Runtime;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DatabaseProfileTest extends TestCase
{
    public function testCertificateModeIsExplicitAndRequiresTheStrictSettings(): void
    {
        $original = getenv('CCS_DB_AUTH');
        $ssl = getenv('PGSSLMODE');
        try {
            putenv('CCS_DB_AUTH');
            self::assertFalse(Runtime::certificateDatabaseLogin());
            putenv('CCS_DB_AUTH=password');
            self::assertFalse(Runtime::certificateDatabaseLogin());
            foreach (['unknown'=>'Unknown database authentication mode.',
                      'certificate'=>'Incomplete certificate database profile.'] as $mode=>$reason) {
                putenv("CCS_DB_AUTH=$mode");
                putenv('PGSSLMODE=require');
                try {
                    Runtime::certificateDatabaseLogin();
                    self::fail('Accepted an invalid database profile.');
                } catch (RuntimeException $failure) {
                    self::assertSame($reason,$failure->getMessage());
                }
            }
        } finally {
            putenv($original === false ? 'CCS_DB_AUTH' : "CCS_DB_AUTH=$original");
            putenv($ssl === false ? 'PGSSLMODE' : "PGSSLMODE=$ssl");
        }
    }
}
