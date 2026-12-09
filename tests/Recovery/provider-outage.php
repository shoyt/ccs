<?php

declare(strict_types=1);

use CCS\Crypto\MlDsa65;
use CCS\Recovery\Recipient;

require dirname(__DIR__,2).'/bootstrap.php';

function expectProviderFailure(string $expected, callable $operation): void
{
    try {
        $operation();
    } catch (RuntimeException $failure) {
        if ($failure->getMessage() === $expected) {return;}
        throw $failure;
    }
    throw new RuntimeException("Missing expected refusal: $expected");
}

if (($argv[1] ?? '') === 'provider') {
    // Only the OpenSSL child starts with the unavailable signing provider.
    putenv('OPENSSL_CONF='.getenv('CCS_TEST_PROVIDER_CONFIG'));
    expectProviderFailure('Signing key generation failed.',MlDsa65::generate(...));
} elseif (($argv[1] ?? '') === 'descriptors') {
    $target = sys_get_temp_dir().'/ccs-recipient-outage-'.bin2hex(random_bytes(10));
    class_exists(Recipient::class);
    class_exists(MlDsa65::class);
    $limits = posix_getrlimit();
    $hard = $limits['hard openfiles'];
    $soft = $limits['soft openfiles'];
    if (!posix_setrlimit(POSIX_RLIMIT_NOFILE,3,$hard)) {throw new RuntimeException('Descriptor fixture unavailable.');}
    try {
        expectProviderFailure('Signing key generation unavailable.',static fn () => @MlDsa65::generate());
        expectProviderFailure('Recipient key write failed.',static fn () => @Recipient::generate($target));
    } finally {
        if (!posix_setrlimit(POSIX_RLIMIT_NOFILE,$soft,$hard)) {throw new RuntimeException('Cannot restore descriptor limit.');}
    }
    if (scandir($target) !== ['.','..']) {throw new RuntimeException('Unexpected partial recovery material.');}
    rmdir($target);
    [, $public] = MlDsa65::generate();
    if (!MlDsa65::validPublicKey($public)) {throw new RuntimeException('Signing generation did not recover.');}
} else {
    throw new RuntimeException('Unknown provider fixture.');
}
echo "PASS ",$argv[1],PHP_EOL;
