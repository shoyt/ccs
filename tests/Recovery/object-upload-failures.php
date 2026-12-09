<?php

declare(strict_types=1);

namespace CCS\Recovery {
    function fopen(string $path,string $mode): mixed
    {
        if ($path === 'php://memory' && $GLOBALS['fault'] === 'manifest-open') {return false;}
        $stream = \fopen($path,$mode);
        if (is_resource($stream)) {$GLOBALS['opened'][] = $stream;}
        return $stream;
    }

    function fstat($stream): array|false
    {
        $stat = \fstat($stream);
        if ($GLOBALS['fault'] === 'stat') {return false;}
        $id = get_resource_id($stream);
        if ($GLOBALS['fault'] === 'truncated' && isset($GLOBALS['sized'][$id])) {$stat['size'] = 0;}
        $GLOBALS['sized'][$id] = true;
        return $stat;
    }

    function fwrite($stream,string $bytes): int|false
    {
        return \fwrite($stream,$GLOBALS['fault'] === 'manifest-write' ? substr($bytes,0,1) : $bytes);
    }

    function rewind($stream): bool
    {
        $manifest = stream_get_meta_data($stream)['uri'] === 'php://memory';
        if ($GLOBALS['fault'] === ($manifest ? 'manifest-rewind' : 'source-rewind')) {return false;}
        return \rewind($stream);
    }

    function hash_update_stream(\HashContext $context,$stream): int
    {
        return \hash_update_stream($context,$stream,$GLOBALS['fault'] === 'short-read' ? 1 : -1);
    }
}

namespace {
    use CCS\Recovery\ObjectStore;
    use CCS\Recovery\SignedBundle;

    require dirname(__DIR__,2).'/bootstrap.php';
    $id = '20261208T040000Z-00000000-0000-4000-8000-000000000001';
    $root = sys_get_temp_dir().'/ccs-upload-'.bin2hex(random_bytes(8));
    mkdir("$root/$id",0700,true);
    $parts = [...SignedBundle::BACKUP,SignedBundle::MANIFEST,SignedBundle::SIGNATURE];
    putenv('CCS_S3_ENDPOINT=https://127.0.0.1:1');
    putenv('CCS_S3_BUCKET=ccs-test');
    putenv('CCS_S3_ACCESS_KEY=fixture');
    putenv('CCS_S3_SECRET_KEY=fixture');
    try {
        foreach ($parts as $part) {file_put_contents("$root/$id/$part","local $part");}
        $store = new ObjectStore();
        foreach (['stat','manifest-open','manifest-write','manifest-rewind','truncated','short-read','source-rewind'] as $fault) {
            $opened = [];
            $sized = [];
            try {
                $store->upload($root,$id);
                throw new \LogicException("Unexpected upload during $fault.");
            } catch (\RuntimeException $failure) {
                $reason = str_starts_with($fault,'manifest-') ? 'Could not prepare backup manifest.' : 'Local backup component unavailable.';
                if ($failure->getMessage() !== $reason) {throw $failure;}
            }
            foreach ($opened as $handle) {
                if (is_resource($handle)) {throw new \RuntimeException("Leaked component handle during $fault.");}
            }
            foreach ($parts as $part) {
                if (file_get_contents("$root/$id/$part") !== "local $part") {throw new \RuntimeException('Local archive changed.');}
            }
        }
    } finally {
        foreach ($parts as $part) {if (is_file("$root/$id/$part")) {unlink("$root/$id/$part");}}
        rmdir("$root/$id");
        rmdir($root);
    }
    echo "PASS interrupted upload preparation preserves components and closes streams\n";
}
