<?php

declare(strict_types=1);

// Owner CLI example. Credentials are read from the process environment.
$base = rtrim(getenv('CCS_URL') ?: '', '/');
if (!str_starts_with($base, 'https://')) {
    throw new RuntimeException('Set CCS_URL to the HTTPS endpoint.');
}
function request(string $url, array $body, ?string $token = null): array
{
    $headers = ['Content-Type: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($body, JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_TIMEOUT=>10,CURLOPT_FOLLOWLOCATION=>false,
    ]);
    $response = curl_exec($curl);
    if (!is_string($response) || curl_getinfo($curl,CURLINFO_RESPONSE_CODE) !== 200) {
        throw new RuntimeException('CCS request failed.');
    }
    return json_decode($response,true,flags:JSON_THROW_ON_ERROR);
}
$appId = getenv('CCS_APP_ID');
$token = request("$base/api/v1/auth/token", ['appId'=>$appId,'ownerId'=>getenv('CCS_OWNER_ID'),'credential'=>getenv('CCS_OWNER_CREDENTIAL')]);
$view = request("$base/api/v1/get", ['appId'=>$appId,'mode'=>'base'], $token['accessToken']);
// Use $view['configuration'] in memory. Print only operational metadata.
echo 'Read version ' . $view['version'] . PHP_EOL;
