<?php

declare(strict_types=1);

use CCS\Persistence\DatabaseRoles;
use CCS\Runtime;

require '/app/bootstrap.php';

$db = Runtime::db();
if (!Runtime::certificateDatabaseLogin() ||
    $db->row("SELECT current_user AS role, current_database() AS db, current_setting('server_version_num')::int AS version")
        !== ['role'=>'ccs', 'db'=>'ccs', 'version'=>180007] || getenv('CCS_FAULT_FIXTURE') !== 'disposable') {
    throw new RuntimeException('Expected the disposable PostgreSQL 18.7 certificate fixture.');
}

// Exercise interrupted enrollment on each service role while other fixture clients are stopped.
foreach (['ccs_runtime','ccs_backup'] as $role) {
    foreach (['marker','credential'] as $case) {
        if ($case === 'marker') {
            $db->pdo->exec("COMMENT ON ROLE $role IS NULL");
        } else {
            $db->atomic(static fn() => DatabaseRoles::password($db,$role,bin2hex(random_bytes(32))));
        }
        try {
            try {
                DatabaseRoles::provision($db);
                throw new RuntimeException('Provisioning accepted a changed service identity.');
            } catch (RuntimeException $failure) {
                if ($failure->getMessage() !== 'Unexpected existing PostgreSQL service role.') {throw $failure;}
            }
            $state = $db->row("SELECT rolpassword IS NULL AS passwordless,
                shobj_description(oid,'pg_authid') IS NULL AS unmarked FROM pg_authid WHERE rolname=?", [$role]);
            if ($state !== ['passwordless'=>$case === 'marker','unmarked'=>$case === 'marker'] || $db->pdo->inTransaction()) {
                throw new RuntimeException('Rejected enrollment modified the role or left an open transaction.');
            }
        } finally {
            $db->pdo->exec("ALTER ROLE $role PASSWORD NULL");
            $db->pdo->exec("COMMENT ON ROLE $role IS 'CCS certificate role v1'");
        }
    }
}
DatabaseRoles::provision($db);
echo "PASS changed enrollment refused and both passwordless service roles recovered\n";
