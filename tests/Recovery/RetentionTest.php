<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Recovery\Retention;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class RetentionTest extends TestCase
{
    public function testKeepDailyWeeklyMonthlyAndNewest(): void
    {
        $suffix = '-aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $ids = array_map(static fn($date) => $date.$suffix, [
            '20261205T030000Z','20261205T010000Z','20261204T030000Z','20261002T030000Z','20261001T030000Z','20250101T030000Z',
        ]);
        $expired = Retention::expired($ids,new DateTimeImmutable('2026-12-05T04:00:00Z'));
        self::assertEqualsCanonicalizing([$ids[1],$ids[4],$ids[5]],$expired);
    }
}
