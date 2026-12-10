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
    $row = $db->row("SELECT current_user AS role, current_database() AS db, current_setting('server_version_num') AS server, ssl, version, client_dn
        FROM pg_stat_ssl WHERE pid=pg_backend_pid()");
    if ($role !== $allowed || $row !== ['role'=>$allowed,'db'=>getenv('PGDATABASE'),'server'=>'180007','ssl'=>true,
        'version'=>'TLSv1.3','client_dn'=>'/CN='.$identity]) {
        throw new RuntimeException("Unexpected certificate login for $identity as $role: ".json_encode($row, JSON_THROW_ON_ERROR));
    }
    if ($allowed === 'ccs_runtime' || $allowed === 'ccs_backup') {
        DatabaseRoles::check($db,$allowed);
        if ($allowed === 'ccs_backup') {
            // Include column-level grants, which table privilege checks alone can miss.
            $tables = $db->row("SELECT count(*) AS tables,
                bool_and(has_table_privilege(oid,'SELECT')) AS readable,
                bool_or(has_any_column_privilege(oid,'INSERT, UPDATE, REFERENCES')
                    OR has_table_privilege(oid,'DELETE, TRUNCATE, TRIGGER')) AS writable
                FROM pg_class WHERE relnamespace='ccs'::regnamespace AND relkind IN ('r','p')");
            $sequences = $db->row("SELECT count(*) AS sequences,
                bool_and(has_sequence_privilege(oid,'SELECT')
                    AND has_sequence_privilege(oid,'USAGE')=(relname='backup_manifest_sequence')
                    AND NOT has_sequence_privilege(oid,'UPDATE')) AS scoped
                FROM pg_class WHERE relnamespace='ccs'::regnamespace AND relkind='S'");
            if (!$tables || $tables['tables'] < 1 || !$tables['readable'] || $tables['writable'] ||
                !$sequences || $sequences['sequences'] < 1 || !$sequences['scoped']) {
                throw new RuntimeException('Unexpected backup table or sequence privileges.');
            }
        }
    } else {
        foreach (['pg_hba_file_rules','pg_ident_file_mappings'] as $view) {
            if ($db->row("SELECT count(*) AS n FROM $view WHERE error IS NOT NULL") !== ['n'=>0]) {
                throw new RuntimeException('Invalid database authentication configuration.');
            }
        }
        $primary = $allowed === 'ccs';
        $rules = $db->query("SELECT type,array_to_string(database,',') AS db,array_to_string(user_name,',') AS roles,
            address,auth_method,array_to_string(options,',') AS options FROM pg_hba_file_rules ORDER BY rule_number")->fetchAll(PDO::FETCH_NUM);
        $expected = [['local','all','all',null,'scram-sha-256',null]];
        if ($primary) {
            $expected[] = ['hostssl','postgres,ccs_restore_upgrade','ccs','samenet','cert','map=ccs_service,clientcert=verify-full'];
            $expected[] = ['hostssl','ccs','ccs,ccs_runtime,ccs_backup','samenet','cert','map=ccs_service,clientcert=verify-full'];
        } else {
            $expected[] = ['hostssl','postgres,/^ccs_restore_[a-z0-9_]+$','verify','samenet','cert','map=ccs_recovery,clientcert=verify-full'];
        }
        $expected[] = ['host','all','all','all','reject',null];
        $mappings = $db->query('SELECT map_name,sys_name,pg_username FROM pg_ident_file_mappings ORDER BY map_number')->fetchAll(PDO::FETCH_NUM);
        $identities = $primary ? [
            ['ccs_service','init','ccs'],['ccs_service','api','ccs_runtime'],['ccs_service','worker','ccs_runtime'],
            ['ccs_service','dispatcher','ccs_runtime'],['ccs_service','notifier','ccs_runtime'],
            ['ccs_service','maintenance','ccs_runtime'],['ccs_service','backup','ccs_backup'],
        ] : [['ccs_recovery','verifier','verify']];
        if ($rules !== $expected || $mappings !== $identities) {throw new RuntimeException('Unexpected ordered HBA rules or certificate role mappings.');}
    }
}
echo "PASS $identity role mapping ($allowed)\n";
