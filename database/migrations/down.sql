BEGIN;
SET LOCAL search_path TO ccs,pg_catalog;
LOCK TABLE configurations IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM configurations) THEN
        RAISE EXCEPTION 'schema rollback requires an empty installation';
    END IF;
END $$;
DROP FUNCTION IF EXISTS reserve_wrap(text),retire_wrap(text);
DROP SEQUENCE IF EXISTS backup_manifest_sequence;
DROP TABLE IF EXISTS wrap_usage,recovery_receipts,registration_recovery,worker_health,dead_letters,callback_keys,request_limits,maintenance_runs,audit_events,
    notification_deliveries,credential_results,outbox_events,operation_payloads,operations,
    credentials,clients,configuration_versions,configurations,owners;
DROP FUNCTION protect_snapshot();
DROP FUNCTION IF EXISTS preserve_audit();
DROP FUNCTION touch_row();
DROP SCHEMA ccs;
COMMIT;
