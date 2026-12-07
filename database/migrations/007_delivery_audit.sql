BEGIN;
SET LOCAL search_path TO ccs,pg_catalog;
ALTER TABLE notification_deliveries
    ADD last_http_status integer CHECK (last_http_status BETWEEN 100 AND 599),
    ADD delivered_at timestamptz,
    ADD terminal_at timestamptz;
-- Historical requests and deliveries have no recorded HTTP trace or exact outcome time.
ALTER TABLE operations ADD correlation_id uuid;
ALTER TABLE audit_events ADD correlation_id uuid;
CREATE INDEX audit_correlation ON audit_events(correlation_id) WHERE correlation_id IS NOT NULL;
COMMIT;
