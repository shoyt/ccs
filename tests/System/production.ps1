param([ValidatePattern('^ccs-system-prod-[0-9a-f]{32}$')][string]$Project = ('ccs-system-prod-' + [guid]::NewGuid().ToString('N')))
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'custody-fixture.ps1')
foreach ($kind in 'container','volume','network') {
    $list = @('ls','-q')
    if ($kind -eq 'container') {$list += '-a'}
    $existing = & docker $kind @list --filter "label=com.docker.compose.project=$Project"
    if ($LASTEXITCODE -or $existing) {throw 'A production-profile test requires an unused disposable project name.'}
}
$fixture = New-Item -ItemType Directory -Path (Join-Path ([IO.Path]::GetTempPath()) $project)
$env:CCS_DB_SECRET_PATH = Join-Path $fixture.FullName 'db'
$env:CCS_RUNTIME_SECRET_PATH = Join-Path $fixture.FullName 'runtime'
$env:CCS_BACKUP_SECRET_PATH = Join-Path $fixture.FullName 'backup'
$env:CCS_BROKER_SECRET_PATH = Join-Path $fixture.FullName 'broker'
$env:CCS_RESTORE_SECRET_PATH = Join-Path $fixture.FullName 'restore'
$env:CCS_RECIPIENT_DIR = Join-Path $fixture.FullName 'recipient'
$env:CCS_FPM_PORT = '0'
$metrics = Join-Path $fixture.FullName 'metrics'
$overlay = Join-Path $fixture.FullName 'metrics.json'
function dockerStep {
    $output = & docker @args
    if ($LASTEXITCODE) {throw "Disposable production check failed ($LASTEXITCODE)."}
    return $output
}
$base = @('compose','-p',$project,'-f','compose.yaml','-f','deploy/compose.production.yaml','-f',$overlay)
$recovery = $base + @('-f','deploy/compose.backup.yaml','-f','deploy/compose.backup.production.yaml','--profile','backup')
try {
    newCustodyFixture $fixture.FullName 'ccs-local:dev'
    foreach ($name in 'db','runtime','backup','broker','restore','metrics') {
        [IO.File]::WriteAllText((Join-Path $fixture.FullName $name),[guid]::NewGuid().ToString('N'))
    }
    $monitoring = @{services=@{api=@{secrets=@('ccs_metrics');environment=@{CCS_METRICS_TOKEN_FILE='/run/secrets/ccs_metrics'}}};secrets=@{ccs_metrics=@{file=$metrics}}}
    [IO.File]::WriteAllText($overlay,($monitoring | ConvertTo-Json -Depth 8).Replace("`r`n","`n"))
    dockerStep run --rm --network none -v "$($fixture.FullName):/fixture" ccs-local:dev php bin/backup.php recipient:init /fixture/recipient
    dockerStep @base up --no-build -d
    $probe = dockerStep run --rm --network ($project+'_default') -v "${PWD}/tests:/app/tests:ro" ccs-local:dev php tests/System/fastcgi-smoke.php | ConvertFrom-Json
    $container = dockerStep @base ps -q api
    foreach ($svc in 'api','worker','dispatcher','notifier','maintenance') {
        $mounts = dockerStep inspect --format '{{json .Mounts}}' (dockerStep @base ps -q $svc) | ConvertFrom-Json
        if ($mounts.Destination -contains '/run/secrets/ccs_db' -or $mounts.Destination -notcontains '/run/secrets/ccs_runtime') {
            throw "Unexpected database credential mounts on $svc."
        }
    }
    dockerStep @base exec -T api php /app/bin/ccs.php keys:rewrap
    $privileges = @'
SELECT
  NOT has_any_column_privilege('ccs_runtime','ccs.audit_events','UPDATE')
  AND NOT has_table_privilege('ccs_runtime','ccs.audit_events','DELETE,TRUNCATE')
  AND NOT has_schema_privilege('ccs_runtime','ccs','CREATE')
  AND NOT has_any_column_privilege('ccs_runtime','ccs.wrap_usage','UPDATE')
  AND NOT has_table_privilege('ccs_runtime','ccs.wrap_usage','DELETE,TRUNCATE')
  AND NOT has_function_privilege('ccs_backup','ccs.reserve_wrap(text)','EXECUTE')
  AND has_column_privilege('ccs_runtime','ccs.configuration_versions','document','UPDATE')
  AND NOT has_column_privilege('ccs_runtime','ccs.configuration_versions','version','UPDATE')
  AND NOT EXISTS (SELECT 1 FROM pg_class WHERE relnamespace='ccs'::regnamespace AND relkind='r' AND
    (has_table_privilege('ccs_backup',oid,'INSERT,UPDATE,DELETE,TRUNCATE')
     OR NOT has_table_privilege('ccs_backup',oid,'SELECT')))
'@
    if ((dockerStep @base exec -T postgres psql -XAt -v ON_ERROR_STOP=1 -U ccs -d ccs -c $privileges) -ne 't') {
        throw 'Database privileges differ from the runtime and backup contracts.'
    }
    $operation = [guid]::Parse($probe.operationId).ToString()
    $origin = [guid]::Parse($probe.correlationId).ToString()
    $sql = "SELECT count(*) FROM ccs.audit_events WHERE operation_id='$operation' AND correlation_id='$origin'"
    if ((dockerStep @base exec -T postgres psql -XAt -v ON_ERROR_STOP=1 -U ccs -d ccs -c $sql) -ne '1') {
        throw 'The worker audit did not preserve the FastCGI request correlation ID.'
    }
    $probe.PSObject.Properties.Remove('operationId')
    $probe.PSObject.Properties.Remove('correlationId')
    $probe | Add-Member -NotePropertyName tracedRequestToAudit -NotePropertyValue $true
    $settings = dockerStep inspect --format '{{json .Config.Env}}' $container | ConvertFrom-Json
    if (@($settings | Where-Object {$_ -match '^CCS_(DB|BROKER)_PASSWORD=.+'}).Count) {
        throw 'A service password is present in production API container configuration.'
    }
    $probe | Add-Member -NotePropertyName mountedDatabaseSecret -NotePropertyValue $true
    $backup = dockerStep @recovery run --rm -T --no-deps backup php bin/schedule-backup.php backup --once | ConvertFrom-Json
    enrollTestBackup 'ccs-local:dev' ($Project+'_backups') $backup.backupId
    $verify = dockerStep @recovery run --rm -T verifier php bin/schedule-backup.php verify --once | ConvertFrom-Json
    if ($verify.versionsDecrypted -lt 1 -or $backup.backupId -ne $verify.backupId -or $verify.status -ne 'verified') {
        throw 'Isolated scheduled restore did not verify the production fixture.'
    }
    & ./scripts/write-report.ps1 scheduler @($backup,$verify)
    dockerStep @recovery up -d --no-build api
    dockerStep run --rm --network ($project+'_default') -v "${metrics}:/fixture-token:ro" -v "${PWD}/tests:/app/tests:ro" ccs-local:dev php tests/System/fastcgi-smoke.php metrics
    $probe | Add-Member -NotePropertyName verifiedProtectedMetrics -NotePropertyValue $true
    & ./scripts/write-report.ps1 fastcgi $probe
    $probe
} finally {
    # All resources belong to the random project and fixture directory created by this invocation.
    & docker @recovery down --volumes | Out-Null
    removeCustodyFixture $fixture.FullName
    foreach ($name in 'db','runtime','backup','broker','restore','metrics','metrics.json','recipient/public','recipient/private') {
        $file = Join-Path $fixture.FullName $name
        if (Test-Path -LiteralPath $file) {Remove-Item -LiteralPath $file}
    }
    if (Test-Path -LiteralPath $env:CCS_RECIPIENT_DIR) {[IO.Directory]::Delete($env:CCS_RECIPIENT_DIR)}
    [IO.Directory]::Delete($fixture.FullName)
}
