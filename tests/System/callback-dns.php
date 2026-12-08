<?php

declare(strict_types=1);

use CCS\Api\Problem;
use CCS\Notifications\Destination;

require dirname(__DIR__,2).'/bootstrap.php';

// The disposable Compose network provides this alias. No callback is delivered.
$host = 'ccs-callback-fixture.test';
$address = gethostbyname($host);
if (!filter_var($address,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) ||
    filter_var($address,FILTER_VALIDATE_IP,FILTER_FLAG_GLOBAL_RANGE)) {
    throw new RuntimeException('A private IPv4 fixture is required.');
}
$uri = "https://$host:9443/status";
$recipient = "$host:9443";
foreach ([[], [$recipient=>[$address]], [$recipient=>[]], ["$host:443"=>[$address]]] as $allow) {
    putenv('CCS_CALLBACK_PRIVATE_ALLOWLIST='.json_encode($allow,JSON_THROW_ON_ERROR));
    $expected = in_array($address,$allow[$recipient] ?? [],true);
    try {
        $resolved = Destination::resolve($uri);
    } catch (Problem $problem) {
        if ($expected || $problem->status !== 400 || $problem->errors[0]['code'] !== 'INVALID_CALLBACK') {
            throw $problem;
        }
        continue;
    }
    if (!$expected || $resolved !== [$host,9443,$address]) {
        throw new RuntimeException('Callback resolution ignored the current destination approval.');
    }
}
echo "Verified private DNS resolution, address pinning, port scope and withdrawal of approval.\n";
