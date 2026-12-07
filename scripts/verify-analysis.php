<?php

declare(strict_types=1);

// Compare individual maximum-level diagnostics. Removing a finding cannot offset a new finding elsewhere.
$root = dirname(__DIR__);
$baseline = fopen($argv[2] ?? $root.'/docs/qualification/candidate-phpstan.csv', 'rb');
if (!$baseline || fgetcsv($baseline, escape:'') !== ['file','line','rule','diagnostic']) {
    throw new RuntimeException('Invalid PHPStan diagnostic register.');
}
$allowed = [];
while (($row = fgetcsv($baseline, escape:'')) !== false) {
    if (count($row) !== 4 || !ctype_digit($row[1]) || $row[2] === '' || $row[3] === '') {
        throw new RuntimeException('Incomplete PHPStan baseline entry.');
    }
    $key = json_encode([$row[0],$row[2],$row[3]], JSON_THROW_ON_ERROR);
    $allowed[$key] = ($allowed[$key] ?? 0) + 1;
}
fclose($baseline);
$report = json_decode(file_get_contents($argv[1] ?? throw new RuntimeException('Supply the PHPStan JSON report.')),
    true, flags: JSON_THROW_ON_ERROR);
if (($report['totals']['errors'] ?? null) !== 0 || ($report['errors'] ?? null) !== [] || !is_array($report['files'] ?? null)) {
    throw new RuntimeException('PHPStan analysis incomplete.');
}
$checked = $new = 0;
foreach ($report['files'] as $file=>$details) {
    $file = str_replace('\\','/',$file);
    foreach ([str_replace('\\','/',$root).'/', '/app/'] as $prefix) {
        if (str_starts_with($file,$prefix)) {
            $file = substr($file,strlen($prefix));
            break;
        }
    }
    if (!is_array($details['messages'] ?? null) || $details['errors'] !== count($details['messages'])) {
        throw new RuntimeException('Incomplete PHPStan file diagnostics.');
    }
    foreach ($details['messages'] as $item) {
        ++$checked;
        $key = json_encode([$file,$item['identifier'],$item['message']], JSON_THROW_ON_ERROR);
        if (($allowed[$key] ?? 0) > 0) {
            --$allowed[$key];
        } else {
            ++$new;
            fwrite(STDERR,$file.' line '.$item['line'].' '.$item['identifier'].PHP_EOL);
        }
    }
}
if ($checked !== ($report['totals']['file_errors'] ?? null)) {
    throw new RuntimeException('PHPStan reported inconsistent diagnostic totals.');
}
echo "$checked maximum-level diagnostics, $new outside the recorded baseline.\n";
exit($new === 0 ? 0 : 1);
