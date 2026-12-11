<?php

declare(strict_types=1);

use CCS\Tests\Coverage\BranchGraph;

require_once __DIR__.'/BranchGraph.php';

try {
    if (count($argv) !== 4) {throw new RuntimeException('Expected inventory directory, run directory and new report directory.');}
    [, $inventory,$runs,$output] = $argv;
    $root = dirname(__DIR__,2);
    $scope = ['bootstrap.php'=>true];
    foreach (['src','bin','public'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir",FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $scope[str_replace('\\','/',substr($file->getPathname(),strlen($root)+1))] = true;
            }
        }
    }
    $map = [];
    $graphs = [];
    $shapes = [];
    $interrupted = [];
    foreach ([[$inventory,false],[$runs,true]] as [$dir,$executed]) {
        foreach (glob("$dir/*.pending") ?: [] as $marker) {
            $interrupted[] = basename($marker);
        }
        if (!($files = glob("$dir/*.json"))) {
            throw new RuntimeException('Missing or interrupted instrumented process.');
        }
        foreach ($files as $file) {
            $receipt = json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
            foreach ($receipt as $name=>$data) {
                if (!isset($scope[$name]) || hash_file('sha256',"$root/$name") !== $data['sha256']) {
                    throw new RuntimeException('Coverage source mismatch.');
                }
                if (!$executed && !isset($graphs[$name])) {
                    $graphs[$name] = $data['graphSha256'] ?? null;
                    $shapes[$name] = $data['shape'] ?? [];
                }
                try {
                    BranchGraph::check($name,$graphs[$name] ?? null,$data['graphSha256'] ?? null,
                        $shapes[$name] ?? [],$data['shape'] ?? []);
                } catch (RuntimeException $error) {
                    throw new RuntimeException($error->getMessage().' Receipt '.basename($file).' '.
                        json_encode($data['collector'] ?? [],JSON_THROW_ON_ERROR), previous:$error);
                }
                foreach (['lines','branches','decisionEdges'] as $kind) {
                    $map[$name][$kind] ??= [];
                    foreach ($data[$kind] as $id=>$hit) {
                        if (!is_bool($hit)) {throw new RuntimeException('Invalid coverage counter.');}
                        $map[$name][$kind][$id] = ($map[$name][$kind][$id] ?? false) || ($executed && $hit);
                    }
                }
            }
        }
        if (array_diff_key($scope,$map)) {
            throw new RuntimeException('Incomplete production source inventory: '.implode(', ',array_keys(array_diff_key($scope,$map))));
        }
    }
    $totals = [];
    $perFile = [];
    ksort($map);
    $html = '<!doctype html><meta charset="utf-8"><title>CCS PHP coverage</title><h1>CCS PHP coverage</h1><table><thead><tr><th>File</th><th>Lines</th><th>Basic blocks</th><th>Decision edges</th></tr></thead><tbody>';
    foreach ($map as $name=>$metrics) {
        $html .= '<tr><th>'.htmlspecialchars($name).'</th>';
        foreach ($metrics as $kind=>$values) {
            $hits = count(array_filter($values));
            $total = count($values);
            $totals[$kind]['covered'] = ($totals[$kind]['covered'] ?? 0)+$hits;
            $totals[$kind]['applicable'] = ($totals[$kind]['applicable'] ?? 0)+$total;
            $perFile[$name][$kind] = ['covered'=>$hits,'applicable'=>$total,'uncovered'=>array_keys(array_filter($values,static fn ($hit)=>!$hit))];
            $html .= "<td>$hits / $total</td>";
        }
        $perFile[$name]['sha256'] = hash_file('sha256',"$root/$name");
        $perFile[$name]['graphSha256'] = $graphs[$name];
        $html .= '</tr>';
    }
    if (!mkdir($output,0700)) {throw new RuntimeException('Choose a new coverage report directory.');}
    $summary = ['format'=>2,'driver'=>'Xdebug','criticalScope'=>'all production PHP','interruptedReceipts'=>$interrupted,'totals'=>$totals,'files'=>$perFile];
    $json = json_encode($summary,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
    if (file_put_contents("$output/coverage.json",$json) !== strlen($json) ||
        file_put_contents("$output/index.html",$html.'</tbody></table>') === false) {throw new RuntimeException('Could not write coverage report.');}
    echo json_encode($totals,JSON_THROW_ON_ERROR).PHP_EOL;
    // All production PHP participates in a trust boundary, so the critical thresholds govern.
    foreach (['lines'=>95,'branches'=>90,'decisionEdges'=>90] as $kind=>$minimum) {
        if ($totals[$kind]['applicable'] <= 0 || 100*$totals[$kind]['covered'] < $minimum*$totals[$kind]['applicable']) {
            fwrite(STDERR,"Qualification coverage threshold missed for $kind.\n");
            $failed = true;
        }
    }
    if ($interrupted) {
        fwrite(STDERR,count($interrupted)." interrupted subprocess receipts. Counts are lower bounds.\n");
    }
    exit(isset($failed) || $interrupted ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR,$error->getMessage().PHP_EOL);
    exit(2);
}
