<?php

declare(strict_types=1);

// Supply the trusted key identified by the key-id header. Invoke the receiver's
// atomic, persistent delivery-id claim only after authentication succeeds.
function verifyCcsCallback(
    string $body,
    string $base64Key,
    string $timestamp,
    string $deliveryId,
    string $signature,
    callable $claimDelivery,
    int $now,
): bool {
    if (!ctype_digit($timestamp) || abs($now - (int) $timestamp) > 300) {
        return false;
    }
    $key = base64_decode($base64Key, true);
    if ($key === false || strlen($key) !== 32) {
        return false;
    }
    $expected = hash_hmac('sha256', "$timestamp\n$deliveryId\n$body", $key);
    return hash_equals($expected, $signature) && $claimDelivery($deliveryId);
}
