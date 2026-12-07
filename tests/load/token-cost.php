<?php

declare(strict_types=1);

use CCS\Api\Input;
use CCS\Crypto\KeyStore;

require '/app/bootstrap.php';
$store = new KeyStore(sys_get_temp_dir().'/ccs-token-cost-'.bin2hex(random_bytes(12)));
$store->initialize();
[, $tokens] = $store->load();
$actor = ['appId'=>Input::uuid(),'credentialId'=>Input::uuid(),'type'=>'owner','sub'=>Input::uuid()];
$now = time();
$times = ['sign'=>[], 'verify'=>[]];
for ($i = 0; $i < 1010; ++$i) {
    $start = hrtime(true);
    $jwt = $tokens->issue($actor,$now);
    $signed = hrtime(true);
    $claims = $tokens->verify($jwt,$now);
    $done = hrtime(true);
    if ($claims['sub'] !== $actor['sub']) {
        throw new RuntimeException('Unexpected benchmark identity.');
    }
    if ($i >= 10) {
        $times['sign'][] = ($signed-$start)/1000;
        $times['verify'][] = ($done-$signed)/1000;
    }
}
$header = json_decode(sodium_base642bin(explode('.',$jwt)[0],SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),true,flags:JSON_THROW_ON_ERROR);
$report = ['algorithm'=>$header['alg'],'samples'=>1000,'bearerValueBytes'=>strlen('Bearer '.$jwt),'unit'=>'microseconds'];
foreach ($times as $action=>$series) {
    sort($series,SORT_NUMERIC);
    foreach (['p50'=>500,'p95'=>950,'p99'=>990,'p99.9'=>999] as $label=>$rank) {
        $report[$action][$label] = $series[$rank-1];
    }
}
echo json_encode($report,JSON_THROW_ON_ERROR).PHP_EOL;
