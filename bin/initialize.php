<?php

declare(strict_types=1);

use CCS\Runtime;
use CCS\Persistence\DatabaseRoles;

require dirname(__DIR__) . '/bootstrap.php';
umask(0077);
Runtime::validateSettings();
$rotating = in_array('--rotate-admin',$argv ?? [],true);
if ($rotating && Runtime::certificateDatabaseLogin()) {
    throw new RuntimeException('Password rotation requires the password database profile.');
}
try {
    $db = Runtime::db();
} catch (PDOException $failure) {
    if (!$rotating) {
        throw $failure;
    }
    $db = DatabaseRoles::connect('ccs', Runtime::secret('CCS_NEXT_ADMIN'));
    // A resumed password promotion must use the accepted credential on each quota connection.
    $nextFile = getenv('CCS_NEXT_ADMIN_FILE');
    if (!$nextFile || !putenv('CCS_DB_PASSWORD_FILE='.$nextFile)) {
        throw new RuntimeException('Resuming administrator rotation requires the mounted next credential.');
    }
}
$db->query("SELECT pg_advisory_lock(9941801)");
$schemaState = $db->row("SELECT to_regclass('ccs.configurations') IS NOT NULL AS existing");
$existing = $schemaState['existing'] ?? null;
if (!is_bool($existing)) {throw new RuntimeException('Cannot determine existing schema.');}
$dir = getenv('CCS_KEY_DIR') ?: '/run/ccs/keys';
if (!$existing && !file_exists($dir)) {
    Runtime::keys()->initialize(false);
}
\CCS\Persistence\Migrations::apply($db);
Runtime::keys()->load();
if (getenv('CCS_PROVISION_ROLES') === '1') {
    DatabaseRoles::provision($db);
    if ($rotating) {
        if ($db->row("SELECT 1 FROM pg_stat_activity WHERE usename='ccs' AND backend_type='client backend' AND pid<>pg_backend_pid()")) {
            throw new RuntimeException('Quiesce other administrator sessions before rotating the legacy login.');
        }
        $next = Runtime::secret('CCS_NEXT_ADMIN');
        $db->atomic(static fn () => DatabaseRoles::password($db,'ccs',$next));
        DatabaseRoles::connect('ccs',$next);
    }
}
