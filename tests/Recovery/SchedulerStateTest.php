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

    public function testSchedulerPreservesExistingSuccessWhenLockOrStateIsInaccessible(): void
    {
        $path = "$this->dir/verify";
        $state = json_encode(['job'=>'verify','completedAt'=>time()],JSON_THROW_ON_ERROR);
        file_put_contents($path,$state);
        mkdir($path.'.lock');
        try {
            self::assertSame(1,$this->runScheduler('verify')[0]);
        } finally {
            rmdir($path.'.lock');
        }
        chmod($path,0000);
        try {
            self::assertNotSame(0,$this->runScheduler('verify')[0]);
        } finally {
            chmod($path,0600);
        }
        self::assertSame($state,file_get_contents($path));
        self::assertFileDoesNotExist($path.'.failed');
        self::assertSame([0,'',''],$this->runScheduler('verify'));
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

    public function testBothSchedulesSkipRecentSuccessAndPreserveTheOriginalCheckpoint(): void
    {
        foreach (['backup','verify'] as $role) {
            $path = "$this->dir/$role";
            $state = json_encode(['job'=>$role,'completedAt'=>time(),'status'=>'completed'],JSON_THROW_ON_ERROR);
            file_put_contents($path,$state);
            self::assertSame([0,'',''],$this->runScheduler($role));
            self::assertSame($state,file_get_contents($path));
            self::assertFileDoesNotExist($path.'.failed');
        }
    }

    public function testIntradayIntervalControlsEligibilityWithoutChangingLastSuccess(): void
    {
        $state = json_encode(['job'=>'backup','completedAt'=>time()-120],JSON_THROW_ON_ERROR);
        $path = "$this->dir/backup";
        file_put_contents($path,$state);
        self::assertSame([0,'',''],$this->runScheduler('backup',['CCS_BACKUP_INTERVAL_SECONDS'=>'300']));
        foreach (['0','59','86401','five'] as $invalid) {
            self::assertNotSame(0,$this->runScheduler('backup',['CCS_BACKUP_INTERVAL_SECONDS'=>$invalid])[0]);
        }
        self::assertSame(1,$this->runScheduler('backup',['CCS_BACKUP_INTERVAL_SECONDS'=>'60','CCS_BACKUP_DIR'=>"$this->dir/missing"])[0]);
        self::assertFileExists($path.'.failed');
        self::assertSame($state,file_get_contents($path));
    }

    public function testFailedPendingUploadKeepsTheSameArchiveScheduledForRetry(): void
    {
        $id = '20261206T120000Z-aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $path = "$this->dir/backup";
        $state = json_encode(['pendingId'=>$id,'completedAt'=>0],JSON_THROW_ON_ERROR);
        file_put_contents($path,$state);
        $settings = ['CCS_BACKUP_DIR'=>$this->dir,'CCS_S3_ENDPOINT'=>'https://127.0.0.1:1','CCS_S3_BUCKET'=>'ccs-fixture',
            'CCS_S3_ACCESS_KEY'=>'fixture','CCS_S3_SECRET_KEY'=>'fixture'];
        for ($attempt=0;$attempt<2;++$attempt) {
            [$code,$out,$err] = $this->runScheduler('backup',$settings);
            self::assertSame(1,$code);
            self::assertSame('',$out);
            self::assertStringContainsString('"job":"backup","status":"failed"',$err);
            self::assertSame($state,file_get_contents($path));
            self::assertFileExists($path.'.failed');
        }
    }

    public function testRestoreHostNameAloneCannotAuthorizeScheduledVerification(): void
    {
        $id = '20261206T120000Z-aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        [$code,$out,$err] = $this->runScheduler('verify',['CCS_BACKUP_CHECKPOINT_FILE'=>'',
            'CCS_BACKUP_CHECKPOINT'=>json_encode(['artifact'=>$id],JSON_THROW_ON_ERROR),
            'PGHOST'=>'restore-db','CCS_RESTORE_ISOLATED'=>'0']);
        self::assertSame(1,$code);
        self::assertSame('',$out);
        self::assertSame(['severity'=>'alert','job'=>'verify','status'=>'failed','category'=>'RuntimeException'],
            json_decode(trim($err),true,flags:JSON_THROW_ON_ERROR));
        self::assertFileDoesNotExist("$this->dir/verify");
    }
}
