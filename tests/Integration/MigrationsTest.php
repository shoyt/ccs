<?php

declare(strict_types=1);

namespace CCS\Tests\Integration;

use CCS\Persistence\Database;
use CCS\Persistence\Migrations;
use CCS\Runtime;
use PDO;
use PHPUnit\Framework\TestCase;

final class MigrationsTest extends TestCase
{
    public function testMigrationRefusalPreservesTheCallersTransaction(): void
    {
        $db = Runtime::db();
        $db->pdo->beginTransaction();
        try {
            $db->query('CREATE TEMP TABLE migration_boundary_probe (id integer)');
            try {
                Migrations::apply($db);
                self::fail('Migrations ran inside an existing transaction.');
            } catch (\RuntimeException $failure) {
                self::assertSame('Schema migrations require their own transaction boundary.',$failure->getMessage());
            }
            self::assertTrue($db->pdo->inTransaction());
        } finally {
            $db->pdo->rollBack();
        }
        self::assertNull($db->row("SELECT to_regclass('pg_temp.migration_boundary_probe') AS relation")['relation']);
    }

    public function testFreshDatabaseUpDownAndUp(): void
    {
        $admin = Runtime::db();
        self::assertSame('ccs_test',$admin->row('SELECT current_database() AS name')['name']);
        $name = 'ccs_migration_' . bin2hex(random_bytes(6));
        $admin->pdo->exec("CREATE DATABASE $name");
        try {
            $dsn = preg_replace('/dbname=ccs_test(?=;|$)/','dbname='.$name,getenv('CCS_DSN'));
            $db = new Database(new PDO($dsn,getenv('CCS_DB_USER'),Runtime::secret('CCS_DB_PASSWORD')));
            self::assertSame($name,$db->row('SELECT current_database() AS name')['name']);
            Migrations::apply($db);
            Migrations::apply($db);
            self::assertSame('dead_letters',$db->row("SELECT to_regclass('ccs.dead_letters')::text AS id")['id']);
            $db->pdo->exec(file_get_contents(dirname(__DIR__,2).'/database/migrations/down.sql'));
            self::assertNull($db->row("SELECT to_regnamespace('ccs') AS schema")['schema']);
            // Upgrade an earlier installation with immutable audit history and a delivered callback.
            $directory = dirname(__DIR__,2).'/database/migrations';
            foreach (glob($directory.'/00[1-6]_*.sql') as $file) {
                $db->pdo->exec(file_get_contents($file));
            }
            $owner = $db->row('INSERT INTO owners(owner_id) VALUES(gen_random_uuid()) RETURNING id');
            $app = $db->row('INSERT INTO configurations(app_id,owner_id) VALUES(gen_random_uuid(),?) RETURNING id',[$owner['id']]);
            $op = $db->row("INSERT INTO operations(configuration_id,idempotency_key,request_digest,type) VALUES(?,gen_random_uuid(),'fixture','create') RETURNING id",[$app['id']]);
            $db->query("INSERT INTO notification_deliveries(operation_id,callback_uri,event,status,attempts) VALUES(?,'https://example.test','{}','delivered',1)",[$op['id']]);
            $db->query("INSERT INTO audit_events(configuration_id,operation_id,action,outcome) VALUES(?,?,'create','completed')",[$app['id'],$op['id']]);
            // Force migration 010 to fail after creating its first table.
            $db->query('CREATE SEQUENCE ccs.backup_manifest_sequence');
            try {
                Migrations::apply($db);
                self::fail('Conflicting schema must stop the migration.');
            } catch (\PDOException $failure) {
                self::assertSame('42P07', $failure->getCode());
            }
            self::assertFalse($db->pdo->inTransaction(), 'Failed migration left the session in a transaction.');
            self::assertNull($db->row("SELECT to_regclass('ccs.wrap_usage') AS id")['id']);
            $observer = new Database(new PDO($dsn,getenv('CCS_DB_USER'),Runtime::secret('CCS_DB_PASSWORD')));
            try {
                self::assertTrue($observer->row('SELECT pg_try_advisory_lock(9941802) AS acquired')['acquired']);
            } finally {
                unset($observer);
            }
            $db->query('DROP SEQUENCE ccs.backup_manifest_sequence');
            Migrations::apply($db);
            Migrations::apply($db);
            self::assertSame(['status'=>'delivered','attempts'=>1,'last_http_status'=>null,'delivered_at'=>null,'terminal_at'=>null],
                $db->row('SELECT status,attempts,last_http_status,delivered_at,terminal_at FROM notification_deliveries'));
            foreach (['configuration_versions','operation_payloads','credential_results'] as $table) {
                self::assertSame($table.'_wrap_kid',$db->row('SELECT to_regclass(?)::text AS name',["ccs.{$table}_wrap_kid"])['name']);
            }
            self::assertSame(['outcome'=>'completed','correlation_id'=>null],$db->row('SELECT outcome,correlation_id FROM audit_events'));
        } finally {
            unset($db);
            $admin->pdo->exec("DROP DATABASE $name");
        }
    }
}
