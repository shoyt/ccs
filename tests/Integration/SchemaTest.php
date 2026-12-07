<?php

declare(strict_types=1);

namespace CCS\Tests\Integration;

use CCS\Runtime;
use PHPUnit\Framework\TestCase;

final class SchemaTest extends TestCase
{
    public function testTableConventions(): void
    {
        $db = Runtime::db();
        $tables = $db->query("SELECT tablename FROM pg_tables WHERE schemaname='ccs'")->fetchAll();
        self::assertGreaterThanOrEqual(13, count($tables));
        foreach ($tables as $table) {
            $name = $table['tablename'];
            $pk = $db->row("SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conrelid=to_regclass(?) AND contype='p'", ["ccs.$name"]);
            self::assertSame('PRIMARY KEY (id)', $pk['def'], $name);
            $time = $db->row("SELECT is_nullable,column_default FROM information_schema.columns WHERE table_schema='ccs' AND table_name=? AND column_name='last_update'", [$name]);
            self::assertSame('NO', $time['is_nullable']);
            self::assertSame('CURRENT_TIMESTAMP', $time['column_default']);
        }
    }
}
