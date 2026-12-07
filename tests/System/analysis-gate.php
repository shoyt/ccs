<?php

declare(strict_types=1);

$dir = sys_get_temp_dir().'/ccs-analysis-gate-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try {
    $baseline = "$dir/baseline.csv";
    file_put_contents($baseline,"file,line,rule,diagnostic\nsrc/Runtime.php,1,fixture.rule,previous\n");
    $issue = ['message'=>'previous','identifier'=>'fixture.rule','line'=>20];
    $cases = [
        'same diagnostic on another line'=>[[$issue],[],0],
        'removed diagnostic'=>[[],[],0],
        'new diagnostic replaces an old one'=>[[['message'=>'new']+$issue],[],1],
        'introduced second occurrence'=>[[$issue,$issue],[],1],
        'analyzer failed'=>[[],['Analysis aborted'],1],
    ];
    foreach ($cases as $label=>[$messages,$errors,$expected]) {
        $count = count($messages);
        $report = ['totals'=>['errors'=>count($errors),'file_errors'=>$count],'errors'=>$errors,
            'files'=>['/app/src/Runtime.php'=>['messages'=>$messages,'errors'=>$count]]];
        file_put_contents("$dir/input.json",json_encode($report,JSON_THROW_ON_ERROR));
        $p = proc_open([PHP_BINARY,dirname(__DIR__,2).'/scripts/verify-analysis.php',"$dir/input.json",$baseline],
            [1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($p)) {
            throw new RuntimeException('Could not run the analysis verifier.');
        }
        foreach ($pipes as $pipe) {
            stream_get_contents($pipe);
            fclose($pipe);
        }
        $exit = proc_close($p);
        if (($exit === 0) !== ($expected === 0)) {
            throw new RuntimeException("Unexpected analysis verdict for $label.");
        }
    }
    echo "Five maximum-level diagnostic comparisons verified.\n";
} finally {
    unlink($baseline);
    unlink("$dir/input.json");
    rmdir($dir);
}
