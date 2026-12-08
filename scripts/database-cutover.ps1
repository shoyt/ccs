# Called by the locked installer for a fresh target project on the current Docker host.
function assertSourceFenced([string]$SourceProject) {
    $filter = "label=com.docker.compose.project=$SourceProject"
    if (!(dockerStep volume ls -q --filter $filter | Where-Object {$_ -eq "${SourceProject}_postgres"})) {
        throw 'The expected PostgreSQL 17 source volume is unavailable.'
    }
    if (@(dockerStep ps -q --filter $filter).Count) {throw 'Stop the source project and fence all external writers before migration.'}
    foreach ($state in 'postgres','keys') {
        if (@(dockerStep ps -q --filter "volume=${SourceProject}_$state").Count) {throw 'A running container still mounts the fenced source state.'}
    }
}

function restoreCertificateDatabase([array]$Compose,[string]$Directory,[string]$Archive,[string]$Recipient,
    [string]$Id,[string]$SourceProject) {
    $checkpoint = Join-Path $env:CCS_BACKUP_CHECKPOINT_DIR 'backup.json'
    $checkpointHash = (Get-FileHash -Algorithm SHA256 -LiteralPath $checkpoint).Hash
    $receipt = Join-Path $Directory '.postgres18-verified'
    $config = Join-Path $Directory '.migration-compose.json'
    [IO.File]::WriteAllText($config,'{"services":{"postgres":{"environment":{"POSTGRES_DB":"postgres"}}}}')
    $maintenance = $Compose + @('-f',$config)
    $sql = @('run','--rm','--no-deps','-T','init','psql','-XAt','-h','postgres','-U','ccs','-d','postgres','-v','ON_ERROR_STOP=1','-c')
    try {
        assertSourceFenced $SourceProject
        dockerStep @maintenance up -d --no-build --wait postgres
        $published = dockerStep @maintenance @sql "SELECT oid FROM pg_database WHERE datname='ccs'"
        $staged = dockerStep @maintenance @sql "SELECT oid FROM pg_database WHERE datname='ccs_restore_upgrade'"
        if (![IO.File]::Exists($receipt)) {
            if ($published -or $staged) {throw 'The target contains an unverified database. Keep the source fenced and retry in a fresh target project.'}
            dockerStep @maintenance @sql 'CREATE DATABASE ccs_restore_upgrade' | Out-Null
            $staged = dockerStep @maintenance @sql "SELECT oid FROM pg_database WHERE datname='ccs_restore_upgrade'"
            $result = (dockerStep @maintenance run --rm --no-deps -T `
                -v "${Archive}:/backups/${Id}:ro" -v "${Recipient}:/recipient:ro" `
                -v ($env:CCS_BACKUP_TRUST_PATH+':/trust.crt:ro') -v ("${checkpoint}:/trusted-checkpoint:ro") `
                -e PGHOST=postgres -e PGUSER=ccs -e PGDATABASE=ccs_restore_upgrade -e 'CCS_DSN=pgsql:host=postgres;dbname=ccs_restore_upgrade' `
                -e CCS_RESTORE_ISOLATED=1 -e CCS_BACKUP_SCOPE -e CCS_BACKUP_CERT_FILE=/trust.crt -e CCS_BACKUP_CHECKPOINT_FILE=/trusted-checkpoint `
                -e CCS_BACKUP_PRIVATE_FILE=/recipient init php bin/backup.php verify $Id) | ConvertFrom-Json
            if ($result.status -cne 'verified' -or $result.backupId -cne $Id -or $staged -notmatch '^\d+$') {throw 'Signed restore verification failed.'}
            [IO.File]::WriteAllText($receipt,"$staged/$checkpointHash")
        }
        $record = [IO.File]::ReadAllText($receipt).Split('/')
        if ($record.Count -ne 2 -or $record[0] -notmatch '^\d+$' -or $record[1] -cne (Get-FileHash -LiteralPath $checkpoint).Hash) {
            throw 'The verified restore receipt or independent checkpoint changed.'
        }
        assertSourceFenced $SourceProject
        if ($staged -eq $record[0] -and !$published) {
            dockerStep @maintenance @sql 'ALTER DATABASE ccs_restore_upgrade RENAME TO ccs' | Out-Null
        } elseif ($published -ne $record[0] -or $staged) {throw 'The target database no longer matches the verified restore.'}
    } finally {
        [IO.File]::Delete($config)
    }
}
