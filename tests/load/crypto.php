<?php

declare(strict_types=1);

use CCS\Crypto\Envelope;

require dirname(__DIR__,2).'/bootstrap.php';
// In-memory envelope timing excludes storage, SQL, network, authentication and external key loading.
$crypto = new Envelope('benchmark',['benchmark'=>random_bytes(32)]);
$rows = [];
foreach ([1024,10240,102400,1048576] as $bytes) {
    $document = (object)['value'=>str_repeat('x',$bytes)];
    $seal = $open = [];
    for ($i=0;$i<51;++$i) {
        $start = hrtime(true);
        $envelope = $crypto->seal($document,'benchmark:1');
        $middle = hrtime(true);
        $restored = $crypto->open($envelope,'benchmark:1');
        $end = hrtime(true);
        if ($restored->value !== $document->value) {
            throw new RuntimeException('Envelope benchmark round trip failed.');
        }
        if ($i > 0) {
            $seal[] = ($middle-$start)/1e6;
            $open[] = ($end-$middle)/1e6;
        }
    }
    sort($seal);
    sort($open);
    $rows[] = ['bytes'=>$bytes,'samples'=>count($seal),'sealMedianMs'=>$seal[24],
        'sealP95Ms'=>$seal[47],'openMedianMs'=>$open[24],'openP95Ms'=>$open[47]];
}
echo json_encode($rows, JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
