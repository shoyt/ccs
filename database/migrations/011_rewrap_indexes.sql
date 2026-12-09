BEGIN;
SET LOCAL search_path TO ccs,pg_catalog;
CREATE INDEX configuration_versions_wrap_kid ON configuration_versions ((document->'wrap'->>'kid'));
CREATE INDEX operation_payloads_wrap_kid ON operation_payloads ((document->'wrap'->>'kid'));
CREATE INDEX credential_results_wrap_kid ON credential_results ((document->'wrap'->>'kid'));
COMMIT;
