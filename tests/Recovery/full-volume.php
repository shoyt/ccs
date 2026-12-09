<?php

declare(strict_types=1);

use CCS\Crypto\DurableFile;
use CCS\Recovery\Archive;

require '/app/bootstrap.php';

// Run only on the bounded memory mount created by the local coverage harness.
$dir = '/ccs-small-volume';
$capacity = disk_total_space($dir);
if (!preg_match('~^tmpfs /ccs-small-volume tmpfs ~m',file_get_contents('/proc/mounts')) ||
    !$capacity || $capacity > 1048576 || scandir($dir) !== ['.','..']) {
    throw new RuntimeException('Expected a fresh tmpfs of at most one MiB.');
}
$checkpoint = "$dir/checkpoint";
DurableFile::write($checkpoint,'previous');
$large = str_repeat('a',2097152);
try {
    @DurableFile::write($checkpoint,$large);
    throw new LogicException('Published a checkpoint on an exhausted volume.');
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'Protected file synchronization failed.' || file_get_contents($checkpoint) !== 'previous' ||
        scandir($dir) !== ['.','..','checkpoint']) {throw $error;}
}
$in = fopen('php://temp','w+b');
fwrite($in,$large);
rewind($in);
$key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
$partial = fopen("$dir/partial",'x+b');
try {
    try {
        @Archive::seal($in,$partial,$key,'fixture');
        throw new LogicException('Sealed an archive larger than the destination.');
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'Backup write failed.') {throw $error;}
    }
    rewind($partial);
    $out = fopen('php://temp','w+b');
    try {
        Archive::open($partial,$out,$key,'fixture');
        throw new LogicException('Incomplete archive passed restore verification.');
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'Backup truncated.') {throw $error;}
    } finally {
        fclose($out);
    }
} finally {
    fclose($partial);
    fclose($in);
}
unlink("$dir/partial");
DurableFile::write($checkpoint,'next');
if (file_get_contents($checkpoint) !== 'next' || scandir($dir) !== ['.','..','checkpoint']) {
    throw new RuntimeException('Checkpoint retry failed after releasing space.');
}
echo "PASS full-volume checkpoint preservation, truncated archive rejection and retry\n";
