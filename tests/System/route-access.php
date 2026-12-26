<?php

declare(strict_types=1);

// A new public operation must declare how it proves identity before entering this matrix.
$groups = [
    'bearer'=>['callbackKey','consume','editOwnResolvedConfiguration','get','provision','revokeCredential','rotate','searchApplicationVersions','status'],
    'body'=>['enrollOwnerRecovery','lookup','redeemOwnerRecovery','registrationRecoveryStatus','replaceBootstrapCredential','retry','token'],
    'registration'=>['put'],
    'metrics'=>['metrics'],
    'public'=>['live','ready'],
];
$modes = [];
foreach ($groups as $mode=>$ids) {
    foreach ($ids as $id) {$modes[$id] = $mode;}
}
$api = json_decode(file_get_contents('/app/openapi/ccs.json'),true,flags:JSON_THROW_ON_ERROR);
$remaining = $modes;
$observed = [];
foreach ($api['paths'] as $template=>$operations) {
    foreach ($operations as $method=>$operation) {
        $id = $operation['operationId'];
        $mode = $remaining[$id] ?? throw new RuntimeException("Unclassified or duplicated operation $id");
        unset($remaining[$id]);
        $expected = match ($mode) {
            'bearer'=>[['bearer'=>[]]], 'metrics'=>[['metricsToken'=>[]]], 'registration'=>[[],['bearer'=>[]]], default=>[],
        };
        if (($operation['security'] ?? $api['security'] ?? []) !== $expected) {
            throw new RuntimeException("Documented authentication differs for $id");
        }
        if ($mode !== 'bearer') {continue;}
        $path = str_replace(['{resultId}','{operationId}'],'11111111-2222-4333-8444-555555555555',$template);
        foreach (['absent','invalid'] as $state) {
            $headers = ['Content-Type: application/json'];
            if ($state === 'invalid') {$headers[] = 'Authorization: Bearer invalid-fixture-token';}
            $ch = curl_init('http://api:8080'.$path);
            curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_PROXY=>'',
                CURLOPT_HTTPHEADER=>$headers,CURLOPT_CUSTOMREQUEST=>strtoupper($method)]);
            if ($method === 'post') {curl_setopt($ch,CURLOPT_POSTFIELDS,'{}');}
            $body = curl_exec($ch);
            if (!is_string($body) || curl_getinfo($ch,CURLINFO_RESPONSE_CODE) !== 401 ||
                empty(json_decode($body,true,flags:JSON_THROW_ON_ERROR)['errors'])) {
                throw new RuntimeException("Expected a JSON authentication rejection for $id ($state).");
            }
            $observed[$id][$state] = 401;
        }
    }
}
if ($remaining !== []) {throw new RuntimeException('Documented operations missing from specification: '.implode(',',array_keys($remaining)));}
echo json_encode(['classified'=>count($modes),'unauthorized'=>$observed],JSON_THROW_ON_ERROR),PHP_EOL;
