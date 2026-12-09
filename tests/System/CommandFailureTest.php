<?php

declare(strict_types=1);

namespace CCS\Tests\System;

use PHPUnit\Framework\TestCase;

final class CommandFailureTest extends TestCase
{
    public function testOperatorCommandsDistinguishInvalidUsageFromUnavailableState(): void
    {
        $dir = sys_get_temp_dir().'/ccs-cli-'.bin2hex(random_bytes(10));
        mkdir($dir,0700);
        $passwordFile = "$dir/pg-password";
        file_put_contents($passwordFile,bin2hex(random_bytes(32)));
        $env = ['PATH'=>getenv('PATH'),'CCS_KEY_DIR'=>"$dir/missing",'PGPASSWORD_FILE'=>$passwordFile];
        foreach (['CCS_COVERAGE_DIR','PHP_INI_SCAN_DIR'] as $name) {
            if (($value = getenv($name)) !== false) {$env[$name] = $value;}
        }
        try {
            foreach ([
                ['worker',[],2,''],
                ['schedule-backup',['unknown'],2,''],
                ['backup',['unknown'],1,"Backup command failed (RuntimeException).\n"],
                ['backup',['verify','invalid-archive-id'],1,"Backup command failed (RuntimeException).\n"],
                ['backup',['fetch','invalid-archive-id'],1,"Backup command failed (RuntimeException).\n"],
                ['artifact',['unknown'],1,"Artifact command failed (RuntimeException).\n"],
                ['artifact',['sign-release','release','fixture',$dir,"$dir/cert",'1',"$dir/unavailable-metadata","$dir/key"],
                    1,"Artifact command failed (RuntimeException).\n"],
                ['ccs',[],2,"Usage: php bin/ccs.php keys:init|keys:rotate|keys:upgrade-signing|keys:rewrap|migrate\n"],
                ['ccs',['keys:rotate'],1,"Command failed (RuntimeException).\n"],
                ['ccs',['keys:upgrade-signing'],1,"Command failed (RuntimeException).\n"],
            ] as [$program,$args,$status,$message]) {
                $process = proc_open([PHP_BINARY,'-d','log_errors=0','-d','display_errors=0',
                    dirname(__DIR__,2)."/bin/$program.php",...$args],
                    [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,env_vars:$env);
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                self::assertSame([$status,'',$message],[proc_close($process),$stdout,$stderr],$program);
            }
            self::assertDirectoryDoesNotExist("$dir/missing");
        } finally {
            unlink($passwordFile);
            rmdir($dir);
        }
    }
}
