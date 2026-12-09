<?php

declare(strict_types=1);

namespace CCS\Tests\Integration;

use CCS\Messaging\Broker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class BrokerProtocolTest extends TestCase
{
    public function testStrictBrokerRequiresItsPolicyBeforeConnecting(): void
    {
        $previous = getenv('CCS_SERVICE_TRANSPORT');
        $policy = getenv('OPENSSL_CONF');
        try {
            putenv('OPENSSL_CONF');
            foreach (['unrecognized'=>'Unknown service transport policy.', 'strict'=>'Strict TLS configuration unavailable.'] as $mode=>$expected) {
                putenv("CCS_SERVICE_TRANSPORT=$mode");
                try {
                    new Broker();
                    self::fail('Broker accepted invalid transport settings.');
                } catch (RuntimeException $failure) {
                    self::assertSame($expected, $failure->getMessage());
                }
            }
        } finally {
            putenv($previous === false ? 'CCS_SERVICE_TRANSPORT' : 'CCS_SERVICE_TRANSPORT='.$previous);
            putenv($policy === false ? 'OPENSSL_CONF' : 'OPENSSL_CONF='.$policy);
        }
    }

    public static function deliveries(): array
    {
        return [
            ['valid', null, 1], ['processing interrupted', 'Interrupted fixture work.', 1],
            ['invalid reference', null, 0], ['missing confirmation', 'Missing broker confirmation.', 0],
            ['missing ack id', 'Missing broker acknowledgement identifier.', 0],
            ['disconnect', 'Broker connection interrupted.', 0],
            ['unexpected frame', 'Unexpected broker response.', 0],
            ['incomplete headers', 'Incomplete broker header.', 0],
            ['malformed header', 'Malformed broker header.', 0],
            ['header limit', 'Too many broker headers.', 0],
            ['body limit', 'Incomplete or oversized broker frame.', 0],
            ['disconnect before body', 'Incomplete or oversized broker frame.', 0],
        ];
    }

    #[DataProvider('deliveries')]
    public function testAcknowledgementFollowsCompletedWorkOrConfirmedDeadLetter(string $case, ?string $failure, int $calls): void
    {
        $peer = proc_open([PHP_BINARY,__DIR__.'/broker-peer.php',$case],
            [STDIN,1=>['pipe','w'],STDERR],$pipes);
        self::assertIsResource($peer);
        $previous = getenv('CCS_BROKER');
        $password = getenv('CCS_BROKER_PASSWORD');
        try {
            stream_set_timeout($pipes[1],5);
            $port = trim((string)fgets($pipes[1]));
            self::assertTrue(ctype_digit($port));
            putenv('CCS_BROKER=tcp://127.0.0.1:'.$port);
            putenv('CCS_BROKER_PASSWORD=synthetic-test-password');
            $broker = new Broker();
            $broker->subscribe();
            $observed = [];
            $error = null;
            try {
                $broker->next(static function (string $id) use (&$observed,$case): void {
                    $observed[] = $id;
                    if ($case === 'processing interrupted') {throw new RuntimeException('Interrupted fixture work.');}
                });
            } catch (RuntimeException $e) {
                $error = $e->getMessage();
            }
            unset($broker);
            self::assertSame($failure,$error);
            self::assertSame($calls ? ['00000000-0000-4000-8000-000000000001'] : [],$observed);
            self::assertSame("verified\n",fgets($pipes[1]));
        } finally {
            putenv($previous === false ? 'CCS_BROKER' : 'CCS_BROKER='.$previous);
            putenv($password === false ? 'CCS_BROKER_PASSWORD' : 'CCS_BROKER_PASSWORD='.$password);
            fclose($pipes[1]);
            proc_close($peer);
        }
    }
}
