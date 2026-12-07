<?php

declare(strict_types=1);

namespace CCS\Recovery;

use CCS\Configuration\DocumentJson;
use CCS\Crypto\DurableFile;
use CCS\Crypto\ManifestSignature;
use RuntimeException;

final class SignedBundle
{
    public const BACKUP = ['database','keys','recipient'];
    public const RELEASE = ['source.bundle','installer.ps1','images.tar','sbom.json','cbom.json','provenance.json',
        'migration.tar','recovery.tar','qualification.json'];
    public const MANIFEST = 'manifest.json';
    public const SIGNATURE = 'manifest.cms';

    /** Copy into a new directory under an operator-controlled parent before verification and use. */
    public static function copy(string $source, string $destination, string $role, ?string $certificate, bool $legacy = false): void
    {
        $names = match ($role) {'backup'=>self::BACKUP,'release'=>self::RELEASE,default=>throw new RuntimeException('Unknown signing role.')};
        if ($legacy && $role === 'backup' && !file_exists("$source/recipient")) {
            $names = ['database','keys'];
        } elseif (!$legacy) {
            $names = [self::MANIFEST,self::SIGNATURE,...$names];
        }
        if (is_link($source) || !is_dir($source) || array_diff(scandir($source),['.','..',...$names]) ||
            !mkdir($destination,0700)) {
            throw new RuntimeException('Unexpected artifact or unavailable private destination.');
        }
        try {
            $sizes = null;
            foreach ($names as $name) {
                $file = "$source/$name";
                $entry = $sizes[$name] ?? null;
                $limit = match ($name) {
                    self::MANIFEST=>65536,self::SIGNATURE=>16384,
                    default=>$sizes === null ? PHP_INT_MAX-1 : (is_array($entry) ? ($entry['bytes'] ?? null) : null)
                };
                if (!is_int($limit) || $limit <= 0 || $limit >= PHP_INT_MAX || is_link($file) || !is_file($file) ||
                    filesize($file) > $limit) {
                    throw new RuntimeException('Artifact copy failed.');
                }
                $in = fopen($file,'rb');
                if (!$in) {
                    throw new RuntimeException('Artifact unavailable.');
                }
                try {
                    $out = fopen("$destination/$name",'xb');
                    if (!$out) {
                        throw new RuntimeException('Cannot stage artifact.');
                    }
                    try {
                        $copied = stream_copy_to_stream($in,$out,$limit+1);
                        if ($copied === false || $copied > $limit || ($sizes !== null && $copied !== $limit)) {
                            throw new RuntimeException('Artifact length changed.');
                        }
                    } finally {
                        fclose($out);
                    }
                } finally {
                    fclose($in);
                }
                if ($name === self::SIGNATURE) {
                    ManifestSignature::verify("$destination/manifest.json","$destination/manifest.cms",
                        $certificate ?? throw new RuntimeException('Missing signing trust.'));
                    $sizes = self::readManifest($destination)['files'] ?? null;
                    if (!is_array($sizes)) {
                        throw new RuntimeException('Missing signed file inventory.');
                    }
                }
            }
        } catch (\Throwable $error) {
            self::discard($destination);
            throw $error;
        }
    }

    public static function discard(string $privateDir): void
    {
        foreach ([...self::BACKUP,...self::RELEASE,self::MANIFEST,self::SIGNATURE] as $name) {
            if (is_file("$privateDir/$name")) {
                unlink("$privateDir/$name");
            }
        }
        rmdir($privateDir);
    }

    /** @return array<string,array{bytes:int,sha512:string}> */
    private static function files(string $dir, string $role): array
    {
        if (is_link($dir) || !is_dir($dir)) {
            throw new RuntimeException('Invalid bundle directory.');
        }
        $names = match ($role) {'backup'=>self::BACKUP,'release'=>self::RELEASE,default=>throw new RuntimeException('Unknown signing role.')};
        $entries = array_diff(scandir($dir),['.','..',self::MANIFEST,self::SIGNATURE]);
        if (array_diff($entries,$names) || array_diff($names,$entries)) {
            throw new RuntimeException('Unexpected or missing bundle file.');
        }
        $files = [];
        foreach ($names as $name) {
            $path = "$dir/$name";
            if (is_link($path) || !is_file($path) || ($size=filesize($path)) === false || $size < 1 ||
                ($hash=hash_file('sha512',$path)) === false) {
                throw new RuntimeException('Invalid bundle component.');
            }
            $files[$name] = ['bytes'=>$size,'sha512'=>$hash];
        }
        return $files;
    }

    /** @param array<array-key,mixed> $info */
    private static function metadata(string $role, array $info): string
    {
        if ($role === 'backup') {
            if (array_keys($info) !== ['backupId','schema','recipientSha256','encryption'] ||
                $info['schema'] !== '010_wrap_usage' || $info['encryption'] !== 'ML-KEM-768/HKDF-SHA256/XChaCha20-Poly1305' ||
                !is_string($info['recipientSha256']) || !is_string($info['backupId']) ||
                !preg_match('/^[a-f0-9]{64}$/D',$info['recipientSha256'])) {
                throw new RuntimeException('Invalid backup manifest metadata.');
            }
            ObjectStore::checkId($info['backupId']);
            return $info['backupId'];
        } elseif ($role === 'release') {
            if (array_keys($info) !== ['version','sourceCommit','platform','images'] || $info['platform'] !== 'linux/amd64' ||
                !is_string($info['version']) || !is_string($info['sourceCommit']) || !is_array($info['images']) ||
                !preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.-]+)?$/D',$info['version']) ||
                !preg_match('/^[0-9a-f]{40}$/D',$info['sourceCommit']) ||
                array_keys($info['images']) !== ['application','postgres','rabbitmq']) {
                throw new RuntimeException('Invalid release manifest metadata.');
            }
            foreach ($info['images'] as $digest) {
                if (!is_string($digest) || !preg_match('/^sha256:[0-9a-f]{64}$/D',$digest)) {
                    throw new RuntimeException('Invalid release image digest.');
                }
            }
            return $info['version'];
        } else {
            throw new RuntimeException('Unknown signing role.');
        }
    }

    /** @param array<array-key,mixed> $info */
    public static function sign(string $dir, string $role, string $scope, int $sequence, array $info, string $cert, string $key): void
    {
        if ($sequence < 1 || !preg_match('/^[a-z0-9][a-z0-9.-]{0,63}$/D',$scope) ||
            file_exists("$dir/manifest.json") || file_exists("$dir/manifest.cms")) {
            throw new RuntimeException('Use a fresh bundle and a valid signing scope and sequence.');
        }
        self::metadata($role,$info);
        if ($role === 'release' && is_string($info['version']) && !str_contains($info['version'],'-')) {
            $reports = getenv('CCS_QUALIFICATION_REPORTS');
            if (!$reports || !is_dir($reports)) {
                throw new RuntimeException('Stable signing requires the reviewed qualification reports.');
            }
            ReleaseQualification::verify("$dir/qualification.json",$info,$reports);
        }
        $manifest = ['format'=>1,'product'=>'CCS','role'=>$role,'scope'=>$scope,'sequence'=>$sequence,
            'createdUtc'=>gmdate('Y-m-d\TH:i:s\Z'),'metadata'=>$info,'files'=>self::files($dir,$role)];
        DurableFile::write("$dir/manifest.json",json_encode($manifest,JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        ManifestSignature::sign("$dir/manifest.json",$cert,$key,"$dir/manifest.cms");
    }

    /** @return array<array-key,mixed> */
    private static function readManifest(string $dir): array
    {
        $bytes = file_get_contents("$dir/manifest.json");
        if ($bytes === false) {
            throw new RuntimeException('Cannot read manifest.');
        }
        DocumentJson::decode($bytes,16,uniqueMembers:true);
        $m = json_decode($bytes,true,16,JSON_THROW_ON_ERROR);
        if (!is_array($m)) {
            throw new RuntimeException('Invalid manifest.');
        }
        return $m;
    }

    /** @return array{role:string,scope:string,sequence:int,manifestSha512:string,artifact:string} */
    public static function inspect(string $dir, string $role, string $scope, string $cert): array
    {
        ManifestSignature::verify("$dir/manifest.json","$dir/manifest.cms",$cert);
        $m = self::readManifest($dir);
        if (array_keys($m) !== ['format','product','role','scope','sequence','createdUtc','metadata','files'] ||
            $m['format'] !== 1 || $m['product'] !== 'CCS' || $m['role'] !== $role || $m['scope'] !== $scope ||
            !is_int($m['sequence']) || $m['sequence'] < 1 || !is_string($m['createdUtc']) || !is_array($m['metadata']) ||
            !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D',$m['createdUtc'])) {
            throw new RuntimeException('Signed manifest scope or format mismatch.');
        }
        $artifact = self::metadata($role,$m['metadata']);
        if ($m['files'] !== self::files($dir,$role)) {
            throw new RuntimeException('Signed payload size or hash mismatch.');
        }
        if ($role === 'release' && !str_contains($artifact,'-')) {
            ReleaseQualification::verify("$dir/qualification.json",$m['metadata']);
        }
        $hash = hash_file('sha512',"$dir/manifest.json");
        if ($hash === false) {
            throw new RuntimeException('Manifest digest unavailable.');
        }
        return ['role'=>$role,'scope'=>$scope,'sequence'=>$m['sequence'],'manifestSha512'=>$hash,
            'artifact'=>$artifact];
    }

    /** @param array{role:string,scope:string,sequence:int,manifestSha512:string,artifact:string} $identity */
    public static function checkpoint(string $path, array $identity, string $mode): void
    {
        if ($mode === 'verify') {
            if (self::readCheckpoint($path) !== $identity) {
                throw new RuntimeException('Independent checkpoint does not authorize this artifact.');
            }
            return;
        }
        $lock = fopen($path.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) {
            throw new RuntimeException('Independent checkpoint lock unavailable.');
        }
        try {
            if ($mode === 'enroll' && !file_exists($path) && !is_link($path)) {
                DurableFile::write($path,json_encode($identity,JSON_THROW_ON_ERROR));
                return;
            }
            if ($mode !== 'advance') {
                throw new RuntimeException('Trust state already exists or enrollment is required.');
            }
            $old = self::readCheckpoint($path);
            if ($old === $identity) {
                return;
            }
            if (($old['role'] ?? null) !== $identity['role'] || ($old['scope'] ?? null) !== $identity['scope'] ||
                !is_int($old['sequence'] ?? null) || $old['sequence'] >= $identity['sequence']) {
                throw new RuntimeException('Checkpoint rollback, substitution or scope mismatch.');
            }
            DurableFile::write($path,json_encode($identity,JSON_THROW_ON_ERROR));
        } finally {
            fclose($lock);
        }
    }

    /** Verify a separately authorized earlier checkpoint without changing current recovery trust.
     * @param array{role:string,scope:string,sequence:int,manifestSha512:string,artifact:string} $identity
     */
    public static function historicalBackup(string $current, string $historical, array $identity): int
    {
        $latest = self::readCheckpoint($current);
        if ($identity['role'] !== 'backup' || ($latest['role'] ?? null) !== 'backup' ||
            ($latest['scope'] ?? null) !== $identity['scope'] || !is_int($latest['sequence']) ||
            $latest['sequence'] <= $identity['sequence']) {
            throw new RuntimeException('Historical recovery requires a later checkpoint in the same deployment.');
        }
        self::checkpoint($historical,$identity,'verify');
        return $latest['sequence'];
    }

    /** @return array<array-key,mixed> */
    private static function readCheckpoint(string $path): array
    {
        if (!is_file($path) || is_link($path) || filesize($path) > 4096) {
            throw new RuntimeException('Independent checkpoint unavailable.');
        }
        $bytes = file_get_contents($path);
        $checkpoint = $bytes === false ? null : json_decode($bytes,true,8,JSON_THROW_ON_ERROR);
        if (!is_array($checkpoint) || !is_int($checkpoint['sequence'] ?? null) || $checkpoint['sequence'] < 1 ||
            !is_string($checkpoint['artifact'] ?? null) || !is_string($checkpoint['manifestSha512'] ?? null) ||
            !preg_match('/^[a-f0-9]{128}$/D',$checkpoint['manifestSha512'])) {
            throw new RuntimeException('Invalid independent checkpoint.');
        }
        return $checkpoint;
    }
}
