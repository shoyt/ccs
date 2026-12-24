<?php

declare(strict_types=1);

// These earlier releases and staging kits authenticate the original bytes.
$historical = [
    'docs/qualification/candidate-build.json' => '728a152f322e00c3ef162dbc0c8c83311a35603f25803d0033993f09f05e2688',
    'docs/qualification/hardening/repeat-build.json' => '0393176bb9897810e25e8b3895fa0f498940a1b756b4725c2470bbf28b08934c',
    'docs/test-results/hardening-build.json' => 'b6cd629877a656cc1d015dc31baa02ee5b20f905193fdd9f1d4aef9002c64f6e',
];
chdir(dirname(__DIR__));
$git = proc_open(['git', 'ls-files', '--eol', '-z'], [1 => ['pipe', 'w']], $pipes);
if (!is_resource($git)) {
    exit(1);
}
$listing = stream_get_contents($pipes[1]);
fclose($pipes[1]);
if (proc_close($git) !== 0 || !$listing) {
    exit(1);
}
$failed = 0;
foreach (explode("\0", rtrim($listing, "\0")) as $entry) {
    [$info, $path] = explode("\t", $entry, 2);
    if (isset($historical[$path])) {
        if (hash_file('sha256', $path) !== $historical[$path]) {
            fwrite(STDERR, "Historical receipt bytes changed in $path\n");
            ++$failed;
        }
        continue;
    }
    if (preg_match('/\b[iw]\/(?:mixed|crlf)\b/', $info)) {
        fwrite(STDERR, "Non-LF line endings in $path\n");
        ++$failed;
    }
}
if ($failed === 0) {
    echo "Verified LF line endings in the Git index and checkout.\n";
}
exit($failed === 0 ? 0 : 1);
