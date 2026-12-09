<?php

declare(strict_types=1);

namespace CCS\Tests\Recovery;

use CCS\Api\Input;
use CCS\Api\Problem;
use CCS\Crypto\Envelope;
use CCS\Crypto\KeyStore;
use CCS\Crypto\WrapBudget;
use CCS\Runtime;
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

    public function testUnavailableCustodyFilesPreventRotationAndPreserveStoredKeys(): void
    {
        $paths = ["$this->dir/root","$this->dir/ring"];
        $before = array_map(static fn($path)=>hash_file('sha256',$path),$paths);
        foreach (['root'=>'Root key unavailable.','lock'=>'Key lock unavailable.'] as $name=>$reason) {
            $path = "$this->dir/$name";
            chmod($path,0000);
            try {
                @$this->keys->load(true);
                self::fail('Rotated a key store with inaccessible custody files.');
            } catch (RuntimeException $error) {
                self::assertSame($reason,$error->getMessage());
            } finally {
                chmod($path,0600);
            }
            self::assertSame($before,array_map(static fn($path)=>hash_file('sha256',$path),$paths));
        }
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

    public function testInvalidRingShapeIsRejectedBeforeKeyGeneration(): void
    {
        $original = file_get_contents("$this->dir/ring");
        file_put_contents("$this->dir/ring",'null');
        $this->rejectsWithoutWriting('Invalid key ring.');
        file_put_contents("$this->dir/ring",$original);
        self::assertNotEmpty($this->keys->load()[3]);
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
            ['retire',[123],'Invalid verifier retirement.'],['active',false,'Invalid authenticated key-ring fields.'],
            ['public',['verifier'],'Invalid key map.'],
        ] as [$field,$value,$reason]) {
            $record = ['keyringVersion'=>3,'rootId'=>$id]+$crypto->seal(array_replace($baseline,[$field=>$value]),$context);
            file_put_contents("$this->dir/ring",json_encode($record,JSON_THROW_ON_ERROR));
            $this->rejectsWithoutWriting($reason);
        }
        file_put_contents("$this->dir/ring",'null');
        $this->rejectsWithoutWriting('Invalid key ring.');
    }

    public function testInitializedStoreCannotBeReinitializedOrUpgradedFromAnUnknownFormat(): void
    {
        $before = file_get_contents("$this->dir/ring");
        try {
            $this->keys->initialize();
            self::fail('Reinitialized an existing key store.');
        } catch (RuntimeException $error) {
            self::assertSame('Key initialization requires a new directory.', $error->getMessage());
        }
        self::assertSame($before, file_get_contents("$this->dir/ring"));
        $future = array_replace($this->ring, ['keyringVersion'=>4]);
        $encoded = json_encode($future, JSON_THROW_ON_ERROR);
        file_put_contents("$this->dir/ring", $encoded);
        try {
            $this->keys->upgradeSigning();
            self::fail('Replaced an unknown ring format.');
        } catch (RuntimeException $error) {
            self::assertSame('Unsupported key ring.', $error->getMessage());
        }
        self::assertSame($encoded, file_get_contents("$this->dir/ring"));
        self::assertSame($this->root, json_decode(file_get_contents("$this->dir/root"), true, flags:JSON_THROW_ON_ERROR));
    }

    public function testInvalidRotationSettingsAndEncodedKeysPreserveTheActiveGeneration(): void
    {
        $this->keys->load();
        foreach (['CCS_TOKEN_TTL','CCS_ROTATE_SECONDS'] as $setting) {
            $previous = getenv($setting);
            try {
                putenv("$setting=-1");
                $this->rejectsWithoutWriting('Invalid rotation interval or lifetime.');
            } finally {
                putenv($previous === false ? $setting : "$setting=$previous");
            }
        }
        $state = json_decode(file_get_contents("$this->dir/root"), true, flags:JSON_THROW_ON_ERROR);
        $record = json_decode(file_get_contents("$this->dir/ring"), true, flags:JSON_THROW_ON_ERROR);
        $context = 'ccs:keyring:v3:'.$record['rootId'];
        $envelope = new Envelope('root', ['root'=>base64_decode($state['current'], true)]);
        $ring = $envelope->open($record, $context);
        foreach (['signingKid','signing'] as $field) {
            $incomplete = clone $ring;
            unset($incomplete->{$field});
            $modified = ['keyringVersion'=>3,'rootId'=>$record['rootId']]+$envelope->seal($incomplete, $context);
            file_put_contents("$this->dir/ring", json_encode($modified, JSON_THROW_ON_ERROR));
            $this->rejectsWithoutWriting('Incomplete active key generation.');
        }
        foreach (['','!'] as $invalid) {
            $ring->wrap->{$ring->active} = $invalid;
            $modified = ['keyringVersion'=>3,'rootId'=>$record['rootId']]+$envelope->seal($ring, $context);
            file_put_contents("$this->dir/ring", json_encode($modified, JSON_THROW_ON_ERROR));
            $this->rejectsWithoutWriting('Invalid encoded key.');
        }
    }

    public function testRestoreFlagAloneCannotRetireKeysOnTheOrdinaryTestDatabase(): void
    {
        $db = Runtime::db();
        self::assertSame('ccs_test', $db->row('SELECT current_database() AS name')['name']);
        $this->keys->load();
        $before = file_get_contents("$this->dir/ring");
        $active = $db->row('SELECT count(*) AS n FROM wrap_usage WHERE NOT retired')['n'];
        self::assertGreaterThan(0, $active);
        $previous = getenv('CCS_RESTORE_ISOLATED');
        try {
            foreach (['0','1'] as $flag) {
                putenv("CCS_RESTORE_ISOLATED=$flag");
                try {
                    $this->keys->prepareRestoredKeys();
                    self::fail('Rekeyed outside a restore database.');
                } catch (RuntimeException $error) {
                    self::assertSame('Rekeying restored material requires an isolated restore database.', $error->getMessage());
                }
                self::assertSame($before, file_get_contents("$this->dir/ring"));
                self::assertSame($active, $db->row('SELECT count(*) AS n FROM wrap_usage WHERE NOT retired')['n']);
            }
        } finally {
            putenv($previous === false ? 'CCS_RESTORE_ISOLATED' : "CCS_RESTORE_ISOLATED=$previous");
        }
    }

    public function testVerifierRetirementPreservesTheActiveSignerAcrossRestart(): void
    {
        $previous = getenv('CCS_TOKEN_TTL');
        try {
            putenv('CCS_TOKEN_TTL=120');
            [, $original] = $this->keys->load();
            $identity = ['appId'=>Input::uuid(),'credentialId'=>Input::uuid(),'type'=>'owner','sub'=>Input::uuid()];
            $issued = time();
            $oldToken = $original->issue($identity,$issued);
            putenv('CCS_TOKEN_TTL=240');
            [, $extended] = $this->keys->load();
            self::assertSame(240,$extended->ttl);
            $oldHeader = explode('.',$oldToken)[0];
            $oldKid = json_decode(sodium_base642bin($oldHeader,SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),true,flags:JSON_THROW_ON_ERROR)['kid'];
            $start = time();
            [, $rotated] = $this->keys->load(true);
            self::assertSame($identity['sub'],$rotated->verify($oldToken,$issued)['sub']);
            $newToken = $rotated->issue($identity,$issued);
            $key = base64_decode($this->root['current'],true);
            $crypto = new Envelope('root',['root'=>$key]);
            $record = json_decode(file_get_contents("$this->dir/ring"),true,flags:JSON_THROW_ON_ERROR);
            $context = 'ccs:keyring:v3:'.$record['rootId'];
            $ring = $crypto->open($record,$context);
            self::assertSame(240,$ring->maxTtl);
            self::assertGreaterThanOrEqual($start+240+60,$ring->retire->{$oldKid});
            self::assertLessThanOrEqual(time()+240+60,$ring->retire->{$oldKid});
            // Reopen an authenticated fixture representing a retirement deadline already reached.
            $ring->retire->{$oldKid} = $issued-1;
            $updated = ['keyringVersion'=>3,'rootId'=>$record['rootId']]+$crypto->seal($ring,$context);
            file_put_contents("$this->dir/ring",json_encode($updated,JSON_THROW_ON_ERROR));
            [, $restarted] = (new KeyStore($this->dir))->load();
            self::assertSame($identity['sub'],$restarted->verify($newToken,$issued)['sub']);
            $saved = json_decode(file_get_contents("$this->dir/ring"),true,flags:JSON_THROW_ON_ERROR);
            $pruned = $crypto->open($saved,$context);
            self::assertArrayNotHasKey($oldKid,(array)$pruned->public);
            self::assertArrayNotHasKey($oldKid,(array)$pruned->retire);
            $this->expectException(Problem::class);
            $restarted->verify($oldToken,$issued);
        } finally {
            putenv($previous === false ? 'CCS_TOKEN_TTL' : 'CCS_TOKEN_TTL='.$previous);
        }
    }
}
