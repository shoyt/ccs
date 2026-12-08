<?php

declare(strict_types=1);

use CCS\Persistence\DatabaseRoles;
use CCS\Runtime;

require '/app/bootstrap.php';
$db = Runtime::db();
if (getenv('CCS_DSN') !== 'pgsql:host=restore-db;dbname=ccs'
    || $db->row("SELECT current_setting('server_version_num')::int / 10000 AS major") !== ['major'=>18]) {
    throw new RuntimeException('Expected a disposable PostgreSQL 18 restore.');
}
foreach (['CCS_RUNTIME_PASSWORD','CCS_BACKUP_PASSWORD'] as $name) {
    putenv($name.'='.bin2hex(random_bytes(32)));
}
DatabaseRoles::provision($db);
foreach (['ccs_runtime'=>'CCS_RUNTIME_PASSWORD','ccs_backup'=>'CCS_BACKUP_PASSWORD'] as $role=>$secret) {
    $connection = DatabaseRoles::connect($role, Runtime::secret($secret));
    DatabaseRoles::check($connection, $role);
    if ($connection->row('SELECT count(*) > 0 AS populated FROM configuration_versions') !== ['populated'=>true]) {
        throw new RuntimeException('Restored role cannot read configuration history.');
    }
}
