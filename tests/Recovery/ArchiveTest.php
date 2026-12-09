<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Recovery\Archive;
use PHPUnit\Framework\TestCase;

final class ArchiveTest extends TestCase
{
    public function testNativeSourceReadFailureIsReportedDuringSealAndRestore(): void
    {
        $key = random_bytes(32);
        foreach (['seal'=>'Backup source unavailable.', 'open'=>'Backup truncated.'] as $method=>$message) {
            // On Linux a directory opens for reading, then read(2) returns EISDIR.
            $directory = fopen(sys_get_temp_dir(), 'rb');
            $output = fopen('php://memory', 'w+b');
            try {
                @Archive::$method($directory, $output, $key, 'fixture');
                self::fail('Accepted an unreadable archive stream.');
            } catch (\RuntimeException $failure) {
                self::assertSame($message, $failure->getMessage());
                if ($method === 'open') {
                    self::assertSame(0, ftell($output));
                } else {
                    rewind($output);
                    $plaintext = fopen('php://memory', 'w+b');
                    try {
                        Archive::open($output, $plaintext, $key, 'fixture');
                        self::fail('Accepted a partial archive as complete.');
                    } catch (\RuntimeException $truncated) {
                        self::assertSame('Backup truncated.', $truncated->getMessage());
                        self::assertSame(0, ftell($plaintext));
                    } finally {
                        fclose($plaintext);
                    }
                }
            } finally {
                fclose($output);
                fclose($directory);
            }
        }
    }

    public function testInvalidFormatOrFrameSizePublishesNoPlaintext(): void
    {
        $key = random_bytes(32);
        [, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        foreach ([
            ['badmagic','Unknown backup format.'],
            ["CCSBK01\n".$header.pack('N',16),'Invalid backup frame.'],
            ["CCSBK01\n".$header.pack('N',1048576+18),'Invalid backup frame.'],
            ["CCSBK01\n".$header.pack('N',17).'short','Backup truncated.'],
        ] as [$bytes,$reason]) {
            $in = fopen('php://memory','w+b');
            $out = fopen('php://memory','w+b');
            try {
                fwrite($in,$bytes);
                rewind($in);
                Archive::open($in,$out,$key,'fixture');
                self::fail('Invalid archive accepted.');
            } catch (\RuntimeException $error) {
                self::assertSame($reason,$error->getMessage());
                self::assertSame(0,ftell($out));
            } finally {
                fclose($out);
                fclose($in);
            }
        }
    }

    public function testWriteFailureCannotPublishACompleteArchive(): void
    {
        $source = fopen('php://memory','w+b');
        $out = fopen('/dev/full','wb');
        try {
            // Linux supplies a real ENOSPC write error without exhausting the host filesystem.
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Backup write failed.');
            @Archive::seal($source,$out,random_bytes(32),'synthetic-capacity-check');
        } finally {
            fclose($source);
            fclose($out);
        }
    }

    public function testInterruptedInputCannotBeMistakenForEndOfArchive(): void
    {
        [$read,$writer] = stream_socket_pair(STREAM_PF_UNIX,STREAM_SOCK_STREAM,0);
        stream_set_blocking($read,false);
        $out = fopen('php://memory','w+b');
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Backup source unavailable.');
            Archive::seal($read,$out,random_bytes(32),'synthetic-interruption');
        } finally {
            fclose($writer);
            fclose($read);
            fclose($out);
        }
    }

    public function testStreamingRoundTripAndTruncation(): void
    {
        $content = random_bytes(1100000);
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, $content);
        rewind($stream);
        $backup = fopen('php://memory', 'w+b');
        $key = random_bytes(32);
        Archive::seal($stream,$backup,$key,'keys:fixture');
        $length = ftell($backup);
        rewind($backup);
        $restored = fopen('php://memory','w+b');
        Archive::open($backup,$restored,$key,'keys:fixture');
        rewind($restored);
        self::assertSame(hash('sha256',$content), hash('sha256',stream_get_contents($restored)));
        ftruncate($backup,$length-1);
        rewind($backup);
        $this->expectException(\RuntimeException::class);
        Archive::open($backup,$restored,$key,'keys:fixture');
    }

    public function testArchiveIdentityAndEndOfStream(): void
    {
        $source = fopen('php://memory', 'w+b');
        $archive = fopen('php://memory', 'w+b');
        $key = random_bytes(32);
        Archive::seal($source, $archive, $key, 'fixture:database');
        foreach (['original', 'different key', 'different archive part', 'trailing byte'] as $case) {
            if ($case === 'trailing byte') {
                fseek($archive, 0, SEEK_END);
                fwrite($archive, 'x');
            }
            rewind($archive);
            $destination = fopen('php://memory', 'w+b');
            try {
                Archive::open($archive, $destination, $case === 'different key' ? random_bytes(32) : $key,
                    $case === 'different archive part' ? 'fixture:keys' : 'fixture:database');
                self::assertSame('original', $case);
                self::assertSame(0, ftell($destination));
            } catch (\RuntimeException $error) {
                self::assertNotSame('original', $case);
                self::assertSame($case === 'trailing byte' ? 'Unexpected trailing backup content.' : 'Backup authentication failed.',
                    $error->getMessage());
            } finally {
                fclose($destination);
            }
        }
        fclose($archive);
        fclose($source);
    }
}
