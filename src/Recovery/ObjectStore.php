<?php

declare(strict_types=1);

namespace CCS\Recovery;

use CCS\Runtime;
use RuntimeException;

final class ObjectStore
{
    private string $base;
    private string $region;

    public function __construct()
    {
        $this->base = rtrim(getenv('CCS_S3_ENDPOINT') ?: '', '/');
        $bucket = getenv('CCS_S3_BUCKET') ?: '';
        if (!str_starts_with($this->base, 'https://') || !preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D', $bucket)) {
            throw new RuntimeException('An HTTPS S3 endpoint and bucket are required.');
        }
        $this->base .= '/' . $bucket;
        $this->region = getenv('CCS_S3_REGION') ?: 'us-east-1';
    }

    /**
     * @param 'GET'|'PUT'|'DELETE' $method
     * @param resource|null $stream
     */
    private function request(string $method, string $path, $stream = null): string
    {
        $curl = curl_init($this->base . '/' . $path);
        $opts = [
            CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_AWS_SIGV4=>'aws:amz:'.$this->region.':s3',
            CURLOPT_USERPWD=>Runtime::secret('CCS_S3_ACCESS_KEY').':'.Runtime::secret('CCS_S3_SECRET_KEY'),
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>3600,
        ];
        curl_setopt_array($curl, $opts);
        if ($ca = getenv('CCS_S3_CA_FILE')) {
            curl_setopt($curl, CURLOPT_CAINFO, $ca);
        }
        if ($method === 'PUT') {
            if ($stream === null) {
                throw new RuntimeException('Local backup component unavailable.');
            }
            $hash = hash_init('sha256');
            $size = fstat($stream)['size'] ?? 0;
            if ($size <= 0 || hash_update_stream($hash, $stream) !== $size || !rewind($stream)) {
                throw new RuntimeException('Local backup component unavailable.');
            }
            curl_setopt_array($curl, [CURLOPT_UPLOAD=>true,CURLOPT_INFILE=>$stream,CURLOPT_INFILESIZE=>$size,
                CURLOPT_HTTPHEADER=>['x-amz-content-sha256: ' . hash_final($hash)]]);
        } elseif ($method === 'GET' && $stream) {
            curl_setopt($curl, CURLOPT_FILE, $stream);
        }
        $body = curl_exec($curl);
        $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if ($body === false || $code < 200 || $code >= 300) {
            throw new RuntimeException('S3 request failed with status ' . $code);
        }
        return is_string($body) ? $body : '';
    }

    public function upload(string $directory, string $id): void
    {
        self::checkId($id);
        $streams = [];
        try {
            // Open every local part before the first remote write. Retain the same handles through upload.
            foreach ([...SignedBundle::BACKUP,SignedBundle::MANIFEST,SignedBundle::SIGNATURE] as $part) {
                $file = @fopen("$directory/$id/$part", 'rb');
                if ($file === false) {
                    throw new RuntimeException('Local backup component unavailable.');
                }
                $streams[$part] = $file;
                $stat = fstat($file);
                if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] <= 0) {
                    throw new RuntimeException('Local backup component unavailable.');
                }
            }
            $manifest = fopen('php://memory', 'w+b');
            if ($manifest === false) {
                throw new RuntimeException('Could not prepare backup manifest.');
            }
            $streams['complete.json'] = $manifest;
            $body = json_encode(['backupId'=>$id,'format'=>2], JSON_THROW_ON_ERROR);
            if (fwrite($manifest, $body) !== strlen($body) || !rewind($manifest)) {
                throw new RuntimeException('Could not prepare backup manifest.');
            }
            foreach ($streams as $part=>$stream) {
                $this->request('PUT', "ccs/$id/$part", $stream);
            }
        } finally {
            foreach ($streams as $stream) {
                fclose($stream);
            }
        }
    }

    public function fetch(string $directory, string $id): void
    {
        self::checkId($id);
        $manifest = json_decode($this->request('GET', "ccs/$id/complete.json"), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || ($manifest['backupId'] ?? '') !== $id || !in_array($manifest['format'] ?? 0,[1,2],true)) {
            throw new RuntimeException('Invalid S3 manifest.');
        }
        $stage = "$directory/.download-$id-" . bin2hex(random_bytes(4));
        if (!mkdir($stage, 0700)) {
            throw new RuntimeException('Could not stage S3 restore.');
        }
        $parts = SignedBundle::BACKUP;
        if ($manifest['format'] === 2) {
            array_push($parts,SignedBundle::MANIFEST,SignedBundle::SIGNATURE);
        }
        try {
            foreach ($parts as $part) {
                $file = fopen("$stage/$part",'xb');
                if (!$file) {
                    throw new RuntimeException('Could not create restore component.');
                }
                try {
                    $this->request('GET', "ccs/$id/$part", $file);
                } finally {
                    fclose($file);
                }
            }
            if (!rename($stage, "$directory/$id")) {
                throw new RuntimeException('Could not publish downloaded backup.');
            }
        } finally {
            if (is_dir($stage)) {
                foreach ($parts as $part) {
                    if (is_file("$stage/$part")) {
                        unlink("$stage/$part");
                    }
                }
                rmdir($stage);
            }
        }
    }

    public function remove(string $id): void
    {
        self::checkId($id);
        foreach (['complete.json',...SignedBundle::BACKUP,SignedBundle::MANIFEST,SignedBundle::SIGNATURE] as $part) {
            $this->request('DELETE', "ccs/$id/$part");
        }
    }

    public static function checkId(string $id): void
    {
        if (!preg_match('/^\d{8}T\d{6}Z-[a-f0-9-]{36}$/D', $id)) {
            throw new RuntimeException('Invalid backup identity.');
        }
    }
}
