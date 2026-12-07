<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Recovery\ObjectStore;
use PHPUnit\Framework\TestCase;

final class ObjectStoreTest extends TestCase
{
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
