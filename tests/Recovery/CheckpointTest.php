<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Recovery\SignedBundle;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CheckpointTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ccs-checkpoint-'.bin2hex(random_bytes(12));
        self::assertTrue(mkdir($this->dir,0700));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    private function identity(int $generation): array
    {
        return ['role'=>'backup','scope'=>'fixture-a','sequence'=>$generation,
            'manifestSha512'=>hash('sha512',"manifest-$generation"),'artifact'=>"archive-$generation"];
    }

    private function rejected(callable $call, string $reason): void
    {
        try {
            $call();
        } catch (RuntimeException $e) {
            self::assertStringContainsString($reason,$e->getMessage());
            return;
        }
        self::fail('Accepted a checkpoint that should have been refused.');
    }

    public function testAdvancementAndExplicitHistoricalAuthorization(): void
    {
        $current = "$this->dir/current";
        $history = "$this->dir/history";
        $first = $this->identity(1);
        $second = $this->identity(2);
        $this->rejected(fn()=>SignedBundle::checkpoint($current,$first,'advance'),'unavailable');
        SignedBundle::checkpoint($current,$first,'enroll');
        SignedBundle::checkpoint($history,$first,'enroll');
        $this->rejected(fn()=>SignedBundle::checkpoint($current,$first,'enroll'),'already exists');
        SignedBundle::checkpoint($current,$second,'advance');
        $saved = file_get_contents($current);
        SignedBundle::checkpoint($current,$second,'advance');
        foreach ([$first,array_replace($second,['artifact'=>'other']),array_replace($this->identity(3),['scope'=>'fixture-b']),
            array_replace($this->identity(3),['role'=>'release'])] as $invalid) {
            $this->rejected(fn()=>SignedBundle::checkpoint($current,$invalid,'advance'),'rollback, substitution or scope mismatch');
            self::assertSame($saved,file_get_contents($current));
        }
        $this->rejected(fn()=>SignedBundle::checkpoint($current,$first,'verify'),'does not authorize');
        foreach ([$second,$this->identity(3),array_replace($first,['role'=>'release']),array_replace($first,['scope'=>'fixture-b'])] as $invalid) {
            $this->rejected(fn()=>SignedBundle::historicalBackup($current,$history,$invalid),'later checkpoint');
        }
        $this->rejected(fn()=>SignedBundle::historicalBackup($current,$history,array_replace($first,['artifact'=>'other'])),'does not authorize');
        self::assertSame(2,SignedBundle::historicalBackup($current,$history,$first));
        self::assertSame($saved,file_get_contents($current));
        SignedBundle::checkpoint($current,$second,'verify');
    }

    public function testUnreadableAndInvalidCheckpointStateFailsClosed(): void
    {
        $path = "$this->dir/state";
        $valid = $this->identity(4);
        $this->rejected(fn()=>@SignedBundle::checkpoint("$this->dir/missing/state",$valid,'enroll'),'lock unavailable');
        self::assertFileDoesNotExist("$this->dir/missing/state");
        $verify = fn()=>SignedBundle::checkpoint($path,$valid,'verify');
        $this->rejected($verify,'unavailable');
        foreach ([false,[],array_replace($valid,['sequence'=>'4']),array_replace($valid,['sequence'=>0]),
            array_replace($valid,['artifact'=>null]),array_replace($valid,['manifestSha512'=>null]),
            array_replace($valid,['manifestSha512'=>'short'])] as $invalid) {
            $bytes = json_encode($invalid,JSON_THROW_ON_ERROR);
            file_put_contents($path,$bytes);
            $this->rejected($verify,'Invalid independent checkpoint');
            self::assertSame($bytes,file_get_contents($path));
        }
        file_put_contents($path,str_repeat(' ',4097));
        clearstatcache(true,$path);
        $this->rejected($verify,'unavailable');
    }

    public function testEnrollmentAndVerificationKeepIndirectOrUnreadableTrustIntact(): void
    {
        $identity = $this->identity(4);
        $state = "$this->dir/state";
        $alias = "$this->dir/alias";
        symlink($state,$alias);
        $this->rejected(fn()=>SignedBundle::checkpoint($alias,$identity,'enroll'),'already exists');
        self::assertFileDoesNotExist($state);
        SignedBundle::checkpoint($state,$identity,'enroll');
        $original = file_get_contents($state);
        $this->rejected(fn()=>SignedBundle::checkpoint($alias,$identity,'verify'),'unavailable');
        chmod($state,0000);
        try {
            $this->rejected(fn()=>@SignedBundle::checkpoint($state,$this->identity(5),'advance'),'Invalid independent checkpoint');
        } finally {
            chmod($state,0600);
        }
        self::assertSame($original,file_get_contents($state));
        SignedBundle::checkpoint($state,$identity,'verify');
    }
}
