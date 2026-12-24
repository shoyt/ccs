<?php

declare(strict_types=1);

use CCS\Configuration\DocumentJson;

require dirname(__DIR__,2) . '/bootstrap.php';

foreach (['/console'=>'text/html','/console/console.css'=>'text/css','/console/json.js'=>'text/javascript',
    '/console/console.js'=>'text/javascript'] as $path=>$media) {
    $asset = curl_init('http://api:8080'.$path);
    curl_setopt_array($asset,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_PROXY=>'']);
    $response = curl_exec($asset);
    if (!is_string($response) || curl_getinfo($asset,CURLINFO_RESPONSE_CODE) !== 200 ||
        !str_starts_with((string)curl_getinfo($asset,CURLINFO_CONTENT_TYPE),$media) ||
        !str_contains($response,"frame-ancestors 'none'") || !str_contains(strtolower($response),'cache-control: no-store')) {
        throw new RuntimeException('Console asset headers or routing failed for '.$path);
    }
}

// Run inside the named disposable Compose network. Only aggregate assertions go to stdout.
function request(string $route, ?string $body, int $expected, ?string $token = null, string $prefix = 'Bearer ', string $contentType = 'application/json'): string
{
    $handle = curl_init('http://api:8080/api/v1/'.$route);
    $headers = ['Content-Type: '.$contentType];
    if ($token !== null) {
        $headers[] = 'Authorization: '.$prefix.$token;
    }
    $noStore = false;
    curl_setopt_array($handle, [
        CURLOPT_HTTPHEADER=>$headers, CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>10,
        CURLOPT_PROXY=>'', CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_HEADERFUNCTION=>static function ($handle, string $line) use (&$noStore): int {
            if (strtolower(trim($line)) === 'cache-control: no-store') {
                $noStore = true;
            }
            return strlen($line);
        },
    ]);
    if ($body !== null) {
        curl_setopt($handle,CURLOPT_POSTFIELDS,$body);
    }
    $response = curl_exec($handle);
    if ($response === false || curl_getinfo($handle,CURLINFO_RESPONSE_CODE) !== $expected || !$noStore) {
        throw new RuntimeException('Unexpected HTTP status, transport error, or missing no-store header.');
    }
    return $response;
}

function waitForCommit(string $route, ?string $body, ?string $token = null): void
{
    for ($i=0;$i<100;++$i) {
        if (json_decode(request($route,$body,200,$token))->status === 'completed') {
            return;
        }
        usleep(100000);
    }
    throw new RuntimeException('Operation did not commit.');
}

$request = '{"configuration":{"serial":92233720368547758081,"db":{"host":"old","port":5432},"items":[1,2],"ratio":0.123456789012345678901}}';
$bytes = random_bytes(32);
$request = '{"recoveryCommitment":"'.hash('sha256',$bytes).'","idempotencyKey":"'.\CCS\Api\Input::uuid().'",'.substr($request,1);
$original = json_decode(request('put',$request,202));
$registration = json_decode(request('put',$request,202));
if (isset($registration->ownerCredential) || $registration->operationId !== $original->operationId) {
    throw new RuntimeException('Registration replay violated the bootstrap contract.');
}
$proof = ['appId'=>$registration->appId,'ownerId'=>$registration->ownerId,'recoveryProof'=>bin2hex($bytes)];
$route = 'operations/'.$registration->operationId.'/recovery/';
request($route.'status',json_encode(['recoveryProof'=>str_repeat('0',64)]+$proof,JSON_THROW_ON_ERROR),401);
$generation = json_decode(request($route.'status',json_encode($proof,JSON_THROW_ON_ERROR),200))->generation;
$body = json_encode($proof+['requestId'=>\CCS\Api\Input::uuid(),'expectedGeneration'=>$generation],JSON_THROW_ON_ERROR);
$registration->ownerCredential = json_decode(request($route.'replace',$body,200))->ownerCredential;
if (isset(json_decode(request($route.'replace',$body,200))->ownerCredential)) {
    throw new RuntimeException('Replacement replay disclosed a credential.');
}
$identity = json_encode(['appId'=>$registration->appId,'ownerId'=>$registration->ownerId,'credential'=>$registration->ownerCredential], JSON_THROW_ON_ERROR);
waitForCommit('operations/'.$registration->operationId.'/lookup',$identity);
request($route.'status',json_encode($proof,JSON_THROW_ON_ERROR),401);
$owner = json_decode(request('auth/token',$identity,200))->accessToken;
$saved = json_decode(request('auth/recovery/enroll',$identity,200))->recoveryCodes;
$account = ['appId'=>$registration->appId,'ownerId'=>$registration->ownerId];
$redeem = json_encode($account+['recoveryCode'=>$saved[0]],JSON_THROW_ON_ERROR);
$recovered = json_decode(request('auth/recovery/redeem',$redeem,200));
request('auth/recovery/redeem',$redeem,401);
request('auth/token',$identity,401);
request('get',json_encode(['appId'=>$registration->appId],JSON_THROW_ON_ERROR),401,$owner);
$identity = json_encode($account+['credential'=>$recovered->ownerCredential],JSON_THROW_ON_ERROR);
$owner = json_decode(request('auth/token',$identity,200))->accessToken;
$update = '{"appId":"'.$registration->appId.'","expectedVersion":1,"writeMode":"partial","configuration":{"db":{"host":null,"new":null},"items":[],"\u0000field":null}}';
$op = json_decode(request('put',$update,202,$owner));
waitForCommit('operations/'.$op->operationId,null,$owner);
$read = json_encode(['appId'=>$registration->appId], JSON_THROW_ON_ERROR);
foreach (['bearer ','BEARER ','bEaReR '] as $prefix) {
    request('get',$read,200,$owner,$prefix);
}
foreach (['Basic ','xBearer ','Bearer','Bearer  '] as $prefix) {
    request('get',$read,401,$owner,$prefix);
}
request('get',$read,401,strtolower($owner),'bearer ');
$view = DocumentJson::decode(request('get',$read,200,$owner));
$expected = '{"serial":92233720368547758081,"db":{"host":null,"port":5432,"new":null},"items":[],"ratio":0.123456789012345678901,"\u0000field":null}';
if (DocumentJson::encode($view->configuration) !== $expected || $view->version !== 2) {
    throw new RuntimeException('Incorrect partial update or numerical precision at the HTTP boundary.');
}
request('get',$read,401);
foreach (['null','[]','"fixture"','12'] as $nonObject) {
    $error = json_decode(request('get',$nonObject,400,$owner),true,flags:JSON_THROW_ON_ERROR);
    if ($error !== ['appId'=>null,'version'=>null,'lastUpdate'=>null,'configuration'=>null,
        'errors'=>[['code'=>'INVALID_REQUEST','message'=>'Expected an object.']]]) {
        throw new RuntimeException('Invalid document type changed the configuration read error contract.');
    }
}
$query = json_decode(request('get?mode=base',$read,400,$owner),true,flags:JSON_THROW_ON_ERROR);
if (($query['errors'][0]['code'] ?? null) !== 'QUERY_UNSUPPORTED' || $query['configuration'] !== null) {
    throw new RuntimeException('Configuration read accepted unsupported query parameters.');
}
request('get',$read,200,$owner,contentType:'Application/JSON; charset=utf-8');
request('get',$read,415,$owner,contentType:'');
$media = json_decode(request('get',$read,415,$owner,contentType:'text/plain'));
if ($media->errors[0]->code !== 'UNSUPPORTED_MEDIA_TYPE' || !property_exists($media,'configuration')) {
    throw new RuntimeException('Incorrect media type response.');
}
foreach (['{"configuration":1,"configuration":2}','{"configuration":[{"a":1,"\u0061":2}]}'] as $duplicate) {
    if (json_decode(request('put',$duplicate,400))->errors[0]->code !== 'INVALID_JSON') {
        throw new RuntimeException('Duplicate JSON member accepted.');
    }
}
$deep = request('put','{"configuration":'.str_repeat('[',65).'0'.str_repeat(']',65).'}',400);
if (json_decode($deep)->errors[0]->code !== 'INVALID_JSON') {
    throw new RuntimeException('Expected ingress depth rejection.');
}
request('put','{"configuration":"'.str_repeat('x',2097152).'"}',413);
$invalidRegistry = '{"appId":"'.$registration->appId.'","expectedVersion":2,"writeMode":"partial",'
    .'"configuration":{"clientIds":{"fixture-first":{},"bad\u0000id":{}}}}';
$pending = json_decode(request('put',$invalidRegistry,202,$owner),flags:JSON_THROW_ON_ERROR);
for ($attempt=0;$attempt<100;++$attempt) {
    $outcome = json_decode(request('operations/'.$pending->operationId,null,200,$owner),flags:JSON_THROW_ON_ERROR);
    if ($outcome->status === 'failed') {break;}
    usleep(100000);
}
if ($outcome->status !== 'failed' || ($outcome->errors[0]->code ?? null) !== 'INVALID_CLIENTS' ||
    ($outcome->credentialResults ?? []) !== []) {
    throw new RuntimeException('An unrepresentable client identifier did not roll back the registry update.');
}
$after = DocumentJson::decode(request('get',$read,200,$owner));
if ($after->version !== 2 || DocumentJson::encode($after->configuration) !== $expected) {
    throw new RuntimeException('A failed client registry update changed the stored configuration.');
}
$repair = json_encode(['appId'=>$registration->appId,'expectedVersion'=>2,'writeMode'=>'partial',
    'configuration'=>['clientIds'=>['fixture-first'=>(object)[]]]],JSON_THROW_ON_ERROR);
$pending = json_decode(request('put',$repair,202,$owner),flags:JSON_THROW_ON_ERROR);
waitForCommit('operations/'.$pending->operationId,null,$owner);
$committed = json_decode(request('operations/'.$pending->operationId,null,200,$owner),flags:JSON_THROW_ON_ERROR);
if (count($committed->credentialResults) !== 1 || DocumentJson::decode(request('get',$read,200,$owner))->version !== 3) {
    throw new RuntimeException('Corrected registry update did not create one client credential and version.');
}
echo json_encode(['partialNulls'=>true,'exactNumbers'=>true,'arrayReplaced'=>true,'noStore'=>true,
    'unauthenticatedRead'=>401,'excessiveDepth'=>400,'excessiveBody'=>413,'duplicateMember'=>400,
    'unsupportedMediaType'=>415,'mediaTypeWithParameters'=>200], JSON_THROW_ON_ERROR).PHP_EOL;
