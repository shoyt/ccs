param(
    [Parameter(Mandatory=$true)][ValidatePattern('^ccs-system-[a-z0-9-]+$')][string]$Project,
    [Parameter(Mandatory=$true)][string]$ReleaseImage,
    [Parameter(Mandatory=$true)][datetimeoffset]$StartedAt,
    [ValidateSet(1,24)][int]$Hours = 1
)
$ErrorActionPreference = 'Stop'
function dockerStep {
    $result = & docker @args
    if ($LASTEXITCODE) {throw 'Unable to verify release evidence.'}
    return $result
}
$digest = dockerStep image inspect --format '{{.Id}}' $ReleaseImage
$services = 'api','worker','dispatcher','notifier','maintenance'
foreach ($service in $services) {
    $id = dockerStep compose -p $Project ps -q $service
    if ((dockerStep inspect --format '{{.Image}}' $id) -ne $digest) {throw "Unexpected $service image."}
    $start = [datetimeoffset](dockerStep inspect --format '{{.State.StartedAt}}' $id)
    if ($start -gt $StartedAt) {throw "$service restarted during the soak."}
}
$results = Join-Path (Split-Path $PSScriptRoot -Parent) 'docs/test-results'
$file = Get-Item -LiteralPath (Join-Path $results 'mixed-soak.json')
if ($file.LastWriteTimeUtc -lt $StartedAt.UtcDateTime.AddHours($Hours)) {throw "Missing completed $Hours-hour report."}
$run = Get-Content -LiteralPath $file.FullName -Raw | ConvertFrom-Json
$metrics = $run.metrics
$accepted = $metrics.ccs_writes_accepted.values.count
$committed = $metrics.ccs_writes_committed.values.count
$conflicts = [int]$metrics.ccs_version_conflicts.values.count
if ($run.state.testRunDurationMs -lt ($Hours * 3600000) -or $metrics.checks.values.rate -ne 1 -or
    $metrics.checks.values.passes -lt 1 -or $metrics.checks.values.fails -ne 0 -or
    $metrics.http_req_failed.values.rate -ne 0 -or $accepted -lt 1 -or $accepted -ne ($committed + $conflicts)) {
    throw 'Mixed soak acceptance criteria failed.'
}
# The dedicated soak project contains one bootstrap operation followed by partial writes.
$sql = @'
SELECT row_to_json(x) FROM (
    SELECT count(*) AS operations,
        count(*) FILTER (WHERE status='completed' AND type='partial') AS committed,
        count(*) FILTER (WHERE status='conflict' AND type='partial') AS conflicts,
        (SELECT count(*) FROM ccs.outbox_events) AS outstanding,
        (SELECT count(*) FROM ccs.audit_events WHERE operation_id IS NOT NULL AND correlation_id IS NULL) AS missing_trace
    FROM ccs.operations
) x
'@
$db = dockerStep compose -p $Project exec -T postgres psql -XAt -v ON_ERROR_STOP=1 -U ccs -d ccs -c $sql | ConvertFrom-Json
if ($db.operations -ne ($accepted+1) -or $db.committed -ne $committed -or $db.conflicts -ne $conflicts -or
    $db.outstanding -ne 0 -or $db.missing_trace -ne 0) {throw 'Database and sustained-load report disagree.'}
$summary = [ordered]@{
    releaseImage=$ReleaseImage; imageDigest=$digest; servicesChecked=$services
    startedAtUtc=$StartedAt.UtcDateTime.ToString('o'); requiredHours=$Hours; durationMs=$run.state.testRunDurationMs
    iterations=$metrics.iterations.values.count; checksPassed=$metrics.checks.values.passes
    checksFailed=$metrics.checks.values.fails; httpFailureRate=$metrics.http_req_failed.values.rate
    acceptedWrites=$accepted; committedWrites=$committed; versionConflicts=$conflicts
    httpP95Ms=$metrics.http_req_duration.values.'p(95)'; commitP95Ms=$metrics.ccs_commit_ms.values.'p(95)'
    finalDatabase=$db; soakReportSha256=(Get-FileHash -LiteralPath $file.FullName).Hash.ToLowerInvariant()
}
& "$PSScriptRoot/write-report.ps1" release-verification $summary
