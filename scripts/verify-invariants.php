<?php

declare(strict_types=1);

// Cross-check the evidence index. Execution of the referenced tests is a separate CI step.
chdir(dirname(__DIR__));
function verifyReference(string $reference): void
{
    [$file,$method] = array_pad(explode('::', $reference, 2), 2, null);
    if (!is_file($file) || ($method !== null && !preg_match('/\bfunction\s+'.preg_quote($method, '/').'\s*\(/',
        file_get_contents($file)))) {
        throw new RuntimeException("Missing evidence reference $reference.");
    }
}

$review = fopen('docs/qualification/asvs-review.csv', 'rb');
if (!$review || fgetcsv($review, escape:'') !== ['control','introduced_at_level','assessment_state','source_or_test','scope_or_remaining_work']) {
    throw new RuntimeException('Invalid ASVS review index.');
}
$controls = [];
while (($row = fgetcsv($review, escape:'')) !== false) {
    if (count($row) !== 5 || isset($controls[$row[0]]) || trim($row[4]) === '' || !in_array($row[2],
        ['requires-control-review','partial-evidence','proposed-scope-exclusion','requires-deployment-evidence'], true)) {
        throw new RuntimeException('Invalid ASVS review entry.');
    }
    verifyReference($row[3]);
    $controls[$row[0]] = $row[0].' '.$row[1];
}
fclose($review);
// Ordered ID and minimum-level pairs in the upstream ASVS 5.0.0 English CSV.
if (hash('sha256',implode("\n",$controls)) !== '6219f005a0d302e6b9d1990d988292e24806b34d2a0f47463aa69ea35b928517') {
    throw new RuntimeException('ASVS control inventory differs from the approved edition.');
}
$registry = json_decode(file_get_contents('docs/qualification/security-invariants.json'), true, flags:JSON_THROW_ON_ERROR);
if (!is_file($registry['qualificationEvidence']) || empty($registry['invariants'])) {
    throw new RuntimeException('Missing security invariant registry or evidence.');
}
$seen = [];
foreach ($registry['invariants'] as $item) {
    foreach (['id','requirement','statement','threat','asvs','nist','implementation','positive','negative'] as $field) {
        if (!is_string($item[$field] ?? null) || trim($item[$field]) === '') {
            throw new RuntimeException("Missing invariant field $field.");
        }
    }
    if (isset($seen[$item['id']]) || !isset($controls[$item['asvs']]) || !is_file($item['implementation'])) {
        throw new RuntimeException('Duplicate invariant or missing control or implementation for '.$item['id']);
    }
    $seen[$item['id']] = true;
    foreach (['positive','negative'] as $case) {
        verifyReference($item[$case]);
    }
}
echo count($seen).' security invariant references and '.count($controls)." ASVS review entries verified.\n";
