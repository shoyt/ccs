<?php

declare(strict_types=1);

namespace CCS\Tests\Integration;

use CCS\Persistence\DatabaseRoles;
use CCS\Runtime;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DatabaseBoundaryTest extends TestCase
{
    private function rejects(callable $action,string $message): void
    {
        try {
            $action();
        } catch (RuntimeException $error) {
            self::assertSame($message,$error->getMessage());
            return;
        }
        self::fail('Expected the database boundary to reject the operation.');
    }

    public function testAdministrationRequiresItsDesignatedDatabaseTransactionAndRole(): void
    {
        $db = Runtime::db();
        self::assertSame('ccs_test',$db->row('SELECT current_database() AS db')['db']);
        $roles = static fn () => $db->query("SELECT rolname FROM pg_roles WHERE rolname LIKE 'ccs%' ORDER BY rolname")->fetchAll();
        $before = $roles();
        $this->rejects(fn()=>DatabaseRoles::provision($db),'Unexpected CCS database ownership.');
        $this->rejects(fn()=>DatabaseRoles::check($db,'ccs_runtime'),'Unexpected PostgreSQL service privileges.');
        $this->rejects(fn()=>DatabaseRoles::password($db,'ccs_runtime','unused-fixture-value'),'Invalid role password change.');
        $this->rejects(fn()=>$db->atomic(fn()=>DatabaseRoles::password($db,'unmanaged_fixture','unused-fixture-value')),'Invalid role password change.');
        self::assertFalse($db->pdo->inTransaction());
        self::assertSame($before,$roles());
    }

    public function testNotificationWorkerCannotClaimWorkInsideCallerTransaction(): void
    {
        $db = Runtime::db();
        self::assertSame('ccs_test',$db->row('SELECT current_database() AS db')['db']);
        $db->pdo->beginTransaction();
        try {
            try {
                \CCS\Notifications\Delivery::once($db,random_bytes(32));
                self::fail('Delivery ran while the caller held a transaction.');
            } catch (\LogicException $failure) {
                self::assertSame('Delivery requires an independent database transaction.',$failure->getMessage());
            }
            self::assertTrue($db->pdo->inTransaction());
            self::assertSame(1,$db->row('SELECT 1 AS n')['n']);
        } finally {
            $db->pdo->rollBack();
        }
    }

    public function testRuntimeConnectionAndProvisioningRejectAnUnsupportedDsn(): void
    {
        $previous = getenv('CCS_DSN');
        try {
            foreach (['','not-a-postgres-dsn'] as $invalid) {
                putenv('CCS_DSN='.$invalid);
                $this->rejects(fn()=>Runtime::db(),'PostgreSQL connection is required.');
                $this->rejects(fn()=>DatabaseRoles::connect('ccs_runtime','unused-fixture-value'),'PostgreSQL connection is required.');
            }
        } finally {
            putenv($previous === false ? 'CCS_DSN' : 'CCS_DSN='.$previous);
        }
    }

    public function testMountedCredentialHasPrecedenceAndFailsClosedWhenUnavailable(): void
    {
        $name = 'CCS_TEST_MOUNT_'.bin2hex(random_bytes(8));
        $file = tempnam(sys_get_temp_dir(),'ccs-mount-');
        try {
            $this->rejects(fn()=>Runtime::secret($name),'Missing service credential.');
            putenv($name.'=environment-fixture');
            self::assertSame('environment-fixture',Runtime::secret($name));
            putenv($name.'_FILE='.$file);
            foreach (['',"\r\n"] as $blank) {
                file_put_contents($file,$blank);
                $this->rejects(fn()=>Runtime::secret($name),'Missing mounted service credential.');
            }
            file_put_contents($file,"mounted fixture \r\n");
            self::assertSame('mounted fixture ',Runtime::secret($name));
            unlink($file);
            $this->rejects(fn()=>Runtime::secret($name),'Missing mounted service credential.');
        } finally {
            putenv($name);
            putenv($name.'_FILE');
            if (is_file($file)) {unlink($file);}
        }
    }
}
