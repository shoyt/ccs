<?php

declare(strict_types=1);

namespace CCS\Tests\Unit;

use CCS\Configuration\ConfigurationWrite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigurationWriteTest extends TestCase
{
    public static function writes(): iterable
    {
        yield 'null replaces and creates' => ['partial', '{"db":{"host":"primary","port":5432}}', '{"db":{"host":null,"password":null}}', '{"db":{"host":null,"port":5432,"password":null}}'];
        yield 'absent client preserved' => ['partial', '{"clientIds":{"a":{},"b":{}}}', '{"clientIds":{"a":{"key":1}}}', '{"clientIds":{"a":{"key":1},"b":{}}}'];
        yield 'array replaces' => ['partial', '{"v":[1,2]}', '{"v":[]}', '{"v":[]}'];
        yield 'object replaces scalar' => ['partial', '{"v":0}', '{"v":{"nested":null}}', '{"v":{"nested":null}}'];
        yield 'root null' => ['partial', '{"v":1}', 'null', 'null'];
        yield 'empty object merges' => ['partial', '{"v":1}', '{}', '{"v":1}'];
        yield 'full replacement' => ['full', '{"a":1,"b":2}', '{"b":null}', '{"b":null}'];
    }

    #[DataProvider('writes')]
    public function testWrites(string $mode, string $stored, string $incoming, string $expected): void
    {
        $original = json_decode($stored, flags: JSON_THROW_ON_ERROR);
        $result = ConfigurationWrite::from($mode)->apply($original, json_decode($incoming, flags: JSON_THROW_ON_ERROR));
        self::assertSame($expected, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame($stored, json_encode($original, JSON_THROW_ON_ERROR));
    }

    public function testPartialWritesAreIdempotentAndPreserveOmittedBranches(): void
    {
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937(20261205));
        $values = [null, true, 0, '', [], [null,1], (object)[], (object)['inner'=>null]];
        for ($i=0;$i<100;++$i) {
            $next = $values[$random->getInt(0,count($values)-1)];
            $stored = (object)['untouched'=>$i,'branch'=>(object)['keep'=>[$i]]];
            $patch = (object)['branch'=>(object)['setting'=>$next]];
            $merged = ConfigurationWrite::Partial->apply($stored,$patch);
            self::assertSame($next, $merged->branch->setting);
            self::assertSame([$i], $merged->branch->keep);
            self::assertSame($i, $merged->untouched);
            self::assertEquals($merged, ConfigurationWrite::Partial->apply($merged,$patch));
            self::assertFalse(property_exists($stored->branch, 'setting'));
        }
    }
}
