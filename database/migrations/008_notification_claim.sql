BEGIN;
ALTER TABLE ccs.notification_deliveries ADD COLUMN claim_token uuid;
COMMIT;
