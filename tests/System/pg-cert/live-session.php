<?php

declare(strict_types=1);

require '/app/bootstrap.php';

$db = CCS\Runtime::db();
if (!CCS\Runtime::certificateDatabaseLogin() || getenv('CCS_FAULT_FIXTURE') !== 'disposable' ||
    $db->row('SELECT current_user AS role,client_dn FROM pg_stat_ssl WHERE pid=pg_backend_pid()')
    !== ['role'=>'ccs_runtime','client_dn'=>'/CN=worker']) {
    throw new RuntimeException('Expected the retiring worker session.');
}
echo "READY existing worker session\n";
flush();
try {
    $db->query('SELECT pg_sleep(120)');
} catch (PDOException $error) {
    if (!str_starts_with((string)$error->getCode(),'08') && $error->getCode() !== '57P01' &&
        !str_contains($error->getMessage(),'terminating connection due to administrator command')) {
        throw $error;
    }
    echo "PASS established worker session terminated during rotation\n";
    exit;
}
throw new RuntimeException('Retired worker session survived rotation.');
