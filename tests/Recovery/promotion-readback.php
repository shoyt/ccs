<?php

declare(strict_types=1);

// The dedicated Apache probe supplies its ephemeral CA and a private tmpfs fixture.
$fixture = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$port = $argv[2];
if ($port !== '19448' || !is_file('ca.crt')) {
    throw new RuntimeException('Expected the isolated loopback listener.');
}
$request = static function (string $path, array $body, int $expected, ?string $token = null) use ($port): array {
    $ch = curl_init("https://calare.org:$port/api/v1/$path");
    $headers = ['Content-Type: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer '.$token;
    }
    curl_setopt_array($ch, [
        CURLOPT_RESOLVE=>["calare.org:$port:127.0.0.1"], CURLOPT_PROXY=>'', CURLOPT_CAINFO=>realpath('ca.crt'),
        CURLOPT_HTTPHEADER=>$headers, CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>10,
        CURLOPT_SSLVERSION=>CURL_SSLVERSION_TLSv1_3, CURLOPT_POSTFIELDS=>json_encode($body, JSON_THROW_ON_ERROR),
    ]);
    $reply = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if (!is_string($reply) || $status !== $expected) {
        throw new RuntimeException("Promotion $path returned HTTP $status.");
    }
    return json_decode($reply, true, flags: JSON_THROW_ON_ERROR);
};
$token = $request('auth/token',$fixture['identity'],200)['accessToken'];
$query = ['appId'=>$fixture['identity']['appId'],'mode'=>'base'];
$view = $request('get',$query,200,$token);
if ($view['version'] !== 2 || $view['configuration']['watermark'] !== $fixture['marker']) {
    throw new RuntimeException('Operational endpoint did not recover the source watermark.');
}
$nonce = bin2hex(random_bytes(32));
$accepted = $request('put',['appId'=>$query['appId'],'expectedVersion'=>2,'writeMode'=>'partial',
    'configuration'=>['promotion'=>$nonce]],202,$token);
$deadline = hrtime(true) + 120_000_000_000;
do {
    $view = $request('get',$query,200,$token);
    if ($view['version'] === 3 && ($view['configuration']['promotion'] ?? null) === $nonce &&
        $view['configuration']['watermark'] === $fixture['marker']) {
        echo json_encode(['sourceWatermarkSha256'=>hash('sha256',$fixture['marker']),
            'promotedWriteSha256'=>hash('sha256',$nonce),'version'=>3,'operationId'=>$accepted['operationId']],
            JSON_THROW_ON_ERROR)."\n";
        exit;
    }
    usleep(1_000_000);
} while (hrtime(true) < $deadline);
throw new RuntimeException('Timed out waiting for authenticated committed readback.');
