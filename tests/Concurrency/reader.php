<?php

declare(strict_types=1);

use CCS\Api\Problem;
use CCS\Runtime;

require dirname(__DIR__,2).'/bootstrap.php';
$request = json_decode(stream_get_contents(STDIN),flags:JSON_THROW_ON_ERROR);
$api = Runtime::service();
echo $api->db->row('SELECT pg_backend_pid() AS pid')['pid'].PHP_EOL;
flush();
try {
    [$status] = $api->handle($request->method,$request->route,$request->body,$request->token);
} catch (Problem $failure) {
    $status = $failure->status;
}
echo $status.PHP_EOL;
