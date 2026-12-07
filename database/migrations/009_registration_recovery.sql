BEGIN;
SET LOCAL search_path TO ccs,pg_catalog;
CREATE TABLE registration_recovery (
    id uuid PRIMARY KEY REFERENCES operations,
    commitment text CHECK (commitment ~ '^[0-9a-f]{64}$'),
    generation integer NOT NULL DEFAULT 0 CHECK (generation >= 0),
    expires_at timestamptz NOT NULL,
    last_update timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX recovery_expiration ON registration_recovery(expires_at) WHERE commitment IS NOT NULL;
CREATE TRIGGER touch BEFORE UPDATE ON registration_recovery FOR EACH ROW EXECUTE FUNCTION touch_row();
CREATE TABLE recovery_receipts (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    operation_id uuid NOT NULL REFERENCES registration_recovery,
    request_id uuid NOT NULL,
    generation integer NOT NULL CHECK (generation > 0),
    last_update timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(operation_id,request_id),
    UNIQUE(operation_id,generation)
);
COMMIT;
