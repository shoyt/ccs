BEGIN;
SET LOCAL search_path TO ccs,pg_catalog;
ALTER TABLE audit_events ADD actor_type text CHECK(actor_type IN ('owner','client','system'));
ALTER TABLE audit_events ADD actor_id text;
CREATE FUNCTION preserve_audit() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'audit events are append only';
END $$;
CREATE TRIGGER immutable_audit BEFORE UPDATE OR DELETE ON audit_events FOR EACH ROW EXECUTE FUNCTION preserve_audit();
COMMIT;
