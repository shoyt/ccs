ALTER TABLE ccs.configuration_versions ADD COLUMN snapshot_kind text NOT NULL DEFAULT 'version'
    CHECK (snapshot_kind IN ('version', 'layered-version'));
