<?php

declare(strict_types=1);

// Collect in-process source line coverage using the PHP distribution's own debugger.
if (PHP_SAPI !== 'phpdbg' || !function_exists('phpdbg_get_executable')) {
    throw new RuntimeException('This coverage check requires PHPDBG with opcode logging.');
}
require dirname(__DIR__, 2).'/bootstrap.php';
$phar = $argv[1] ?? '';
if (!is_file($phar) || hash_file('sha256', $phar) !== '21f4c1d4cb06d9f5dd3e4bebe53d99ae78f6529581d763c11bb7011d1f1c5953') {
    throw new RuntimeException('Supply the approved PHPUnit 12.5.1 PHAR.');
}
require $phar;
$root = dirname(__DIR__, 2);
$services = ($argv[2] ?? '') === '--services';
$suites = [__DIR__];
if ($services) {
    $db = CCS\Runtime::db();
    if ($db->row('SELECT current_database() AS name')['name'] !== 'ccs_test') {
        throw new RuntimeException('Service coverage requires the disposable ccs_test database.');
    }
    CCS\Persistence\Migrations::apply($db);
    if (!file_exists(getenv('CCS_KEY_DIR'))) {
        CCS\Runtime::keys()->initialize();
    }
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/src', FilesystemIterator::SKIP_DOTS)) as $entry) {
        if ($entry->getExtension() === 'php') {
            $files[] = $entry->getPathname();
        }
    }
    sort($files);
    $suites = array_map(static fn (string $name): string => "$root/tests/$name",
        ['Unit','Integration','Security','Recovery','Concurrency','System']);
} else {
    $files = glob($root.'/src/Configuration/*.php');
}
if (!$files) {
    throw new RuntimeException('No configuration source files found.');
}
foreach ($files as $file) {
    require_once $file;
}
phpdbg_start_oplog();
$status = (new PHPUnit\TextUI\Application())->run([$phar, '--no-configuration', '--do-not-cache-result', ...$suites]);
$executed = phpdbg_end_oplog();
if ($status !== 0) {
    exit($status);
}
$executable = phpdbg_get_executable();
$counts = [];
foreach ($files as $file) {
    $path = realpath($file);
    if (!$path || empty($executable[$path])) {
        throw new RuntimeException('Missing executable line map for '.basename($file));
    }
    $lines = $executable[$path];
    $hits = array_intersect_key($lines, $executed[$path] ?? []);
    $name = str_replace('\\','/',substr($file,strlen($root)+1));
    $counts[$name] = ['covered'=>count($hits), 'executable'=>count($lines),
        'uncovered'=>array_keys(array_diff_key($lines, $hits))];
}
echo PHP_EOL, json_encode(['phpdbg'=>PHP_VERSION,'sourceLineCoverage'=>$counts], JSON_THROW_ON_ERROR), PHP_EOL;
