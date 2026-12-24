BEGIN;
SET LOCAL search_path TO ccs,pg_catalog;
ALTER TABLE notification_deliveries
    ALTER COLUMN operation_id DROP NOT NULL,
    ADD COLUMN recovery_audit_id bigint UNIQUE REFERENCES audit_events,
    ADD CHECK (num_nonnulls(operation_id,recovery_audit_id) = 1),
    ADD CHECK (recovery_audit_id IS NULL OR client_id IS NULL);
COMMIT;
