<?php

declare(strict_types=1);

use CCS\Runtime;

require dirname(__DIR__, 2).'/bootstrap.php';

if (getenv('CCS_FAULT_FIXTURE') !== 'disposable') {
    throw new RuntimeException('Run only inside the disposable promotion fixture.');
}
[$crypto] = Runtime::keys()->load();
$context = 'ccs:test:promotion-watermark';
if (($argv[1] ?? '') === 'create' && getenv('PGHOST') === 'postgres') {
    $s = Runtime::service();
    $reg = $s->ops->accept((object)['configuration'=>(object)['generation'=>1]], null);
    $s->ops->process($reg['operationId']);
    $identity = (object)['appId'=>$reg['appId'], 'ownerId'=>$reg['ownerId'], 'credential'=>$reg['ownerCredential']];
    $token = $s->auth->exchange($identity)['accessToken'];
    $marker = bin2hex(random_bytes(32));
    $write = $s->ops->accept((object)['appId'=>$reg['appId'], 'expectedVersion'=>1, 'writeMode'=>'partial',
        'configuration'=>(object)['watermark'=>$marker]], $s->auth->principal($token));
    $s->ops->process($write['operationId']);
    [, $view] = $s->handle('POST', '/api/v1/get', (object)['appId'=>$reg['appId'],'mode'=>'base'], $token);
    if ($view['version'] !== 2 || $view['configuration']->watermark !== $marker ||
        file_put_contents('/state/watermark.sha256', hash('sha256',$marker)."\n") !== 65) {
        throw new RuntimeException('Source watermark readback failed.');
    }
    echo json_encode($crypto->seal(compact('identity','marker'), $context), JSON_THROW_ON_ERROR);
} elseif (($argv[1] ?? '') === 'open' && getenv('PGHOST') === 'restore-db') {
    $fixture = $crypto->open(json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR), $context);
    echo json_encode($fixture, JSON_THROW_ON_ERROR);
} else {
    throw new RuntimeException('Unexpected watermark mode or database host.');
}
