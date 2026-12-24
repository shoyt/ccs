<?php

declare(strict_types=1);

use CCS\Api\Problem;
use CCS\Configuration\DocumentJson;
use CCS\Runtime;

require dirname(__DIR__) . '/bootstrap.php';
ini_set('display_errors', '0');
header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$correlation = \CCS\Api\Input::uuid();
header('X-Correlation-Id: '.$correlation);
$path = '';
// FastCGI exposes CGI variables as strings. Reject malformed request metadata before dispatch.
$serverString = static function (string $name): string {
    $value = $_SERVER[$name] ?? '';
    if (!is_string($value)) {throw new Problem(400,'INVALID_REQUEST','Invalid request metadata.');}
    return $value;
};
$body = new stdClass();
try {
    $path = explode('?',$serverString('REQUEST_URI'),2)[0];
    $method = $serverString('REQUEST_METHOD');
    if ($method === 'GET' && $path === '/health/live') {
        $status = 200;
        $response = ['status'=>'live'];
    } else {
        if (($_SERVER['HTTPS'] ?? '') !== 'on' && getenv('CCS_INTERNAL_HTTP') !== '1') {
            throw new Problem(403, 'HTTPS_REQUIRED', 'HTTPS required.');
        }
        if ($_SERVER['QUERY_STRING'] ?? '') {
            throw new Problem(400, 'QUERY_UNSUPPORTED', 'Use a request body.');
        }
        $assets = [
            '/console'=>['console.html','text/html'], '/console/'=>['console.html','text/html'],
            '/console/console.js'=>['console.js','text/javascript'], '/console/json.js'=>['json.js','text/javascript'],
            '/console/console.css'=>['console.css','text/css'],
        ];
        if ($method === 'GET' && isset($assets[$path])) {
            [$file,$media] = $assets[$path];
            header('Content-Type: '.$media.'; charset=utf-8');
            header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
            header('Referrer-Policy: no-referrer');
            readfile(__DIR__.'/'.$file);
            exit;
        }
        $service = Runtime::service();
        $header = isset($_SERVER['HTTP_AUTHORIZATION']) ? $serverString('HTTP_AUTHORIZATION') : null;
        $token = null;
        if ($header !== null) {
            $token = strncasecmp($header, 'bearer ', 7) === 0 ? substr($header, 7) : '';
        }
        if ($method === 'GET' && $path === '/metrics') {
            $file = getenv('CCS_METRICS_TOKEN_FILE');
            $bytes = $file && is_readable($file) ? file_get_contents($file) : false;
            $expected = is_string($bytes) ? trim($bytes) : '';
            if ($expected === '' || !hash_equals($expected, $token ?? '')) {
                throw new Problem(403, 'FORBIDDEN', 'Metrics credentials required.');
            }
            $row = $service->db->row("SELECT
                (SELECT count(*) FROM outbox_events) AS ccs_pending_operations,
                (SELECT coalesce(extract(epoch FROM now()-min(o.accepted_at)),0) FROM operations o JOIN outbox_events e ON e.operation_id=o.id) AS ccs_oldest_pending_seconds,
                (SELECT count(*) FROM notification_deliveries WHERE status='undelivered') AS ccs_undelivered_callbacks,
                (SELECT count(*) FROM notification_deliveries WHERE recovery_audit_id IS NOT NULL AND status='undelivered') AS ccs_undelivered_recovery_notices,
                (SELECT count(*) FROM notification_deliveries WHERE recovery_audit_id IS NOT NULL AND status='pending') AS ccs_pending_recovery_notices,
                (SELECT count(*) FROM notification_deliveries WHERE status='pending') AS ccs_pending_callbacks");
            if ($row === null) {throw new RuntimeException('Metrics unavailable.');}
            $lines = [];
            foreach ($row as $metric=>$value) {
                if (!is_numeric($value)) {throw new RuntimeException('Invalid numeric metric.');}
                $lines[] = $metric . ' ' . $value;
            }
            foreach ($service->db->query('SELECT id,extract(epoch FROM last_update)::bigint AS seen FROM worker_health') as $worker) {
                if (!is_array($worker) || !is_string($worker['id'] ?? null) ||
                    !in_array($worker['id'],['dispatch','consume','notify','maintain'],true) || !is_int($worker['seen'] ?? null)) {
                    throw new RuntimeException('Invalid worker metric.');
                }
                $lines[] = 'ccs_worker_last_ready_unixtime{role="'.$worker['id'].'"} '.$worker['seen'];
            }
            $lines[] = 'ccs_key_rotation_unixtime '.Runtime::keys()->load()[4];
            foreach (['backup','verify'] as $job) {
                $state = getenv('CCS_'.strtoupper($job).'_STATUS_FILE');
                if ($state) {
                    $bytes = is_readable($state) ? file_get_contents($state) : '{}';
                    $last = is_string($bytes) ? json_decode($bytes,true,flags:JSON_THROW_ON_ERROR) : null;
                    if (!is_array($last) || !is_int($last['completedAt'] ?? 0)) {throw new RuntimeException('Invalid backup metric.');}
                    $lines[] = 'ccs_backup_last_success_unixtime{job="'.$job.'"} '.(int)($last['completedAt'] ?? 0);
                    $failed = is_readable($state.'.failed') ? (int)file_get_contents($state.'.failed') : 0;
                    $lines[] = 'ccs_backup_last_failure_unixtime{job="'.$job.'"} '.$failed;
                }
            }
            header('Content-Type: text/plain; version=0.0.4');
            echo implode("\n",$lines)."\n";
            exit;
        } elseif ($method === 'GET' && $path === '/health/ready') {
            $service->db->row('SELECT id FROM configurations LIMIT 1');
            $status = 200;
            $response = ['status'=>'ready'];
        } else {
            \CCS\Api\Admission::check($service->db, $serverString('REMOTE_ADDR'), $path);
            if ($method === 'POST') {
                $media = trim(explode(';', $serverString('CONTENT_TYPE'), 2)[0]);
                if (strcasecmp($media, 'application/json') !== 0) {
                    throw new Problem(415, 'UNSUPPORTED_MEDIA_TYPE', 'Use Content-Type application/json.');
                }
                $limit = (int) (getenv('CCS_MAX_BODY') ?: 2097152);
                if ($limit < 1 || $limit > 2147483647) {throw new RuntimeException('Invalid request size limit.');}
                $raw = file_get_contents('php://input', false, null, 0, $limit + 1);
                if ($raw === false) {throw new RuntimeException('Request body unavailable.');}
                if (strlen($raw) > $limit) {
                    throw new Problem(413, 'BODY_TOO_LARGE', 'Request too large.');
                }
                try {
                    $depth = max(4, min(256, (int) (getenv('CCS_MAX_DEPTH') ?: 64)));
                    $decoded = DocumentJson::decode($raw, $depth, uniqueMembers: true);
                } catch (JsonException) {
                    throw new Problem(400, 'INVALID_JSON', 'Invalid JSON body.');
                }
                if (!$decoded instanceof stdClass) {
                    throw new Problem(400, 'INVALID_REQUEST', 'Expected an object.');
                }
                $body = $decoded;
            }
            [$status, $response] = $service->handle($method, $path, $body, $token, $correlation);
        }
    }
} catch (Throwable $error) {
    $status = $error instanceof Problem ? $error->status : 503;
    $errors = $error instanceof Problem ? $error->errors : [['code'=>'SERVICE_UNAVAILABLE','message'=>'Service unavailable.']];
    $response = $path === '/api/v1/get' ? ['appId'=>is_string($body->appId ?? null) ? $body->appId : null,'version'=>null,'lastUpdate'=>null,'configuration'=>null,'errors'=>$errors] : ['errors'=>$errors];
    if ($error instanceof Problem) {
        $response = $error->metadata + $response;
    } else {
        error_log(json_encode(['event'=>'request_failed','correlationId'=>$correlation,'category'=>get_class($error)],JSON_THROW_ON_ERROR));
    }
}
http_response_code($status);
echo DocumentJson::encode($response);
