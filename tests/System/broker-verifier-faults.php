<?php
declare(strict_types=1);

namespace CCS\Messaging {
    function stream_context_get_options($stream): array
    {
        $options = \stream_context_get_options($stream);
        if ($GLOBALS['fault'] === 'options') {unset($options['ssl']);}
        if ($GLOBALS['fault'] === 'peer') {unset($options['ssl']['peer_certificate']);}
        return $options;
    }

    function openssl_x509_export(\OpenSSLCertificate $peer, mixed &$pem): bool
    {
        if ($GLOBALS['fault'] === 'export') {return false;}
        $result = \openssl_x509_export($peer,$pem);
        if ($GLOBALS['fault'] === 'missing-pem') {$pem = null;}
        return $result;
    }

    function proc_open(array $cmd,array $descriptors,?array &$pipes): mixed
    {
        if ($GLOBALS['fault'] === 'subprocess') {return false;}
        return \proc_open($cmd,$descriptors,$pipes);
    }

    function fwrite($stream,string $data): int|false
    {
        if ($GLOBALS['fault'] === 'short-write') {return \fwrite($stream,substr($data,0,10));}
        if (str_starts_with($data,"STOMP\n")) {
            if ($GLOBALS['fault'] === 'unwritable') {return false;}
            if ($GLOBALS['fault'] === 'header') {throw new \LogicException('Wrote an invalid header.');}
        }
        return \fwrite($stream,$data);
    }
}

namespace {
    use CCS\Messaging\BrokerTransport;
    require '/app/bootstrap.php';
    if (getenv('CCS_SERVICE_TRANSPORT') !== 'strict') {throw new LogicException('Strict broker fixture required.');}
    foreach (['options','peer','export','missing-pem','subprocess','short-write'] as $fault) {
        try {
            BrokerTransport::connect();
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'Untrusted broker certificate.') {throw $error;}
            continue;
        }
        throw new LogicException("Connection returned after verifier failure: $fault.");
    }
    $fault = null;
    fclose(BrokerTransport::connect());
    $password = tempnam(sys_get_temp_dir(),'ccs-broker-');
    try {
        putenv("CCS_BROKER_PASSWORD_FILE=$password");
        foreach (["a\nb","a\0b","fixture"] as $index=>$value) {
            $fault = $index === 2 ? 'unwritable' : 'header';
            file_put_contents($password,$value);
            try {
                new \CCS\Messaging\Broker();
            } catch (RuntimeException $error) {
                $expected = $index === 2 ? 'Broker write failed.' : 'Invalid broker header.';
                if ($error->getMessage() !== $expected) {throw $error;}
                continue;
            }
            throw new LogicException('Unexpected broker session.');
        }
    } finally {
        unlink($password);
    }
    echo "PASS broker peer inspection failures and healthy TLS retry\n";
}
