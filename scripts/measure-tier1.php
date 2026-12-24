<?php

declare(strict_types=1);

use CCS\Configuration\DocumentJson;
use CCS\Recovery\TierOneRecovery;

require dirname(__DIR__).'/bootstrap.php';

if (count($argv) !== 2) {
    fwrite(STDERR,"Usage: php scripts/measure-tier1.php <observer-transcript.json>\n");
    exit(2);
}
try {
    $bytes = file_get_contents($argv[1], length:1048577);
    if ($bytes === false || strlen($bytes) > 1048576) {
        throw new RuntimeException('Recovery transcript unavailable or oversized.');
    }
    DocumentJson::decode($bytes,32,uniqueMembers:true);
    $drill = json_decode($bytes,true,32,JSON_THROW_ON_ERROR);
    if (!is_array($drill)) {throw new RuntimeException('Expected a recovery transcript object.');}
    echo json_encode(TierOneRecovery::measure($drill),JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR,"Recovery measurement rejected.\n");
    exit(1);
}
