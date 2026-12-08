# Disposable test keys only. The caller supplies a fresh test scratch directory.
function newTransportFixture([string]$Project,[string]$Image,[string]$Repo) {
    if ($Project -notmatch '^ccs-(system|test)-[a-z0-9-]+-[0-9a-f]{32}$') {throw 'Expected a unique disposable project.'}
    foreach ($name in 'DB','BROKER','RESTORE') {
        $volume = "$Project-$($name.ToLowerInvariant())"
        & docker volume create $volume | Out-Null
        if ($LASTEXITCODE) {throw 'Could not allocate fixture PKI.'}
        [Environment]::SetEnvironmentVariable("CCS_${name}_PKI_VOLUME",$volume)
        & docker run --rm --network none --pull never --user 0 --tmpfs /tmp -v "${volume}:/fixture" -v "${Repo}/tests:/app/tests:ro" $Image sh tests/System/service-pki.sh database
        if ($LASTEXITCODE) {throw 'Could not provision fixture PKI.'}
    }
}
function newCustodyFixture([string]$Parent,[string]$Image) {
    $dir = Join-Path $Parent 'synthetic-custody'
    if (Test-Path -LiteralPath $dir) {throw 'A fresh custody fixture is required.'}
    [IO.Directory]::CreateDirectory($dir) | Out-Null
    $env:CCS_BACKUP_SCOPE = 'test-deployment'
    $env:CCS_BACKUP_CERT_PATH = Join-Path $dir 'writer.crt'
    $env:CCS_BACKUP_SIGNER_PATH = Join-Path $dir 'writer.key'
    $env:CCS_BACKUP_TRUST_PATH = Join-Path $dir 'trusted.crt'
    $env:CCS_BACKUP_CHECKPOINT_DIR = Join-Path $dir 'checkpoints'
    [IO.Directory]::CreateDirectory($env:CCS_BACKUP_CHECKPOINT_DIR) | Out-Null
    & docker run --rm --network none --pull never -v ("${dir}:/keys") $Image openssl req -new -x509 -newkey ML-DSA-65 -noenc -days 1 -subj /CN=Disposable-CCS-Backup -addext keyUsage=critical,digitalSignature -keyout /keys/writer.key -out /keys/writer.crt
    if ($LASTEXITCODE) {throw 'Synthetic key generation failed.'}
    Copy-Item -LiteralPath $env:CCS_BACKUP_CERT_PATH -Destination $env:CCS_BACKUP_TRUST_PATH
}
function removeCustodyFixture([string]$Parent) {
    $dir = Join-Path $Parent 'synthetic-custody'
    foreach ($file in 'writer.key','writer.crt','trusted.crt','checkpoints/backup.json','checkpoints/backup.json.lock') {
        $path=Join-Path $dir $file
        if ([IO.File]::Exists($path)) {[IO.File]::Delete($path)}
    }
    foreach ($path in (Join-Path $dir 'checkpoints'),$dir) {
        if ([IO.Directory]::Exists($path)) {[IO.Directory]::Delete($path)}
    }
}
function enrollTestBackup([string]$Image,[string]$ArchiveMount,[string]$Id) {
    & docker run --rm --network none --pull never --tmpfs /tmp -v ("${ArchiveMount}:/archives:ro") -v ($env:CCS_BACKUP_TRUST_PATH+':/trust.crt:ro') -v ($env:CCS_BACKUP_CHECKPOINT_DIR+':/state') $Image php bin/artifact.php enroll backup test-deployment ("/archives/"+$Id) /trust.crt /state/backup.json
    if ($LASTEXITCODE) {throw 'Independent test checkpoint enrollment failed.'}
}
