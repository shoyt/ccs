<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Recovery\Retention;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class RetentionTest extends TestCase
{
    public function testInvalidPolicyCannotSelectBackupsForDeletion(): void
    {
        foreach ([[0,1,1],[1,-1,1],[1,1,0]] as $policy) {
            try {
                Retention::expired([], new DateTimeImmutable('2026-12-05Z'), ...$policy);
                self::fail('Accepted a nonpositive retention interval.');
            } catch (\InvalidArgumentException $failure) {
                self::assertSame('Backup retention intervals must be positive.', $failure->getMessage());
            }
        }
    }

    public function testClockRollbackAndLastAvailableArchiveArePreserved(): void
    {
        $suffix = '-aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $now = new DateTimeImmutable('2026-12-05T04:00:00Z');
        $future = '20261206T030000Z'.$suffix;
        $old = '20240101T030000Z'.$suffix;
        self::assertSame([], Retention::expired([$future], $now));
        self::assertSame([], Retention::expired([$old], $now));
        self::assertSame([], Retention::expired([], $now));
    }

    public function testKeepDailyWeeklyMonthlyAndNewest(): void
    {
        $suffix = '-aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $ids = array_map(static fn($date) => $date.$suffix, [
            '20261205T030000Z','20261205T010000Z','20261204T030000Z','20261002T030000Z','20261001T030000Z','20250101T030000Z',
        ]);
        $expired = Retention::expired($ids,new DateTimeImmutable('2026-12-05T04:00:00Z'));
        self::assertEqualsCanonicalizing([$ids[1],$ids[4],$ids[5]],$expired);
        self::assertEqualsCanonicalizing([$ids[4],$ids[5]],Retention::expired($ids,
            new DateTimeImmutable('2026-12-05T04:00:00Z'),keepIntraday:true));
    }
}
