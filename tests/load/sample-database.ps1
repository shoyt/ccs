param(
    [Parameter(Mandatory=$true)][ValidatePattern('^ccs-(test|system)-[a-z0-9-]+$')][string]$Project,
    [Parameter(Mandatory=$true)][ValidatePattern('^ccs-soak-[0-9a-f]{32}$')][string]$Runner,
    [switch]$Once,
    [ValidatePattern('^[a-z0-9-]+$')][string]$ReportName='soak-database',
    [ValidateRange(1,300)][int]$IntervalSeconds=55
)
$ErrorActionPreference = 'Stop'
$samples = [Collections.Generic.List[object]]::new()
$sql = @'
SELECT row_to_json(sample) FROM (
    SELECT clock_timestamp() AS utc,
        (SELECT count(*) FROM pg_stat_activity WHERE datname=current_database()) AS connections,
        (SELECT count(*) FROM ccs.outbox_events) AS outstanding,
        (SELECT count(*) FROM ccs.operations) AS operations,
        (SELECT count(*) FROM ccs.configuration_versions) AS versions,
        (SELECT count(*) FROM ccs.notification_deliveries WHERE status='pending') AS pending_callbacks,
        (SELECT round((percentile_cont(0.95) WITHIN GROUP (ORDER BY extract(epoch FROM terminal_at-accepted_at)*1000))::numeric,2)
         FROM ccs.operations WHERE terminal_at>now()-interval '1 minute' AND status='completed') AS recent_commit_p95_ms
) sample
'@
$labels = & docker inspect --format '{{json .Config.Labels}}' $Runner | ConvertFrom-Json
if ($LASTEXITCODE -or $labels.'com.docker.compose.project' -ne $Project) {throw 'The k6 runner must belong to the selected disposable project.'}
while ((& docker ps --filter "name=$Runner" --format '{{.Names}}') -contains $Runner) {
    $sample = & docker compose -p $Project exec -T postgres psql -XAt -v ON_ERROR_STOP=1 -U ccs -d ccs -c $sql
    if ($LASTEXITCODE) {throw 'Database sampling failed.'}
    $value = $sample | ConvertFrom-Json
    if ($Once) {return $value}
    $samples.Add($value)
    & ./scripts/write-report.ps1 $ReportName $samples.ToArray()
    Start-Sleep -Seconds $IntervalSeconds
}
