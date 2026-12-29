# Run with Windows PowerShell 5.1 and Docker Compose v2 from a trusted CCS checkout.
[CmdletBinding()]
param(
    [ValidatePattern('^[a-z0-9][a-z0-9_-]*$')][string]$Project = 'ccs',
    [ValidateRange(0,65535)][int]$FpmPort = 9000,
    [switch]$BuildFromSource,
    [switch]$UpgradeDatabaseRoles,
    [switch]$UpgradeTokenSigning,
    [switch]$UpgradeWrappingKeys,
    [switch]$LegacyPasswordProfile,
    [string]$MigrationArchive,
    [string]$MigrationRecipient,
    [ValidatePattern('^[a-z0-9][a-z0-9_-]*$')][string]$FencedSourceProject,
    [string]$VerifiedBuild,
    [hashtable]$ReleaseImages
)
$ErrorActionPreference = 'Stop'
if (!$ReleaseImages -and !$VerifiedBuild -and !$BuildFromSource) {
    throw 'Run scripts/verify-release.ps1 -Install for a signed package. For a reviewed development checkout, explicitly select -BuildFromSource.'
}
function dockerStep {
    & docker @args
    if ($LASTEXITCODE -ne 0) { throw "Docker failed during '$($args[0])' (exit $LASTEXITCODE)." }
}
function newPrivateDirectory([string]$Path) {
    $sid = [Security.Principal.WindowsIdentity]::GetCurrent().User
    $trusted = @($sid.Value,'S-1-5-18','S-1-5-32-544')
    if (![IO.Directory]::Exists($Path)) {
        $acl = New-Object Security.AccessControl.DirectorySecurity
        $acl.SetAccessRuleProtection($true,$false)
        foreach ($principal in $trusted) {
            $who = [Security.Principal.SecurityIdentifier]::new($principal)
            $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($who,'FullControl','ContainerInherit,ObjectInherit','None','Allow'))
        }
        [IO.Directory]::CreateDirectory($Path,$acl) | Out-Null
    }
    $item = Get-Item -LiteralPath $Path
    if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) {throw "Use a local, private secret directory."}
    $rules = (Get-Acl -LiteralPath $Path).GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])
    foreach ($rule in $rules) {
        if ($rule.AccessControlType -eq 'Allow' -and $trusted -notcontains $rule.IdentityReference.Value) {
            throw "Restrict access to $Path to the installing account, SYSTEM and local administrators before continuing."
        }
    }
}
function writeNewPassword([string]$Path) {
    $bytes = New-Object byte[] 32
    $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
    try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
    $encoded = [Text.Encoding]::ASCII.GetBytes([Convert]::ToBase64String($bytes))
    $stream = [IO.File]::Open($Path,'CreateNew','Write','None')
    try { $stream.Write($encoded,0,$encoded.Length) } finally { $stream.Dispose() }
}
Push-Location $PSScriptRoot
$environmentNames = 'CCS_DB_SECRET_PATH','CCS_RUNTIME_SECRET_PATH','CCS_BACKUP_SECRET_PATH','CCS_BROKER_SECRET_PATH','CCS_RESTORE_SECRET_PATH','CCS_RECIPIENT_DIR','CCS_FPM_PORT'
$previous = @{}
foreach ($name in $environmentNames) { $previous[$name] = [Environment]::GetEnvironmentVariable($name,'Process') }
$lock = $null
$imageOverride = $null
try {
    $certificate = !$LegacyPasswordProfile
    $migration = [bool]($MigrationArchive -or $MigrationRecipient -or $FencedSourceProject)
    if ($migration -and (!$certificate -or !$MigrationArchive -or !$MigrationRecipient -or !$FencedSourceProject -or $FencedSourceProject -eq $Project)) {
        throw 'Migration requires a distinct fenced source project, signed archive directory and recovery recipient private key.'
    }
    if ($certificate -and $UpgradeDatabaseRoles) {throw 'Use a fenced migration to a new project for the major database upgrade.'}
    if ($ReleaseImages -and ($BuildFromSource -or $VerifiedBuild)) {throw 'Choose one verified image source.'}
    foreach ($name in 'CCS_BACKUP_SIGNER_PATH','CCS_BACKUP_CERT_PATH','CCS_BACKUP_TRUST_PATH') {
        $value=[Environment]::GetEnvironmentVariable($name)
        if (!$value -or !(Test-Path -LiteralPath $value -PathType Leaf)) {throw "Provision $name before installation. See docs/key-custody.md."}
    }
    if ($env:CCS_BACKUP_SCOPE -cnotmatch '^[a-z0-9][a-z0-9.-]{0,63}$' -or !$env:CCS_BACKUP_SCOPE -or
        !$env:CCS_BACKUP_CHECKPOINT_DIR -or !(Test-Path -LiteralPath $env:CCS_BACKUP_CHECKPOINT_DIR -PathType Container)) {
        throw 'Provision the backup scope and independent checkpoint directory. See docs/key-custody.md.'
    }
    dockerStep compose version
    if ($certificate) {
        $pki = @($env:CCS_DB_PKI_VOLUME,$env:CCS_RESTORE_PKI_VOLUME,$env:CCS_BROKER_PKI_VOLUME)
        if (@($pki | Sort-Object -Unique).Count -ne 3) {throw 'Use independent main, restore and broker PKI volumes.'}
        foreach ($volume in $pki) {
            if (!$volume -or $volume -cnotmatch '^[a-zA-Z0-9][a-zA-Z0-9_.-]*$') {throw 'Provision the required PKI volumes before installation.'}
            dockerStep volume inspect --format '{{.Name}}' $volume | Out-Null
        }
    }
    $dir = Join-Path $PSScriptRoot 'secrets'
    newPrivateDirectory $dir
    if ($Project -ne 'ccs') {
        $dir = Join-Path $dir $Project
        newPrivateDirectory $dir
    }
    $lock = [IO.File]::Open((Join-Path $dir '.install.lock'),'OpenOrCreate','ReadWrite','None')
    $env:CCS_DB_SECRET_PATH = Join-Path $dir 'postgres-password'
    $env:CCS_RUNTIME_SECRET_PATH = Join-Path $dir 'runtime-password'
    $env:CCS_BACKUP_SECRET_PATH = Join-Path $dir 'backup-password'
    $env:CCS_BROKER_SECRET_PATH = Join-Path $dir 'broker-password'
    $env:CCS_RESTORE_SECRET_PATH = Join-Path $dir 'restore-password'
    $env:CCS_RECIPIENT_DIR = Join-Path $dir 'recipient'
    $env:CCS_FPM_PORT = [string]$FpmPort
    $secrets = @($env:CCS_DB_SECRET_PATH,$env:CCS_BROKER_SECRET_PATH,$env:CCS_RESTORE_SECRET_PATH)
    $pair = @((Join-Path $env:CCS_RECIPIENT_DIR 'public'),(Join-Path $env:CCS_RECIPIENT_DIR 'private'))
    $volumes = @(dockerStep volume ls -q --filter "label=com.docker.compose.project=$Project")
    $profile = Join-Path $dir '.postgres18-certificate'
    $pending = Join-Path $dir '.postgres18-migration'
    if (!$certificate -and !$volumes.Count -and $Project -notmatch '^ccs-test-') {throw 'New installations require the PostgreSQL 18 certificate profile.'}
    if ($certificate -and !$volumes.Count -and [IO.File]::Exists($profile)) {throw 'Recorded installation volumes are missing. Recover into a new project before starting services.'}
    if (!$certificate -and ([IO.File]::Exists($profile) -or $volumes -contains "${Project}_postgres18")) {throw 'Certificate installations require the certificate profile.'}
    if ($certificate -and $volumes.Count -and ![IO.File]::Exists($profile)) {throw 'Fence the existing installation and restore its signed backup into a fresh project.'}
    if (!$migration -and [IO.File]::Exists($pending)) {throw 'An unfinished migration requires the original source, archive and recovery recipient.'}
    if ($migration) {
        . "$PSScriptRoot/scripts/database-cutover.ps1"
        $archivePath = (Get-Item -LiteralPath $MigrationArchive).FullName
        $archiveId = Split-Path -Leaf $archivePath
        $recipientPath = (Get-Item -LiteralPath $MigrationRecipient).FullName
        if ($archiveId -cnotmatch '^\d{8}T\d{6}Z-[a-f0-9-]{36}$' -or ![IO.Directory]::Exists($archivePath) -or ![IO.File]::Exists($recipientPath)) {throw 'Invalid signed archive or recovery recipient.'}
        assertSourceFenced $FencedSourceProject
        if ([IO.File]::Exists($pending)) {
            if ([IO.File]::ReadAllText($pending) -cne "$FencedSourceProject/$archiveId") {throw 'Resume with the original source and archive.'}
            $filter = "label=com.docker.compose.project=$Project"
            $active = @(dockerStep ps -q --filter $filter)
            $database = dockerStep ps -q --filter $filter --filter label=com.docker.compose.service=postgres
            if (@($active | Where-Object {$_ -ne $database}).Count) {throw 'Fence all target services before resuming the interrupted migration.'}
        } elseif ($volumes.Count -or [IO.File]::Exists($profile)) {throw 'Use a fresh target project for migration.'}
    }
    $checkpoint = Join-Path $dir '.role-upgrade'
    $signingCheckpoint = Join-Path $dir '.signing-upgrade'
    $signingResume = [IO.File]::Exists($signingCheckpoint)
    if ($signingResume -and !($UpgradeTokenSigning -or $UpgradeWrappingKeys)) {throw 'Resume the fenced cutover with the original key-upgrade flag.'}
    $installed = Join-Path $dir '.roles-v1'
    $next = Join-Path $dir 'postgres-password.next'
    $retired = Join-Path $dir 'postgres-password.retired'
    $resuming = [IO.File]::Exists($checkpoint)
    $roleSecrets = @($env:CCS_RUNTIME_SECRET_PATH,$env:CCS_BACKUP_SECRET_PATH)
    if ($certificate) {$roleSecrets = @()}
    $legacy = $volumes.Count -and ![IO.File]::Exists($installed) -and !$resuming
    if (($legacy -or $resuming) -and !$UpgradeDatabaseRoles) {
        throw 'Existing beta database or paused cutover. Fence other replicas and rerun with -UpgradeDatabaseRoles.'
    }
    if ($volumes.Count) {
        $databaseVolume = if ($certificate) {'postgres18'} else {'postgres'}
        foreach ($name in $databaseVolume,'keys') {
            if ($migration -and $name -eq 'keys' -and [IO.File]::Exists($pending)) {continue}
            if ($volumes -notcontains ($Project + '_' + $name)) {
                throw "Missing volume $name in existing project $Project. Check the Docker context and recover the deployment before reinstalling."
            }
        }
    }
    foreach ($path in ($secrets + $pair + $roleSecrets)) {
        if (Test-Path -LiteralPath $path) {
            $item = Get-Item -LiteralPath $path
            if ($item.PSIsContainer -or $item.Length -eq 0 -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)) {throw "Invalid secret file at $path."}
        } elseif ($volumes.Count -and !(($legacy -or $resuming) -and $roleSecrets -contains $path)) {
            throw "Existing project volumes found. Restore the original $path before starting CCS."
        }
    }
    if ((Test-Path -LiteralPath $env:CCS_RECIPIENT_DIR) -and
        (!(Test-Path -LiteralPath $pair[0]) -or !(Test-Path -LiteralPath $pair[1]))) {throw 'Recovery key pair is incomplete.'}
    $compose = @('compose','-p',$Project,'-f','compose.yaml','-f','deploy/compose.production.yaml','-f','deploy/compose.backup.yaml','-f','deploy/compose.backup.production.yaml')
    if ($certificate) {$compose += @('-f','deploy/compose.certificate.yaml')}
    if ($VerifiedBuild -or $ReleaseImages) {
        if ($BuildFromSource) {throw 'Choose source build or a verified image receipt.'}
        $publishedReceipt = Join-Path $PSScriptRoot 'docs/qualification/rc8/current-build.json'
        $published = Get-Content -LiteralPath $publishedReceipt -Raw | ConvertFrom-Json
        if ($VerifiedBuild) {
            $fromRegistry = (Get-FileHash -LiteralPath $VerifiedBuild).Hash -ceq (Get-FileHash -LiteralPath $publishedReceipt).Hash
            $receipt = if ($fromRegistry) {$published} else {Get-Content -LiteralPath $VerifiedBuild -Raw | ConvertFrom-Json}
        }
        $services = @{}
        foreach ($role in 'app','postgres','rabbitmq') {
            if ($ReleaseImages) {
                $digest=$ReleaseImages[$role]
                if ($digest -cnotmatch '^sha256:[0-9a-f]{64}$') {throw "Invalid signed digest for $role."}
                $name=$digest
            } else {
                $entry = $receipt.images.$role
                $digests = @($entry.manifests)
                if ($entry.matched -isnot [bool] -or !$entry.matched -or $digests.Count -ne 2 -or $digests[0] -cnotmatch '^sha256:[0-9a-f]{64}$' -or
                    $digests[0] -cne $digests[1] -or (!$fromRegistry -and $entry.localImage -cnotmatch ("^ccs-rebuild-[0-9a-f]{32}:"+$role+'-b$'))) {
                    throw "Invalid verified build receipt for $role."
                }
                $digest = $digests[0]
                $name = if ($fromRegistry) {"stevenhoyt/ccs@$digest"} else {$entry.localImage.Split(':')[0]+'@'+$digest}
            }
            if ($ReleaseImages -and (dockerStep image inspect --format '{{.Descriptor.mediaType}}' $name) -notin @('application/vnd.oci.image.manifest.v1+json','application/vnd.docker.distribution.manifest.v2+json')) {throw "A signed platform manifest is required for $role."}
            if ((dockerStep image inspect --format '{{.Os}}/{{.Architecture}} {{.Descriptor.digest}}' $name) -cne "linux/amd64 $digest") {throw "Load the verified $role platform image first."}
            $targets = switch ($role) {
                'app' {'init','api','worker','notifier','dispatcher','maintenance','backup','verifier'}
                'postgres' {'postgres','restore-db'}
                'rabbitmq' {'rabbitmq'}
            }
            if ($certificate -and $role -eq 'postgres' -and $digest -cnotin @($published.images.postgres.manifests[0],'sha256:6f30542618c47a79a3ec44f0fd92c7ebcd39960d19bdb9da8ee87bde96714413')) {throw 'The package must contain a supported patched PostgreSQL 18.7 platform image.'}
            foreach ($target in $targets) {$services[$target]=@{image=$name;pull_policy='never'}}
        }
        $imageOverride = Join-Path $dir '.verified-images.json'
        [IO.File]::WriteAllText($imageOverride,(@{services=$services} | ConvertTo-Json -Depth 5).Replace("`r`n","`n"))
        $compose += @('-f',$imageOverride)
    }
    $compose += @('--profile','backup')
    $model = (dockerStep @compose config --format json) -join [Environment]::NewLine | ConvertFrom-Json
    $appImage = $model.services.api.image
    # The published beta predates separate database roles. Build this revision as a unit.
    if (!$VerifiedBuild -and !$ReleaseImages) {
        if ($certificate) {
            & "$PSScriptRoot/scripts/build-postgres18.ps1"
            dockerStep @compose build api rabbitmq
        } else {dockerStep @compose build api postgres rabbitmq}
    }
    $upgradeSigning = ($UpgradeTokenSigning -or $UpgradeWrappingKeys) -and $volumes.Count -gt 0
    if (($legacy -or $upgradeSigning) -and !$resuming -and !$signingResume) {
        # Stop writers before capturing the archive. Use the running beta backup and verifier
        # containers, which still have their original mounts, image and isolated restore host.
        dockerStep @compose stop api worker dispatcher notifier maintenance
        $archive = (dockerStep @compose exec -T backup php bin/backup.php create --local-only) | ConvertFrom-Json
        $verificationDir = '/tmp/ccs-cutover-' + [guid]::NewGuid().ToString('N')
        dockerStep @compose exec -T verifier mkdir -m 700 $verificationDir
        $verified = (dockerStep @compose exec -T -e "CCS_SCHEDULE_DIR=$verificationDir" verifier php bin/schedule-backup.php verify --once) | ConvertFrom-Json
        if (!$archive.backupId -or $archive.backupId -ne $verified.backupId -or $verified.status -ne 'verified') {
            throw 'Cutover requires a matching, verified backup. Writes remain paused.'
        }
        if ($legacy) {
            [IO.File]::WriteAllText($checkpoint,$archive.backupId)
            $resuming = $true
        }
        if ($upgradeSigning) {[IO.File]::WriteAllText($signingCheckpoint,$archive.backupId)}
    }
    foreach ($path in ($secrets + $roleSecrets)) {
        if (![IO.File]::Exists($path)) { writeNewPassword $path }
    }
    if (![IO.Directory]::Exists($env:CCS_RECIPIENT_DIR)) {
        dockerStep run --rm --network none --mount "type=bind,source=$dir,target=/fixture" $appImage php bin/backup.php recipient:init /fixture/recipient
    }
    if ($resuming -or $upgradeSigning) {
        dockerStep @compose stop api worker dispatcher notifier maintenance backup verifier
    }
    if ($upgradeSigning) {
        dockerStep @compose run --rm --no-deps -T init php bin/ccs.php keys:upgrade-signing
    }
    if ($resuming) {
        if (![IO.File]::Exists($next)) { writeNewPassword $next }
        dockerStep @compose run --rm --no-deps -T -v ("${next}:/run/secrets/ccs_next:ro") -e CCS_NEXT_ADMIN_FILE=/run/secrets/ccs_next init php bin/initialize.php --rotate-admin
        [IO.File]::Replace($next,$env:CCS_DB_SECRET_PATH,$retired)
        [IO.File]::Delete($retired)
    }
    # Record a fresh installation before its first volume is created so an interrupted
    # first startup can be retried. A legacy database always requires the verified cutover.
    if (!$volumes.Count) { [IO.File]::WriteAllText($installed,'1') }
    if ($certificate) {
        if ($migration -and ![IO.File]::Exists($pending)) {[IO.File]::WriteAllText($pending,"$FencedSourceProject/$archiveId")}
        [IO.File]::WriteAllText($profile,'18.7')
        if ($migration) {
            restoreCertificateDatabase $compose $dir $archivePath $recipientPath $archiveId $FencedSourceProject
        }
    }
    dockerStep @compose up -d --no-build --wait --wait-timeout 180
    if ($migration) {[IO.File]::Delete($pending)}
    [IO.File]::WriteAllText($installed,'1')
    if ($resuming) { [IO.File]::Delete($checkpoint) }
    if ($upgradeSigning) { [IO.File]::Delete($signingCheckpoint) }
    dockerStep @compose port api 9000
    Write-Output 'CCS is running. Point the existing TLS proxy at the FastCGI address above. Store an offline recovery key copy.'
} finally {
    if ($imageOverride -and [IO.File]::Exists($imageOverride)) { [IO.File]::Delete($imageOverride) }
    if ($lock) { $lock.Dispose() }
    foreach ($name in $environmentNames) { [Environment]::SetEnvironmentVariable($name,$previous[$name],'Process') }
    Pop-Location
}
