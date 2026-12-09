<?php
declare(strict_types=1);

// Process-local doubles model provider and I/O failures at the consumer boundary.
namespace CCS\Recovery {
    function unpack(string $format,string $bytes): array|false
    {
        return $GLOBALS['fault'] === 'frame-length' ? false : \unpack($format,$bytes);
    }

    function sodium_crypto_kem_mlkem768_enc(string $key): array
    {
        [$capsule,$shared] = \sodium_crypto_kem_mlkem768_enc($key);
        return match ($GLOBALS['fault']) {
            'capsule'=>[false,$shared], 'shared'=>[$capsule,false], default=>[$capsule,$shared],
        };
    }

    function sodium_crypto_secretstream_xchacha20poly1305_init_push(string $key): array
    {
        [$state,$header] = \sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        return match ($GLOBALS['fault']) {
            'state'=>[false,$header], 'header'=>[$state,false], default=>[$state,$header],
        };
    }

    function sodium_crypto_secretstream_xchacha20poly1305_pull(string &$state,string $bytes,string $aad): array|false
    {
        $frame = \sodium_crypto_secretstream_xchacha20poly1305_pull($state,$bytes,$aad);
        if ($frame === false) {return false;}
        return match ($GLOBALS['fault']) {
            'plaintext'=>[false,$frame[1]], 'tag'=>[$frame[0],false], default=>$frame,
        };
    }
}

namespace CCS\Crypto {
    function file_get_contents(string $path): string|false
    {
        $bytes = \file_get_contents($path);
        if ($GLOBALS['fault'] === 'legacy-root' && basename($path) === 'root') {
            // A restored legacy root has no reservation counters. Even a well-formed
            // 32-byte key cannot authorize initialization of a new encrypted ring.
            return json_decode($bytes,true,flags:JSON_THROW_ON_ERROR)['current'];
        }
        return $bytes;
    }

    function openssl_pkey_get_details(\OpenSSLAsymmetricKey $key): array|false
    {
        return $GLOBALS['fault'] === 'public-details' ? ['key'=>false] : \openssl_pkey_get_details($key);
    }

    function stream_get_contents($stream): string|false
    {
        $bytes = \stream_get_contents($stream);
        return $GLOBALS['fault'] === 'key-read' ? false : $bytes;
    }

    function proc_close($process): int
    {
        $exit = \proc_close($process);
        return $GLOBALS['fault'] === 'key-exit' ? 1 : $exit;
    }

    function openssl_encrypt(string $plain,string $algo,string $key,int $flags,string $iv,?string &$tag,string $aad,int $length): string|false
    {
        if ($GLOBALS['fault'] === 'encrypt') {return false;}
        return \openssl_encrypt($plain,$algo,$key,$flags,$iv,$tag,$aad,$length);
    }

    function openssl_decrypt(string $cipher,string $algo,string $key,int $flags,string $iv,string $tag,string $aad): string|false
    {
        $plain = \openssl_decrypt($cipher,$algo,$key,$flags,$iv,$tag,$aad);
        // Corrupt only the provider's readback of the replacement wrap during rewrap.
        if ($plain !== false && $GLOBALS['fault'] === 'readback' && ++$GLOBALS['decryptions'] === 2) {
            $plain[0] = ~$plain[0];
        }
        return $plain;
    }
}

namespace {
    use CCS\Crypto\Envelope;
    use CCS\Crypto\KeyStore;
    use CCS\Crypto\MlDsa65;
    use CCS\Recovery\Archive;
    use CCS\Recovery\Recipient;

    require dirname(__DIR__,2).'/bootstrap.php';
    $fault = null;
    function expectFault(string $mode,string $message,callable $operation): void
    {
        $GLOBALS['fault'] = $mode;
        try {
            $operation();
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== $message) {throw $error;}
            return;
        } finally {
            $GLOBALS['fault'] = null;
        }
        throw new LogicException("Unexpected success for $mode.");
    }

    $pair = sodium_crypto_kem_mlkem768_keypair();
    $public = base64_encode(sodium_crypto_kem_mlkem768_publickey($pair));
    $private = base64_encode(sodium_crypto_kem_mlkem768_secretkey($pair));
    foreach (['capsule','shared'] as $mode) {
        expectFault($mode,'Backup encapsulation failed.',fn()=>Recipient::encapsulate($public,'fixture'));
    }
    [$capsule,$key] = Recipient::encapsulate($public,'fixture');
    if (Recipient::recover($private,$capsule,'fixture') !== $key) {throw new LogicException('Recipient retry failed.');}
    $source = tmpfile();
    $cipher = tmpfile();
    $plain = tmpfile();
    fwrite($source,'fixture payload');
    rewind($source);
    foreach (['header','state'] as $mode) {
        expectFault($mode,'Backup encryption unavailable.',fn()=>Archive::seal($source,$cipher,$key,'fixture'));
        if (ftell($cipher) !== 0) {throw new LogicException('Wrote an invalid archive header.');}
    }
    Archive::seal($source,$cipher,$key,'fixture');
    rewind($cipher);
    expectFault('frame-length','Invalid backup frame.',fn()=>Archive::open($cipher,$plain,$key,'fixture'));
    if (ftell($plain) !== 0) {throw new LogicException('Released data without a frame length.');}
    foreach (['plaintext','tag'] as $mode) {
        rewind($cipher);
        expectFault($mode,'Invalid authenticated frame.',fn()=>Archive::open($cipher,$plain,$key,'fixture'));
        if (ftell($plain) !== 0) {throw new LogicException('Released an invalid frame.');}
    }
    rewind($cipher);
    Archive::open($cipher,$plain,$key,'fixture');
    rewind($plain);
    if (stream_get_contents($plain) !== 'fixture payload') {throw new LogicException('Archive retry failed.');}

    foreach (['key-exit','key-read'] as $mode) {
        expectFault($mode,'Signing key generation failed.',MlDsa65::generate(...));
    }
    expectFault('public-details','Incorrect signing key algorithm.',MlDsa65::generate(...));
    [$privatePem,$publicPem] = MlDsa65::generate();
    $signature = MlDsa65::sign('fixture',MlDsa65::privateKey($privatePem));
    if (openssl_verify('fixture',$signature,$publicPem,0) !== 1) {throw new LogicException('Signing retry failed.');}

    $dir = sys_get_temp_dir().'/ccs-root-fixture-'.bin2hex(random_bytes(12));
    try {
        $store = new KeyStore($dir);
        expectFault('legacy-root','Active root reservation unavailable.',fn()=>$store->initialize(false));
        $root = json_decode(file_get_contents("$dir/root"),true,flags:JSON_THROW_ON_ERROR);
        if (file_exists("$dir/ring") || $root['spent'] !== 0) {throw new LogicException('Published unreserved ring.');}
    } finally {
        if (is_file("$dir/root")) {unlink("$dir/root");}
        if (is_file("$dir/ring")) {unlink("$dir/ring");}
        if (is_dir($dir)) {rmdir($dir);}
    }

    $keys = ['original'=>random_bytes(32),'replacement'=>random_bytes(32)];
    $first = new Envelope('original',$keys);
    $next = new Envelope('replacement',$keys);
    expectFault('encrypt','Encryption failed.',fn()=>$first->seal('payload','fixture'));
    $record = $first->seal('payload','fixture');
    $decryptions = 0;
    expectFault('readback','Key verification failed.',fn()=>$next->rewrap($record,'fixture'));
    $updated = $next->rewrap($record,'fixture');
    if ($updated['wrap']['kid'] !== 'replacement' || $record['data'] !== $updated['data'] ||
        $first->open($record,'fixture') !== 'payload' || $next->open($updated,'fixture') !== 'payload') {
        throw new LogicException('Envelope retry failed.');
    }
    echo "PASS provider result validation and clean retry\n";
}
