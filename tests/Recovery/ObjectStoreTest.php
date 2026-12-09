<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Recovery\ObjectStore;
use PHPUnit\Framework\TestCase;

final class ObjectStoreTest extends TestCase
{
    public function testInterruptedUploadClosesEveryComponentAndPreservesLocalArchive(): void
    {
        $proc = proc_open([PHP_BINARY,__DIR__.'/object-upload-failures.php'],
            [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>STDERR],$pipes);
        self::assertIsResource($proc);
        $result = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0,proc_close($proc));
        self::assertSame("PASS interrupted upload preparation preserves components and closes streams\n",$result);
    }

    public function testInvalidStorageConfigurationFailsAtConstruction(): void
    {
        $endpoint = getenv('CCS_S3_ENDPOINT');
        $bucket = getenv('CCS_S3_BUCKET');
        try {
            foreach ([['','valid-bucket'],['http://storage.test','valid-bucket'],['https://storage.test',''],
                ['https://storage.test','INVALID'],['https://storage.test','a']] as [$url,$name]) {
                putenv('CCS_S3_ENDPOINT='.$url);
                putenv('CCS_S3_BUCKET='.$name);
                try {
                    new ObjectStore();
                    self::fail('Invalid backup storage accepted.');
                } catch (\RuntimeException $failure) {
                    self::assertSame('An HTTPS S3 endpoint and bucket are required.',$failure->getMessage());
                }
            }
        } finally {
            putenv($endpoint === false ? 'CCS_S3_ENDPOINT' : 'CCS_S3_ENDPOINT='.$endpoint);
            putenv($bucket === false ? 'CCS_S3_BUCKET' : 'CCS_S3_BUCKET='.$bucket);
        }
    }

    public function testIncompleteLocalBackupFailsBeforeAnUploadRequest(): void
    {
        $previous = [];
        $base = sys_get_temp_dir().'/ccs-local-upload-'.bin2hex(random_bytes(8));
        $id = '20261206T010203Z-00000000-0000-4000-8000-000000000001';
        mkdir("$base/$id", 0700, true);
        try {
            foreach (['CCS_S3_ENDPOINT'=>'https://127.0.0.1:1', 'CCS_S3_BUCKET'=>'fixture-bucket'] as $key=>$value) {
                $previous[$key] = getenv($key);
                putenv("$key=$value");
            }
            $store = new ObjectStore();
            file_put_contents("$base/$id/database", 'synthetic');
            file_put_contents("$base/$id/keys", 'synthetic');
            foreach (['missing','empty'] as $case) {
                if ($case === 'empty') {
                    touch("$base/$id/recipient");
                }
                try {
                    $store->upload($base, $id);
                    self::fail("Accepted $case local backup component.");
                } catch (\RuntimeException $error) {
                    self::assertSame('Local backup component unavailable.', $error->getMessage());
                }
            }
        } finally {
            foreach ($previous as $key=>$value) {
                putenv($value === false ? $key : "$key=$value");
            }
            foreach (['database','keys','recipient'] as $name) {
                if (file_exists("$base/$id/$name")) {
                    unlink("$base/$id/$name");
                }
            }
            rmdir("$base/$id");
            rmdir($base);
        }
    }
}
