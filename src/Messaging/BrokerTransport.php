<?php

declare(strict_types=1);

namespace CCS\Messaging;

use OpenSSLCertificate;
use RuntimeException;

final class BrokerTransport
{
    /** @return resource */
    public static function connect()
    {
        $mode = getenv('CCS_SERVICE_TRANSPORT');
        if ($mode === false || $mode === '') {
            $socket = @stream_socket_client(getenv('CCS_BROKER') ?: 'tcp://rabbitmq:61613', $errno, $message, 3);
        } elseif ($mode === 'strict') {
            $dir = '/run/ccs-tls';
            $policy = '/etc/ccs-transport/openssl.cnf';
            if (getenv('OPENSSL_CONF') !== $policy || !is_readable($policy)) {
                throw new RuntimeException('Strict TLS configuration unavailable.');
            }
            foreach (['ca.crt','ca.crl','leaf.crt','leaf.key'] as $file) {
                if (!is_readable("$dir/$file")) {
                    throw new RuntimeException('Service TLS material unavailable.');
                }
            }
            $context = stream_context_create(['ssl'=>[
                'crypto_method'=>STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
                'cafile'=>"$dir/ca.crt", 'local_cert'=>"$dir/leaf.crt", 'local_pk'=>"$dir/leaf.key",
                'verify_peer'=>true, 'verify_peer_name'=>true, 'peer_name'=>'rabbitmq',
                'capture_peer_cert'=>true,
            ]]);
            $socket = @stream_socket_client('tlsv1.3://rabbitmq:61614', $errno, $message, 3, STREAM_CLIENT_CONNECT, $context);
            if (is_resource($socket)) {
                try {
                    $options = stream_context_get_options($socket)['ssl'] ?? null;
                    $peer = is_array($options) ? ($options['peer_certificate'] ?? null) : null;
                    if (!$peer instanceof OpenSSLCertificate || !self::validPeer($peer, $dir)) {
                        throw new RuntimeException('Untrusted broker certificate.');
                    }
                } catch (\Throwable $failure) {
                    fclose($socket);
                    throw $failure;
                }
            }
        } else {
            throw new RuntimeException('Unknown service transport policy.');
        }
        if ($socket === false) {
            throw new RuntimeException('Broker unavailable.');
        }
        return $socket;
    }

    // PHP streams verify the handshake and name. Check the CRL for that exact leaf
    // before sending STOMP credentials. The dedicated issuing CA signs leaves directly.
    private static function validPeer(OpenSSLCertificate $peer, string $dir): bool
    {
        if (!openssl_x509_export($peer, $pem) || !is_string($pem)) {
            return false;
        }
        $process = proc_open(['/usr/bin/openssl','verify','-no-CApath','-no-CAstore','-CAfile',"$dir/ca.crt",
            '-CRLfile',"$dir/ca.crl",'-crl_check','-purpose','sslserver','-verify_hostname','rabbitmq'],
            [['pipe','r'],['file','/dev/null','w'],['file','/dev/null','w']], $pipes);
        if (!is_resource($process)) {
            return false;
        }
        try {
            $written = fwrite($pipes[0], $pem);
        } finally {
            fclose($pipes[0]);
            $exit = proc_close($process);
        }
        return $written === strlen($pem) && $exit === 0;
    }
}
