<?php

declare(strict_types=1);

// Translate a measured report back to the matching Xdebug inventory for source review.
use CCS\Tests\Coverage\BranchGraph;

require_once __DIR__.'/BranchGraph.php';
$dumpPath = $argv[2] ?? null;
if (($argc !== 2 && $argc !== 3) || !extension_loaded('xdebug') || !opcache_get_status(false)) {
    throw new RuntimeException('Supply a coverage report and enable Xdebug and CLI opcache.');
}
$files = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR)['files'];
$root = dirname(__DIR__, 2);
xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE | XDEBUG_CC_BRANCH_CHECK);
foreach ($files as $name=>$report) {
    $file = "$root/$name";
    if (!preg_match('~^(?:bootstrap\.php|(?:src|bin|public)/[a-zA-Z0-9_/-]+\.php)$~D', $name) ||
        realpath($file) !== $file ||
        hash_file('sha256', $file) !== $report['sha256'] || !opcache_compile_file($file)) {
        throw new RuntimeException("Coverage source or digest mismatch for $name.");
    }
}
$graphs = xdebug_get_code_coverage();
xdebug_stop_code_coverage();
$instructions = [];
if ($dumpPath !== null) {
    $symbol = $source = null;
    $listing = new SplFileObject($dumpPath);
    while (!$listing->eof()) {
        $line = rtrim($listing->fgets());
        if (preg_match('/^(\S.*):$/D', $line, $match)) {
            $symbol = $match[1];
            $source = null;
        } elseif ($symbol !== null && preg_match('~^\s*; (/app/[^:]+):(\d+-\d+)$~D', $line, $match)) {
            $source = $match[1];
            if (!isset($graphs[$source])) {continue;}
            $symbol = match (true) {
                $symbol === '$_main' => '{main}',
                str_starts_with($symbol, '{closure:') => "{closure:$source:$match[2]}",
                default => str_replace('::', '->', $symbol),
            };
        } elseif ($source !== null && isset($graphs[$source]) && preg_match('/^(\d+) (.+)$/D', $line, $match)) {
            $op = (int)$match[1];
            if (isset($instructions[$source][$symbol][$op])) {
                throw new RuntimeException("Ambiguous opcode in $source for $symbol at $op.");
            }
            $instructions[$source][$symbol][$op] = $match[2];
        }
    }
}
$columns = ['file','startLine','endLine','uncoveredDecisionEdge'];
if ($dumpPath !== null) {array_push($columns, 'endOpcode', 'instruction');}
fputcsv(STDOUT, $columns, escape:'');
foreach ($files as $name=>$report) {
    $functions = $graphs["$root/$name"]['functions'];
    BranchGraph::check($name, $report['graphSha256'], BranchGraph::measure($functions)['graphSha256']);
    $locations = [];
    foreach ($functions as $symbol=>$function) {
        $branches = $function['branches'];
        ksort($branches, SORT_NUMERIC);
        foreach (array_values($branches) as $index=>$branch) {
            $locations["$symbol@$index"] = [$branch['line_start'], $branch['line_end'], $symbol, $branch['op_end']];
        }
    }
    foreach ($report['decisionEdges']['uncovered'] as $edge) {
        $separator = strrpos($edge, '>');
        [$start,$end,$symbol,$opcode] = $locations[substr($edge, 0, $separator)];
        $row = [$name,$start,$end,$edge];
        if ($dumpPath !== null) {
            $row[] = $opcode;
            $row[] = $instructions["$root/$name"][$symbol][$opcode]
                ?? throw new RuntimeException("Missing instruction in $name for $edge.");
        }
        fputcsv(STDOUT, $row, escape:'');
    }
}
