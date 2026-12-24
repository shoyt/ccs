BEGIN;
ALTER TABLE ccs.operations ADD COLUMN client_credential uuid REFERENCES ccs.credentials(id);
COMMIT;
