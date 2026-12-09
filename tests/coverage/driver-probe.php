<?php

declare(strict_types=1);

use CCS\Tests\Coverage\Sample;

// Run independently of the production inventory with the same Xdebug build.
$sample = __DIR__.'/driver-sample.php';
xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE | XDEBUG_CC_BRANCH_CHECK);
require $sample;
$cleanups = 0;
$results = [Sample\sum([]), Sample\sum([3]), Sample\guarded(false, $cleanups),
    Sample\guarded(true, $cleanups), $cleanups, Sample\lowercase('ABC')];
$results[] = Sample\requireResult(true);
try {
    Sample\requireResult(false);
    throw new RuntimeException('Expected the missing result to be rejected.');
} catch (UnderflowException) {
    $results[] = 'missing';
}
if ($results !== [0, 3, 'ok', 'caught', 2, 'abc', 1, 'missing']) {
    throw new RuntimeException('Unexpected PHP behavior during driver calibration.');
}
$switch = array_map(Sample\choose(...),['alpha','beta','gamma','delta','epsilon','absent']);
$handled = Sample\catchOne(new UnderflowException());
$propagated = false;
try {
    Sample\catchOne(new OverflowException());
} catch (OverflowException) {
    $propagated = true;
}
if ($switch !== [1,2,3,4,5,0] || $handled !== 'handled' || !$propagated) {
    throw new RuntimeException('Unexpected switch or exception result.');
}
$edges = [];
foreach (xdebug_get_code_coverage()[$sample]['functions'] as $name => $function) {
    foreach ($function['branches'] as $branch) {
        if (count($branch['out']) > 1) {
            $edges[] = ['function'=>$name, 'opcode'=>$branch['op_end'], 'targets'=>$branch['out'],
                'hits'=>$branch['out_hit']];
        }
    }
}
xdebug_stop_code_coverage();
echo json_encode(['observations'=>$results,'switchResults'=>$switch,'exceptionPropagated'=>$propagated,
    'driverEdges'=>$edges], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
