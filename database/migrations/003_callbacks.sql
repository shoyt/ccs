BEGIN;
SET LOCAL search_path TO ccs,pg_catalog;
CREATE TABLE callback_keys (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    configuration_id bigint NOT NULL REFERENCES configurations,
    client_id bigint REFERENCES clients,
    callback_uri text NOT NULL,
    generation integer NOT NULL DEFAULT 1 CHECK (generation > 0),
    retrieved_at timestamptz,
    last_update timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE NULLS NOT DISTINCT(configuration_id,client_id,callback_uri)
);
CREATE TRIGGER touch BEFORE UPDATE ON callback_keys FOR EACH ROW EXECUTE FUNCTION touch_row();
ALTER TABLE notification_deliveries ADD key_generation integer NOT NULL DEFAULT 1;
COMMIT;
