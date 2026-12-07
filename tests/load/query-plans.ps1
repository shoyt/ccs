param(
    [Parameter(Mandatory=$true)][ValidatePattern('^ccs-(test|system)-[a-z0-9-]+$')][string]$Project,
    [ValidateSet('ccs','ccs_test')][string]$Database = 'ccs'
)
$ErrorActionPreference = 'Stop'

function readPlanData([string]$sql) {
    $output = & docker compose -p $Project exec -T postgres psql -XAtq -v ON_ERROR_STOP=1 -U ccs -d $Database -c "BEGIN READ ONLY; SET LOCAL statement_timeout='5s'; $sql; COMMIT"
    if ($LASTEXITCODE) { throw 'Could not inspect the disposable database.' }
    return (($output -join [Environment]::NewLine) | ConvertFrom-Json)
}

function planNodes($node) {
    # Exclude filters, literals, returned identifiers and row contents from the report.
    [ordered]@{operation=$node.'Node Type'; index=$node.'Index Name'; rows=$node.'Actual Rows'; loops=$node.'Actual Loops'}
    foreach ($child in $node.Plans) { planNodes $child }
}

$size = readPlanData 'SELECT json_build_object(''operations'',(SELECT count(*) FROM ccs.operations),''versions'',(SELECT count(*) FROM ccs.configuration_versions),''outbox'',(SELECT count(*) FROM ccs.outbox_events),''notifications'',(SELECT count(*) FROM ccs.notification_deliveries))'
if ($size.operations -lt 1) { throw 'Seed the disposable stack with the CCS workload first.' }
$queries = [ordered]@{
    operationStatus = 'SELECT status FROM ccs.operations WHERE id=(SELECT id FROM ccs.operations LIMIT 1)'
    idempotency = 'SELECT status FROM ccs.operations WHERE idempotency_key=(SELECT idempotency_key FROM ccs.operations LIMIT 1)'
    historicalVersion = 'SELECT id FROM ccs.configuration_versions WHERE configuration_id=(SELECT id FROM ccs.configurations LIMIT 1) AND version=1'
    dueOutbox = 'SELECT id FROM ccs.outbox_events WHERE next_attempt_at<=clock_timestamp() ORDER BY next_attempt_at,id LIMIT 1'
    dueNotification = 'SELECT id FROM ccs.notification_deliveries WHERE status=''pending'' AND next_attempt_at<=clock_timestamp() ORDER BY next_attempt_at,id LIMIT 1'
}
$plans = [ordered]@{}
foreach ($item in $queries.GetEnumerator()) {
    $plan = readPlanData ("EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) " + $item.Value)
    $plans[$item.Key] = [ordered]@{executionMs=$plan.'Execution Time'; sharedReadBlocks=$plan.Plan.'Shared Read Blocks'; sharedHitBlocks=$plan.Plan.'Shared Hit Blocks'; nodes=@(planNodes $plan.Plan)}
}
& "$PSScriptRoot/../../scripts/write-report.ps1" candidate-query-plans ([ordered]@{sampleUtc=[datetime]::UtcNow.ToString('o'); tables=$size; plans=$plans})
