<?php

declare(strict_types=1);

use CCS\Notifications\Delivery;
use CCS\Runtime;

require dirname(__DIR__,2).'/bootstrap.php';
$db = Runtime::db();
$session = $db->row('SELECT current_database() AS db, pg_backend_pid() AS pid');
if ($session['db'] !== 'ccs_test') {
    throw new RuntimeException('A disposable callback database is required.');
}
// Tell the test exactly which connection belongs to this child before making the request.
fwrite(STDOUT, $session['pid'].PHP_EOL);
try {
    exit(Delivery::once($db,Runtime::keys()->load()[2]) ? 0 : 1);
} catch (PDOException $error) {
    // A deliberately terminated connection can surface as SQLSTATE 57P01, HY000 or 08xxx.
    if (!in_array($error->getCode(), ['57P01','HY000'], true) && !str_starts_with((string)$error->getCode(),'08')) {
        throw $error;
    }
    exit(2);
}
