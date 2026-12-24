-- Executed by the database owner after all migrations, on the dedicated CCS database.
REVOKE ALL ON DATABASE ccs FROM PUBLIC;
GRANT CONNECT ON DATABASE ccs TO ccs_runtime, ccs_backup;
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA ccs TO ccs_runtime, ccs_backup;
GRANT SELECT ON ALL TABLES IN SCHEMA ccs TO ccs_backup;
GRANT SELECT ON ALL SEQUENCES IN SCHEMA ccs TO ccs_backup;
GRANT USAGE ON SEQUENCE backup_manifest_sequence TO ccs_backup;
GRANT SELECT, INSERT ON owners, configurations, configuration_versions, clients, credentials,
    operations, operation_payloads, outbox_events, credential_results, notification_deliveries,
    audit_events, request_limits, callback_keys, dead_letters, worker_health, registration_recovery,
    recovery_receipts TO ccs_runtime;
GRANT UPDATE (state,version,current_version_id,revoked,recovery_codes) ON configurations TO ccs_runtime;
GRANT UPDATE (document) ON configuration_versions, operation_payloads TO ccs_runtime;
GRANT UPDATE (revoked,callback_uri) ON clients TO ccs_runtime;
GRANT UPDATE (revoked,valid_until,secret_hash) ON credentials TO ccs_runtime;
GRANT UPDATE (status,errors,result_version,terminal_at,processing_attempts,retry_after) ON operations TO ccs_runtime;
GRANT UPDATE (attempts,next_attempt_at), DELETE ON outbox_events TO ccs_runtime;
GRANT UPDATE (document,consumed_at) ON credential_results TO ccs_runtime;
GRANT UPDATE (status,claim_token,attempts,last_http_status,delivered_at,terminal_at,next_attempt_at)
    ON notification_deliveries TO ccs_runtime;
GRANT UPDATE (bucket,hits), DELETE ON request_limits TO ccs_runtime;
GRANT UPDATE (generation,retrieved_at) ON callback_keys TO ccs_runtime;
GRANT UPDATE (last_update) ON worker_health TO ccs_runtime;
GRANT UPDATE (generation,commitment) ON registration_recovery TO ccs_runtime;
GRANT SELECT, INSERT (id,ceiling) ON wrap_usage TO ccs_runtime;
GRANT EXECUTE ON FUNCTION reserve_wrap(text),retire_wrap(text) TO ccs_runtime;
