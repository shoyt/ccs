<?php

declare(strict_types=1);

use CCS\Recovery\ReleaseQualification;

require dirname(__DIR__).'/bootstrap.php';

try {
    if (count($argv) !== 4) {
        throw new RuntimeException('Usage: php scripts/qualify-release.php metadata.json reports-directory new-qualification.json');
    }
    [, $metadataPath, $reports, $output] = $argv;
    $read = static function (string $path): array {
        $bytes = is_file($path) && !is_link($path) ? file_get_contents($path, length:1048577) : false;
        if ($bytes === false || strlen($bytes) > 1048576) {
            throw new RuntimeException('Required qualification input unavailable: '.basename($path));
        }
        $data = json_decode($bytes,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new RuntimeException('Invalid input: '.basename($path));
        }
        return [$data,hash('sha512',$bytes)];
    };
    [$metadata] = $read($metadataPath);
    $images = $metadata['images'] ?? [];
    foreach (['application','postgres','rabbitmq'] as $role) {
        if (!is_string($images[$role] ?? null) || !preg_match('/^sha256:[a-f0-9]{64}$/D',$images[$role])) {
            throw new RuntimeException('Invalid image subject.');
        }
    }
    $result = ['format'=>1,'sourceCommit'=>$metadata['sourceCommit'] ?? null,'images'=>$images,'gates'=>[]];
    foreach (ReleaseQualification::GATES as $gate) {
        [$report,$hash] = $read("$reports/$gate.json");
        $result['gates'][$gate] = ['status'=>$report['status'] ?? null,'sha512'=>$hash,'metrics'=>$report['metrics'] ?? null];
    }
    $temporary = tempnam(dirname($output),'.qualification-');
    if ($temporary === false) {
        throw new RuntimeException('Qualification output directory unavailable.');
    }
    try {
        $json = json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
        if (file_put_contents($temporary,$json) !== strlen($json)) {
            throw new RuntimeException('Cannot stage qualification report.');
        }
        ReleaseQualification::verify($temporary,$metadata,$reports);
        if (!link($temporary,$output)) {
            throw new RuntimeException('Cannot publish qualification report. Use a new output path on the same filesystem.');
        }
    } finally {
        unlink($temporary);
    }
    echo "Mandatory report checks passed. Offline custodian review and signing are required.\n";
} catch (Throwable $error) {
    fwrite(STDERR,$error->getMessage().PHP_EOL);
    exit(1);
}
