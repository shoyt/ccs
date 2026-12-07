<?php

declare(strict_types=1);

use CCS\Crypto\WrapBudget;
use CCS\Runtime;

require dirname(__DIR__,2).'/bootstrap.php';
if (Runtime::db()->row('SELECT current_database() AS name')['name'] !== 'ccs_test') {
    throw new RuntimeException('Use a disposable ccs_test database.');
}
$id = hash('sha256',random_bytes(32));
$budget = new WrapBudget();
$budget->enroll($id);
$samples = [];
for ($i=0;$i<250;++$i) {
    $start = hrtime(true);
    $budget->reserve($id);
    $samples[] = (hrtime(true)-$start)/1e6;
}
$budget->retire($id);
sort($samples,SORT_NUMERIC);
echo json_encode(['serialReservations'=>count($samples),'unit'=>'ms','p50'=>$samples[124],
    'p95'=>$samples[237],'p99'=>$samples[247]],JSON_THROW_ON_ERROR).PHP_EOL;
