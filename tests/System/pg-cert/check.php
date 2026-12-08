<?php

declare(strict_types=1);

use CCS\Persistence\DatabaseRoles;
use CCS\Runtime;

require '/app/bootstrap.php';
[$script,$identity,$allowed] = $argv;
$roles = ['ccs','ccs_runtime','ccs_backup','verify'];
foreach ($roles as $role) {
    putenv('CCS_DB_USER='.$role);
    try {
        $db = Runtime::db();
    } catch (PDOException $failure) {
        if ($role === $allowed || !preg_match('/certificate authentication failed|pg_hba.conf rejects connection/i',$failure->getMessage())) {
            throw $failure;
        }
        continue;
    }
    $row = $db->row("SELECT current_user AS role, current_database() AS db, ssl, version, client_dn
        FROM pg_stat_ssl WHERE pid=pg_backend_pid()");
    if ($role !== $allowed || $row !== ['role'=>$allowed,'db'=>getenv('PGDATABASE'),'ssl'=>true,
        'version'=>'TLSv1.3','client_dn'=>'/CN='.$identity]) {
        throw new RuntimeException("Unexpected certificate login for $identity as $role: ".json_encode($row, JSON_THROW_ON_ERROR));
    }
    if ($allowed === 'ccs_runtime' || $allowed === 'ccs_backup') {
        DatabaseRoles::check($db,$allowed);
    } else {
        foreach (['pg_hba_file_rules','pg_ident_file_mappings'] as $view) {
            if ($db->row("SELECT count(*) AS n FROM $view WHERE error IS NOT NULL") !== ['n'=>0]) {
                throw new RuntimeException('Invalid database authentication configuration.');
            }
        }
        if ($db->row("SELECT count(*) AS n FROM pg_hba_file_rules WHERE type<>'local' AND auth_method NOT IN ('cert','reject')") !== ['n'=>0]) {
            throw new RuntimeException('Unexpected network login method.');
        }
    }
}
echo "PASS $identity role mapping ($allowed)\n";
