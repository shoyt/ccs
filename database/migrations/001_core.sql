BEGIN;
CREATE SCHEMA ccs;
SET LOCAL search_path TO ccs, public;

CREATE TABLE owners (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    owner_id uuid NOT NULL UNIQUE
);
CREATE TABLE configurations (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    app_id uuid NOT NULL UNIQUE,
    owner_id bigint NOT NULL UNIQUE REFERENCES owners,
    version bigint NOT NULL DEFAULT 0 CHECK (version >= 0),
    current_version_id bigint,
    revoked boolean NOT NULL DEFAULT false,
    state text NOT NULL DEFAULT 'pending' CHECK (state IN ('pending','active','failed')),
    CHECK ((version = 0) = (current_version_id IS NULL)),
    CHECK ((state = 'active') = (version > 0))
);
CREATE TABLE configuration_versions (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    configuration_id bigint NOT NULL REFERENCES configurations,
    version bigint NOT NULL CHECK (version > 0),
    source_version bigint,
    committed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    document jsonb NOT NULL,
    UNIQUE(configuration_id,version),
    UNIQUE(configuration_id,version,id),
    FOREIGN KEY (configuration_id,source_version) REFERENCES configuration_versions(configuration_id,version)
);
ALTER TABLE configurations ADD FOREIGN KEY (id,version,current_version_id)
    REFERENCES configuration_versions(configuration_id,version,id);
CREATE TABLE clients (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    configuration_id bigint NOT NULL REFERENCES configurations,
    client_id text NOT NULL,
    revoked boolean NOT NULL DEFAULT false,
    callback_uri text,
    UNIQUE(configuration_id,client_id)
);
CREATE TABLE credentials (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    owner_id bigint REFERENCES owners,
    client_id bigint REFERENCES clients,
    secret_hash text NOT NULL,
    revoked boolean NOT NULL DEFAULT false,
    valid_until timestamptz,
    CHECK (num_nonnulls(owner_id,client_id) = 1)
);
CREATE INDEX credentials_owner ON credentials(owner_id) WHERE NOT revoked;
CREATE INDEX credentials_client ON credentials(client_id) WHERE NOT revoked;
CREATE TABLE operations (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    configuration_id bigint NOT NULL REFERENCES configurations,
    idempotency_key uuid NOT NULL UNIQUE,
    request_digest text NOT NULL,
    type text NOT NULL CHECK (type IN ('create','full','partial','revert','revoke','reinstate')),
    expected_version bigint,
    status text NOT NULL DEFAULT 'accepted' CHECK (status IN ('accepted','queued','processing','completed','failed','conflict')),
    errors jsonb NOT NULL DEFAULT '[]',
    result_version bigint,
    callback_uri text,
    accepted_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    terminal_at timestamptz,
    FOREIGN KEY (configuration_id,result_version) REFERENCES configuration_versions(configuration_id,version)
);
CREATE TABLE operation_payloads (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    operation_id uuid NOT NULL UNIQUE REFERENCES operations,
    document jsonb NOT NULL
);
CREATE TABLE outbox_events (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    operation_id uuid NOT NULL UNIQUE REFERENCES operations,
    next_attempt_at timestamptz NOT NULL DEFAULT now(),
    attempts integer NOT NULL DEFAULT 0
);
CREATE INDEX outbox_pending ON outbox_events(next_attempt_at,id);
CREATE TABLE credential_results (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    operation_id uuid REFERENCES operations,
    credential_id uuid NOT NULL UNIQUE REFERENCES credentials,
    document jsonb,
    expires_at timestamptz NOT NULL DEFAULT now() + interval '10 minutes',
    consumed_at timestamptz
);
CREATE TABLE notification_deliveries (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    operation_id uuid NOT NULL REFERENCES operations,
    client_id bigint REFERENCES clients,
    callback_uri text NOT NULL,
    event jsonb NOT NULL,
    attempts integer NOT NULL DEFAULT 0,
    status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','delivered','undelivered')),
    created_at timestamptz NOT NULL DEFAULT now(),
    next_attempt_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX notification_pending ON notification_deliveries(next_attempt_at) WHERE status='pending';
CREATE TABLE audit_events (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    configuration_id bigint REFERENCES configurations,
    operation_id uuid REFERENCES operations,
    action text NOT NULL,
    outcome text NOT NULL,
    occurred_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE FUNCTION touch_row() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    NEW.last_update := clock_timestamp();
    RETURN NEW;
END $$;
DO $$
DECLARE t record;
BEGIN
    FOR t IN SELECT tablename FROM pg_tables WHERE schemaname='ccs' LOOP
        EXECUTE format('ALTER TABLE ccs.%I ADD last_update timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP', t.tablename);
        EXECUTE format('CREATE TRIGGER touch BEFORE UPDATE ON ccs.%I FOR EACH ROW EXECUTE FUNCTION ccs.touch_row()', t.tablename);
    END LOOP;
END $$;
CREATE FUNCTION protect_snapshot() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP='DELETE' THEN RAISE EXCEPTION 'immutable snapshot'; END IF;
    IF (to_jsonb(NEW) - ARRAY['last_update','document']) IS DISTINCT FROM
       (to_jsonb(OLD) - ARRAY['last_update','document']) OR
       (NEW.document - 'wrap') IS DISTINCT FROM (OLD.document - 'wrap') THEN
        RAISE EXCEPTION 'immutable snapshot';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER immutable_snapshot BEFORE UPDATE OR DELETE ON configuration_versions
    FOR EACH ROW EXECUTE FUNCTION protect_snapshot();
COMMIT;
