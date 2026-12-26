# Run with Windows PowerShell 5.1 on a host with Docker running.
param([ValidatePattern('^ccs-system-install-[0-9a-f]{32}$')][string]$Project = ('ccs-system-install-' + [guid]::NewGuid().ToString('N')),
    [string]$VerifiedBuild)
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'custody-fixture.ps1')
foreach ($kind in 'container','volume','network') {
    $list = @('ls','-q')
    if ($kind -eq 'container') {$list += '-a'}
    $existing = & docker $kind @list --filter "label=com.docker.compose.project=$Project"
    if ($LASTEXITCODE -or $existing) {throw 'The installer test requires an unused disposable project name.'}
}
$root = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$fixture = Join-Path (Join-Path $root 'secrets') $project
$mounts = 'postgres-password','runtime-password','backup-password','broker-password','restore-password','recipient/public','recipient/private'
function runInstaller {
    $options = @{}
    if ($VerifiedBuild) {$options.VerifiedBuild = $VerifiedBuild} else {$options.BuildFromSource = $true}
    & (Join-Path $root 'install.ps1') -Project $project -LegacyPasswordProfile -FpmPort 0 @options | Out-Null
}
function fingerprints {
    foreach ($mount in $mounts) { (Get-FileHash -LiteralPath (Join-Path $fixture $mount)).Hash }
}
function fastCgi {
    $probeImage = & docker inspect --format '{{.Config.Image}}' ($project+'-api-1')
    if ($LASTEXITCODE -or !$probeImage) {throw 'Unable to locate the installed API image.'}
    $output = & docker run --rm --pull never --network ($project+'_default') -v ((Join-Path $root 'tests')+':/app/tests:ro') $probeImage php tests/System/fastcgi-smoke.php
    if ($LASTEXITCODE -or ($output | ConvertFrom-Json).readVersion -ne 1) { throw 'FastCGI probe failed.' }
}
if (Test-Path -LiteralPath $fixture) { throw 'Disposable fixture path already exists.' }
Push-Location $root
try {
    $custodyTemp=New-Item -ItemType Directory -Path (Join-Path ([IO.Path]::GetTempPath()) $project)
    newCustodyFixture $custodyTemp.FullName 'ccs-local:dev'
    $refused=$false
    try {& (Join-Path $root 'install.ps1') -Project $project -FpmPort 0} catch {$refused=$_.Exception.Message -like 'Run scripts/verify-release.ps1*'}
    if (!$refused -or (Test-Path -LiteralPath $fixture)) {throw 'Default installer must require signed package verification.'}
    runInstaller
    if ($VerifiedBuild) {
        $receipt = Get-Content -Raw -LiteralPath $VerifiedBuild | ConvertFrom-Json
        $imageDigest = $receipt.images.app.manifests[0]
        foreach ($service in 'postgres','restore-db','rabbitmq') {
            $role = if ($service -eq 'restore-db') {'postgres'} else {$service}
            $actual = & docker inspect --format '{{.Image}}' ($project+'-'+$service+'-1')
            if ($LASTEXITCODE -or $actual -ne $receipt.images.$role.manifests[0]) {throw "Unexpected image for $service."}
        }
    } else {
        $imageDigest = & docker image inspect --format '{{.Id}}' ccs-local:dev
    }
    foreach ($service in 'init','api','worker','dispatcher','notifier','maintenance','backup','verifier') {
        $actual = & docker inspect --format '{{.Image}}' ($project+'-'+$service+'-1')
        if ($LASTEXITCODE -or $actual -ne $imageDigest) { throw "Unexpected image for $service." }
    }
    fastCgi
    $original = @(fingerprints)
    runInstaller
    if (Compare-Object $original @(fingerprints)) { throw 'Rerun replaced protected material.' }
    $versions = & docker compose -p $project exec -T postgres psql -U ccs -d ccs -Atc 'SELECT count(*) FROM ccs.configuration_versions'
    if ($LASTEXITCODE -or $versions -ne '1') { throw 'Rerun lost the existing version.' }
    fastCgi
    $file = Join-Path $fixture 'broker-password'
    $saved = Join-Path $fixture 'broker-password.saved'
    Move-Item -LiteralPath $file -Destination $saved
    try {
        $refused = $false
        try { runInstaller } catch { $refused = $_.Exception.Message -like 'Existing project volumes found*' }
        if (!$refused -or (Test-Path -LiteralPath $file)) { throw 'Reinstall should refuse a missing credential.' }
    } finally {
        if (!(Test-Path -LiteralPath $file)) { Move-Item -LiteralPath $saved -Destination $file }
    }
    & ./scripts/write-report.ps1 installer @{installs=2;fastcgiReads=2;preservedSecretFiles=$mounts.Count;preservedVersions=1;missingSecretRejected=$true;imageDigest=$imageDigest;verifiedServiceImages=8}
} finally {
    # This random project and directory are exclusively owned by this invocation.
    & docker compose -p $project -f compose.yaml -f deploy/compose.production.yaml -f deploy/compose.backup.yaml -f deploy/compose.backup.production.yaml --profile backup down --volumes | Out-Null
    if ($LASTEXITCODE) {throw 'Disposable installer project teardown failed.'}
    foreach ($name in ($mounts + @('broker-password.saved','.install.lock','.roles-v1'))) {
        $path = Join-Path $fixture $name
        if (Test-Path -LiteralPath $path) { Remove-Item -LiteralPath $path }
    }
    foreach ($path in @((Join-Path $fixture 'recipient'),$fixture)) {
        if (Test-Path -LiteralPath $path) { [IO.Directory]::Delete($path) }
    }
    removeCustodyFixture $custodyTemp.FullName
    [IO.Directory]::Delete($custodyTemp.FullName)
    Pop-Location
}
