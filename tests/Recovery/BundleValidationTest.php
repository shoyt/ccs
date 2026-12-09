<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Crypto\ManifestSignature;
use CCS\Recovery\SignedBundle;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class BundleValidationTest extends TestCase
{
    private string $dir;
    private string $payload;
    private array $info = [
        'backupId'=>'20261206T190000Z-aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        'schema'=>'010_wrap_usage','recipientSha256'=>'',
        'encryption'=>'ML-KEM-768/HKDF-SHA256/XChaCha20-Poly1305',
    ];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ccs-bundle-'.bin2hex(random_bytes(12));
        $this->payload = "$this->dir/payload";
        mkdir($this->dir,0700);
        mkdir($this->payload,0700);
        foreach (SignedBundle::BACKUP as $name) { file_put_contents("$this->payload/$name","synthetic $name"); }
        $this->info['recipientSha256'] = hash('sha256','synthetic recipient');
    }

    protected function tearDown(): void
    {
        SignedBundle::discard($this->payload);
        foreach (glob($this->dir.'/*') as $file) { unlink($file); }
        rmdir($this->dir);
    }

    private function refuse(callable $call, string $message): void
    {
        try { $call(); } catch (RuntimeException $error) {
            self::assertSame($message,$error->getMessage());
            return;
        }
        self::fail('Unexpected authorization of an invalid bundle.');
    }

    private function sign(string $role,array $info): void
    {
        SignedBundle::sign($this->payload,$role,'fixture',1,$info,"$this->dir/cert","$this->dir/key");
    }

    public function testWriterRequiresUnambiguousRoleAndMetadata(): void
    {
        foreach ([['schema','older'],['recipientSha256',false],['recipientSha256','short'],['backupId',null],
            ['encryption','unknown'],['additional',true]] as [$k,$v]) {
            $this->refuse(fn()=>$this->sign('backup',array_replace($this->info,[$k=>$v])),'Invalid backup manifest metadata.');
        }
        $this->refuse(fn()=>$this->sign('backup',array_replace($this->info,['backupId'=>'no-date'])),'Invalid backup identity.');
        $release = ['version'=>'1.0.0-rc.2','sourceCommit'=>str_repeat('a',40),'platform'=>'linux/amd64',
            'images'=>array_fill_keys(['application','postgres','rabbitmq'],'sha256:'.str_repeat('a',64))];
        foreach ([['version',12],['version','next'],['platform','other'],['sourceCommit',false],['sourceCommit','short'],
            ['images',null],['images',[]]] as [$k,$v]) {
            $this->refuse(fn()=>$this->sign('release',array_replace($release,[$k=>$v])),'Invalid release manifest metadata.');
        }
        foreach ([false,'short'] as $digest) {
            $release['images']['postgres'] = $digest;
            $this->refuse(fn()=>$this->sign('release',$release),'Invalid release image digest.');
        }
        $incomplete = $release;
        unset($incomplete['images']);
        $this->refuse(fn()=>$this->sign('release',$incomplete),'Invalid release manifest metadata.');
        $this->refuse(fn()=>SignedBundle::copy($this->payload,"$this->dir/staged",'other',null),'Unknown signing role.');
        self::assertDirectoryDoesNotExist("$this->dir/staged");
        $this->refuse(fn()=>$this->sign('other',[]),'Unknown signing role.');
        self::assertFileDoesNotExist("$this->payload/manifest.json");
        self::assertFileDoesNotExist("$this->payload/manifest.cms");
    }

    private function generateSigner(): void
    {
        $null = ['file','/dev/null','w'];
        $proc = proc_open(['/usr/bin/openssl','req','-x509','-newkey','ML-DSA-65','-noenc','-days','1','-subj',
            '/CN=Disposable-Backup','-addext','keyUsage=critical,digitalSignature','-keyout',"$this->dir/key",'-out',"$this->dir/cert"],
            [0=>['file','/dev/null','r'],1=>$null,2=>$null],$pipes);
        self::assertSame(0,proc_close($proc));
    }

    public function testSigningRequiresFreshPathsAndLeavesExistingFilesIntact(): void
    {
        $sign = fn(string $scope, int $sequence)=>SignedBundle::sign($this->payload,'backup',$scope,$sequence,
            $this->info,"$this->dir/cert","$this->dir/key");
        $reason = 'Use a fresh bundle and a valid signing scope and sequence.';
        foreach ([['fixture',0],['',1],[str_repeat('a',65),1]] as [$scope,$sequence]) {
            $this->refuse(fn()=>$sign($scope,$sequence),$reason);
            self::assertFileDoesNotExist("$this->payload/manifest.json");
        }
        file_put_contents("$this->payload/manifest.cms",'existing evidence');
        $this->refuse(fn()=>$sign('fixture',1),$reason);
        self::assertSame('existing evidence',file_get_contents("$this->payload/manifest.cms"));
        self::assertFileDoesNotExist("$this->payload/manifest.json");
    }

    public function testCopyAndSigningRejectIndirectSourcesAndPreserveTheDestination(): void
    {
        $this->generateSigner();
        $cert = "$this->dir/cert";
        $key = "$this->dir/key";
        $dest = "$this->dir/staged";
        $alias = "$this->dir/alias";
        $copy = fn(string $source)=>SignedBundle::copy($source,$dest,'backup',$cert);
        symlink($this->payload,$alias);
        try {
            $this->refuse(fn()=>$copy($alias),'Unexpected artifact or unavailable private destination.');
            $this->refuse(fn()=>SignedBundle::sign($alias,'backup','fixture',1,$this->info,$cert,$key),'Invalid bundle directory.');
            $this->refuse(fn()=>$copy("$this->dir/absent"),'Unexpected artifact or unavailable private destination.');
            self::assertDirectoryDoesNotExist($dest);
        } finally {
            unlink($alias);
        }
        $this->sign('backup',$this->info);
        rename("$this->payload/database","$this->dir/original");
        symlink("$this->dir/original","$this->payload/database");
        try {
            $this->refuse(fn()=>$copy($this->payload),'Artifact copy failed.');
            $this->refuse(fn()=>SignedBundle::inspect($this->payload,'backup','fixture',$cert),'Invalid bundle component.');
            self::assertDirectoryDoesNotExist($dest);
            self::assertSame('synthetic database',file_get_contents("$this->dir/original"));
        } finally {
            unlink("$this->payload/database");
            rename("$this->dir/original","$this->payload/database");
        }
        mkdir($dest,0700);
        try {
            file_put_contents("$dest/marker",'owned');
            $this->refuse(fn()=>@$copy($this->payload),'Unexpected artifact or unavailable private destination.');
            self::assertSame(['.','..','marker'],scandir($dest));
            self::assertSame('owned',file_get_contents("$dest/marker"));
        } finally {
            unlink("$dest/marker");
            rmdir($dest);
        }
    }

    public function testIncompleteSourcesCannotBeSignedOrReplaceAnExistingBundle(): void
    {
        $this->generateSigner();
        $file = "$this->payload/keys";
        $original = file_get_contents($file);
        file_put_contents($file,'');
        $this->refuse(fn()=>$this->sign('backup',$this->info),'Invalid bundle component.');
        self::assertFileDoesNotExist("$this->payload/manifest.json");
        self::assertFileDoesNotExist("$this->payload/manifest.cms");
        file_put_contents($file,$original);
        clearstatcache(true,$file);
        $this->sign('backup',$this->info);
        $manifest = file_get_contents("$this->payload/manifest.json");
        $signature = file_get_contents("$this->payload/manifest.cms");
        $this->refuse(fn()=>$this->sign('backup',$this->info),'Use a fresh bundle and a valid signing scope and sequence.');
        self::assertSame($manifest,file_get_contents("$this->payload/manifest.json"));
        self::assertSame($signature,file_get_contents("$this->payload/manifest.cms"));
        self::assertSame($this->info['backupId'],SignedBundle::inspect($this->payload,'backup','fixture',"$this->dir/cert")['artifact']);
    }

    public function testCopyRequiresPinnedTrustAndAUsableSignedInventory(): void
    {
        $this->generateSigner();
        $this->sign('backup',$this->info);
        $dest = "$this->dir/checked";
        $cert = "$this->dir/cert";
        $copy = fn(?string $trust)=>SignedBundle::copy($this->payload,$dest,'backup',$trust);
        $this->refuse(fn()=>$copy(null),'Missing signing trust.');
        self::assertDirectoryDoesNotExist($dest);
        $manifest = "$this->payload/manifest.json";
        $original = json_decode(file_get_contents($manifest),true,flags:JSON_THROW_ON_ERROR);
        foreach ([
            [null,'Invalid manifest.'],
            [array_replace($original,['files'=>false]),'Missing signed file inventory.'],
            [array_replace($original,['files'=>[]]),'Artifact copy failed.'],
            [array_replace($original,['files'=>['database'=>['bytes'=>'1']]]),'Artifact copy failed.'],
            [array_replace($original,['files'=>['database'=>['bytes'=>0]]]),'Artifact copy failed.'],
        ] as [$invalid,$reason]) {
            file_put_contents($manifest,json_encode($invalid,JSON_THROW_ON_ERROR));
            ManifestSignature::sign($manifest,$cert,"$this->dir/key","$this->payload/manifest.cms");
            $this->refuse(fn()=>$copy($cert),$reason);
            self::assertDirectoryDoesNotExist($dest);
            self::assertSame('synthetic database',file_get_contents("$this->payload/database"));
        }
    }

    public function testUnreadablePayloadAndTrustCanBeRetriedAfterPermissionsAreRestored(): void
    {
        $this->generateSigner();
        $this->sign('backup',$this->info);
        $cert = "$this->dir/cert";
        $dest = "$this->dir/verified";
        $copy = fn()=>SignedBundle::copy($this->payload,$dest,'backup',$cert);
        foreach (["$this->payload/database"=>'Artifact unavailable.', $cert=>'Cannot read pinned certificate.'] as $path=>$reason) {
            chmod($path,0000);
            try {
                $this->refuse(fn()=>@$copy(),$reason);
                self::assertDirectoryDoesNotExist($dest);
            } finally {
                chmod($path,0600);
            }
        }
        $copy();
        try {
            self::assertSame($this->info['backupId'],SignedBundle::inspect($dest,'backup','fixture',$cert)['artifact']);
        } finally {
            SignedBundle::discard($dest);
        }
    }

    public function testVerificationRequiresBoundedRegularFilesAndOnePinnedCertificate(): void
    {
        $this->generateSigner();
        $this->sign('backup',$this->info);
        $manifest = "$this->payload/manifest.json";
        $signature = "$this->payload/manifest.cms";
        $cert = "$this->dir/cert";
        $verify = fn()=>ManifestSignature::verify($manifest,$signature,$cert);
        foreach ([$manifest=>65536,$signature=>16384,$cert=>32768] as $path=>$limit) {
            $original = file_get_contents($path);
            foreach (['',str_repeat('x',$limit+1)] as $invalid) {
                file_put_contents($path,$invalid);
                clearstatcache(true,$path);
                $this->refuse($verify,'Missing or oversized signed artifact.');
            }
            unlink($path);
            $this->refuse($verify,'Missing or oversized signed artifact.');
            file_put_contents("$this->dir/indirect",$original);
            symlink("$this->dir/indirect",$path);
            $this->refuse($verify,'Missing or oversized signed artifact.');
            unlink($path);
            rename("$this->dir/indirect",$path);
        }
        $pinned = file_get_contents($cert);
        file_put_contents($cert,"-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n");
        $this->refuse(fn()=>@$verify(),'Invalid pinned ML-DSA-65 certificate.');
        file_put_contents($cert,$pinned.$pinned);
        $this->refuse($verify,'Invalid pinned ML-DSA-65 certificate.');
        file_put_contents($cert,$pinned);
        $der = file_get_contents($signature);
        file_put_contents($signature,$der."\0");
        $this->refuse($verify,'Noncanonical CMS encoding.');
        file_put_contents($signature,$der);
        self::assertSame($this->info['backupId'],SignedBundle::inspect($this->payload,'backup','fixture',$cert)['artifact']);
    }

    public function testPinnedSignerAndSignedContentsAreBothRequired(): void
    {
        $this->generateSigner();
        $this->sign('backup',$this->info);
        $manifest = "$this->payload/manifest.json";
        $cms = "$this->payload/manifest.cms";
        $cert = "$this->dir/cert";
        $original = json_decode(file_get_contents($manifest),true,flags:JSON_THROW_ON_ERROR);
        $inspect = fn()=>SignedBundle::inspect($this->payload,'backup','fixture',$cert);
        self::assertSame($this->info['backupId'],$inspect()['artifact']);
        foreach ([['format',0],['product','different'],['role','release'],['scope','different'],['sequence','1'],['sequence',0],
            ['createdUtc',null],['createdUtc','invalid'],['metadata',false],['newField',1]] as [$field,$value]) {
            file_put_contents($manifest,json_encode(array_replace($original,[$field=>$value]),JSON_THROW_ON_ERROR));
            ManifestSignature::sign($manifest,$cert,"$this->dir/key",$cms);
            $this->refuse($inspect,'Signed manifest scope or format mismatch.');
        }
        file_put_contents($manifest,json_encode($original,JSON_THROW_ON_ERROR));
        ManifestSignature::sign($manifest,$cert,"$this->dir/key",$cms);
        foreach (['short','larger than the original keys component'] as $contents) {
            file_put_contents("$this->payload/keys",$contents);
            clearstatcache();
            $copy = "$this->dir/checked";
            $this->refuse(fn()=>SignedBundle::copy($this->payload,$copy,'backup',$cert),
                strlen($contents) < strlen('synthetic keys') ? 'Artifact length changed.' : 'Artifact copy failed.');
            self::assertDirectoryDoesNotExist($copy);
            $this->refuse($inspect,'Signed payload size or hash mismatch.');
        }
        unlink("$this->payload/keys");
        $this->refuse($inspect,'Unexpected or missing bundle file.');
    }
}
