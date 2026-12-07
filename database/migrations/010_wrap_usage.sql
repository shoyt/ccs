BEGIN;
SET LOCAL search_path TO ccs,pg_catalog;
CREATE TABLE wrap_usage (
    id text PRIMARY KEY CHECK (id ~ '^[a-f0-9]{64}$'),
    spent integer NOT NULL DEFAULT 0,
    ceiling integer NOT NULL CHECK (ceiling BETWEEN 1 AND 1048576),
    retired boolean NOT NULL DEFAULT false,
    last_update timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK (spent BETWEEN 0 AND ceiling)
);
CREATE TRIGGER touch BEFORE UPDATE ON wrap_usage FOR EACH ROW EXECUTE FUNCTION touch_row();
CREATE SEQUENCE backup_manifest_sequence AS bigint NO CYCLE;
CREATE FUNCTION reserve_wrap(fingerprint text) RETURNS boolean
LANGUAGE sql SECURITY DEFINER SET search_path=pg_catalog AS $$
    UPDATE ccs.wrap_usage SET spent=spent+1 WHERE id=fingerprint AND NOT retired AND spent<ceiling RETURNING true
$$;
CREATE FUNCTION retire_wrap(fingerprint text) RETURNS void
LANGUAGE sql SECURITY DEFINER SET search_path=pg_catalog AS $$
    UPDATE ccs.wrap_usage SET retired=true WHERE id=fingerprint AND NOT retired
$$;
REVOKE ALL ON FUNCTION reserve_wrap(text),retire_wrap(text) FROM PUBLIC;
COMMIT;
