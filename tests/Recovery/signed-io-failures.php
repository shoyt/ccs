<?php

declare(strict_types=1);

// Run by signed-bundles.sh in its private directory with already verified synthetic artifacts.
namespace CCS\Recovery {
    function fopen(string $path, string $mode): mixed
    {
        if (basename($path) === 'source.bundle' && $GLOBALS['failIo'] === "open-$mode") {return false;}
        return \fopen($path,$mode);
    }

    function stream_copy_to_stream($from, $to, int $limit): int|false
    {
        if (basename(stream_get_meta_data($from)['uri']) === 'source.bundle') {
            if ($GLOBALS['failIo'] === 'copy') {return false;}
            if ($GLOBALS['failIo'] === 'short') {return \stream_copy_to_stream($from,$to,1);}
        }
        return \stream_copy_to_stream($from,$to,$limit);
    }

    function file_get_contents(string $path): string|false
    {
        return basename($path) === $GLOBALS['failIo'] ? false : \file_get_contents($path);
    }

    function hash_file(string $algorithm, string $path): string|false
    {
        return 'hash-'.basename($path) === $GLOBALS['failIo'] ? false : \hash_file($algorithm,$path);
    }

    function filesize(string $path): int|false
    {
        return 'size-'.basename($path) === $GLOBALS['failIo'] ? false : \filesize($path);
    }

    function flock($file, int $operation): bool
    {
        return $GLOBALS['failIo'] !== 'lock' && \flock($file,$operation);
    }
}

namespace CCS\Crypto {
    function proc_open(array $command, array $descriptors, &$pipes): mixed
    {
        return $GLOBALS['failIo'] === 'launch' ? false : \proc_open($command,$descriptors,$pipes);
    }

    function stream_get_contents($stream): string|false
    {
        $bytes = \stream_get_contents($stream);
        return $GLOBALS['failIo'] === 'provider-output' ? false : $bytes;
    }

    function file_get_contents(string $path): string|false
    {
        return $GLOBALS['failIo'] === 'certificate-read' && $path === 'release.crt' ? false : \file_get_contents($path);
    }
}

namespace {
    use CCS\Crypto\MlDsa65;
    use CCS\Recovery\SignedBundle;

    require dirname(__DIR__,2).'/bootstrap.php';
    $failIo = null;
    $inspect = static fn() => SignedBundle::inspect('one','release','evaluation','release.crt');
    $copy = static fn() => SignedBundle::copy('one','io-staged','release','release.crt');
    $identity = $inspect();
    $advance = static fn() => SignedBundle::checkpoint('checkpoint',$identity,'advance');
    $checkpoint = file_get_contents('checkpoint');
    foreach ([
        [$copy,'open-rb','Artifact unavailable.'],[$copy,'open-xb','Cannot stage artifact.'],
        [$copy,'copy','Artifact length changed.'],[$copy,'short','Artifact length changed.'],
        [$inspect,'manifest.json','Cannot read manifest.'],[$inspect,'hash-manifest.json','Manifest digest unavailable.'],
        [$inspect,'size-source.bundle','Invalid bundle component.'],[$inspect,'hash-source.bundle','Invalid bundle component.'],
        [$inspect,'launch','CMS provider unavailable.'],[$inspect,'provider-output','CMS signature or certificate rejected.'],
        [$inspect,'certificate-read','Cannot read pinned certificate.'],
        [$advance,'lock','Independent checkpoint lock unavailable.'],[$advance,'checkpoint','Invalid independent checkpoint.'],
        [MlDsa65::generate(...),'launch','Signing key generation unavailable.'],
        [MlDsa65::generate(...),'provider-output','Signing key generation failed.'],
    ] as [$operation,$fault,$message]) {
        $failIo = $fault;
        try {
            $operation();
            throw new \LogicException("Unexpected success during $fault.");
        } catch (\RuntimeException $failure) {
            if ($failure->getMessage() !== $message) {throw $failure;}
        } finally {
            $failIo = null;
        }
        if (file_exists('io-staged') || file_get_contents('checkpoint') !== $checkpoint) {
            throw new \RuntimeException("Published partial data during $fault.");
        }
    }
    $copy();
    $verified = SignedBundle::inspect('io-staged','release','evaluation','release.crt');
    SignedBundle::checkpoint('checkpoint',$verified,'verify');
    SignedBundle::discard('io-staged');
    if ($verified !== $identity) {throw new \RuntimeException('Clean retry changed release identity.');}
    echo "PASS interrupted artifact copies, provider errors and unchanged checkpoint\n";
}
