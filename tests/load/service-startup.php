<?php

declare(strict_types=1);

// Run in the disposable qualification API container with its normal runtime identity.
require '/app/bootstrap.php';
try {
    $ms = static fn(int $a, int $b): float => ($b - $a) / 1000000;
    for ($i = 0; $i < 21; ++$i) {
        $start = hrtime(true);
        if (($argv[1] ?? '') === '--service') {
            // Exercise each image's actual startup sequence for before/after comparisons.
            $db = CCS\Runtime::service()->db;
        } else {
            $keys = CCS\Runtime::keys()->load();
            $loaded = hrtime(true);
            $db = CCS\Runtime::db();
        }
        $connected = hrtime(true);
        if (($db->row('SELECT 1 AS ok')['ok'] ?? null) !== 1) {exit(1);}
        $finished = hrtime(true);
        unset($keys, $db);
        if ($i === 0) {continue;}
        if (isset($loaded)) {
            $samples['key_load_ms'][] = $ms($start, $loaded);
            $samples['db_open_ms'][] = $ms($loaded, $connected);
        } else {
            $samples['service_start_ms'][] = $ms($start, $connected);
        }
        $samples['existing_db_query_ms'][] = $ms($connected, $finished);
        $samples['combined_ms'][] = $ms($start, $finished);
    }
    foreach ($samples as $phase => $values) {
        sort($values, SORT_NUMERIC);
        printf("%-21s median=%6.1f  p95=%6.1f ms\n", $phase, ($values[9]+$values[10])/2, $values[18]);
    }
} catch (Throwable $failure) {
    fwrite(STDERR, "Startup diagnostic failed (".get_class($failure).").\n");
    exit(1);
}
