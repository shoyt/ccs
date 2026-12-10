<?php

declare(strict_types=1);

// Verify locally produced baseline SBOMs against the exact images in a trusted build receipt.
$dir = $argv[1] ?? __DIR__ . '/../docs/qualification/image-inventory';
$receipt = $argv[2] ?? __DIR__ . '/../docs/test-results/hardening-build.json';
function document(string $path): array
{
    return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}
$index = document("$dir/index.json");
$build = document($receipt);
if (!hash_equals(hash_file('sha256', $receipt), $index['receiptSha256'])) {
    throw new RuntimeException('Build receipt hash mismatch.');
}
foreach (['app','postgres','rabbitmq'] as $role) {
    $entry = $index['images'][$role];
    $file = "$dir/$role.cdx.json";
    if ($entry['file'] !== basename($file) || $build['images'][$role]['manifests'] !== [$entry['manifest'], $entry['manifest']]
        || !hash_equals(hash_file('sha256', $file), $entry['sha256'])) {
        throw new RuntimeException("Inventory identity mismatch for $role.");
    }
    $bom = document($file);
    $packages = array_filter($bom['components'], static fn(array $c): bool => str_starts_with($c['purl'] ?? '', 'pkg:apk/'));
    if ($bom['bomFormat'] !== 'CycloneDX' || count($packages) !== $build['images'][$role]['packageSet']['packages']
        || count($bom['components']) !== $entry['components']) {
        throw new RuntimeException("Inventory count mismatch for $role.");
    }
    if (isset($argv[3])) {
        $scan = document("$argv[3]/scan-$role.json");
        $properties = array_column($bom['metadata']['component']['properties'], 'value', 'name');
        $config = $properties['aquasecurity:trivy:ImageID'] ?? '';
        if (!preg_match('/^sha256:[0-9a-f]{64}$/D', $config) || ($scan['config'] ?? null) !== $config
            || ($scan['manifest'] ?? null) !== $entry['manifest'] || ($scan['scanner'] ?? null) !== $index['scanner']) {
            throw new RuntimeException("Scan subject or scanner mismatch for $role.");
        }
    }
}
echo "Three platform image inventories verified.\n";
