<?php

declare(strict_types=1);

// Probe the fixed FastCGI front controller on a disposable Compose network.
function record(int $type,string $content): string
{
    return pack('CCnnCC',1,$type,1,strlen($content),0,0).$content;
}

function sizeField(string $value): string
{
    $length = strlen($value);
    return $length < 128 ? chr($length) : pack('N',$length | 0x80000000);
}

function probe(string $path,string $method,string $body,?string $token = null,string $scheme = 'Bearer',bool $https = true): string
{
    $socket = stream_socket_client('tcp://api:9000',$errno,$error,3);
    stream_set_timeout($socket,5);
    $params = [
        'SCRIPT_FILENAME'=>'/app/public/index.php','SCRIPT_NAME'=>'/index.php','REQUEST_URI'=>$path,
        'REQUEST_METHOD'=>$method,'CONTENT_TYPE'=>'application/json',
        'CONTENT_LENGTH'=>(string)strlen($body),'REMOTE_ADDR'=>'127.0.0.1','SERVER_PROTOCOL'=>'HTTP/1.1',
    ];
    if ($https) {$params['HTTPS'] = 'on';}
    $fields = '';
    if ($token !== null) {
        $params['HTTP_AUTHORIZATION'] = $scheme.' '.$token;
    }
    foreach ($params as $key=>$value) {
        $fields .= sizeField($key).sizeField($value).$key.$value;
    }
    $request = record(1,pack('nCxxxxx',1,0)).record(4,$fields).record(4,'');
    if ($body !== '') {
        $request .= record(5,$body);
    }
    $request .= record(5,'');
    if (fwrite($socket,$request) !== strlen($request)) {
        throw new RuntimeException('FastCGI write failed.');
    }
    $raw = stream_get_contents($socket);
    fclose($socket);
    $output = '';
    for ($pos=0; $pos+8 <= strlen($raw);) {
        $h=unpack('Cversion/Ctype/nid/nlength/Cpadding/Cr',substr($raw,$pos,8));
        if ($h['type'] === 6) {
            $output .= substr($raw,$pos+8,$h['length']);
        }
        $pos += 8+$h['length']+$h['padding'];
    }
    return $output;
}

if (($argv[1] ?? '') === 'dependency-outage') {
    $deadline = hrtime(true)+5_000_000_000;
    do {
        $socket = @stream_socket_client('tcp://api:9000',$errno,$error,0.25);
        if ($socket) {fclose($socket); break;}
        usleep(50000);
    } while (hrtime(true)<$deadline);
    $live = probe('/health/live','GET','',https:false);
    if (!str_contains($live,'{"status":"live"}')) {throw new RuntimeException('Liveness required a database connection.');}
    foreach ([
        ['/api/v1/get','POST',false,403,'HTTPS_REQUIRED'],
        ['/health/ready','GET',true,503,'SERVICE_UNAVAILABLE'],
        ['/api/v1/get','POST',true,503,'SERVICE_UNAVAILABLE'],
    ] as [$path,$method,$https,$status,$code]) {
        $raw = probe($path,$method,$method === 'POST' ? '{}' : '',https:$https);
        $body = response($raw);
        if (!str_contains($raw,"Status: $status") || !str_contains(strtolower($raw),'cache-control: no-store') ||
            ($body->errors[0]->code ?? null) !== $code || str_contains($raw,'PostgreSQL connection is required')) {
            throw new RuntimeException('FastCGI dependency or HTTPS rejection exposed an unexpected response.');
        }
        if ($path === '/api/v1/get' && (!property_exists($body,'configuration') || $body->configuration !== null)) {
            throw new RuntimeException('Failed configuration read supplied an invalid envelope.');
        }
    }
    echo "PASS isolated FastCGI liveness, readiness and HTTPS enforcement\n";
    exit(0);
}
if (($argv[1] ?? '') === 'metrics') {
    $token = file_get_contents('/fixture-token');
    $text = probe('/metrics','GET','',$token,'bEaReR');
    foreach (['consume','dispatch','maintain','notify'] as $role) {
        if (!preg_match('/^ccs_worker_last_ready_unixtime\{role="'.$role.'"\} [1-9][0-9]+$/m',$text)) {
            throw new RuntimeException('Missing worker health metric.');
        }
    }
    foreach (['backup','verify'] as $role) {
        if (!preg_match('/^ccs_backup_last_success_unixtime\{job="'.$role.'"\} [1-9][0-9]+$/m',$text)) {
            throw new RuntimeException('Missing scheduled job metric.');
        }
    }
    if (!str_contains(probe('/metrics','GET',''),'Status: 403') || !str_contains($text,'ccs_key_rotation_unixtime ')) {
        throw new RuntimeException('Metrics policy or rotation metric failed.');
    }
    exit(0);
}
$ready = probe('/health/ready','GET','');
if (($argv[1] ?? '') === 'ready') {
    if (!str_contains($ready,'{"status":"ready"}')) {
        throw new RuntimeException('CCS FastCGI readiness check failed.');
    }
    echo "CCS FastCGI ready.\n";
    exit(0);
}
$denied = probe('/api/v1/get','POST','{"appId":"00000000-0000-4000-8000-000000000000"}');
if (!str_contains($ready,'{"status":"ready"}') || !str_contains($denied,'Status: 401') ||
    !str_contains(strtolower($denied),'cache-control: no-store') || !str_contains($denied,'"code":"UNAUTHORIZED"')) {
    throw new RuntimeException('FastCGI smoke failed.');
}
function response(string $raw): object
{
    return json_decode(explode("\r\n\r\n",$raw,2)[1], flags:JSON_THROW_ON_ERROR);
}
function tokenAlgorithm(string $token): string
{
    return json_decode(sodium_base642bin(explode('.',$token)[0],SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
        flags:JSON_THROW_ON_ERROR)->alg;
}
if (($argv[1] ?? '') === 'verify-cutover') {
    $session = json_decode(file_get_contents('/fixture-session'),flags:JSON_THROW_ON_ERROR);
    $body = json_encode(['appId'=>json_decode($session->login,flags:JSON_THROW_ON_ERROR)->appId],JSON_THROW_ON_ERROR);
    if (!str_contains(probe('/api/v1/get','POST',$body,$session->legacy),'Status: 401')) {
        throw new RuntimeException('Classical session survived signing cutover.');
    }
    $fresh = response(probe('/api/v1/auth/token','POST',$session->login))->accessToken;
    $restored = response(probe('/api/v1/get','POST',$body,$fresh,'bEaReR'));
    if (tokenAlgorithm($fresh) !== 'ML-DSA-65' || $restored->version !== 1 || $restored->configuration->mountedSecrets !== true) {
        throw new RuntimeException('Original owner could not access the pre-upgrade configuration.');
    }
    echo '{"readVersion":1}';
    exit(0);
}
$accepted = probe('/api/v1/put','POST','{"configuration":{"mountedSecrets":true}}');
if (!str_contains($accepted,'Status: 202') || !preg_match('/^X-Correlation-Id: ([0-9a-f-]{36})\r?$/mi',$accepted,$trace)) {
    throw new RuntimeException('FastCGI registration failed.');
}
$op = response($accepted);
$login = json_encode(['appId'=>$op->appId,'ownerId'=>$op->ownerId,'credential'=>$op->ownerCredential],JSON_THROW_ON_ERROR);
for ($i=0;$i<150;++$i) {
    $status = response(probe('/api/v1/operations/'.$op->operationId.'/lookup','POST',$login));
    if (($status->status ?? '') === 'completed') {
        break;
    }
    usleep(150000);
}
if ($i === 150) {
    throw new RuntimeException('Registration did not commit through the production worker.');
}
$token = response(probe('/api/v1/auth/token','POST',$login))->accessToken;
if (($argv[1] ?? '') === 'save-legacy') {
    if (tokenAlgorithm($token) !== 'EdDSA' || file_put_contents('/fixture-session',json_encode(['login'=>$login,'legacy'=>$token],JSON_THROW_ON_ERROR)) === false) {
        throw new RuntimeException('Could not preserve the synthetic legacy session for the upgrade test.');
    }
}
$read = response(probe('/api/v1/get','POST',json_encode(['appId'=>$op->appId]),$token));
if ($read->version !== 1 || $read->configuration->mountedSecrets !== true) {
    throw new RuntimeException('Authenticated FastCGI read failed.');
}
echo json_encode(['ready'=>true,'unauthenticatedRead'=>401,'noStore'=>true,'registration'=>202,'readVersion'=>$read->version,
    'operationId'=>$op->operationId,'correlationId'=>$trace[1]],JSON_THROW_ON_ERROR).PHP_EOL;
