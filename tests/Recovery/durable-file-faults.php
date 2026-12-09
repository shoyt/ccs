<?php

declare(strict_types=1);

// Run in a separate CLI process. Each test injects one filesystem failure into DurableFile.
namespace CCS\Crypto {
    function tempnam(string $dir, string $prefix): string|false
    {
        return match ($GLOBALS['ioFailure']) {
            'temporary'=>false,
            'fallback'=>\tempnam(dirname($dir),$prefix),
            default=>\tempnam($dir,$prefix),
        };
    }

    function fopen(string $path, string $mode): mixed
    {
        $failure = $GLOBALS['ioFailure'];
        if (($failure === 'open-file' && $mode === 'wb') || ($failure === 'open-directory' && $mode === 'r')) {
            return false;
        }
        return \fopen($path,$mode);
    }

    function fwrite($stream, string $bytes): int|false
    {
        return \fwrite($stream,$GLOBALS['ioFailure'] === 'partial' ? substr($bytes,0,1) : $bytes);
    }

    function fflush($stream): bool
    {
        return $GLOBALS['ioFailure'] !== 'flush' && \fflush($stream);
    }

    function fsync($stream): bool
    {
        $directory = (fstat($stream)['mode'] & 0170000) === 0040000;
        if ($GLOBALS['ioFailure'] === ($directory ? 'sync-directory' : 'sync-file')) {return false;}
        return \fsync($stream);
    }
}

namespace {
    use CCS\Crypto\DurableFile;

    require dirname(__DIR__,2).'/bootstrap.php';

    $base = sys_get_temp_dir().'/ccs-durable-fixture-'.bin2hex(random_bytes(12));
    $dir = "$base/private";
    mkdir($dir,0700,true);
    $path = "$dir/checkpoint";
    $cases = [
        'temporary'=>'Protected directory unavailable.',
        'fallback'=>'Protected directory unavailable.',
        'open-file'=>'Protected file unavailable.',
        'partial'=>'Protected file synchronization failed.',
        'flush'=>'Protected file synchronization failed.',
        'sync-file'=>'Protected file synchronization failed.',
        'open-directory'=>'Protected directory unavailable.',
        'sync-directory'=>'Protected directory synchronization failed.',
    ];
    try {
        foreach ($cases as $failure=>$message) {
            $ioFailure = null;
            DurableFile::write($path,'previous');
            $ioFailure = $failure;
            try {
                DurableFile::write($path,'replacement');
                throw new RuntimeException("Write incorrectly acknowledged during $failure.");
            } catch (RuntimeException $error) {
                if ($error->getMessage() !== $message) {throw $error;}
            }
            $expected = in_array($failure,['open-directory','sync-directory'],true) ? 'replacement' : 'previous';
            if (file_get_contents($path) !== $expected || glob("$dir/.ccs-*") || glob("$base/.ccs-*")) {
                throw new RuntimeException("Unexpected checkpoint or temporary file after $failure.");
            }
            $ioFailure = null;
            DurableFile::write($path,'retry');
            if (file_get_contents($path) !== 'retry') {throw new RuntimeException("Retry failed after $failure.");}
        }
    } finally {
        if (is_file($path)) {unlink($path);}
        rmdir($dir);
        rmdir($base);
    }
    echo "PASS eight durable publication failures and retries\n";
}
