<?php
declare(strict_types=1);

use CCS\Runtime;
require '/app/bootstrap.php';

try {
    Runtime::db();
} catch (RuntimeException $error) {
    if (preg_match($argv[1],$error->getMessage()) !== 1) {
        throw $error;
    }
    echo "PASS expected connection refusal\n";
    exit;
}
throw new RuntimeException('Unexpected successful connection.');
