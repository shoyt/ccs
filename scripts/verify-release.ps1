# Obtain this bootstrap script, verifier digest, certificate and checkpoint independently.
[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$Bundle,
    [Parameter(Mandatory=$true)][string]$Destination,
    [Parameter(Mandatory=$true)][ValidatePattern('^.+@sha256:[0-9a-f]{64}$')][string]$VerifierImage,
    [Parameter(Mandatory=$true)][string]$Certificate,
    [Parameter(Mandatory=$true)][string]$Checkpoint,
    [Parameter(Mandatory=$true)][ValidatePattern('^[a-z0-9][a-z0-9.-]{0,63}$')][string]$Channel,
    [ValidatePattern('^[a-z0-9][a-z0-9_-]*$')][string]$Project = 'ccs',
    [ValidateRange(0,65535)][int]$FpmPort = 9000,
    [switch]$UpgradeDatabaseRoles,
    [switch]$UpgradeTokenSigning,
    [switch]$UpgradeWrappingKeys,
    [string]$MigrationArchive,
    [string]$MigrationRecipient,
    [string]$FencedSourceProject,
    [switch]$Install
)
$ErrorActionPreference='Stop'
function requireExit([string]$Step) {
    if ($LASTEXITCODE -ne 0) {throw "$Step failed."}
}
$inputDir=(Resolve-Path -LiteralPath $Bundle).Path
$pin=(Resolve-Path -LiteralPath $Certificate).Path
$receipt=(Resolve-Path -LiteralPath $Checkpoint).Path
$out=[IO.Path]::GetFullPath($Destination)
if (Test-Path -LiteralPath $out) {throw 'Choose a new destination in a private, trusted parent directory.'}
[IO.Directory]::CreateDirectory($out) | Out-Null
& docker run --rm --network none --pull never --read-only --tmpfs /tmp -v ("${inputDir}:/bundle:ro") -v ("${pin}:/trust.crt:ro") -v ("${receipt}:/checkpoint:ro") -v ("${out}:/result") $VerifierImage php bin/artifact.php verify release $Channel /bundle /trust.crt /checkpoint /result/verified
requireExit 'Independent release verification'
$verified=Join-Path $out 'verified'
$m=Get-Content -LiteralPath (Join-Path $verified 'manifest.json') -Raw | ConvertFrom-Json
$source=Join-Path $out 'source'
& git -c protocol.file.allow=always clone --quiet --no-checkout --no-local -- (Join-Path $verified 'source.bundle') $source
requireExit 'Reading verified Git bundle'
& git -C $source -c advice.detachedHead=false checkout --quiet --detach $m.metadata.sourceCommit
requireExit 'Checking out signed revision'
if ((& git -C $source rev-parse HEAD) -cne $m.metadata.sourceCommit) {throw 'Source revision mismatch.'}
$installer=Join-Path $source 'install.ps1'
# Git working trees may use native CRLF. Compare the signed installer bytes with the Git blob.
$expected=& git -C $source rev-parse HEAD:install.ps1
requireExit 'Reading installer blob'
$given=& git -C $source hash-object --no-filters (Join-Path $verified 'installer.ps1')
requireExit 'Checking separately signed installer'
if ($expected -cne $given) {throw 'Installer differs from the signed source commit.'}
Write-Output ("Verified release "+$m.metadata.version+" at "+$m.metadata.sourceCommit)
if ($Install) {
    & docker load --input (Join-Path $verified 'images.tar')
    requireExit 'Loading verified images'
    $migration = @{}
    if ($MigrationArchive -or $MigrationRecipient -or $FencedSourceProject) {
        $migration = @{MigrationArchive=$MigrationArchive;MigrationRecipient=$MigrationRecipient;FencedSourceProject=$FencedSourceProject}
    }
    & $installer -Project $Project -FpmPort $FpmPort @migration -UpgradeDatabaseRoles:$UpgradeDatabaseRoles -UpgradeTokenSigning:$UpgradeTokenSigning -UpgradeWrappingKeys:$UpgradeWrappingKeys -ReleaseImages @{app=$m.metadata.images.application;postgres=$m.metadata.images.postgres;rabbitmq=$m.metadata.images.rabbitmq}
}
