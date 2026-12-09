<?php

declare(strict_types=1);

// Exercise the packaged controller with the same certificate-only runtime role as PHP-FPM.
// Each CLI request gets fresh environment and server variables, including the startup-only limits.
if (isset($argv[1])) {
    if (str_starts_with($argv[1],'projection-')) {
        require __DIR__.'/projection-statement.php';
        require __DIR__.'/metrics-projection.php';
    }
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/metrics';
    $_SERVER['HTTPS'] = 'on';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer fixture';
    if ($argv[1] === 'metadata') {$_SERVER['REQUEST_URI'] = [];}
    if (in_array($argv[1],['size','input-unavailable'],true)) {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/v1/get';
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        if ($argv[1] === 'input-unavailable' && !stream_wrapper_unregister('php')) {
            throw new LogicException('Could not isolate the request input stream.');
        }
    }
    register_shutdown_function(static fn() => fwrite(STDERR,"\nHTTP ".(http_response_code() ?: 200)."\n"));
    require dirname(__DIR__,3).'/public/index.php';
    exit;
}

$dir = sys_get_temp_dir().'/ccs-metrics-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$base = getenv();
unset($base['CCS_BACKUP_STATUS_FILE'],$base['CCS_VERIFY_STATUS_FILE'],$base['CCS_METRICS_TOKEN_FILE']);
$run = static function (string $case,array $settings,int $status,?string $code = null) use ($base): string {
    $proc = proc_open([PHP_BINARY,__FILE__,$case],
        [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,env_vars:array_replace($base,$settings));
    $response = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($proc) !== 0 || !str_ends_with($errors,"HTTP $status\n")) {
        throw new RuntimeException("Unexpected controller status for $case.");
    }
    if ($code !== null && (json_decode($response,true,flags:JSON_THROW_ON_ERROR)['errors'][0]['code'] ?? null) !== $code) {
        throw new RuntimeException("Unexpected public error for $case.");
    }
    return $response;
};
try {
    $run('metadata',[],400,'INVALID_REQUEST');
    $run('metrics',[],403,'FORBIDDEN');
    $run('metrics',['CCS_METRICS_TOKEN_FILE'=>"$dir/missing"],403,'FORBIDDEN');
    $settings = ['CCS_METRICS_TOKEN_FILE'=>"$dir/token"];
    file_put_contents("$dir/token","\n");
    $run('metrics',$settings,403,'FORBIDDEN');
    file_put_contents("$dir/token","fixture\n");
    foreach (['aggregate','count','worker','id','role','time'] as $shape) {
        $response = $run('projection-'.$shape,$settings,503,'SERVICE_UNAVAILABLE');
        if (str_contains($response,'ccs_pending_operations')) {throw new LogicException('Exposed partial metrics.');}
    }
    $metrics = $run('metrics',$settings,200);
    if (!str_contains($metrics,'ccs_pending_operations ') || str_contains($metrics,'ccs_backup_last_success')) {
        throw new RuntimeException('Unexpected metrics with scheduler reporting disabled.');
    }
    $settings['CCS_BACKUP_STATUS_FILE'] = "$dir/state";
    if (!str_contains($run('metrics',$settings,200),'ccs_backup_last_success_unixtime{job="backup"} 0')) {
        throw new RuntimeException('Missing checkpoint should report zero successful backups.');
    }
    file_put_contents("$dir/state",'{"completedAt":"unavailable"}');
    $run('metrics',$settings,503,'SERVICE_UNAVAILABLE');
    file_put_contents("$dir/state",'{"completedAt":1234}');
    if (!str_contains($run('metrics',$settings,200),'ccs_backup_last_success_unixtime{job="backup"} 1234')) {
        throw new RuntimeException('Corrected scheduler checkpoint was not observed.');
    }
    foreach (['-1','2147483648'] as $value) {
        $run('size',['CCS_MAX_BODY'=>$value],503,'SERVICE_UNAVAILABLE');
    }
    $run('input-unavailable',[],503,'SERVICE_UNAVAILABLE');
} finally {
    foreach (['token','state'] as $name) {if (is_file("$dir/$name")) {unlink("$dir/$name");}}
    rmdir($dir);
}
echo "PASS controller metadata, metrics credentials, status-file recovery and request limits\n";
