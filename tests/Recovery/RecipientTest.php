<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Recovery\Recipient;
use PHPUnit\Framework\TestCase;

final class RecipientTest extends TestCase
{
    public function testKeyGenerationRefusesProviderAndDescriptorOutages(): void
    {
        $config = tempnam(sys_get_temp_dir(),'ccs-provider-');
        file_put_contents($config,"openssl_conf = init\n[init]\nproviders = providers\n[providers]\nbase = base_provider\n[base_provider]\nactivate = 1\n");
        try {
            foreach (['provider','descriptors'] as $case) {
                $env = getenv();
                if ($case === 'provider') {$env['CCS_TEST_PROVIDER_CONFIG'] = $config;}
                $proc = proc_open([PHP_BINARY,__DIR__.'/provider-outage.php',$case],
                    [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>STDERR],$pipes,env_vars:$env);
                $output = stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                self::assertSame(0,proc_close($proc),$case);
                self::assertSame("PASS $case\n",$output);
            }
        } finally {
            unlink($config);
        }
    }

    public function testRepeatProvisioningPreservesOriginalRecoveryPair(): void
    {
        $dir = sys_get_temp_dir().'/ccs-recipient-'.bin2hex(random_bytes(12));
        Recipient::generate($dir);
        try {
            $original = [hash_file('sha256',"$dir/public"),hash_file('sha256',"$dir/private")];
            try {
                @Recipient::generate($dir);
                self::fail('Repeat provisioning replaced a recovery recipient.');
            } catch (\RuntimeException $failure) {
                self::assertSame('Use a new recovery key directory.',$failure->getMessage());
            }
            self::assertSame($original,[hash_file('sha256',"$dir/public"),hash_file('sha256',"$dir/private")]);
        } finally {
            unlink("$dir/private");
            unlink("$dir/public");
            rmdir($dir);
        }
    }
    public function testMalformedRecipientMaterialIsRejectedBeforeKeyAgreement(): void
    {
        foreach (['!',base64_encode('short')] as $invalid) {
            foreach ([fn () => Recipient::encapsulate($invalid,'fixture'),
                fn () => Recipient::recover($invalid,base64_encode(str_repeat("\0",SODIUM_CRYPTO_KEM_MLKEM768_CIPHERTEXTBYTES)),'fixture'),
                fn () => Recipient::recover('unused',$invalid,'fixture')] as $attempt) {
                try {
                    $attempt();
                    self::fail('Invalid material was accepted.');
                } catch (\RuntimeException $e) {
                    self::assertSame('Invalid backup recipient material.',$e->getMessage());
                }
            }
        }
    }

    public function testOnlyTheMatchingRecipientAndArchiveIdentityRecoverTheDataKey(): void
    {
        $base = sys_get_temp_dir().'/ccs-recipient-'.bin2hex(random_bytes(8));
        $mask = umask(0077);
        mkdir($base,0700);
        try {
            foreach (['first','second'] as $name) {
                Recipient::generate("$base/$name");
            }
            $public = file_get_contents("$base/first/public");
            $private = file_get_contents("$base/first/private");
            [$capsule,$expected] = Recipient::encapsulate($public,'archive-A');
            self::assertSame(32,strlen($expected));
            self::assertTrue(hash_equals($expected,Recipient::recover($private,$capsule,'archive-A')));
            self::assertFalse(hash_equals($expected,Recipient::recover($private,$capsule,'archive-B')));
            self::assertFalse(hash_equals($expected,Recipient::recover(file_get_contents("$base/second/private"),$capsule,'archive-A')));
            [$nextCapsule,$nextKey] = Recipient::encapsulate($public,'archive-A');
            self::assertFalse(hash_equals($capsule,$nextCapsule));
            self::assertFalse(hash_equals($expected,$nextKey));
        } finally {
            umask($mask);
            foreach (['first','second'] as $name) {
                foreach (['public','private'] as $part) {
                    if (is_file("$base/$name/$part")) {
                        unlink("$base/$name/$part");
                    }
                }
                if (is_dir("$base/$name")) {
                    rmdir("$base/$name");
                }
            }
            rmdir($base);
        }
    }
}
