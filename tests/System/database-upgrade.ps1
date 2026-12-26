# Supply the trusted beta installer checkout. All writes and credentials belong to a fresh test project.
param([Parameter(Mandatory=$true)][string]$BetaCheckout,
    [ValidatePattern('^ccs-test-upgrade-[0-9a-f]{32}$')][string]$Project = ('ccs-test-upgrade-' + [guid]::NewGuid().ToString('N')))
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'custody-fixture.ps1')
$candidate = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$beta = (Resolve-Path $BetaCheckout).Path
$temp = [IO.Path]::GetFullPath([IO.Path]::GetTempPath()).TrimEnd('\')
$fixture = Join-Path $temp $Project
if (Test-Path -LiteralPath $fixture) {throw 'Test directory must be new.'}
function dockerStep {
    $output = & docker @args
    if ($LASTEXITCODE) {throw "Database upgrade fixture failed at docker $($args[0])."}
    $output
}
foreach ($kind in 'container','volume','network') {
    $list = @('ls','-q')
    if ($kind -eq 'container') {$list += '-a'}
    if (dockerStep $kind @list --filter "label=com.docker.compose.project=$Project") {throw 'Test project must be new.'}
}
function copyInstaller($source) {
    $files = @('install.ps1','compose.yaml')
    $prefix = ''
    if (Test-Path -LiteralPath (Join-Path $source 'deploy/compose.production.yaml')) {
        $prefix = 'deploy/'
        [void][IO.Directory]::CreateDirectory((Join-Path $fixture 'deploy'))
    }
    foreach ($overlay in 'production','backup','backup.production','release') {
        $files += "${prefix}compose.$overlay.yaml"
    }
    foreach ($file in $files) {
        Copy-Item -LiteralPath (Join-Path $source $file) -Destination (Join-Path $fixture $file) -Force
    }
}
function runProbe($image,[string]$mode='normal') {
    $tests = Join-Path $candidate 'tests'
    $argsList = @('run','--rm','--network',($Project+'_default'),'-v',("${tests}:/app/tests:ro"))
    if ($mode -ne 'normal') {
        $session = Join-Path $fixture "secrets/$Project/synthetic-upgrade-session"
        if ($mode -eq 'save-legacy') {[IO.File]::WriteAllBytes($session,[byte[]]@())}
        $access = if ($mode -eq 'save-legacy') {'rw'} else {'ro'}
        $argsList += @('-v',("${session}:/fixture-session:"+$access))
    }
    $result = (dockerStep @argsList $image php tests/System/fastcgi-smoke.php $mode) | ConvertFrom-Json
    if ($result.readVersion -ne 1) {throw 'Authenticated FastCGI write/read failed.'}
}
[void][IO.Directory]::CreateDirectory($fixture)
Push-Location $fixture
try {
    copyInstaller $beta
    Copy-Item -LiteralPath (Join-Path $beta 'docker') -Destination $fixture -Recurse
    & .\install.ps1 -Project $Project -FpmPort 0 | Out-Null
    $oldImage = dockerStep inspect --format '{{.Image}}' ($Project+'-api-1')
    runProbe $oldImage 'save-legacy'
    $password = Join-Path $fixture "secrets/$Project/postgres-password"
    Copy-Item -LiteralPath $password -Destination ($password+'.test-original')
    copyInstaller $candidate
    newCustodyFixture $fixture 'ccs-local:dev'
    foreach ($file in '.dockerignore','bootstrap.php','composer.json','src','bin','database','public') {
        Copy-Item -LiteralPath (Join-Path $candidate $file) -Destination $fixture -Recurse
    }
    Copy-Item -Path (Join-Path $candidate 'docker/*') -Destination (Join-Path $fixture 'docker') -Recurse -Force
    # Isolate the development tag from other local CCS installations.
    foreach ($file in 'compose.yaml','deploy/compose.backup.yaml') {
        $path = Join-Path $fixture $file
        [IO.File]::WriteAllText($path,[IO.File]::ReadAllText($path).Replace('ccs-local:dev',($Project+':candidate')))
    }
    & .\install.ps1 -BuildFromSource -LegacyPasswordProfile -Project $Project -FpmPort 0 -UpgradeDatabaseRoles -UpgradeTokenSigning | Out-Null
    # Reconstruct the durable state after the DB accepted the new password and before file promotion.
    $verifier = $Project+'-verifier-1'
    $schedule = '/tmp/ccs-upgrade-resume-check'
    $signed = (dockerStep exec ($Project+'-backup-1') php bin/backup.php create --local-only) | ConvertFrom-Json
    enrollTestBackup ($Project+':candidate') ($Project+'_backups') $signed.backupId
    dockerStep exec $verifier mkdir -m 700 $schedule
    $verified = (dockerStep exec -e "CCS_SCHEDULE_DIR=$schedule" $verifier php bin/schedule-backup.php verify --once) | ConvertFrom-Json
    if ($verified.status -ne 'verified' -or !$verified.backupId) {throw 'Missing verified upgrade archive.'}
    $checkpoint = Join-Path (Split-Path $password -Parent) '.role-upgrade'
    [IO.File]::WriteAllText($checkpoint,$verified.backupId)
    Copy-Item -LiteralPath $password -Destination ($password+'.next')
    Copy-Item -LiteralPath ($password+'.test-original') -Destination $password -Force
    & .\install.ps1 -BuildFromSource -LegacyPasswordProfile -Project $Project -FpmPort 0 -UpgradeDatabaseRoles | Out-Null
    foreach ($file in $checkpoint,($password+'.next'),($password+'.retired')) {
        if (Test-Path -LiteralPath $file) { throw 'The resumed cutover left an intermediate host file.' }
    }
    # A cached rebuild can replace the image index while Compose retains the same platform image.
    $apiContainer = $Project+'-api-1'
    $image = dockerStep inspect --format '{{.Config.Image}}' $apiContainer
    $probe = dockerStep create --pull never --network none $image php -v
    try {
        $active = (dockerStep inspect --format '{{json .ImageManifestDescriptor}}' $apiContainer) | ConvertFrom-Json
        $checkImage = (dockerStep inspect --format '{{json .ImageManifestDescriptor}}' $probe) | ConvertFrom-Json
        if (!$active.digest -or $active.digest -ne $checkImage.digest) {throw 'The probe platform image differs from the installed API.'}
    } finally {dockerStep rm $probe | Out-Null}
    $check = @'
<?php
$dsn = 'pgsql:host=postgres;dbname=ccs';
$db = new PDO($dsn,'ccs',file_get_contents('/run/secrets/current'));
if ((int)$db->query('SELECT count(*) FROM ccs.configuration_versions')->fetchColumn() !== 1) {exit(2);}
try {new PDO($dsn,'ccs',file_get_contents('/run/secrets/beta')); exit(3);} catch (PDOException $error) {
    if (!str_contains($error->getMessage(),'password authentication failed')) {exit(4);}
}
'@
    $check | & docker run --rm -i --network ($Project+'_default') -v ("${password}:/run/secrets/current:ro") -v ("${password}.test-original:/run/secrets/beta:ro") $image php
    if ($LASTEXITCODE) {throw "Version continuity or administrator rotation failed (probe exit $LASTEXITCODE)."}
    runProbe $image 'verify-cutover'
    runProbe $image
    Write-Output 'Verified beta upgrade, interrupted password promotion, original version, retired password and authenticated FastCGI access.'
} finally {
    try {
        $prefix = if (Test-Path -LiteralPath 'deploy/compose.backup.production.yaml') {'deploy/'} else {''}
        if (Test-Path -LiteralPath "${prefix}compose.backup.production.yaml") {
            dockerStep compose -p $Project -f compose.yaml -f "${prefix}compose.production.yaml" -f "${prefix}compose.backup.yaml" -f "${prefix}compose.backup.production.yaml" --profile backup down --volumes | Out-Null
        }
    } finally {Pop-Location}
    $resolved = (Resolve-Path -LiteralPath $fixture).Path
    if ([IO.Path]::GetDirectoryName($resolved) -ne $temp -or [IO.Path]::GetFileName($resolved) -ne $Project) {throw 'Unexpected fixture cleanup path.'}
    Remove-Item -LiteralPath $resolved -Recurse -Force
}
