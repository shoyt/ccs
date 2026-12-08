<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Crypto\WrapBudget;
use CCS\Crypto\KeyStore;
use CCS\Runtime;
use PHPUnit\Framework\TestCase;

final class WrapBudgetTest extends TestCase
{
    public function testMissingUsageStateRequiresExplicitEnrollment(): void
    {
        $budget = new WrapBudget();
        $id = hash('sha256',random_bytes(32));
        try {
            $budget->nearLimit($id);
            self::fail('An unknown wrapping key appeared to have available capacity.');
        } catch (\RuntimeException $failure) {
            self::assertSame('Wrapping-key usage record missing.',$failure->getMessage());
        }
        self::assertNull(Runtime::db()->row('SELECT spent FROM wrap_usage WHERE id=?',[$id]));
        $budget->enroll($id,1);
        self::assertFalse($budget->nearLimit($id));
        $budget->reserve($id);
        self::assertTrue($budget->nearLimit($id));
    }
    public function testRotationCheckUsesOpenConnectionAndObservesCommittedUsage(): void
    {
        $id = hash('sha256',random_bytes(32));
        $budget = new WrapBudget();
        $budget->enroll($id, 1);
        $db = Runtime::db();
        $dsn = getenv('CCS_DSN');
        self::assertIsString($dsn);
        try {
            // An unnecessary second connection would now fail immediately.
            putenv('CCS_DSN=unavailable');
            self::assertFalse($budget->nearLimit($id, $db));
        } finally {
            putenv('CCS_DSN='.$dsn);
        }
        $db->pdo->beginTransaction();
        try {
            $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            self::assertSame(0, $db->row('SELECT spent FROM wrap_usage WHERE id=?', [$id])['spent']);
            $budget->reserve($id);
            self::assertTrue($budget->nearLimit($id, $db));
            self::assertSame(0, $db->row('SELECT spent FROM wrap_usage WHERE id=?', [$id])['spent']);
        } finally {
            $db->pdo->rollBack();
        }
        self::assertTrue($budget->nearLimit($id, $db));
    }

    public function testRootLimitAndInterruptedRingPublication(): void
    {
        $dir = sys_get_temp_dir().'/ccs-root-limit-'.bin2hex(random_bytes(12));
        $store = new KeyStore($dir);
        try {
            $store->initialize();
            [$first] = $store->load();
            $historical = $first->seal('historical value','fixture');
            $state = json_decode(file_get_contents("$dir/root"),true,flags:JSON_THROW_ON_ERROR);
            $state['spent'] = WrapBudget::LIMIT - 1;
            file_put_contents("$dir/root",json_encode($state,JSON_THROW_ON_ERROR));
            $store->load(true);
            $last = json_decode(file_get_contents("$dir/root"),true,flags:JSON_THROW_ON_ERROR);
            self::assertSame(WrapBudget::LIMIT,$last['spent']);
            self::assertTrue($state['current'] === $last['current']);
            $previousRing = file_get_contents("$dir/ring");
            $store->load(true);
            $next = json_decode(file_get_contents("$dir/root"),true,flags:JSON_THROW_ON_ERROR);
            self::assertSame(1,$next['spent']);
            self::assertTrue($next['current'] !== $last['current']);
            // Reconstruct interruption after the durable root reservation and before ring rename.
            file_put_contents("$dir/ring",$previousRing);
            [$recovered] = $store->load(true);
            self::assertSame('historical value',$recovered->open($historical,'fixture'));
            self::assertSame(2,json_decode(file_get_contents("$dir/root"),true,flags:JSON_THROW_ON_ERROR)['spent']);
        } finally {
            foreach (['root','ring','lock'] as $name) {
                if (is_file("$dir/$name")) {unlink("$dir/$name");}
            }
            if (is_dir($dir)) {rmdir($dir);}
        }
    }

    public function testCommittedReservationSurvivesRollbackAndProcessDeath(): void
    {
        $id = hash('sha256',random_bytes(32));
        $budget = new WrapBudget();
        $budget->enroll($id,2);
        $db = Runtime::db();
        $db->pdo->beginTransaction();
        $budget->reserve($id);
        $db->pdo->rollBack();
        $pid = pcntl_fork();
        self::assertGreaterThanOrEqual(0,$pid);
        if ($pid === 0) {
            (new WrapBudget())->reserve($id);
            posix_kill(getmypid(),SIGKILL);
            exit(3);
        }
        pcntl_waitpid($pid,$status);
        self::assertTrue(pcntl_wifsignaled($status));
        self::assertSame(2,$db->row('SELECT spent FROM wrap_usage WHERE id=?',[$id])['spent']);
        $this->expectException(\RuntimeException::class);
        $budget->reserve($id);
    }

    public function testConcurrentLastSlotAndStaleWriter(): void
    {
        $id = hash('sha256',random_bytes(32));
        (new WrapBudget())->enroll($id,1);
        $pids = [];
        for ($i=0;$i<8;++$i) {
            $pid = pcntl_fork();
            self::assertGreaterThanOrEqual(0,$pid);
            if ($pid === 0) {
                try {
                    (new WrapBudget())->reserve($id);
                    exit(0);
                } catch (\RuntimeException) {
                    exit(2);
                }
            }
            $pids[] = $pid;
        }
        $winners = 0;
        foreach ($pids as $pid) {
            pcntl_waitpid($pid,$status);
            self::assertTrue(pcntl_wifexited($status));
            self::assertContains(pcntl_wexitstatus($status),[0,2]);
            $winners += (int)(pcntl_wexitstatus($status) === 0);
        }
        self::assertSame(1,$winners);
        $store = Runtime::keys();
        [$stale] = $store->load();
        $record = $stale->seal('preserved','rotation');
        [$active] = $store->load(true);
        self::assertSame('preserved',$active->open($record,'rotation'));
        $this->expectException(\RuntimeException::class);
        $stale->seal('denied','rotation');
    }
}
