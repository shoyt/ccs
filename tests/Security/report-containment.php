<?php

declare(strict_types=1);

// Inspect decoded names and values, including escaped JSON. Diagnostics never print report content.
function hasPrivateReportData(mixed $value): bool
{
    if (is_string($value)) {
        return preg_match('~[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\.[0-9a-f]{64}|eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+~i', $value) === 1;
    }
    if (is_array($value) || $value instanceof stdClass) {
        foreach ($value as $name => $item) {
            if (in_array(strtolower((string) $name), ['setup_data', 'credential', 'ownercredential', 'token', 'accesstoken', 'resulttoken', 'authorization', 'signingkey', 'password'], true)
                || hasPrivateReportData((string) $name) || hasPrivateReportData($item)) {
                return true;
            }
        }
    }
    return false;
}

/** @param list<string> $args */
function gitReportBytes(array $args): string
{
    $process = proc_open(['git', ...$args], [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Git report inventory is unavailable.');
    }
    $bytes = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || !is_string($bytes)) {
        throw new RuntimeException('Could not read the report inventory.');
    }
    return $bytes;
}

function reportAccepted(string|false $bytes): bool
{
    if (!is_string($bytes)) {return false;}
    try {
        $document = json_decode($bytes, flags: JSON_THROW_ON_ERROR);
        return !hasPrivateReportData($bytes) && !hasPrivateReportData($document);
    } catch (JsonException) {
        return false;
    }
}

chdir(dirname(__DIR__, 2));
$scope = ['docs/test-results/*', 'docs/qualification/*', 'docs/hardening-baseline.json'];
$index = gitReportBytes(['ls-files','--stage','-z','--',...$scope]);
$untracked = gitReportBytes(['ls-files','--others','--exclude-standard','-z','--',...$scope]);
$paths = array_merge(explode("\0",rtrim($untracked,"\0")),array_slice($argv,1));
$failed = $indexed = $working = 0;
foreach (explode("\0",rtrim($index,"\0")) as $entry) {
    if ($entry === '') {continue;}
    if (!preg_match('/^[0-7]+ ([a-f0-9]{40,64}) ([0-3])\t(.*)$/sD',$entry,$parts)) {
        throw new RuntimeException('Invalid Git index entry.');
    }
    [, $object, $stage, $path] = $parts;
    if (!str_ends_with($path,'.json')) {continue;}
    ++$indexed;
    if ($stage !== '0' || !reportAccepted(gitReportBytes(['cat-file','blob',$object]))) {
        ++$failed;
        fwrite(STDERR,"Private data, conflict or invalid JSON in staged report: $path\n");
    }
    if (file_exists($path)) {$paths[] = $path;}
}
foreach (array_unique($paths) as $path) {
    if (!str_ends_with($path,'.json')) {continue;}
    ++$working;
    if (!reportAccepted(file_get_contents($path))) {
        ++$failed;
        fwrite(STDERR,"Private data or invalid JSON in working report: $path\n");
    }
}
printf("Checked %d indexed and %d working JSON reports, %d rejected.\n",$indexed,$working,$failed);
exit($failed === 0 && $indexed+$working > 0 ? 0 : 1);
