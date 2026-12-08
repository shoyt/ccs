<?php

declare(strict_types=1);

namespace CCS\Crypto;

use RuntimeException;

final class DurableFile
{
    public static function write(string $path, #[\SensitiveParameter] string $bytes): void
    {
        $dir = realpath(dirname($path));
        if ($dir === false || !is_dir($dir) || !is_writable($dir)) {
            throw new RuntimeException('Protected directory unavailable.');
        }
        $tmp = @tempnam($dir, '.ccs-');
        if ($tmp === false) {
            throw new RuntimeException('Protected directory unavailable.');
        }
        try {
            // tempnam may fall back to the system temp directory if the parent disappears.
            if (dirname($tmp) !== $dir) {
                throw new RuntimeException('Protected directory unavailable.');
            }
            $file = fopen($tmp, 'wb');
            if (!$file) {
                throw new RuntimeException('Protected file unavailable.');
            }
            try {
                if (fwrite($file,$bytes) !== strlen($bytes) || !fflush($file) || !fsync($file)) {
                    throw new RuntimeException('Protected file synchronization failed.');
                }
            } finally {
                fclose($file);
            }
            if (!@rename($tmp,$path)) {
                throw new RuntimeException('Protected file publication failed.');
            }
            self::syncDirectory($dir);
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    public static function syncDirectory(string $dir): void
    {
        $directory = fopen($dir,'r');
        if (!$directory) {
            throw new RuntimeException('Protected directory unavailable.');
        }
        try {
            if (!fsync($directory)) {
                throw new RuntimeException('Protected directory synchronization failed.');
            }
        } finally {
            fclose($directory);
        }
    }
}
