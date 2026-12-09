-- Run with psql -X -v ON_ERROR_STOP=1. All measurements use a session-local synthetic table.
BEGIN;
CREATE TEMP TABLE rewrap_plan_fixture (id bigserial PRIMARY KEY, document jsonb);
INSERT INTO rewrap_plan_fixture(document)
SELECT jsonb_build_object('wrap',jsonb_build_object('kid','m'),'cipher',repeat(md5(n::text),320))
FROM generate_series(1,31859) n;
ANALYZE rewrap_plan_fixture;
EXPLAIN (ANALYZE,BUFFERS,COSTS OFF,TIMING OFF)
SELECT id FROM rewrap_plan_fixture WHERE document->'wrap'->>'kid' <> 'm'
ORDER BY id LIMIT 50 FOR UPDATE SKIP LOCKED;
CREATE INDEX fixture_wrap_kid ON rewrap_plan_fixture ((document->'wrap'->>'kid'));
ANALYZE rewrap_plan_fixture;
EXPLAIN (ANALYZE,BUFFERS,COSTS OFF,TIMING OFF)
SELECT id FROM rewrap_plan_fixture WHERE document->'wrap'->>'kid' < 'm' OR document->'wrap'->>'kid' > 'm'
ORDER BY id LIMIT 50 FOR UPDATE SKIP LOCKED;
INSERT INTO rewrap_plan_fixture(document) VALUES ('{"wrap":{"kid":"a"}}'),('{"wrap":{"kid":"z"}}'),(NULL);
DO $$
DECLARE selected bigint[];
BEGIN
    SELECT array_agg(id ORDER BY id) INTO selected FROM rewrap_plan_fixture
    WHERE document->'wrap'->>'kid' < 'm' OR document->'wrap'->>'kid' > 'm';
    IF selected IS DISTINCT FROM ARRAY[31860,31861]::bigint[] THEN
        RAISE EXCEPTION 'Unexpected stale key selection';
    END IF;
END $$;
ROLLBACK;
