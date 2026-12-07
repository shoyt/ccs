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
        foreach (['http://example.com','https://127.0.0.1','https://[::1]','https://169.254.169.254','https://10.0.0.1','https://user@example.com'] as $uri) {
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
        $sig = Delivery::signature($key, 123, 'id', '{}');
        foreach ([[124,'id','{}'],[123,'other','{}'],[123,'id','{ }']] as [$time,$id,$body]) {
            self::assertNotSame($sig, Delivery::signature($key, $time, $id, $body));
        }
    }
}
