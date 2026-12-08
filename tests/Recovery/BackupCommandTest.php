<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Api\Input;
use CCS\Recovery\SignedBundle;
use CCS\Runtime;
use PHPUnit\Framework\TestCase;

final class BackupCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ccs-backup-command-'.bin2hex(random_bytes(12));
        mkdir($this->dir,0700);
    }

    protected function tearDown(): void
    {
        $children = new \RecursiveDirectoryIterator($this->dir,\FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($children,\RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {rmdir($entry->getPathname());}
            else {unlink($entry->getPathname());}
        }
        rmdir($this->dir);
    }

    private function command(array $args,array $settings = []): array
    {
        $env = ['PATH'=>getenv('PATH'),'CCS_BACKUP_DIR'=>$this->dir,'CCS_KEY_DIR'=>"$this->dir/keys"];
        foreach (['CCS_COVERAGE_DIR','PHP_INI_SCAN_DIR'] as $name) {
            if (($value=getenv($name)) !== false) {$env[$name] = $value;}
        }
        $proc = proc_open([PHP_BINARY,dirname(__DIR__,2).'/bin/backup.php',...$args],
            [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,env_vars:array_replace($env,$settings));
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proc),$stdout,$stderr];
    }

    public function testRetentionKeepsLatestArchiveAndIgnoresNonArchiveEntries(): void
    {
        $older = '20000101T000000Z-'.Input::uuid();
        $latest = '20000102T000000Z-'.Input::uuid();
        foreach ([$older,$latest,'unrelated'] as $folder) {
            mkdir("$this->dir/$folder");
            foreach ([...SignedBundle::BACKUP,SignedBundle::MANIFEST,SignedBundle::SIGNATURE] as $part) {
                file_put_contents("$this->dir/$folder/$part","fixture $part");
            }
        }
        $link = "$this->dir/20000103T000000Z-".Input::uuid();
        symlink("$this->dir/unrelated",$link);
        self::assertSame([0,'',''],$this->command(['retain']));
        self::assertDirectoryDoesNotExist("$this->dir/$older");
        self::assertTrue(is_link($link));
        foreach ([$latest,'unrelated'] as $folder) {
            self::assertSame('fixture database',file_get_contents("$this->dir/$folder/database"));
        }
    }

    public function testRemoteRetentionFailurePreservesTheLocalRecoveryCopy(): void
    {
        $old = '20000101T000000Z-'.Input::uuid();
        $latest = '20000201T000000Z-'.Input::uuid();
        foreach ([$old,$latest] as $id) {
            mkdir("$this->dir/$id");
            file_put_contents("$this->dir/$id/database","synthetic $id");
        }
        $settings = ['CCS_S3_ENDPOINT'=>'https://127.0.0.1:1','CCS_S3_BUCKET'=>'ccs-fixture',
            'CCS_S3_ACCESS_KEY'=>'fixture','CCS_S3_SECRET_KEY'=>'fixture'];
        self::assertSame([1,'',"Backup command failed (RuntimeException).\n"],$this->command(['retain'],$settings));
        foreach ([$old,$latest] as $id) {
            self::assertSame("synthetic $id",file_get_contents("$this->dir/$id/database"));
        }
        self::assertSame([0,'',''],$this->command(['retain']));
        self::assertDirectoryDoesNotExist("$this->dir/$old");
        self::assertSame("synthetic $latest",file_get_contents("$this->dir/$latest/database"));
    }

    public function testVerifyRefusesOccupiedAndConflictingRecoveryTargets(): void
    {
        $id = '20000101T000000Z-'.Input::uuid();
        $refused = [1,'',"Backup command failed (RuntimeException).\n"];
        self::assertSame($refused,$this->command(['verify',$id],['PGDATABASE'=>'ccs_test','CCS_RESTORE_ISOLATED'=>'1']));
        $isolated = ['PGDATABASE'=>'ccs_restore_fixture','CCS_RESTORE_ISOLATED'=>'1'];
        self::assertSame($refused,$this->command(['verify',$id,'--legacy-isolated','--historical-signed'],$isolated));
        mkdir("$this->dir/keys");
        file_put_contents("$this->dir/keys/root",'original');
        self::assertSame($refused,$this->command(['verify',$id],$isolated));
        self::assertSame('original',file_get_contents("$this->dir/keys/root"));
    }

    public function testHistoricalInventoryMustIdentifyEveryArchiveComponentBeforeRestore(): void
    {
        $id = '20000101T000000Z-'.Input::uuid();
        mkdir("$this->dir/$id");
        $files = [];
        foreach (['database','keys'] as $part) {
            file_put_contents("$this->dir/$id/$part","historical fixture $part");
            $files[$part] = hash_file('sha512',"$this->dir/$id/$part");
        }
        foreach ([null, ['backupId'=>'other','files'=>$files], ['backupId'=>$id,'files'=>null],
            ['backupId'=>$id,'files'=>['database'=>$files['database']]],
            ['backupId'=>$id,'files'=>array_replace($files,['keys'=>null])],
            ['backupId'=>$id,'files'=>array_replace($files,['keys'=>str_repeat('0',128)])]] as $inventory) {
            $settings = ['PGDATABASE'=>'ccs_restore_fixture','CCS_RESTORE_ISOLATED'=>'1',
                'CCS_HISTORICAL_INVENTORY'=>json_encode($inventory,JSON_THROW_ON_ERROR)];
            self::assertSame([1,'',"Backup command failed (RuntimeException).\n"],
                $this->command(['verify',$id,'--legacy-isolated'],$settings));
            self::assertDirectoryDoesNotExist("$this->dir/keys");
            foreach ($files as $part=>$digest) {
                self::assertSame($digest,hash_file('sha512',"$this->dir/$id/$part"));
            }
        }
    }

    public function testFailedCreateDiscardsPrivateStageAndPreservesExistingFiles(): void
    {
        $target = Runtime::db()->row("SELECT current_database() AS name,host(inet_server_addr()) AS address,current_setting('port') AS port");
        self::assertSame('ccs_test',$target['name']);
        $settings = ['PGHOST'=>$target['address'] ?? '','PGPORT'=>$target['port'],'PGDATABASE'=>'ccs_test','PGUSER'=>getenv('CCS_DB_USER'),
            'PGPASSWORD'=>Runtime::secret('CCS_DB_PASSWORD'),'CCS_BACKUP_SCOPE'=>'fixture',
            'CCS_BACKUP_CERT_FILE'=>"$this->dir/cert",'CCS_BACKUP_SIGNER_FILE'=>"$this->dir/signer"];
        file_put_contents("$this->dir/keep",'previous');
        // The database snapshot succeeds, then the empty root prevents publication.
        mkdir("$this->dir/keys");
        touch("$this->dir/keys/lock");
        touch("$this->dir/keys/root");
        $recipient = base64_encode(sodium_crypto_kem_mlkem768_publickey(sodium_crypto_kem_mlkem768_keypair()));
        $sequence = static fn() => Runtime::db()->row('SELECT nextval(\'ccs.backup_manifest_sequence\') AS n')['n'];
        $before = $sequence();
        self::assertSame([1,'',"Backup command failed (RuntimeException).\n"],
            $this->command(['create','--local-only'],$settings+['CCS_BACKUP_PUBLIC'=>$recipient]));
        self::assertSame($before+2,$sequence(),'The failed backup must burn its sequence.');
        self::assertSame(['.','..','keep','keys'],scandir($this->dir));
        self::assertSame('previous',file_get_contents("$this->dir/keep"));
    }
}
