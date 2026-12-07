<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Crypto\Envelope;
use CCS\Crypto\KeyStore;
use CCS\Crypto\WrapBudget;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class KeyStoreIntegrityTest extends TestCase
{
    private string $dir;
    private KeyStore $keys;
    private array $root;
    private array $ring;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ccs-key-fixture-'.bin2hex(random_bytes(12));
        $this->keys = new KeyStore($this->dir);
        $this->keys->initialize(false);
        $this->root = json_decode(file_get_contents("$this->dir/root"),true,flags:JSON_THROW_ON_ERROR);
        $this->ring = json_decode(file_get_contents("$this->dir/ring"),true,flags:JSON_THROW_ON_ERROR);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    private function rejectsWithoutWriting(string $message): void
    {
        $files = ["$this->dir/root","$this->dir/ring"];
        $digest = static fn(string $path) => is_file($path) ? hash_file('sha256',$path) : null;
        $before = array_map($digest,$files);
        try {
            $this->keys->load();
            self::fail('Accepted invalid key store.');
        } catch (RuntimeException $error) {
            self::assertSame($message,$error->getMessage());
        }
        self::assertSame($before,array_map($digest,$files));
    }

    public function testRootAccountingAndPairingMustBeIntact(): void
    {
        foreach ([['spent',-1],['spent',WrapBudget::LIMIT+1],['spent',null],['current',false],
                  ['current',base64_encode('short')],['previous',false]] as [$field,$value]) {
            file_put_contents("$this->dir/root",json_encode(array_replace($this->root,[$field=>$value]),JSON_THROW_ON_ERROR));
            $this->rejectsWithoutWriting('Invalid wrapping root state.');
        }
        foreach ([['previous','short','Invalid root material.'],['current',base64_encode(random_bytes(32)),'Key ring and wrapping root do not match.']] as [$field,$value,$reason]) {
            file_put_contents("$this->dir/root",json_encode(array_replace($this->root,[$field=>$value]),JSON_THROW_ON_ERROR));
            $this->rejectsWithoutWriting($reason);
        }
        unlink("$this->dir/root");
        $this->rejectsWithoutWriting('Key store unavailable.');
    }

    public function testAuthenticatedRingRequiresConsistentFields(): void
    {
        $key = base64_decode($this->root['current'],true);
        $crypto = new Envelope('root',['root'=>$key]);
        $id = hash('sha256',$key);
        $context = "ccs:keyring:v3:$id";
        $baseline = (array)$crypto->open($this->ring,$context);
        foreach ([
            ['wrap',false,'Missing key map.'],['public',['id'=>null],'Invalid key map.'],
            ['active','missing','Invalid authenticated key-ring fields.'],['wrap',['key'=>'value'],'Invalid authenticated key-ring fields.'],
            ['created','yesterday','Invalid authenticated key-ring fields.'],['maxTtl',false,'Invalid authenticated key-ring fields.'],
            ['callback',false,'Invalid authenticated key-ring fields.'],['signingKid',10,'Invalid authenticated key-ring fields.'],
            ['signing',false,'Invalid authenticated key-ring fields.'],['retire',['id'=>'later'],'Invalid verifier retirement.'],
        ] as [$field,$value,$reason]) {
            $record = ['keyringVersion'=>3,'rootId'=>$id]+$crypto->seal(array_replace($baseline,[$field=>$value]),$context);
            file_put_contents("$this->dir/ring",json_encode($record,JSON_THROW_ON_ERROR));
            $this->rejectsWithoutWriting($reason);
        }
        file_put_contents("$this->dir/ring",'null');
        $this->rejectsWithoutWriting('Invalid key ring.');
    }
}
