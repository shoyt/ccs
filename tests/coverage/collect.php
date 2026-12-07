<?php

declare(strict_types=1);

// Test image only. Install as auto_prepend_file so PHP subprocesses also record their work.
$collectCoverage = static function (): void {
    $output = getenv('CCS_COVERAGE_DIR');
    if (!$output) { return; }
    if (!extension_loaded('xdebug') || !in_array('coverage',xdebug_info('mode'),true) || !is_dir($output)) {
        throw new RuntimeException('Test coverage driver or output directory unavailable.');
    }
    $root = '/app';
    $paths = ["$root/src/","$root/bin/","$root/public/","$root/bootstrap.php"];
    xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE,XDEBUG_PATH_INCLUDE,$paths);
    xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE | XDEBUG_CC_BRANCH_CHECK);
    $runId = bin2hex(random_bytes(12));
    $pending = "$output/$runId.pending";
    if (file_put_contents($pending,basename($_SERVER['SCRIPT_FILENAME'] ?? 'unknown')) === false) {
        throw new RuntimeException('Cannot open coverage receipt.');
    }
    $pid = getmypid();
    register_shutdown_function(static function () use ($output,$root,$paths,$runId,$pending,$pid): void {
        $result = [];
        foreach (xdebug_get_code_coverage() as $path=>$data) {
            if ($path !== $paths[3] && !str_starts_with($path,$paths[0]) &&
                !str_starts_with($path,$paths[1]) && !str_starts_with($path,$paths[2])) {
                continue;
            }
            $name = substr($path,strlen($root)+1);
            $lines = $branches = $edges = [];
            foreach ($data['lines'] as $line=>$hits) {
                if ($hits !== -2) { $lines[$line] = $hits > 0; }
            }
            foreach ($data['functions'] as $function=>$graph) {
                foreach ($graph['branches'] as $index=>$branch) {
                    $id = "$function@$index";
                    $branches[$id] = $branch['hit'] > 0;
                    if (count($branch['out']) > 1) {
                        foreach ($branch['out'] as $slot=>$target) {
                            $edges["$id>$slot:$target"] = ($branch['out_hit'][$slot] ?? 0) > 0;
                        }
                    }
                }
            }
            $result[$name] = ['sha256'=>hash_file('sha256',$path),'lines'=>$lines,'branches'=>$branches,'decisionEdges'=>$edges];
        }
        $file = "$output/$runId-".getmypid().'.json';
        if (file_put_contents($file,json_encode($result,JSON_THROW_ON_ERROR)) === false) {
            throw new RuntimeException('Cannot persist coverage receipt.');
        }
        if (getmypid() === $pid && !unlink($pending)) {
            throw new RuntimeException('Cannot complete coverage receipt.');
        }
    });
};
$collectCoverage();
unset($collectCoverage);
