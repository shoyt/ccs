<?php

declare(strict_types=1);

use CCS\Recovery\RecoveryWitness;
use CCS\Runtime;

require dirname(__DIR__).'/bootstrap.php';
if (($argv[1] ?? null) !== 'capture' || count($argv) !== 2) {
    fwrite(STDERR,"Usage: php bin/recovery-witness.php capture\n");
    exit(2);
}
echo json_encode(RecoveryWitness::capture(Runtime::db()),JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT),PHP_EOL;
