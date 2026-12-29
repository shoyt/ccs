# Start in a separate PowerShell process. Only disposable test PKI is generated.
param([Parameter(Mandatory=$true)][string]$Image,[switch]$WindowsInstaller,[string]$SourceProject,
    [string]$Archive,[string]$RecoveryRecipient,[string]$BrokerImage='ccs-broker-install:local',
    [string]$VerifiedBuild)
$ErrorActionPreference = 'Stop'
$repo = (Resolve-Path "$PSScriptRoot/../..").Path
$project = 'ccs-test-certcompose-' + [guid]::NewGuid().ToString('N')
$scratch = (New-Item -ItemType Directory -Path (Join-Path ([IO.Path]::GetTempPath()) $project)).FullName
$volumes = @()
$compose = @('compose','-p',$project,'--profile','backup')
function dockerStep {
    & docker @args
    if ($LASTEXITCODE) {throw "Docker $($args[0]) failed ($LASTEXITCODE)."}
}
Push-Location $repo
try {
    . "$PSScriptRoot/custody-fixture.ps1"
    if (!$Archive) {newCustodyFixture $scratch $Image}
    foreach ($name in 'DB','BROKER','RESTORE') {
        $secret = Join-Path $scratch "$name-password"
        [IO.File]::WriteAllText($secret,[guid]::NewGuid().ToString('N'))
        [Environment]::SetEnvironmentVariable("CCS_${name}_SECRET_PATH",$secret)
        $volume = "$project-$($name.ToLowerInvariant())"
        $volumes += $volume
    }
    newTransportFixture $project $Image $repo
    $env:CCS_RECIPIENT_DIR = Join-Path $scratch 'recipient'
    dockerStep run --rm --network none --pull never -v "${scratch}:/fixture" $Image php bin/backup.php recipient:init /fixture/recipient
    $env:CCS_FPM_PORT = '0'
    $services = @{}
    foreach ($name in 'api','init','worker','dispatcher','notifier','maintenance','backup','verifier') {
        $services[$name] = @{image=$Image}
    }
    $override = Join-Path $scratch 'images.json'
    [IO.File]::WriteAllText($override,(@{services=$services;networks=@{default=@{internal=$true}}} | ConvertTo-Json -Depth 6).Replace("`r`n","`n"))
    foreach ($file in 'compose.yaml','deploy/compose.production.yaml','deploy/compose.backup.yaml','deploy/compose.backup.production.yaml','deploy/compose.certificate.yaml',$override) {
        $compose += @('-f',$file)
    }
    if ($WindowsInstaller) {
        $options = @{Project=$project;FpmPort=0}
        if ($VerifiedBuild) {
            $options.VerifiedBuild = $VerifiedBuild
        } else {
            $digests = @{postgres='sha256:6f30542618c47a79a3ec44f0fd92c7ebcd39960d19bdb9da8ee87bde96714413'}
            $digests.app = dockerStep image inspect --format '{{.Descriptor.digest}}' $Image
            $digests.rabbitmq = dockerStep image inspect --format '{{.Descriptor.digest}}' $BrokerImage
            $options.ReleaseImages = $digests
        }
        if ($Archive) {
            $migration = @{FencedSourceProject=$SourceProject;MigrationArchive=$Archive;MigrationRecipient=$RecoveryRecipient}
            & "$repo/install.ps1" @options @migration
            # Reconstruct interruption after database rename and before the installer cleared its marker.
            $pending = Join-Path $repo "secrets/$project/.postgres18-migration"
            [IO.File]::WriteAllText($pending,"$SourceProject/$(Split-Path -Leaf $Archive)")
            try {
                & "$repo/install.ps1" @options
                throw 'Unexpected activation with an incomplete migration.'
            } catch {if ($_.Exception.Message -notlike 'An unfinished migration requires*') {throw}}
            try {
                & "$repo/install.ps1" @options @migration
                throw 'Unexpected resume with active target services.'
            } catch {if ($_.Exception.Message -notlike 'Fence all target services*') {throw}}
            dockerStep @compose stop
            $checkpointDir = $env:CCS_BACKUP_CHECKPOINT_DIR
            $otherState = Join-Path $scratch 'different-checkpoint'
            [IO.Directory]::CreateDirectory($otherState) | Out-Null
            $otherCheckpoint = Join-Path $otherState 'backup.json'
            [IO.File]::WriteAllText($otherCheckpoint,'{}')
            try {
                $env:CCS_BACKUP_CHECKPOINT_DIR = $otherState
                try {
                    & "$repo/install.ps1" @options @migration
                    throw 'Interrupted promotion accepted changed independent trust.'
                } catch {if ($_.Exception.Message -notlike 'The verified restore receipt or independent checkpoint changed*') {throw}}
                if (@(dockerStep ps -q --filter "label=com.docker.compose.project=$project" --filter label=com.docker.compose.service=api).Count) {
                    throw 'A refused migration started the API.'
                }
            } finally {
                $env:CCS_BACKUP_CHECKPOINT_DIR = $checkpointDir
                [IO.File]::Delete($otherCheckpoint)
                [IO.Directory]::Delete($otherState)
            }
            & "$repo/install.ps1" @options @migration
        } else {& "$repo/install.ps1" @options}
        & "$repo/install.ps1" @options
        $fixture = Join-Path $repo "secrets/$project"
        $env:CCS_DB_SECRET_PATH = Join-Path $fixture 'postgres-password'
        $env:CCS_BROKER_SECRET_PATH = Join-Path $fixture 'broker-password'
        $env:CCS_RESTORE_SECRET_PATH = Join-Path $fixture 'restore-password'
        $env:CCS_RECIPIENT_DIR = Join-Path $fixture 'recipient'
        foreach ($password in 'runtime-password','backup-password') {
            if (Test-Path -LiteralPath (Join-Path $fixture $password)) {throw 'Certificate-only login installed an unnecessary network password.'}
        }
        $originalPki = $env:CCS_RESTORE_PKI_VOLUME
        try {
            $env:CCS_RESTORE_PKI_VOLUME = $env:CCS_DB_PKI_VOLUME
            try {
                & "$repo/install.ps1" @options
                throw 'Installer accepted shared primary and recovery custody.'
            } catch {if ($_.Exception.Message -notlike 'Use independent main, restore and broker PKI*') {throw}}
        } finally {$env:CCS_RESTORE_PKI_VOLUME = $originalPki}
        if ($Archive) {
            $sql = "SELECT count(DISTINCT version) >= 2 FROM ccs.configuration_versions"
            $history = dockerStep @compose run --rm --no-deps -T init psql -XAt -h postgres -U ccs -d ccs -c $sql
            if ($history -ne 't') {throw 'Promoted database lost the original configuration versions.'}
        }
    } else {dockerStep @compose up -d --no-build --pull never --wait --wait-timeout 150}
    dockerStep run --rm --pull never --network "${project}_default" -v "${repo}/tests:/app/tests:ro" $Image php tests/System/fastcgi-smoke.php
    dockerStep @compose run --rm --no-deps -T init php bin/initialize.php
    dockerStep @compose run --rm --no-deps -T backup php bin/backup.php create --local-only
    Write-Output 'PASS certificate Compose installation, authenticated read, asynchronous write, repeat initialization and signed backup'
} finally {
    if ($override) {dockerStep @compose down --volumes}
    foreach ($volume in $volumes) {dockerStep volume rm $volume | Out-Null}
    foreach ($file in 'DB-password','BROKER-password','RESTORE-password','recipient/public','recipient/private','images.json') {
        $path = Join-Path $scratch $file
        if ([IO.File]::Exists($path)) {[IO.File]::Delete($path)}
    }
    $recipient = Join-Path $scratch 'recipient'
    if ([IO.Directory]::Exists($recipient)) {[IO.Directory]::Delete($recipient)}
    if (!$Archive) {removeCustodyFixture $scratch}
    if ($WindowsInstaller) {
        $fixture = Join-Path $repo "secrets/$project"
        foreach ($file in 'postgres-password','broker-password','restore-password','recipient/public','recipient/private','.install.lock','.postgres18-certificate','.postgres18-migration','.postgres18-verified','.roles-v1') {
            $path = Join-Path $fixture $file
            if ([IO.File]::Exists($path)) {[IO.File]::Delete($path)}
        }
        $pair = Join-Path $fixture 'recipient'
        if ([IO.Directory]::Exists($pair)) {[IO.Directory]::Delete($pair)}
        if ([IO.Directory]::Exists($fixture)) {[IO.Directory]::Delete($fixture)}
    }
    [IO.Directory]::Delete($scratch)
    Pop-Location
}
