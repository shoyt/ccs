<?php

declare(strict_types=1);

// Invoked only from the disposable certificate and legacy migration fixtures.
require_once dirname(__DIR__, 2).'/bootstrap.php';

$certificate = CCS\Runtime::certificateDatabaseLogin();
$keeper = CCS\Runtime::db();
if ($keeper->row('SELECT current_user AS role, current_database() AS db') !== ['role'=>'ccs', 'db'=>'ccs']) {
    throw new RuntimeException('Expected the fixture administrator on the CCS database.');
}
$expected = $certificate ? 'Password rotation requires the password database profile.'
    : 'Quiesce other administrator sessions before rotating the legacy login.';
$argv = ['bin/initialize.php', '--rotate-admin'];
try {
    require dirname(__DIR__, 2).'/bin/initialize.php';
    throw new RuntimeException('Initializer accepted an unsafe password rotation.');
} catch (RuntimeException $failure) {
    if ($failure->getMessage() !== $expected) {throw $failure;}
}
// Check both the held session and a new login using the original identity.
foreach ([$keeper, CCS\Runtime::db()] as $connection) {
    if ($connection->row('SELECT current_user AS role') !== ['role'=>'ccs']) {
        throw new RuntimeException('Administrator login changed during refused rotation.');
    }
}
