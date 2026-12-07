<?php

declare(strict_types=1);

// Compile scripts without invoking their API, worker, migration or backup entry points.
if (getenv('CCS_COVERAGE_DIR') === false || !extension_loaded('xdebug') || !opcache_get_status(false)) {
    throw new RuntimeException('Inventory requires test coverage and CLI opcode compilation.');
}
$root = dirname(__DIR__,2);
foreach (['bootstrap.php','src','bin','public'] as $name) {
    $path = "$root/$name";
    $files = is_file($path) ? [$path] : new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS));
    foreach ($files as $entry) {
        $file = (string)$entry;
        if (str_ends_with($file,'.php') && !opcache_compile_file($file)) {
            throw new RuntimeException('Cannot compile '.basename($file));
        }
    }
}
