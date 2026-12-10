<?php

declare(strict_types=1);

namespace CCS\Tests\Security;

use CCS\Api\Problem;
use CCS\Notifications\Delivery;
use CCS\Notifications\Destination;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CallbackTest extends TestCase
{
    public static function invalid(): iterable
    {
        foreach (['http://example.com','https://127.0.0.1','https://[::1]','https://169.254.169.254','https://10.0.0.1','https://user@example.com',
            'https://host','https://bad_label.test','https://example.test/a b','https://example.test/a?query',
            'https://example.test/#fragment','https://example.test/'.str_repeat('a',2048)] as $uri) {
            yield [$uri];
        }
    }

    #[DataProvider('invalid')]
    public function testRejectsDisallowedDestination(string $uri): void
    {
        $this->expectException(Problem::class);
        Destination::resolve($uri);
    }

    public function testRecipientAndBodyBinding(): void
    {
        $root = random_bytes(32);
        $key = Delivery::signingKey($root, 'app', 1, 'https://example.com');
        self::assertNotSame($key, Delivery::signingKey($root, 'app', 2, 'https://example.com'));
        self::assertNotSame($key, Delivery::signingKey($root, 'app', 1, 'https://example.com', 2));
        self::assertNotSame($key, Delivery::signingKey($root, 'app', 1, 'https://example.com/other'));
        self::assertNotSame($key, Delivery::signingKey($root, 'other', 1, 'https://example.com'));
        $sig = Delivery::signature($key, 123, 'id', '{}');
        foreach ([[124,'id','{}'],[123,'other','{}'],[123,'id','{ }']] as [$time,$id,$body]) {
            self::assertNotSame($sig, Delivery::signature($key, $time, $id, $body));
        }
    }

    public function testInvalidConfigurationAndUnresolvedHostDoNotAuthorizeDelivery(): void
    {
        $previous = getenv('CCS_CALLBACK_PRIVATE_ALLOWLIST');
        try {
            putenv('CCS_CALLBACK_PRIVATE_ALLOWLIST=null');
            foreach ([null,'https://hostname.invalid:99999/','https://ccs-no-record.invalid/','https://10.10.0.1/'] as $uri) {
                try {
                    // An isolated resolver may return a temporary DNS failure for the reserved domain.
                    @Destination::resolve($uri);
                    self::fail('Accepted an unresolved or unauthorized callback.');
                } catch (Problem $failure) {
                    self::assertSame('INVALID_CALLBACK',$failure->errors[0]['code']);
                }
            }
        } finally {
            putenv($previous === false ? 'CCS_CALLBACK_PRIVATE_ALLOWLIST' : 'CCS_CALLBACK_PRIVATE_ALLOWLIST='.$previous);
        }
    }

    public function testPrivateSubscriptionApprovalIncludesBothAddressAndPort(): void
    {
        $previous = getenv('CCS_CALLBACK_PRIVATE_ALLOWLIST');
        $approved = ['10.10.0.1','172.16.0.1','172.31.255.254','192.168.1.2','fd00::1'];
        try {
            foreach ($approved as $ip) {
                $authority = str_contains($ip,':') ? "[$ip]" : $ip;
                putenv('CCS_CALLBACK_PRIVATE_ALLOWLIST='.json_encode(["$ip:9443"=>[$ip]],JSON_THROW_ON_ERROR));
                self::assertSame([$ip,9443,$ip],Destination::resolve("https://$authority:9443/callback"));
                try {
                    Destination::resolve("https://$authority/callback");
                    self::fail('Private address accepted on a different port.');
                } catch (Problem $error) {
                    self::assertSame('INVALID_CALLBACK',$error->errors[0]['code']);
                }
            }
        } finally {
            putenv($previous === false ? 'CCS_CALLBACK_PRIVATE_ALLOWLIST' : 'CCS_CALLBACK_PRIVATE_ALLOWLIST='.$previous);
        }
    }
}
