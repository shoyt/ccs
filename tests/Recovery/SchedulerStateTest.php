<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use PHPUnit\Framework\TestCase;

final class SchedulerStateTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ccs-schedule-'.bin2hex(random_bytes(12));
        mkdir($this->dir,0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') as $file) { unlink($file); }
        rmdir($this->dir);
    }

    private function runScheduler(string $role,array $settings=[]): array
    {
        $env = array_replace(getenv(),['CCS_SCHEDULE_DIR'=>$this->dir],$settings);
        $proc = proc_open([PHP_BINARY,dirname(__DIR__,2).'/bin/schedule-backup.php',$role,'--once'],
            [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,env_vars:$env);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proc),$out,$err];
    }

    public function testInvalidStateOrConcurrentOwnerCannotCreateNewJob(): void
    {
        self::assertSame(2,$this->runScheduler('unknown')[0]);
        self::assertNotSame(0,$this->runScheduler('backup',['CCS_SCHEDULE_DIR'=>"$this->dir/missing"])[0]);
        self::assertSame([],glob($this->dir.'/*'));
        $lock = fopen("$this->dir/backup.lock",'c');
        try {
            self::assertTrue(flock($lock,LOCK_EX));
            self::assertSame(1,$this->runScheduler('backup')[0]);
            self::assertFileDoesNotExist("$this->dir/backup");
        } finally { fclose($lock); }
        foreach (['null','{"completedAt":"tomorrow"}','{"pendingId":false}'] as $state) {
            file_put_contents("$this->dir/backup",$state);
            self::assertNotSame(0,$this->runScheduler('backup')[0]);
            self::assertSame($state,file_get_contents("$this->dir/backup"));
        }
    }

    public function testRestoreSchedulerRequiresCheckpointAndSeparateDatabase(): void
    {
        $checkpoint = "$this->dir/checkpoint";
        $id = '20261206T120000Z-aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        foreach (['null',json_encode(['artifact'=>$id],JSON_THROW_ON_ERROR)] as $state) {
            file_put_contents($checkpoint,$state);
            [$code,$out,$err] = $this->runScheduler('verify',['CCS_BACKUP_CHECKPOINT_FILE'=>$checkpoint,
                'PGHOST'=>'unconfigured','CCS_RESTORE_ISOLATED'=>'1']);
            self::assertSame(1,$code);
            self::assertSame('',$out);
            self::assertSame('failed',json_decode(trim($err),true,flags:JSON_THROW_ON_ERROR)['status']);
            self::assertFileExists("$this->dir/verify.failed");
            self::assertFileDoesNotExist("$this->dir/verify");
            self::assertSame($state,file_get_contents($checkpoint));
        }
    }
}
