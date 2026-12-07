BEGIN;
SET LOCAL search_path TO ccs,pg_catalog;
ALTER TABLE operations ADD processing_attempts integer NOT NULL DEFAULT 0;
ALTER TABLE operations ADD retry_after timestamptz;
CREATE TABLE dead_letters (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    operation_id uuid NOT NULL REFERENCES operations,
    reason text NOT NULL,
    last_update timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TRIGGER touch BEFORE UPDATE ON dead_letters FOR EACH ROW EXECUTE FUNCTION touch_row();
COMMIT;
