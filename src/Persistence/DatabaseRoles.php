<?php

declare(strict_types=1);

namespace CCS\Persistence;

use CCS\Runtime;
use PDO;
use RuntimeException;

final class DatabaseRoles
{
    public static function check(Database $db, string $role): void
    {
        $safe = $db->row("SELECT 1 FROM pg_roles r WHERE rolname=current_user AND rolname=?
            AND rolcanlogin AND NOT (rolsuper OR rolcreaterole OR rolcreatedb OR rolreplication OR rolbypassrls)
            AND NOT EXISTS (SELECT 1 FROM pg_auth_members WHERE member=r.oid)
            AND NOT EXISTS (SELECT 1 FROM pg_class WHERE relowner=r.oid AND relnamespace='ccs'::regnamespace)
            AND NOT has_schema_privilege('ccs','CREATE') AND NOT has_schema_privilege('public','CREATE')
            AND NOT has_database_privilege(current_database(),'CREATE')
            AND NOT has_table_privilege('ccs.audit_events','TRUNCATE')
            AND NOT has_any_column_privilege('ccs.audit_events','UPDATE')", [$role]);
        if (!$safe) {
            throw new RuntimeException('Unexpected PostgreSQL service privileges.');
        }
    }

    public static function provision(Database $db): void
    {
        if (!$db->row("SELECT 1 FROM pg_database WHERE datname=current_database() AND datname='ccs'
            AND datdba=current_user::regrole AND current_user='ccs'
            AND (SELECT nspowner FROM pg_namespace WHERE nspname='ccs')=datdba")) {
            throw new RuntimeException('Unexpected CCS database ownership.');
        }
        $certificate = Runtime::certificateDatabaseLogin();
        $logins = ['ccs_runtime'=>$certificate ? null : Runtime::secret('CCS_RUNTIME_PASSWORD'),
                   'ccs_backup'=>$certificate ? null : Runtime::secret('CCS_BACKUP_PASSWORD')];
        $db->atomic(static function () use ($db,$logins) {
            foreach ($logins as $role=>$password) {
                if ($db->row('SELECT 1 FROM pg_roles WHERE rolname=?', [$role])) {
                    // Resume only a role created under the same provisioning policy.
                    $marker = $password === null ? 'CCS certificate role v1' : 'CCS service role v1';
                    $catalog = $password === null ? 'pg_authid' : 'pg_roles';
                    $condition = $password === null ? ' AND rolpassword IS NULL' : '';
                    $known = $db->row("SELECT 1 FROM $catalog WHERE rolname=? AND shobj_description(oid,'pg_authid')=?".$condition, [$role,$marker]);
                    if (!$known) {
                        throw new RuntimeException('Unexpected existing PostgreSQL service role.');
                    }
                    if ($password !== null) {self::connect($role,$password);}
                } else {
                    $db->pdo->exec("CREATE ROLE $role LOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS");
                    if ($password === null) {
                        $db->pdo->exec("COMMENT ON ROLE $role IS 'CCS certificate role v1'");
                    } else {
                        self::password($db,$role,$password);
                        $db->pdo->exec("COMMENT ON ROLE $role IS 'CCS service role v1'");
                    }
                }
            }
            $db->executeSqlFile(dirname(__DIR__,2).'/database/runtime-grants.sql');
            foreach ($logins as $role=>$password) {
                if ($password === null) {
                    $db->pdo->exec("SET LOCAL ROLE $role");
                    self::check($db,$role);
                    $db->pdo->exec('RESET ROLE');
                }
            }
        });
        foreach ($logins as $role=>$password) {
            if ($password !== null) {self::check(self::connect($role,$password),$role);}
        }
    }

    public static function connect(string $role, #[\SensitiveParameter] string $password): Database
    {
        $dsn = getenv('CCS_DSN');
        if (!is_string($dsn) || !str_starts_with($dsn,'pgsql:')) {
            throw new RuntimeException('PostgreSQL connection is required.');
        }
        return new Database(new PDO($dsn,$role,$password));
    }

    // Use a bound password and PostgreSQL's own SCRAM implementation. Never put the password
    // in a command argument, client SQL string, persistent function or SQL statement log.
    public static function password(Database $db, string $role, #[\SensitiveParameter] string $password): void
    {
        if (!$db->pdo->inTransaction() || !in_array($role,['ccs','ccs_runtime','ccs_backup'],true)) {
            throw new RuntimeException('Invalid role password change.');
        }
        $db->pdo->exec("SET LOCAL password_encryption='scram-sha-256'; SET LOCAL log_statement='none';
            SET LOCAL log_min_duration_statement=-1; SET LOCAL log_min_duration_sample=-1;
            SET LOCAL log_parameter_max_length=0; SET LOCAL log_parameter_max_length_on_error=0;
            SET LOCAL log_min_error_statement='panic';
            CREATE OR REPLACE FUNCTION pg_temp.set_ccs_password(name,text) RETURNS void LANGUAGE plpgsql AS
            'BEGIN EXECUTE format(''ALTER ROLE %I PASSWORD %L'', $1, $2); END'");
        $db->query('SELECT pg_temp.set_ccs_password(?,?)', [$role,$password]);
    }
}
