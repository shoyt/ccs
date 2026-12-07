<?php

declare(strict_types=1);

// Run inside the dedicated two-API Compose fixture with CCS_RATE_AUTH=3.
$project = getenv('CCS_TEST_PROJECT') ?: '';
if (!preg_match('/^ccs-system-[a-z0-9-]+$/D',$project)) {
    throw new RuntimeException('A disposable replica project is required.');
}
function post(string $host, string $route, string $forwarded): int
{
    $curl = curl_init("http://$host:8080/api/v1/$route");
    curl_setopt_array($curl,[CURLOPT_POSTFIELDS=>'{}',CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>4,
        CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_HTTPHEADER=>[
            'Content-Type: application/json','X-Forwarded-For: '.$forwarded,
        ]]);
    if (curl_exec($curl) === false) {
        throw new RuntimeException('Disposable replica unavailable.');
    }
    return curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
}

// All observations must fit within the same server-side fixed-minute bucket.
$remaining = 60 - time() % 60;
if ($remaining < 12) {
    sleep($remaining);
}
$bucket = intdiv(time(),60);
$op = 'operations/00000000-0000-4000-8000-000000000001';
$routes = ['auth/token','auth/token','auth/token',"$op/lookup","$op/retry","$op/recovery/status","$op/recovery/replace",'auth/token'];
foreach ($routes as $index=>$route) {
    $replica = 1 + $index % 2;
    $code = post("$project-api-$replica",$route,'192.0.2.'.($index+1));
    // The three admitted empty token requests reach normal credential validation.
    if ($code !== ($index < 3 ? 401 : 429)) {
        throw new RuntimeException("Unexpected admission status $code at request $index.");
    }
}
if (post("$project-api-2",'get','192.0.2.99') !== 401 || intdiv(time(),60) !== $bucket) {
    throw new RuntimeException('Unexpected read budget or inconclusive clock boundary.');
}
echo json_encode(['replicas'=>2,'allowedToAuthenticate'=>3,'rateLimited'=>5,'untrustedForwardingIgnored'=>true,
    'readBudgetIndependent'=>true],JSON_THROW_ON_ERROR).PHP_EOL;
