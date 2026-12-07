BEGIN;
SET LOCAL search_path TO ccs,pg_catalog;
CREATE TABLE worker_health (
    id text PRIMARY KEY CHECK (id IN ('consume','dispatch','notify','maintain')),
    last_update timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TRIGGER touch BEFORE UPDATE ON worker_health FOR EACH ROW EXECUTE FUNCTION touch_row();
COMMIT;
