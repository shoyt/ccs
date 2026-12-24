<?php

declare(strict_types=1);

namespace CCS\Persistence;

final class Migrations
{
    public static function apply(Database $db): void
    {
        if ($db->pdo->inTransaction()) {
            throw new \RuntimeException('Schema migrations require their own transaction boundary.');
        }
        $db->query('SELECT pg_advisory_lock(9941802)');
        try {
            $migrations = ['001_core'=>'ccs.configurations','002_operations'=>'ccs.request_limits',
                '003_callbacks'=>'ccs.callback_keys','004_worker_retries'=>'ccs.dead_letters'];
            foreach ($migrations as $file => $relation) {
                if (($db->row('SELECT to_regclass(?) AS id', [$relation])['id'] ?? null) === null) {
                    $db->executeSqlFile(dirname(__DIR__, 2) . "/database/migrations/$file.sql");
                }
            }
            if (($db->row("SELECT to_regprocedure('ccs.preserve_audit()') AS id")['id'] ?? null) === null) {
                $db->executeSqlFile(dirname(__DIR__,2).'/database/migrations/005_audit.sql');
            }
            if (($db->row("SELECT to_regclass('ccs.worker_health') AS id")['id'] ?? null) === null) {
                $db->executeSqlFile(dirname(__DIR__,2).'/database/migrations/006_worker_health.sql');
            }
            if (($db->row("SELECT to_regclass('ccs.audit_correlation') AS id")['id'] ?? null) === null) {
                $db->executeSqlFile(dirname(__DIR__,2).'/database/migrations/007_delivery_audit.sql');
            }
            if (!$db->row("SELECT 1 FROM pg_attribute WHERE attrelid='ccs.notification_deliveries'::regclass AND attname='claim_token' AND NOT attisdropped")) {
                $db->executeSqlFile(dirname(__DIR__,2).'/database/migrations/008_notification_claim.sql');
            }
            if (($db->row("SELECT to_regclass('ccs.registration_recovery') AS id")['id'] ?? null) === null) {
                $db->executeSqlFile(dirname(__DIR__,2).'/database/migrations/009_registration_recovery.sql');
            }
            if (!($db->row("SELECT to_regclass('ccs.wrap_usage') AS id")['id'] ?? null)) {
                $db->executeSqlFile(dirname(__DIR__,2).'/database/migrations/010_wrap_usage.sql');
            }
            if (!($db->row("SELECT to_regclass('ccs.configuration_versions_wrap_kid') AS id")['id'] ?? null)) {
                $db->executeSqlFile(dirname(__DIR__,2).'/database/migrations/011_rewrap_indexes.sql');
            }
            if (!$db->row("SELECT 1 FROM pg_attribute WHERE attrelid='ccs.configurations'::regclass AND attname='recovery_codes' AND NOT attisdropped")) {
                $db->executeSqlFile(dirname(__DIR__,2).'/database/migrations/012_owner_recovery.sql');
            }
            if (!$db->row("SELECT 1 FROM pg_attribute WHERE attrelid='ccs.configuration_versions'::regclass AND attname='snapshot_kind' AND NOT attisdropped")) {
                $db->executeSqlFile(dirname(__DIR__,2).'/database/migrations/013_layered_snapshots.sql');
            }
            if (!$db->row("SELECT 1 FROM pg_attribute WHERE attrelid='ccs.operations'::regclass AND attname='client_credential' AND NOT attisdropped")) {
                $db->executeSqlFile(dirname(__DIR__,2).'/database/migrations/014_client_edits.sql');
            }
            if (!$db->row("SELECT 1 FROM pg_attribute WHERE attrelid='ccs.notification_deliveries'::regclass AND attname='recovery_audit_id' AND NOT attisdropped")) {
                $db->executeSqlFile(dirname(__DIR__,2).'/database/migrations/015_recovery_notifications.sql');
            }
        } finally {
            if ($db->pdo->inTransaction()) {
                $db->pdo->rollBack();
            }
            $db->query('SELECT pg_advisory_unlock(9941802)');
        }
    }
}
