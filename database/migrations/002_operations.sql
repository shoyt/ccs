BEGIN;
SET LOCAL search_path TO ccs,pg_catalog;
CREATE TABLE request_limits (
    id text PRIMARY KEY,
    bucket bigint NOT NULL,
    hits integer NOT NULL,
    last_update timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TRIGGER touch BEFORE UPDATE ON request_limits FOR EACH ROW EXECUTE FUNCTION touch_row();
CREATE TABLE maintenance_runs (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    task text NOT NULL,
    result jsonb NOT NULL,
    last_update timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TRIGGER touch BEFORE UPDATE ON maintenance_runs FOR EACH ROW EXECUTE FUNCTION touch_row();
COMMIT;
