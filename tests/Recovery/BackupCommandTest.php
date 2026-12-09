<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Api\Input;
use CCS\Recovery\Archive;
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

    public function testRetentionPreservesUnexpectedMembersAndCanResumeAfterInspection(): void
    {
        $old = '20000101T000000Z-'.Input::uuid();
        $latest = '20000201T000000Z-'.Input::uuid();
        foreach ([$old,$latest] as $id) {
            mkdir("$this->dir/$id",0700);
            file_put_contents("$this->dir/$id/database",$id);
        }
        $unknown = "$this->dir/$old/operator-note";
        file_put_contents($unknown,'retain for inspection');
        [$code,$out,$err] = $this->command(['retain']);
        self::assertSame(1,$code);
        self::assertSame('',$out);
        self::assertStringContainsString('Backup command failed',$err);
        self::assertSame('retain for inspection',file_get_contents($unknown));
        self::assertSame($latest,file_get_contents("$this->dir/$latest/database"));
        unlink($unknown);
        self::assertSame([0,'',''],$this->command(['retain']));
        self::assertDirectoryDoesNotExist("$this->dir/$old");
        self::assertSame($latest,file_get_contents("$this->dir/$latest/database"));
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

    public function testRetentionRetriesWhenAnExpiredDirectoryCannotBeModified(): void
    {
        $old = '20000101T000000Z-'.Input::uuid();
        $latest = '20000201T000000Z-'.Input::uuid();
        foreach ([$old, $latest] as $id) {
            mkdir("$this->dir/$id", 0700);
            file_put_contents("$this->dir/$id/database", $id);
        }
        chmod("$this->dir/$old", 0500);
        try {
            [$exit, $output, $errors] = $this->command(['retain']);
            self::assertSame(1, $exit);
            self::assertSame('', $output);
            self::assertStringContainsString('Backup command failed', $errors);
            self::assertSame($old, file_get_contents("$this->dir/$old/database"));
        } finally {
            chmod("$this->dir/$old", 0700);
        }
        self::assertSame([0, '', ''], $this->command(['retain']));
        self::assertDirectoryDoesNotExist("$this->dir/$old");
        self::assertSame($latest, file_get_contents("$this->dir/$latest/database"));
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

    public function testSignedHistoricalRestoreRequiresIndependentApprovalAndRecordsItsDecision(): void
    {
        $id = '20000101T000000Z-'.Input::uuid();
        $later = '20000102T000000Z-'.Input::uuid();
        $cert = "$this->dir/cert";
        $key = "$this->dir/key";
        $null = ['file','/dev/null','w'];
        $process = proc_open(['/usr/bin/openssl','req','-x509','-newkey','ML-DSA-65','-noenc','-days','1',
            '-subj','/CN=Disposable-Backup','-addext','keyUsage=critical,digitalSignature','-out',$cert,'-keyout',$key],
            [0=>['file','/dev/null','r'],1=>$null,2=>$null],$pipes);
        self::assertSame(0,proc_close($process));
        $checkpoints = [];
        foreach ([$id,$later] as $index=>$artifact) {
            $dir = "$this->dir/$artifact";
            mkdir($dir,0700);
            foreach (SignedBundle::BACKUP as $name) {file_put_contents("$dir/$name","fixture $name");}
            SignedBundle::sign($dir,'backup','fixture',$index+1,['backupId'=>$artifact,'schema'=>'010_wrap_usage',
                'recipientSha256'=>hash('sha256','fixture recipient'),'encryption'=>'ML-KEM-768/HKDF-SHA256/XChaCha20-Poly1305'],$cert,$key);
            $identity = SignedBundle::inspect($dir,'backup','fixture',$cert);
            $checkpoints[$artifact] = "$this->dir/checkpoint-$index";
            SignedBundle::checkpoint($checkpoints[$artifact],$identity,'enroll');
        }
        $settings = ['PGDATABASE'=>'ccs_restore_fixture','CCS_RESTORE_ISOLATED'=>'1',
            'CCS_BACKUP_SCOPE'=>'fixture','CCS_BACKUP_CERT_FILE'=>$cert];
        $refused = [1,'',"Backup command failed (RuntimeException).\n"];
        self::assertSame($refused,$this->command(['verify',$id],$settings));
        $settings['CCS_BACKUP_CHECKPOINT_FILE'] = $checkpoints[$later];
        self::assertSame($refused,$this->command(['verify',$id],$settings));
        self::assertSame($refused,$this->command(['verify',$id,'--historical-signed'],$settings));
        $settings['CCS_HISTORICAL_CHECKPOINT_FILE'] = $checkpoints[$id];
        $latestBefore = file_get_contents($checkpoints[$later]);
        // A deliberately absent database prevents restoration after the audited authorization.
        [$code,$out,$err] = $this->command(['verify',$id,'--historical-signed'],$settings);
        self::assertSame(1,$code);
        self::assertSame('',$out);
        $lines = explode("\n",trim($err));
        self::assertCount(2,$lines);
        $event = json_decode($lines[0],true,flags:JSON_THROW_ON_ERROR);
        self::assertSame(['event'=>'authorizedHistoricalRestore','backupId'=>$id,'selectedSequence'=>1,'currentSequence'=>2,
            'manifestSha512'=>hash_file('sha512',"$this->dir/$id/manifest.json")],$event);
        self::assertSame('Backup command failed (RuntimeException).',$lines[1]);
        self::assertSame($latestBefore,file_get_contents($checkpoints[$later]));
        self::assertDirectoryDoesNotExist("$this->dir/keys");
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

    public function testRestoreSeparatesDatabaseImportFromSuccessfulKeyRecovery(): void
    {
        $admin = Runtime::db();
        self::assertSame('pgsql:host=postgres;dbname=ccs_test',getenv('CCS_DSN'));
        self::assertSame('ccs_test',$admin->row('SELECT current_database() AS name')['name']);
        $password = Runtime::secret('CCS_DB_PASSWORD');
        $settings = ['PGHOST'=>'postgres','PGUSER'=>getenv('CCS_DB_USER'),'PGPASSWORD'=>$password,
            'CCS_DB_USER'=>getenv('CCS_DB_USER'),'CCS_DB_PASSWORD'=>$password,'CCS_RESTORE_ISOLATED'=>'1'];
        $id = '20000101T000000Z-'.Input::uuid();
        $archive = "$this->dir/$id";
        mkdir($archive,0700);
        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        $dump = "$this->dir/empty.dump";
        $proc = proc_open(['pg_dump','--dbname=ccs_test','--format=custom','--exclude-schema=*','--no-owner','--no-acl'],
            [0=>['file','/dev/null','r'],1=>['file',$dump,'wb'],2=>['file','/dev/null','w']],$pipes,
            env_vars:array_replace(getenv(),$settings));
        self::assertSame(0,proc_close($proc));
        $seal = static function (string $part,string $bytes) use ($archive,$id,$key): void {
            $in = fopen('php://temp','w+b');
            $out = fopen("$archive/$part",'wb');
            try {
                fwrite($in,$bytes);
                rewind($in);
                Archive::seal($in,$out,$key,"$id:$part");
            } finally {
                fclose($out);
                fclose($in);
            }
        };
        foreach (['mismatched database','occupied database','invalid key encoding','short key','unusable dump',
            'missing key material','absent root','absent ring','invalid ring'] as $case) {
            $database = 'ccs_restore_'.bin2hex(random_bytes(8));
            $admin->pdo->exec("CREATE DATABASE $database");
            try {
                $dsn = "pgsql:host=postgres;dbname=$database";
                $target = new \PDO($dsn,$settings['PGUSER'],$password);
                if ($case === 'occupied database') {$target->exec('CREATE SCHEMA ccs');}
                $material = match ($case) {
                    'missing key material'=>null,
                    'absent root'=>['ring'=>'{}'],
                    'absent ring'=>['root'=>'fixture'],
                    default=>['root'=>'fixture','ring'=>'null'],
                };
                $seal('database',$case === 'unusable dump' ? 'not a database dump' : file_get_contents($dump));
                $seal('keys',json_encode($material,JSON_THROW_ON_ERROR));
                $files = ['database'=>hash_file('sha512',"$archive/database"),'keys'=>hash_file('sha512',"$archive/keys")];
                $env = $settings + ['CCS_DSN'=>$dsn,'PGDATABASE'=>$case === 'mismatched database' ? $database.'_other' : $database,
                    'CCS_BACKUP_KEY'=>match ($case) {'invalid key encoding'=>'!','short key'=>base64_encode('short'),default=>base64_encode($key)},
                    'CCS_HISTORICAL_INVENTORY'=>json_encode(['backupId'=>$id,'files'=>$files],JSON_THROW_ON_ERROR)];
                [$code,$out,$err] = $this->command(['verify',$id,'--legacy-isolated'],$env);
                self::assertSame(1,$code,$case);
                self::assertSame('',$out,$case);
                self::assertStringContainsString('"event":"authorizedHistoricalRestore"',$err,$case);
                self::assertStringEndsWith("Backup command failed (RuntimeException).\n",$err,$case);
                self::assertDirectoryDoesNotExist("$this->dir/keys",$case);
                $migrated = $target->query("SELECT to_regclass('ccs.configurations') IS NOT NULL")->fetchColumn();
                self::assertSame(in_array($case,['missing key material','absent root','absent ring','invalid ring'],true),$migrated,$case);
                foreach ($files as $part=>$hash) {self::assertSame($hash,hash_file('sha512',"$archive/$part"),$case);}
            } finally {
                unset($target);
                $admin->pdo->exec("DROP DATABASE $database");
            }
        }
    }
}
