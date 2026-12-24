<?php

declare(strict_types=1);

use CCS\Runtime;

require dirname(__DIR__,2) . '/bootstrap.php';
$input = json_decode(stream_get_contents(STDIN), flags: JSON_THROW_ON_ERROR);
$service = Runtime::service();
if (isset($input->route)) {
    try {
        [, $response] = $service->handle('POST',$input->route,$input->body,null);
        echo json_encode(['issued'=>isset($response['ownerCredential']),'generation'=>$response['generation'] ?? null],JSON_THROW_ON_ERROR);
    } catch (CCS\Api\Problem $problem) {
        echo json_encode(['error'=>$problem->errors[0]['code']],JSON_THROW_ON_ERROR);
    }
    return;
}
if (isset($input->operationId)) {
    echo $service->db->row('SELECT pg_backend_pid() AS pid')['pid'].PHP_EOL;
    fflush(STDOUT);
    $service->ops->process($input->operationId);
    return;
}
$actor = $input->token === null ? null : $service->auth->principal($input->token);
try {
    $result = $service->ops->accept($input->body, $actor);
} catch (CCS\Api\Problem $problem) {
    echo json_encode(['error'=>$problem->errors[0]['code']], JSON_THROW_ON_ERROR);
    exit(0);
}
if ($input->process) {
    $service->ops->process($result['operationId']);
}
echo json_encode(['id'=>$result['operationId'],'bootstrap'=>isset($result['ownerCredential'])], JSON_THROW_ON_ERROR);
