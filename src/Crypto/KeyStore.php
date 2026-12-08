<?php

declare(strict_types=1);

namespace CCS\Crypto;

use CCS\Api\Input;
use CCS\Auth\Tokens;
use CCS\Persistence\Database;
use RuntimeException;

final class KeyStore
{
    public function __construct(private string $dir)
    {
    }

    public function initialize(bool $activate = true): void
    {
        if (file_exists($this->dir) || !mkdir($this->dir, 0700)) {
            throw new RuntimeException('Key initialization requires a new directory.');
        }
        $this->newRoot(null);
        $this->writeRing([
            'wrap' => [], 'public' => [], 'callback' => base64_encode(random_bytes(32)),
        ]);
        if ($activate) {
            $this->load();
        }
    }

    private function write(string $name, string $content): void
    {
        DurableFile::write("$this->dir/$name",$content);
    }

    private function newRoot(#[\SensitiveParameter] ?string $previous): void
    {
        $this->write('root',json_encode(['current'=>base64_encode(random_bytes(32)),'previous'=>$previous,'spent'=>0],JSON_THROW_ON_ERROR));
    }

    /** @return array{current:?string,previous:?string,spent:?int} */
    private function rootState(): array
    {
        $raw = file_get_contents("$this->dir/root");
        if ($raw === false) {
            throw new RuntimeException('Root key unavailable.');
        }
        if (!str_starts_with($raw,'{')) {
            return ['current'=>null,'previous'=>$raw,'spent'=>null];
        }
        $state = json_decode($raw,true,flags:JSON_THROW_ON_ERROR);
        if (!is_array($state) || !is_int($state['spent'] ?? null) || $state['spent'] < 0 || $state['spent'] > WrapBudget::LIMIT ||
            !is_string($state['current'] ?? null) || strlen((string)base64_decode($state['current'],true)) !== 32 ||
            (isset($state['previous']) && !is_string($state['previous']))) {
            throw new RuntimeException('Invalid wrapping root state.');
        }
        return ['current'=>$state['current'],'previous'=>is_string($state['previous'] ?? null) ? $state['previous'] : null,'spent'=>$state['spent']];
    }

    /** @param array<mixed> $record
     * @return array{array<array-key,mixed>,string}
     */
    private function openRing(array $record): array
    {
        $state = $this->rootState();
        $version = $record['keyringVersion'] ?? 1;
        if (!in_array($version,[1,2,3],true)) {
            throw new RuntimeException('Unsupported key ring.');
        }
        foreach ([$state['previous'], $state['current']] as $encoded) {
            if (!is_string($encoded)) {
                continue;
            }
            $key = base64_decode($encoded,true);
            if (!is_string($key) || strlen($key) !== 32) {
                throw new RuntimeException('Invalid root material.');
            }
            $id = hash('sha256',$key);
            if ($version === 3 ? $id !== ($record['rootId'] ?? null) : $encoded !== $state['previous']) {
                continue;
            }
            $context = $version === 3 ? "ccs:keyring:v3:$id" : "ccs:keyring:v$version";
            return [(array)(new Envelope('root',['root'=>$key]))->open($record,$context),$encoded];
        }
        throw new RuntimeException('Key ring and wrapping root do not match.');
    }

    /** @param array<array-key,mixed> $ring */
    private function writeRing(array $ring, #[\SensitiveParameter] ?string $oldRoot = null, bool $replace = false): void
    {
        $state = $this->rootState();
        if ($replace || $state['spent'] >= WrapBudget::LIMIT) {
            $this->newRoot($oldRoot);
            $state = $this->rootState();
        }
        $key = $state['current'] === null ? false : base64_decode($state['current'],true);
        if ($key === false || $state['spent'] === null) {
            throw new RuntimeException('Active root reservation unavailable.');
        }
        $id = hash('sha256',$key);
        ++$state['spent'];
        // Retain the root for the last committed ring until the replacement is durable.
        $state['previous'] = $oldRoot === $state['current'] ? null : $oldRoot;
        $this->write('root',json_encode($state,JSON_THROW_ON_ERROR));
        $record = (new Envelope('root',['root'=>$key]))->seal($ring,"ccs:keyring:v3:$id");
        $this->write('ring',json_encode(['keyringVersion'=>3,'rootId'=>$id]+$record,JSON_THROW_ON_ERROR));
    }

    /** @return array{Envelope,Tokens,string,string,int} */
    public function load(bool $force = false, ?Database $budgetReader = null): array
    {
        return $this->readKeys($force, false, budgetReader: $budgetReader);
    }

    public function upgradeSigning(): void
    {
        $this->readKeys(false, true);
    }

    private static function decode(string $value): string
    {
        $bytes = base64_decode($value,true);
        if ($bytes === false || $bytes === '') {
            throw new RuntimeException('Invalid encoded key.');
        }
        return $bytes;
    }

    /** @return array<string,string> */
    private static function keyMap(mixed $map): array
    {
        if (!is_array($map) && !$map instanceof \stdClass) {
            throw new RuntimeException('Missing key map.');
        }
        $keys = [];
        foreach ((array)$map as $id=>$value) {
            if (!is_string($id) || !is_string($value)) {
                throw new RuntimeException('Invalid key map.');
            }
            $keys[$id] = $value;
        }
        return $keys;
    }

    public function prepareRestoredKeys(): void
    {
        $db = \CCS\Runtime::db();
        $target = $db->row('SELECT current_database() AS name');
        if (getenv('CCS_RESTORE_ISOLATED') !== '1' || !is_string($target['name'] ?? null) ||
            !preg_match('/^ccs_restore_[a-z0-9_]+$/D',$target['name'])) {
            throw new RuntimeException('Rekeying restored material requires an isolated restore database.');
        }
        // The database snapshot may predate retirement recorded in the later key-ring snapshot.
        $db->query('UPDATE wrap_usage SET retired=true WHERE NOT retired');
        $this->readKeys(false,true,true);
    }

    /** @return array{Envelope,Tokens,string,string,int} */
    private function readKeys(bool $force, bool $allowUpgrade, bool $restored = false, ?Database $budgetReader = null): array
    {
        if (!is_file("$this->dir/ring") || !is_file("$this->dir/root")) {
            throw new RuntimeException('Key store unavailable.');
        }
        $lock = fopen("$this->dir/lock", 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Key lock unavailable.');
        }
        try {
            $raw = file_get_contents("$this->dir/ring");
            $record = $raw === false ? null : json_decode($raw,true,flags:JSON_THROW_ON_ERROR);
            if (!is_array($record)) {
                throw new RuntimeException('Invalid key ring.');
            }
            $legacy = !array_key_exists('keyringVersion', $record);
            $cutover = ($record['keyringVersion'] ?? 1) !== 3 || $restored;
            if ($cutover && !$allowUpgrade) {
                throw new RuntimeException('Key usage requires a fenced key-ring upgrade.');
            }
            [$ring,$oldRoot] = $this->openRing($record);
            $ring['wrap'] = self::keyMap($ring['wrap'] ?? null);
            $ring['public'] = self::keyMap($ring['public'] ?? null);
            $active = $ring['active'] ?? null;
            $created = $ring['created'] ?? 0;
            $maxTtl = $ring['maxTtl'] ?? 0;
            $signingKid = $ring['signingKid'] ?? null;
            if (($active !== null && (!is_string($active) || !isset($ring['wrap'][$active]))) ||
                ($active === null && $ring['wrap'] !== []) || !is_string($ring['callback'] ?? null) ||
                !is_int($created) || !is_int($maxTtl) ||
                ($signingKid !== null && !is_string($signingKid)) || !is_string($ring['signing'] ?? '')) {
                throw new RuntimeException('Invalid authenticated key-ring fields.');
            }
            $retire = (array) ($ring['retire'] ?? []);
            foreach ($retire as $id=>$deadline) {
                if (!is_string($id) || !is_int($deadline)) {
                    throw new RuntimeException('Invalid verifier retirement.');
                }
            }
            $ttl = (int) (getenv('CCS_TOKEN_TTL') ?: 900);
            $rotation = (int) (getenv('CCS_ROTATE_SECONDS') ?: 2592000);
            if ($rotation < 1 || $ttl < 1) {
                throw new RuntimeException('Invalid rotation interval or lifetime.');
            }
            if ($legacy) {
                $old = base64_decode($ring['signing'] ?? '', true);
                if (!is_string($active) || !is_string($old) || strlen($old) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES || !isset($ring['wrap'][$active])
                    || base64_encode(sodium_crypto_sign_publickey_from_secretkey($old)) !== ($ring['public'][$active] ?? null)) {
                    throw new RuntimeException('Invalid legacy signing key ring.');
                }
                $ring['public'] = [];
                $retire = [];
            }
            $budget = new WrapBudget();
            $rotate = $cutover || $force || $active === null || time() >= $created + $rotation ||
                $budget->nearLimit(hash('sha256',self::decode($ring['wrap'][$active])), $budgetReader);
            if ($rotate) {
                if (is_string($active) && isset($ring['wrap'][$active])) {
                    $budget->retire(hash('sha256',self::decode($ring['wrap'][$active])));
                }
                $ring['active'] = Input::uuid();
                $ring['wrap'][$ring['active']] = base64_encode(random_bytes(32));
                $budget->enroll(hash('sha256',self::decode($ring['wrap'][$ring['active']])));
                $ring['created'] = time();
            }
            $dirty = $legacy || $rotate || $ttl > $maxTtl;
            if ($legacy || $rotate) {
                if ($signingKid !== null) {
                    $retire[$signingKid] = time() + max($ttl, $maxTtl) + 60;
                }
                [$private,$verifier] = MlDsa65::generate();
                $ring['signingKid'] = Input::uuid();
                $ring['signing'] = base64_encode($private);
                $ring['public'][$ring['signingKid']] = base64_encode($verifier);
                $ring['maxTtl'] = $ttl;
            } elseif ($dirty) {
                $ring['maxTtl'] = $ttl;
            }
            foreach ($retire as $id => $deadline) {
                if ($deadline <= time()) {
                    unset($ring['public'][$id], $retire[$id]);
                    $dirty = true;
                }
            }
            $ring['retire'] = $retire;
            if (!is_string($ring['active'] ?? null) || !isset($ring['wrap'][$ring['active']]) ||
                !is_string($ring['signingKid'] ?? null) || !is_string($ring['signing'] ?? null) ||
                !is_int($ring['created'] ?? null)) {
                throw new RuntimeException('Incomplete active key generation.');
            }
            $fingerprint = hash('sha256',self::decode($ring['wrap'][$ring['active']]));
            $result = [
                new Envelope($ring['active'], array_map(self::decode(...), $ring['wrap']),
                    static fn () => $budget->reserve($fingerprint)),
                new Tokens($ring['signingKid'], self::decode($ring['signing']), array_map(self::decode(...), $ring['public']), $ttl),
                self::decode($ring['callback']),
                $ring['active'],
                $ring['created']
            ];
            if ($dirty) {
                $this->writeRing($ring,$oldRoot,$cutover);
            }
            return $result;
        } finally {
            fclose($lock);
        }
    }
}
