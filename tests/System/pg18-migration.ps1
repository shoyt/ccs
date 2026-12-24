# Start in a separate PowerShell process. Everything belongs to one newly generated project.
param([Parameter(Mandatory=$true)][string]$Image, [Parameter(Mandatory=$true)][string]$ReportFile,
    [switch]$WindowsInstaller,[string]$BrokerImage='ccs-broker-install:local')
$ErrorActionPreference = 'Stop'
$repo = (Resolve-Path "$PSScriptRoot/../..").Path
$report = [IO.Path]::GetFullPath($ReportFile)
if (Test-Path -LiteralPath $report) {throw 'Choose a new migration report path.'}
$project = 'ccs-test-pg18-' + [guid]::NewGuid().ToString('N')
$override = [IO.Path]::GetTempFileName()
Push-Location $repo
try {
    $services = [ordered]@{}
    foreach ($role in 'init','api','worker','dispatcher','notifier','maintenance') {
        $services[$role] = @{image=$Image}
    }
    [IO.File]::WriteAllText($override, (@{services=$services;networks=@{default=@{internal=$true}}} | ConvertTo-Json -Depth 6).Replace("`r`n","`n"))
    $env:COMPOSE_FILE = (Join-Path $repo 'compose.yaml') + [IO.Path]::PathSeparator + $override
    $env:CCS_DB_PASSWORD = [guid]::NewGuid().ToString('N')
    $env:CCS_BROKER_PASSWORD = [guid]::NewGuid().ToString('N')
    $env:CCS_LOCAL_PORT = '0'
    & docker compose -p $project up -d --pull never --no-build --wait --wait-timeout 180
    if ($LASTEXITCODE) {throw 'Disposable source failed to start.'}
    & "$repo/tests/Recovery/verify-backup.ps1" -Project $project -Image $Image -ExerciseReplay -Pg18Migration -ReportFile $report -WindowsInstaller:$WindowsInstaller -BrokerImage $BrokerImage
} finally {
    & docker compose -p $project down --volumes
    $cleanup = $LASTEXITCODE
    Remove-Item -LiteralPath $override
    Pop-Location
    if ($cleanup) {throw 'Disposable source cleanup failed.'}
}
