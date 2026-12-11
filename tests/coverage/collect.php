<?php

declare(strict_types=1);

// Test image only. Install as auto_prepend_file so PHP subprocesses also record their work.
$collectCoverage = static function (): void {
    $output = getenv('CCS_COVERAGE_DIR');
    if (!$output) { return; }
    require_once __DIR__.'/BranchGraph.php';
    if (!extension_loaded('xdebug') || !in_array('coverage',xdebug_info('mode'),true) || !is_dir($output)) {
        throw new RuntimeException('Test coverage driver or output directory unavailable.');
    }
    $root = '/app';
    $paths = ["$root/src/","$root/bin/","$root/public/","$root/bootstrap.php"];
    $alreadyIncluded = array_fill_keys(get_included_files(),true);
    xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE,XDEBUG_PATH_INCLUDE,$paths);
    xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE | XDEBUG_CC_BRANCH_CHECK);
    $runId = bin2hex(random_bytes(12));
    $pending = "$output/$runId.pending";
    if (file_put_contents($pending,basename($_SERVER['SCRIPT_FILENAME'] ?? 'unknown')) === false) {
        throw new RuntimeException('Cannot open coverage receipt.');
    }
    $pid = getmypid();
    $finish = static function () use ($output,$root,$paths,$runId,$pending,$pid,$alreadyIncluded): void {
        $result = [];
        $opcacheActive = (bool)opcache_get_status(false);
        foreach (xdebug_get_code_coverage() as $path=>$data) {
            if ($path !== $paths[3] && !str_starts_with($path,$paths[0]) &&
                !str_starts_with($path,$paths[1]) && !str_starts_with($path,$paths[2])) {
                continue;
            }
            $name = substr($path,strlen($root)+1);
            $lines = [];
            foreach ($data['lines'] as $line=>$hits) {
                if ($hits !== -2) { $lines[$line] = $hits > 0; }
            }
            $result[$name] = ['sha256'=>hash_file('sha256',$path),'lines'=>$lines,
                'collector'=>['sapi'=>PHP_SAPI,'entry'=>basename($_SERVER['SCRIPT_FILENAME'] ?? 'unknown'),
                    'opcacheActive'=>$opcacheActive,'includedBeforeCoverage'=>isset($alreadyIncluded[$path])]]
                + \CCS\Tests\Coverage\BranchGraph::measure($data['functions']);
        }
        $file = "$output/$runId-".getmypid().'.json';
        if (file_put_contents($file,json_encode($result,JSON_THROW_ON_ERROR)) === false) {
            throw new RuntimeException('Cannot persist coverage receipt.');
        }
        if (getmypid() === $pid && !unlink($pending)) {
            throw new RuntimeException('Cannot complete coverage receipt.');
        }
    };
    register_shutdown_function($finish);
    // Only the instrumented callback fault fixture requests this signal. Record every hit
    // up to interruption, then die before any more application PHP or shutdown code runs.
    if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === '/app/tests/System/callback-attempt.php' &&
        ($_SERVER['argv'][1] ?? '') === '--checkpoint-kill') {
        pcntl_async_signals(true);
        pcntl_signal(SIGUSR1,static function () use ($finish): void {
            $finish();
            posix_kill(getmypid(),SIGKILL);
            throw new RuntimeException('Callback fixture survived SIGKILL.');
        });
    }
};
$collectCoverage();
unset($collectCoverage);
