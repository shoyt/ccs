<?php

declare(strict_types=1);

namespace CCS\Crypto;

use RuntimeException;

final class ManifestSignature
{
    /** @param list<string> $args */
    private static function cms(array $args): string
    {
        $p = proc_open(['/usr/bin/openssl','cms',...$args],
            [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
        if (!is_resource($p)) {
            throw new RuntimeException('CMS provider unavailable.');
        }
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($p) !== 0 || $out === false) {
            throw new RuntimeException('CMS signature or certificate rejected.');
        }
        return $out;
    }

    public static function sign(string $manifest, string $certificate, string $key, string $output): void
    {
        $passphrase = getenv('CCS_SIGNER_PASSPHRASE_FILE');
        $unlock = $passphrase === false || $passphrase === '' ? [] : ['-passin','file:'.$passphrase];
        $signature = self::cms(['-sign','-binary','-in',$manifest,'-signer',$certificate,'-inkey',$key,
            ...$unlock,'-md','sha512','-nocerts','-nosmimecap','-outform','DER']);
        DurableFile::write($output,$signature);
        self::verify($manifest,$output,$certificate);
    }

    public static function verify(string $manifest, string $signature, string $certificate): void
    {
        foreach ([$manifest=>65536,$signature=>16384,$certificate=>32768] as $file=>$limit) {
            if (!is_file($file) || is_link($file) || filesize($file) < 1 || filesize($file) > $limit) {
                throw new RuntimeException('Missing or oversized signed artifact.');
            }
        }
        $pem = file_get_contents($certificate);
        if ($pem === false) {
            throw new RuntimeException('Cannot read pinned certificate.');
        }
        $cert = openssl_x509_read($pem);
        $key = $cert ? openssl_pkey_get_public($cert) : false;
        $public = $key ? (openssl_pkey_get_details($key)['key'] ?? null) : null;
        if (!is_string($public) || substr_count($pem,'-----BEGIN CERTIFICATE-----') !== 1 ||
            !MlDsa65::validPublicKey($public)) {
            throw new RuntimeException('Invalid pinned ML-DSA-65 certificate.');
        }
        $der = ['-inform','DER','-in',$signature];
        if (self::cms(['-cmsout',...$der,'-outform','DER']) !== file_get_contents($signature)) {
            throw new RuntimeException('Noncanonical CMS encoding.');
        }
        $profile = self::cms(['-cmsout',...$der,'-print']);
        preg_match_all('/^\s*algorithm: ([^\n]+)$/m',$profile,$algorithms);
        preg_match_all('/^\s*object: ([^\n]+)$/m',$profile,$attributes);
        if ($algorithms[1] !== ['sha512 (2.16.840.1.101.3.4.2.3)','sha512 (2.16.840.1.101.3.4.2.3)',
                'ML-DSA-65 (2.16.840.1.101.3.4.3.18)'] ||
            $attributes[1] !== ['contentType (1.2.840.113549.1.9.3)','signingTime (1.2.840.113549.1.9.5)',
                'messageDigest (1.2.840.113549.1.9.4)'] ||
            substr_count($profile,'parameter: <ABSENT>') !== 3 ||
            !preg_match('/eContentType: pkcs7-data \(1\.2\.840\.113549\.1\.7\.1\)\s+eContent: <ABSENT>\s+certificates:\s+<ABSENT>\s+crls:\s+<ABSENT>/',$profile) ||
            !preg_match('/unsignedAttrs:\s+<ABSENT>\s*$/D',$profile)) {
            throw new RuntimeException('Unsupported CMS profile.');
        }
        self::cms(['-verify','-binary',...$der,'-content',$manifest,'-nointern','-certfile',$certificate,
            '-CAfile',$certificate,'-no-CApath','-no-CAstore','-partial_chain','-verify_retcode','-out','/dev/null']);
    }
}
