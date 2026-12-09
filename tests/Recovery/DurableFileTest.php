<?php
declare(strict_types=1);
namespace CCS\Tests\Recovery;

use CCS\Crypto\DurableFile;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DurableFileTest extends TestCase
{
    public function testInterruptedPublicationAndRetry(): void
    {
        $process = proc_open([PHP_BINARY,__DIR__.'/durable-file-faults.php'],
            [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>STDERR],$pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0,proc_close($process));
        self::assertSame("PASS eight durable publication failures and retries\n",$output);
    }

    public function testMissingSyncTargetAndReadOnlyParentAreReportedBeforePublication(): void
    {
        $dir = sys_get_temp_dir().'/ccs-read-only-'.bin2hex(random_bytes(10));
        mkdir($dir,0700);
        file_put_contents("$dir/checkpoint",'retained');
        try {
            try {
                @DurableFile::syncDirectory("$dir/absent");
                self::fail('Reported durability for a missing directory.');
            } catch (RuntimeException $failure) {
                self::assertSame('Protected directory unavailable.',$failure->getMessage());
            }
            chmod($dir,0500);
            try {
                DurableFile::write("$dir/checkpoint",'replacement');
                self::fail('Published in a read-only parent.');
            } catch (RuntimeException $failure) {
                self::assertSame('Protected directory unavailable.',$failure->getMessage());
            }
            self::assertSame('retained',file_get_contents("$dir/checkpoint"));
            self::assertSame([],glob("$dir/.ccs-*"));
        } finally {
            chmod($dir,0700);
            unlink("$dir/checkpoint");
            rmdir($dir);
        }
    }

    public function testFailedPublicationCleansUpAndAllowsRetry(): void
    {
        $dir = sys_get_temp_dir().'/ccs-publish-'.bin2hex(random_bytes(12));
        mkdir($dir,0700);
        $path = "$dir/checkpoint";
        mkdir($path);
        file_put_contents("$path/keep",'original');
        try {
            try {
                DurableFile::write($path,'fixture replacement');
                self::fail('Overwrote an occupied directory.');
            } catch (RuntimeException $error) {
                self::assertSame('Protected file publication failed.',$error->getMessage());
            }
            self::assertSame('original',file_get_contents("$path/keep"));
            self::assertSame([],glob("$dir/.ccs-*"));
            unlink("$path/keep");
            rmdir($path);
            DurableFile::write($path,'retry');
            self::assertSame('retry',file_get_contents($path));
            self::assertSame(0600,fileperms($path) & 0777);
            try {
                DurableFile::write("$path/missing/key",'fixture');
                self::fail('Published into a missing directory.');
            } catch (RuntimeException $error) {
                self::assertSame('Protected directory unavailable.',$error->getMessage());
            }
            self::assertSame('retry',file_get_contents($path));
        } finally {
            if (is_file("$path/keep")) {unlink("$path/keep");}
            if (is_dir($path)) {rmdir($path);} elseif (is_file($path)) {unlink($path);}
            rmdir($dir);
        }
    }
}
