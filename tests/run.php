<?php

declare(strict_types=1);

use CCS\Runtime;
use CCS\Persistence\Migrations;

require dirname(__DIR__) . '/bootstrap.php';
$db = Runtime::db();
if ($db->row('SELECT current_database() AS name')['name'] !== 'ccs_test') {
    throw new RuntimeException('Tests require a disposable ccs_test database.');
}
$phar = getenv('CCS_PHPUNIT') ?: '/tmp/phpunit-12.5.1.phar';
if (!is_file($phar) && !copy('https://phar.phpunit.de/phpunit-12.5.1.phar', $phar)) {
    throw new RuntimeException('PHPUnit download failed.');
}
if (hash_file('sha256',$phar) !== '21f4c1d4cb06d9f5dd3e4bebe53d99ae78f6529581d763c11bb7011d1f1c5953') {
    throw new RuntimeException('Unexpected PHPUnit artifact.');
}
Migrations::apply($db);
if (!file_exists(getenv('CCS_KEY_DIR'))) {
    Runtime::keys()->initialize();
}
$cmd = [PHP_BINARY,$phar,'--log-junit','docs/test-results/phpunit-container.xml','tests/Unit','tests/Integration','tests/Security','tests/Recovery','tests/Concurrency','tests/System'];
$process = proc_open($cmd, [STDIN,STDOUT,STDERR], $pipes);
$exit = proc_close($process);
$junit = simplexml_load_file('docs/test-results/phpunit-container.xml');
if ($junit !== false) {
    $suite = $junit->testsuite[0];
    $summary = ['php'=>PHP_VERSION, 'phpunit'=>'12.5.1', 'exitCode'=>$exit];
    foreach (['tests','assertions','errors','failures','skipped'] as $field) {
        $summary[$field] = (int)$suite[$field];
    }
    file_put_contents('docs/test-results/phpunit-summary.json',json_encode($summary,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL);
}
exit($exit);
