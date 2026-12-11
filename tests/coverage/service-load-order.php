<?php

declare(strict_types=1);

use CCS\Api\Service;
use CCS\Auth\Credentials;
use CCS\Operations\Operations;
use CCS\Persistence\Database;
use CCS\Tests\Coverage\BranchGraph;

// Run each mode in a fresh instrumented CLI process. The constructor only stores its dependencies.
require '/app/bootstrap.php';
require_once __DIR__.'/BranchGraph.php';
$order = $argv[1] ?? '';
if (!in_array($order,['before','after'],true) || getenv('CCS_COVERAGE_DIR') || !extension_loaded('xdebug')) {
    throw new RuntimeException('Supply before or after in the isolated coverage image, outside a measurement.');
}
$path = '/app/src/Api/Service.php';
if ($order === 'before') {require $path;}
xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE,XDEBUG_PATH_INCLUDE,['/app/src/']);
xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE | XDEBUG_CC_BRANCH_CHECK);
if ($order === 'after') {require $path;}
$unconnected = static fn (string $class): object => (new ReflectionClass($class))->newInstanceWithoutConstructor();
new Service($unconnected(Database::class),$unconnected(Credentials::class),$unconnected(Operations::class),'fixture');
$file = xdebug_get_code_coverage()[$path];
xdebug_stop_code_coverage();
$graph = BranchGraph::measure($file['functions']);
echo json_encode(['loaded'=>$order,'sourceSha256'=>hash_file('sha256',$path),'graphSha256'=>$graph['graphSha256'],
    'blocks'=>count($graph['branches']),'edges'=>count($graph['decisionEdges'])],JSON_THROW_ON_ERROR),PHP_EOL;
