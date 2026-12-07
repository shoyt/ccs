<?php

declare(strict_types=1);

// Launched by strict-workstation.sh after pinning the temporary staging leaf.
function postThroughTunnel(string $route, #[SensitiveParameter] array $payload, #[SensitiveParameter] ?string $token = null): array
{
    $curl = curl_init('https://calare.org/api/v1/' . $route);
    $headers = ['Content-Type: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $noStore = false;
    curl_setopt_array($curl, [
        CURLOPT_CONNECT_TO => ['calare.org:443:host.docker.internal:29443'],
        CURLOPT_CAINFO => getcwd() . '/leaf.pem',
        CURLOPT_PINNEDPUBLICKEY => getcwd() . '/leaf-public.pem',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_3 | CURL_SSLVERSION_MAX_TLSv1_3,
        CURLOPT_SSL_EC_CURVES => 'X25519MLKEM768',
        CURLOPT_SSL_SIGNATURE_ALGORITHMS => 'mldsa65',
        CURLOPT_PROXY => '',
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$noStore): int {
            if (strcasecmp(trim($line), 'Cache-Control: no-store') === 0) {
                $noStore = true;
            }
            return strlen($line);
        },
    ]);
    $response = curl_exec($curl);
    if (!is_string($response)) {
        throw new RuntimeException("Transport failure on $route (cURL " . curl_errno($curl) . ').');
    }
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if (!$noStore) {
        throw new RuntimeException("Missing no-store header on $route (HTTP $status).");
    }
    return [$status, json_decode($response, true, flags: JSON_THROW_ON_ERROR)];
}

try {
    $marker = bin2hex(random_bytes(16));
    [$status, $app] = postThroughTunnel('put', ['configuration' => ['probe' => $marker]]);
    if ($status !== 202 || !is_string($app['appId'] ?? null) || !is_string($app['ownerId'] ?? null)
        || !is_string($app['ownerCredential'] ?? null)) {
        throw new RuntimeException("Synthetic registration failed (HTTP $status).");
    }
    $identity = ['appId' => $app['appId'], 'ownerId' => $app['ownerId'], 'credential' => $app['ownerCredential']];
    $deadline = hrtime(true) + 30_000_000_000;
    do {
        [$status, $login] = postThroughTunnel('auth/token', $identity);
        if ($status !== 401 || hrtime(true) >= $deadline) {
            break;
        }
        // The owner credential becomes active when the worker commits registration.
        usleep(500_000);
    } while (true);
    if ($status !== 200 || !is_string($login['accessToken'] ?? null) || $login['accessToken'] === '') {
        throw new RuntimeException("Owner token exchange failed (HTTP $status).");
    }
    $query = ['appId' => $app['appId'], 'mode' => 'base'];
    [$status, $denied] = postThroughTunnel('get', $query);
    if ($status !== 401 || !array_key_exists('configuration', $denied) || $denied['configuration'] !== null) {
        throw new RuntimeException("Unexpected unauthenticated read result (HTTP $status).");
    }
    [$status, $view] = postThroughTunnel('get', $query, $login['accessToken']);
    if ($status !== 200 || ($view['appId'] ?? null) !== $app['appId'] || ($view['version'] ?? null) !== 1
        || ($view['errors'] ?? null) !== [] || ($view['configuration'] ?? null) !== ['probe' => $marker]) {
        throw new RuntimeException("Authenticated read did not match the registered configuration (HTTP $status).");
    }
    echo "PASS: registration 202, owner token 200, unauthenticated read 401, authenticated version 1 read 200\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
