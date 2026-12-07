param([Parameter(Mandatory=$true)][ValidatePattern('^ccs-system-[a-z0-9-]+$')][string]$Project)
$ErrorActionPreference = 'Stop'
function compose {
    $output = & docker compose -p $Project @args
    if ($LASTEXITCODE) {throw 'Disposable broker boundary test failed.'}
    return $output
}
$counts = @(compose ps -q worker)
if ($counts.Count -ne 1) {throw 'Run this fixture on a disposable stack with one worker.'}
try {
    compose stop dispatcher worker | Out-Null
    $report = compose run --rm -T --no-deps -e CCS_FAULT_FIXTURE=disposable -v "${PWD}/tests:/app/tests:ro" worker php tests/Recovery/ack-boundary.php | ConvertFrom-Json
    if (!$report.redeliveryAcked -or $report.version -ne 1 -or $report.auditEvents -ne 1) {throw 'Broker boundary test did not produce a single audited version.'}
    & ./scripts/write-report.ps1 ack-boundary $report
    $lease = compose run --rm -T --no-deps -e CCS_FAULT_FIXTURE=disposable -v "${PWD}/tests:/app/tests:ro" worker php tests/Recovery/lease-replay.php | ConvertFrom-Json
    & ./scripts/write-report.ps1 lease-replay $lease
} finally {
    compose start dispatcher worker | Out-Null
}
