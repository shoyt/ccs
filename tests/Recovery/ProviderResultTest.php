<?php
declare(strict_types=1);

namespace CCS\Tests\Recovery;

use PHPUnit\Framework\TestCase;

final class ProviderResultTest extends TestCase
{
    public function testInvalidProviderResultsCannotReleaseDataAndCanBeRetried(): void
    {
        $process = proc_open([PHP_BINARY,__DIR__.'/provider-result-faults.php'],
            [STDIN,1=>['pipe','w'],STDERR],$pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0,proc_close($process));
        self::assertSame("PASS provider result validation and clean retry\n",$output);
    }
}
