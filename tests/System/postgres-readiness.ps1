# Exercise Compose's actual database health commands on both sides of first-time initialization.
param([string]$Image = 'ccs-postgres:17.12')
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$id = 'ccs-test-db-readiness-'+[guid]::NewGuid().ToString('N')
$hook = Join-Path ([IO.Path]::GetTempPath()) ($id+'.sh')
$emptyEnv = Join-Path ([IO.Path]::GetTempPath()) ($id+'.env')
$previousTestPassword = $env:CCS_TEST_PASSWORD
$previousPostgresPassword = $env:POSTGRES_PASSWORD
$started = $false
function composeModel {
    $json = & docker compose --project-directory $root --env-file $emptyEnv @args config --format json
    if ($LASTEXITCODE) {throw 'Could not read the disposable Compose model.'}
    return (($json -join [Environment]::NewLine) | ConvertFrom-Json)
}
function waitFor([string[]]$command) {
    $end = [DateTime]::UtcNow.AddSeconds(60)
    do {
        & docker exec $id @command 2>$null | Out-Null
        if (!$LASTEXITCODE) {return}
        Start-Sleep -Milliseconds 250
    } while ([DateTime]::UtcNow -lt $end)
    throw 'The disposable PostgreSQL fixture did not reach its expected state.'
}
try {
    [IO.File]::WriteAllText($emptyEnv,'')
    $env:CCS_TEST_PASSWORD = [guid]::NewGuid().ToString('N')
    $env:POSTGRES_PASSWORD = [guid]::NewGuid().ToString('N')
    $dbs = composeModel -f (Join-Path $root 'compose.yaml') -f (Join-Path $root 'deploy/compose.backup.yaml') --profile backup
    $tests = composeModel -f (Join-Path $root 'deploy/compose.test.yaml') --profile tests
    $probes = [ordered]@{primary=$dbs.services.postgres.healthcheck; restore=$dbs.services.'restore-db'.healthcheck; test=$tests.services.postgres.healthcheck}
    # The official entry point executes this hook with its temporary socket-only server running.
    $lines = @('touch /tmp/ccs-initializing','for i in $(seq 1 90); do',
        '    if [ -f /tmp/ccs-finish-init ]; then break; fi','    sleep 1','done')
    [IO.File]::WriteAllText($hook,($lines -join [char]10)+[char]10)
    & docker run -d --rm --pull never --network none --name $id --tmpfs /var/lib/postgresql/data:uid=70,gid=70,mode=0700 -e POSTGRES_PASSWORD -v "${hook}:/docker-entrypoint-initdb.d/ccs-hold.sh:ro" $Image | Out-Null
    if ($LASTEXITCODE) {throw 'Could not start the isolated PostgreSQL fixture.'}
    $started = $true
    waitFor @('test','-f','/tmp/ccs-initializing')
    waitFor @('pg_isready','-q')
    foreach ($entry in $probes.GetEnumerator()) {
        $test = $entry.Value.test
        if ($test[0] -ne 'CMD' -or $test[1] -ne 'pg_isready') {throw 'Unknown database health command.'}
        $command = @($test | Select-Object -Skip 1)
        & docker exec $id @command | Out-Null
        if (!$LASTEXITCODE) {throw "The $($entry.Key) health check accepted a socket-only initialization server."}
        if ($LASTEXITCODE -ne 2) {throw 'Unexpected PostgreSQL health probe result.'}
    }
    & docker exec $id touch /tmp/ccs-finish-init
    if ($LASTEXITCODE) {throw 'Could not release the test fixture.'}
    foreach ($entry in $probes.GetEnumerator()) {
        waitFor @($entry.Value.test | Select-Object -Skip 1)
    }
    Write-Output 'All three Compose probes waited for TCP readiness before admitting clients.'
} finally {
    if ($started) {& docker rm -f $id | Out-Null}
    [IO.File]::Delete($hook)
    [IO.File]::Delete($emptyEnv)
    $env:CCS_TEST_PASSWORD = $previousTestPassword
    $env:POSTGRES_PASSWORD = $previousPostgresPassword
}
