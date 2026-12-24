# Collect system entry points into the same report as the Xdebug unit/integration run.
param(
    [Parameter(Mandatory=$true)][string]$Image,
    [Parameter(Mandatory=$true)][string]$Measurement,
    [string]$MinioBinary
)
$ErrorActionPreference='Stop'
$repo=(Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$measurementPath=(Resolve-Path -LiteralPath $Measurement).Path
$receipts=(Resolve-Path -LiteralPath (Join-Path $measurementPath 'runs')).Path
$project='ccs-system-coverage-'+[guid]::NewGuid().ToString('N')
$services=[ordered]@{}
$bind=$receipts.Replace('\','/')
foreach ($role in 'api','init','worker','dispatcher','notifier','maintenance') {
    $services[$role]=@{image=$Image;environment=@{CCS_COVERAGE_DIR='/coverage'};volumes=@("${bind}:/coverage")}
}
$metricsToken=[guid]::NewGuid().ToString('N')
$metricsFile=Join-Path $measurementPath ($project+'.token')
[IO.File]::WriteAllText($metricsFile,$metricsToken)
$services.api.environment.CCS_METRICS_TOKEN_FILE='/run/metrics-token'
$statusDir=[IO.Directory]::CreateDirectory((Join-Path $measurementPath ($project+'-status'))).FullName
$services.api.environment.CCS_BACKUP_STATUS_FILE='/schedule-fixture/backup'
$services.api.environment.CCS_VERIFY_STATUS_FILE='/schedule-fixture/verify'
$services.api.volumes+=($statusDir.Replace('\','/')+':/schedule-fixture:ro')
$services.api.volumes+=($metricsFile.Replace('\','/')+':/run/metrics-token:ro')
$services.postgres = @{networks=@{default=@{aliases=@('ccs-callback-fixture.test')}}}
$override=Join-Path $measurementPath ($project+'.json')
[IO.File]::WriteAllText($override,(@{services=$services}|ConvertTo-Json -Depth 6).Replace("`r`n","`n"))
$env:COMPOSE_FILE=(Join-Path $repo 'compose.yaml')+[IO.Path]::PathSeparator+$override
$env:CCS_DB_PASSWORD='disposable-'+[guid]::NewGuid().ToString('N')
$env:CCS_BROKER_PASSWORD='disposable-'+[guid]::NewGuid().ToString('N')
$env:CCS_LOCAL_PORT='0'
function checkExit([string]$action) {if ($LASTEXITCODE) {throw "Failed $action."}}
$probe="if (!extension_loaded('xdebug') || ini_get('auto_prepend_file') !== '/opt/ccs-test/collect.php') {exit(1);}"
& docker run --pull never --rm --network none $Image php -r $probe
checkExit 'coverage image preflight'
& docker run --pull never --rm --network none --tmpfs '/ccs-small-volume:size=1m,uid=10001,gid=10001,mode=0700' `
    -v ("${repo}/tests:/app/tests:ro") -v ("${bind}:/coverage") -e CCS_COVERAGE_DIR=/coverage $Image php tests/Recovery/full-volume.php
checkExit 'bounded disk exhaustion and recovery'
& docker run --pull never --rm --network none --add-host api:127.0.0.1 -e CCS_INTERNAL_HTTP=0 `
    -v ("${repo}/tests:/app/tests:ro") -v ("${bind}:/coverage") -e CCS_COVERAGE_DIR=/coverage $Image `
    sh -ec 'php-fpm -F & pid=$!; trap ''kill -QUIT $pid; wait $pid'' EXIT; php tests/System/fastcgi-smoke.php dependency-outage'
checkExit 'isolated FastCGI dependency outage'
Push-Location $repo
try {
    & docker compose -p $project up -d --no-build --wait --wait-timeout 180
    checkExit 'coverage services'
    $authority=(& docker compose -p $project port api 8080).Trim()
    if ($authority -notmatch '^127\.0\.0\.1:[0-9]+$') {throw 'Expected disposable loopback HTTP.'}
    $url='http://'+$authority
    foreach ($state in 'live','ready') {
        $response=Invoke-RestMethod -Uri "$url/health/$state"
        if ($response.status -cne $state) {throw "Unexpected $state health response."}
    }
    try {
        Invoke-RestMethod -Uri "$url/metrics" -ErrorAction Stop | Out-Null
        throw 'Metrics accepted an anonymous request.'
    } catch {
        if ([int]$_.Exception.Response.StatusCode -ne 403) {throw}
    }
    $metrics=Invoke-RestMethod -Uri "$url/metrics" -Headers @{Authorization=('bEaReR '+$metricsToken)}
    foreach ($line in 'ccs_pending_operations [0-9]+','ccs_key_rotation_unixtime [0-9]+','ccs_backup_last_success_unixtime\{job="backup"\} 0','ccs_backup_last_failure_unixtime\{job="verify"\} 0') {
        if ($metrics -cnotmatch ("(?m)^"+$line+'\r?$')) {throw 'A required numeric metric is missing.'}
    }
    $backupState=Join-Path $statusDir 'backup'
    $headers=@{Authorization=('Bearer '+$metricsToken)}
    try {
        [IO.File]::WriteAllText($metricsFile," `n")
        try {
            Invoke-RestMethod -Uri "$url/metrics" -Headers $headers -ErrorAction Stop | Out-Null
            throw 'Metrics accepted a previous credential after its file was cleared.'
        } catch {
            if ([int]$_.Exception.Response.StatusCode -ne 403) {throw}
        }
    } finally {
        [IO.File]::WriteAllText($metricsFile,$metricsToken)
    }
    [IO.File]::WriteAllText((Join-Path $statusDir 'backup.failed'),'1700000001')
    foreach ($invalidState in 'null','{"completedAt":"invalid"}') {
        [IO.File]::WriteAllText($backupState,$invalidState)
        try {
            Invoke-RestMethod -Uri "$url/metrics" -Headers $headers -ErrorAction Stop | Out-Null
            throw 'Metrics accepted a damaged backup checkpoint.'
        } catch {
            if ([int]$_.Exception.Response.StatusCode -ne 503) {throw}
        }
        if ((Invoke-RestMethod -Uri "$url/health/ready").status -ne 'ready') {throw 'Metrics failure affected API readiness.'}
    }
    [IO.File]::WriteAllText($backupState,'{"completedAt":1700000002}')
    $metrics=Invoke-RestMethod -Uri "$url/metrics" -Headers $headers
    foreach ($line in 'ccs_backup_last_success_unixtime{job="backup"} 1700000002','ccs_backup_last_failure_unixtime{job="backup"} 1700000001') {
        if ($metrics -cnotmatch ('(?m)^'+[regex]::Escape($line)+'\r?$')) {throw 'Metrics did not recover the recorded backup timestamps.'}
    }
    & docker run --pull never --rm --network ($project+'_default') -v ("${repo}/tests:/app/tests:ro") $Image php tests/System/http-contract.php
    checkExit 'HTTP interface'
    & docker run --pull never --rm --network ($project+'_default') -v ("${repo}/tests:/app/tests:ro") -v ("${bind}:/coverage") -e CCS_COVERAGE_DIR=/coverage $Image php tests/System/callback-dns.php
    checkExit 'private callback hostname resolution'
    foreach ($command in 'migrate','keys:upgrade-usage','keys:rotate','keys:rewrap') {
        & docker compose -p $project exec -T api php bin/ccs.php $command
        checkExit $command
    }
    & docker compose -p $project run --rm -T --no-deps -e CCS_KEY_DIR=/run/ccs/coverage-fixture init php bin/ccs.php keys:init
    checkExit 'isolated key initialization'
    $options=@{Project=$project;Image=$Image;CoverageDirectory=$receipts;ExerciseReplay=$true}
    if ($MinioBinary) {$options.MinioBinary=$MinioBinary}
    & "$repo/tests/Recovery/verify-backup.ps1" @options
    checkExit 'signed restore and replay'
    # Provision fresh least-privilege PostgreSQL roles inside this disposable installation.
    $env:CCS_RUNTIME_PASSWORD='fixture-'+[guid]::NewGuid().ToString('N')
    $env:CCS_BACKUP_PASSWORD='fixture-'+[guid]::NewGuid().ToString('N')
    foreach ($attempt in 1,2) {
        & docker compose -p $project run --rm -T --no-deps -e CCS_PROVISION_ROLES=1 -e CCS_RUNTIME_PASSWORD -e CCS_BACKUP_PASSWORD init php bin/initialize.php
        checkExit 'role provisioning and restart'
    }
    & docker compose -p $project stop worker dispatcher maintenance notifier
    checkExit 'graceful worker stop'
    foreach ($role in 'worker','dispatcher','maintenance','notifier') {
        $id= & docker compose -p $project ps -aq $role
        $status= & docker inspect -f '{{.State.ExitCode}}' $id
        if ($LASTEXITCODE -or $status -ne '0') {throw "Worker $role did not exit cleanly."}
    }
    # On this disposable legacy source, exercise the password transition that can precede major upgrade.
    & docker compose -p $project stop api
    checkExit 'source API fence'
    $newPassword = [guid]::NewGuid().ToString('N')
    $nextFile = Join-Path $measurementPath ($project+'.next')
    [IO.File]::WriteAllText($nextFile,$newPassword)
    try {
        $rotate = @('compose','-p',$project,'run','--rm','-T','--no-deps',
            '-e','CCS_PROVISION_ROLES=1','-e','CCS_RUNTIME_PASSWORD','-e','CCS_BACKUP_PASSWORD',
            '-v',"${nextFile}:/run/next:ro",'-e','CCS_NEXT_ADMIN_FILE=/run/next')
        & docker @rotate -v ("${repo}/tests:/app/tests:ro") init php tests/System/admin-rotation-guard.php
        checkExit 'administrator rotation refused with an active session'
        & docker @rotate init php bin/initialize.php --rotate-admin
        checkExit 'legacy administrator rotation'
        # The caller still has the old password. Only the independently mounted next credential allows resume.
        & docker @rotate init php bin/initialize.php --rotate-admin
        checkExit 'interrupted administrator rotation resume'
        $errorMode = $ErrorActionPreference
        $env:CCS_NEXT_ADMIN = $newPassword
        try {
            $ErrorActionPreference = 'Continue'
            $ordinary = & docker compose -p $project run --rm -T --no-deps init php bin/initialize.php 2>&1 | Out-String
            if (!$LASTEXITCODE -or $ordinary -notmatch 'password authentication failed') {throw 'Installer accepted the retired administrator login.'}
            $unmounted = & docker compose -p $project run --rm -T --no-deps -e CCS_NEXT_ADMIN init php bin/initialize.php --rotate-admin 2>&1 | Out-String
            if (!$LASTEXITCODE -or $unmounted -notmatch 'Resuming administrator rotation requires the mounted next credential') {
                throw 'Interrupted rotation did not require the mounted replacement.'
            }
        } finally {
            $ErrorActionPreference = $errorMode
            Remove-Item Env:CCS_NEXT_ADMIN
        }
        $check = @('compose','-p',$project,'run','--rm','-T','--no-deps','-e','PGPASSWORD','init','psql','-w','-h','postgres','-U','ccs','-d','ccs','-XAtc','SELECT 1')
        $env:PGPASSWORD = $env:CCS_DB_PASSWORD
        $errorMode = $ErrorActionPreference
        try {
            $ErrorActionPreference = 'Continue'
            $denied = & docker @check 2>&1 | Out-String
        } finally {$ErrorActionPreference = $errorMode}
        if (!$LASTEXITCODE -or $denied -notmatch 'password authentication failed') {throw 'Retired source password was not rejected.'}
        $env:PGPASSWORD = $newPassword
        $accepted = & docker @check
        if ($LASTEXITCODE -or $accepted -ne '1') {throw 'Replacement source password did not authenticate.'}
    } finally {
        [IO.File]::Delete($nextFile)
    }
} finally {
    & docker compose -p $project down --volumes
    $shutdown=$LASTEXITCODE
    Remove-Item -LiteralPath $metricsFile
    Pop-Location
    if ($shutdown) {throw 'Disposable coverage service cleanup failed.'}
}
& docker run --rm --pull never --network none -v ("${repo}/tests:/app/tests:ro") -v ("${measurementPath}:/measurement") $Image php tests/coverage/report.php /measurement/inventory /measurement/runs /measurement/system-report
exit $LASTEXITCODE
