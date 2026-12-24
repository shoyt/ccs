param(
    [Parameter(Mandatory=$true)][ValidatePattern('^ccs-(test|system)-[a-z0-9-]+$')][string]$Project,
    [string]$Image = 'ccs-local:dev',
    [string]$MinioBinary,
    [string]$CoverageDirectory,
    [string]$ReportFile,
    [switch]$ExerciseReplay,
    [switch]$Pg18Migration,
    [switch]$WindowsInstaller,
    [string]$BrokerImage='ccs-broker-install:local',
    [string]$DatabaseImage = 'ccs-postgres:17.12'
)
$ErrorActionPreference = 'Stop'
if ($WindowsInstaller -and !$Pg18Migration) {throw 'The installer migration test requires the disposable major upgrade fixture.'}
if ($Pg18Migration) {
    if (!$ExerciseReplay -or $Project -notmatch '^ccs-test-pg18-[0-9a-f]{32}$') {throw 'Use the disposable PostgreSQL 18 migration runner.'}
    $DatabaseImage = 'sha256:6f30542618c47a79a3ec44f0fd92c7ebcd39960d19bdb9da8ee87bde96714413'
}
if ($ReportFile -and (Test-Path -LiteralPath $ReportFile)) {throw 'Choose a new recovery report path.'}
. (Join-Path $PSScriptRoot '../System/custody-fixture.ps1')
# Coverage mounts are used only with an explicitly selected test derivative.
$instrument=@()
if ($CoverageDirectory) {
    $coverage=(Resolve-Path -LiteralPath $CoverageDirectory).Path
    $instrument=@('-v',("${coverage}:/coverage"),'-e','CCS_COVERAGE_DIR=/coverage')
}
function runDocker {
    $arguments=@($args)
    if ($instrument.Count -and $arguments[0] -eq 'run' -and $arguments -contains $Image -and $arguments -notcontains 'CCS_COVERAGE_DIR=/coverage') {
        $arguments=@('run') + $instrument + $arguments[1..($arguments.Count-1)]
    }
    $result = & docker @arguments
    if ($LASTEXITCODE -ne 0) { throw "Docker verification step failed ($LASTEXITCODE)" }
    return $result
}
$run = 'ccs-restore-' + [guid]::NewGuid().ToString('N')
$target = 'ccs_restore_verify'
$backupDir = New-Item -ItemType Directory -Path (Join-Path ([IO.Path]::GetTempPath()) $run)
$recipientDir = New-Item -ItemType Directory -Path (Join-Path ([IO.Path]::GetTempPath()) ($run + '-recipient'))
$env:PGPASSWORD = $env:CCS_DB_PASSWORD
if (!$env:PGPASSWORD) {throw 'Set CCS_DB_PASSWORD to the disposable stack password.'}
$source = runDocker compose -p $Project ps -q api
if (!$source) {throw 'Disposable source API is unavailable.'}
$mountData = runDocker inspect --format '{{json .Mounts}}' $source | ConvertFrom-Json
$keys = ($mountData | Where-Object Destination -eq '/run/ccs').Name
if (!$keys -or !$keys.StartsWith($Project + '_')) {throw 'Project key volume unavailable.'}
$pauseRequested = $false
try {
    newCustodyFixture $recipientDir.FullName $Image
    if ($ExerciseReplay) {
        $pauseRequested = $true
        runDocker compose -p $Project stop worker dispatcher notifier | Out-Null
        $sealed = runDocker compose -p $Project run --rm -T --no-deps -e CCS_FAULT_FIXTURE=disposable -v "${PWD}/tests:/app/tests:ro" api php tests/Recovery/restored-access.php seed
        if ($Pg18Migration) {
            # Keep the migration source on an internal network. Queue work inside its API container.
            $pending = runDocker compose -p $Project run --rm -T --no-deps -e CCS_FAULT_FIXTURE=disposable -v "${PWD}/tests:/app/tests:ro" api php tests/Recovery/restored-access.php pending
            if ($pending.Count -ne 2) {throw 'Expected two pending migration operations.'}
            $readyId = [guid]$pending[0]
            $deferredId = [guid]$pending[1]
        } else {
            $address = (runDocker compose -p $Project port api 8080).Trim()
            if (!$address.StartsWith('127.0.0.1:')) {throw 'The replay fixture requires a disposable loopback API.'}
            $put = 'http://'+$address+'/api/v1/put'
            $readyId = [guid](Invoke-RestMethod -Uri $put -Method Post -ContentType 'application/json' -Body '{"configuration":null}').operationId
            $deferredId = [guid](Invoke-RestMethod -Uri $put -Method Post -ContentType 'application/json' -Body '{"configuration":null}').operationId
        }
        runDocker compose -p $Project exec -T postgres psql -U ccs -d ccs -v ON_ERROR_STOP=1 -c "UPDATE ccs.operations SET retry_after=now()+interval '1 hour' WHERE id='$deferredId'" | Out-Null
    }
    if ($Pg18Migration) {
        $sourceVersion = runDocker compose -p $Project exec -T postgres psql -XAt -U ccs -d ccs -c 'SHOW server_version_num'
        if ($sourceVersion -notmatch '^17[0-9]{4}$') {throw 'Expected a PostgreSQL 17 source.'}
        $outage = [Diagnostics.Stopwatch]::StartNew()
        runDocker compose -p $Project stop api maintenance | Out-Null
    }
    runDocker run --rm --network none -v "$($recipientDir.FullName):/fixture" $Image php bin/backup.php recipient:init /fixture/recipient
    $pub = Join-Path $recipientDir.FullName 'recipient/public'
    $priv = Join-Path $recipientDir.FullName 'recipient/private'
    $signArgs = @('-v',($env:CCS_BACKUP_CERT_PATH+':/cert:ro'),'-v',($env:CCS_BACKUP_SIGNER_PATH+':/signer:ro'),
        '-e','CCS_BACKUP_SCOPE','-e','CCS_BACKUP_CERT_FILE=/cert','-e','CCS_BACKUP_SIGNER_FILE=/signer')
    $backup = runDocker run --rm --network ($Project + '_default') @signArgs -v "$($backupDir.FullName):/backups" -v "$($keys):/run/ccs:ro" -v "${pub}:/recipient:ro" -e CCS_BACKUP_PUBLIC_FILE=/recipient -e PGPASSWORD -e PGHOST=postgres -e PGUSER=ccs -e PGDATABASE=ccs $Image php bin/backup.php create | ConvertFrom-Json
    enrollTestBackup $Image $backupDir.FullName $backup.backupId
    if ($WindowsInstaller) {
        runDocker compose -p $Project stop | Out-Null
        $selectedArchive = Join-Path $backupDir.FullName $backup.backupId
        & powershell -NoProfile -ExecutionPolicy RemoteSigned -File "$PSScriptRoot/../System/certificate-compose.ps1" -Image $Image -WindowsInstaller -SourceProject $Project -Archive $selectedArchive -RecoveryRecipient $priv -BrokerImage $BrokerImage
        if ($LASTEXITCODE) {throw 'Production installer migration failed.'}
        # Target teardown completes before the source is usable again.
        runDocker compose -p $Project up -d --no-build --wait postgres | Out-Null
    }
    $verifyDir = $backupDir.FullName
    if ($MinioBinary) {
        if ((Get-FileHash -LiteralPath $MinioBinary).Hash -ne '7c5bd8512c6e966455b1d198209358b2d191c77a83ab377c4073281065fb855f') {throw 'Unexpected MinIO digest.'}
        $download = New-Item -ItemType Directory -Path (Join-Path $backupDir.FullName 'download')
        $verifyDir = $download.FullName
        runDocker run --rm --network none -v "${MinioBinary}:/fixture/minio:ro" -v "$($backupDir.FullName):/source:ro" -v "${verifyDir}:/download" -v "${PWD}/tests:/app/tests:ro" $Image php tests/Recovery/minio.php $backup.backupId
    }
    $provisioningTimer = [Diagnostics.Stopwatch]::StartNew()
    runDocker network create --internal $run | Out-Null
    $dataMount = if ($Pg18Migration) {'/var/lib/postgresql:uid=70,gid=70,mode=0700'} else {'/var/lib/postgresql/data:uid=70,gid=70,mode=0700'}
    runDocker run -d --pull never --user postgres --name $run --network $run --network-alias restore-db --tmpfs $dataMount -e "POSTGRES_DB=$target" -e POSTGRES_USER=ccs -e "POSTGRES_PASSWORD=$env:PGPASSWORD" $DatabaseImage | Out-Null
    $ready = $false
    for ($i = 0; $i -lt 60; $i++) {
        & docker exec $run pg_isready -h 127.0.0.1 -U ccs -d $target *> $null
        if ($LASTEXITCODE -eq 0) { $ready = $true; break }
        Start-Sleep -Seconds 1
    }
    if (!$ready) {throw 'Restore database did not start.'}
    $env:CCS_DSN = "pgsql:host=restore-db;dbname=$target"
    $timer = [Diagnostics.Stopwatch]::StartNew()
    $restoreArgs = @('run','--rm','-i','--network',$run,'--tmpfs','/restore:uid=10001,gid=10001,mode=0700',
        '-e','CCS_BACKUP_SCOPE','-e','CCS_BACKUP_CERT_FILE=/cert','-e','CCS_BACKUP_CHECKPOINT_FILE=/state/backup.json',
        '-v',($env:CCS_BACKUP_TRUST_PATH+':/cert:ro'),'-v',($env:CCS_BACKUP_CHECKPOINT_DIR+':/state:ro'),
        '-v',"${verifyDir}:/backups:ro",'-v',"${priv}:/recipient:ro",'-e','CCS_BACKUP_PRIVATE_FILE=/recipient',
        '-e','CCS_DSN','-e','CCS_DB_USER=ccs','-e','CCS_DB_PASSWORD','-e','PGPASSWORD',
        '-e','CCS_KEY_DIR=/restore/keys','-e','CCS_RESTORE_ISOLATED=1','-e','PGHOST=restore-db',
        '-e','PGUSER=ccs','-e',"PGDATABASE=$target")
    if ($instrument.Count) {$restoreArgs=@('run')+$instrument+$restoreArgs[1..($restoreArgs.Count-1)]}
    if ($ExerciseReplay) {
        $output = $sealed | & docker @restoreArgs -v "${PWD}/tests:/app/tests:ro" $Image php tests/Recovery/restored-access.php verify $backup.backupId
        if ($LASTEXITCODE) {throw 'Restored access verification failed.'}
        $result = $output | ConvertFrom-Json
    } else {
        $result = runDocker @restoreArgs $Image php bin/backup.php verify $backup.backupId | ConvertFrom-Json
    }
    $timer.Stop()
    if ($Pg18Migration) {
        $outage.Stop()
        $targetVersion = runDocker exec $run psql -XAt -U ccs -d $target -c 'SHOW server_version_num'
        if ($targetVersion -notmatch '^18[0-9]{4}$') {throw 'Expected a PostgreSQL 18 destination.'}
        runDocker exec $run createdb -U ccs -T $target ccs
        runDocker run --rm --network $run -v "${PWD}/tests:/app/tests:ro" -e CCS_DB_USER=ccs -e CCS_DB_PASSWORD -e 'CCS_DSN=pgsql:host=restore-db;dbname=ccs' $Image php tests/System/pg18-roles.php
        . "$PSScriptRoot/certificate-target.ps1"
        verifyCertificateTarget $Project $Image $verifyDir $priv $backup.backupId $sealed
        $result | Add-Member -NotePropertyName migration -NotePropertyValue ([ordered]@{sourceVersion=[int]$sourceVersion;targetVersion=[int]$targetVersion;validatedRoleGrants=$true;sourceStopThroughRestoredWriteMs=$outage.ElapsedMilliseconds;certificateOnlyRestoreVerified=$true;scope='Disposable data compatibility target and separate certificate-only restore target. Both fenced before source fallback.'})
    }
    if ($ExerciseReplay) {
        if ($result.verifiedRestoredWrites -ne 1) {throw 'Restored configuration write was not verified.'}
        $schedulerArgs = @($restoreArgs) + @('--tmpfs','/schedule:uid=10001,gid=10001,mode=0700')
        $scheduler = runDocker @schedulerArgs $Image sh -ec 'php bin/schedule-backup.php verify --once && php bin/schedule-backup.php verify --once'
        $job = ($scheduler -join [Environment]::NewLine) | ConvertFrom-Json
        if ($job.job -ne 'verify' -or $job.status -ne 'verified' -or $job.backupId -ne $backup.backupId -or !$job.completedAt) {
            throw 'Scheduled verifier failed to persist one successful run and skip the next interval.'
        }
    }
    if ($ExerciseReplay) {
        $readyStatus = runDocker exec $run psql -XAt -U ccs -d $target -c "SELECT status FROM ccs.operations WHERE id='$readyId'"
        $deferredStatus = runDocker exec $run psql -XAt -U ccs -d $target -c "SELECT status FROM ccs.operations WHERE id='$deferredId'"
        if ($readyStatus -ne 'completed' -or $deferredStatus -ne 'accepted' -or $result.operationsReplayed -lt 1 -or $result.deferredOperationsVerified -lt 1) {
            throw 'The restored outbox did not preserve the two fixture operations.'
        }
    }
    if ($MinioBinary) {
        $result | Add-Member -NotePropertyName resumedSameBackupAfterS3Outage -NotePropertyValue $true
        $result | Add-Member -NotePropertyName incompleteDownloadCleaned -NotePropertyValue $true
    }
    $result | Add-Member -NotePropertyName verificationMilliseconds -NotePropertyValue $timer.ElapsedMilliseconds
    $result | Add-Member -NotePropertyName provisionAndVerifyMilliseconds -NotePropertyValue $provisioningTimer.ElapsedMilliseconds
    if ($ExerciseReplay -and $result.restoreToFirstAuthorizedReadMilliseconds -le 0) {throw 'Missing restored-read timing.'}
    if ($result.backupId -ne $backup.backupId -or $result.status -ne 'verified' -or $result.versionsDecrypted -lt 1) {throw 'Restore did not verify the selected backup and its populated configuration history.'}
    if ($ExerciseReplay) {
        $active=runDocker exec $run psql -XAt -U ccs -d $target -c 'SELECT count(*) FILTER (WHERE NOT retired),count(*) FILTER (WHERE retired) FROM ccs.wrap_usage'
        if ($active -notmatch '^1\|[1-9][0-9]*$') {throw 'Expected a fresh wrapping generation and retired historical budget.'}
        $laterDir=New-Item -ItemType Directory -Path (Join-Path $backupDir.FullName 'later')
        $retained=Join-Path $env:CCS_BACKUP_CHECKPOINT_DIR 'historical.json'
        Copy-Item -LiteralPath (Join-Path $env:CCS_BACKUP_CHECKPOINT_DIR 'backup.json') -Destination $retained
        try {
            $later=runDocker run --rm --network ($Project+'_default') @signArgs -v "$($laterDir.FullName):/backups" -v "$($keys):/run/ccs:ro" -v "${pub}:/recipient:ro" -e CCS_BACKUP_PUBLIC_FILE=/recipient -e PGPASSWORD -e PGHOST=postgres -e PGUSER=ccs -e PGDATABASE=ccs $Image php bin/backup.php create | ConvertFrom-Json
            runDocker run --rm --network none --tmpfs /tmp -v "$($laterDir.FullName):/archives:ro" -v ($env:CCS_BACKUP_TRUST_PATH+':/trust:ro') -v ($env:CCS_BACKUP_CHECKPOINT_DIR+':/state') $Image php bin/artifact.php advance backup test-deployment ("/archives/"+$later.backupId) /trust /state/backup.json
            $head=(Get-FileHash -LiteralPath (Join-Path $env:CCS_BACKUP_CHECKPOINT_DIR 'backup.json')).Hash
            $oldDb='ccs_restore_signed_history'
            runDocker exec $run createdb -U ccs $oldDb
            $oldArgs=$restoreArgs + @('-e',"PGDATABASE=$oldDb",'-e',"CCS_DSN=pgsql:host=restore-db;dbname=$oldDb")
            runDocker @oldArgs $Image sh -c 'php bin/backup.php verify "$1" 2>/dev/null; test $? -eq 1' probe $backup.backupId
            runDocker @oldArgs $Image sh -c 'php bin/backup.php verify "$1" --historical-signed 2>/dev/null; test $? -eq 1' probe $backup.backupId
            $signedOld=runDocker @oldArgs -e CCS_HISTORICAL_CHECKPOINT_FILE=/state/historical.json $Image php bin/backup.php verify $backup.backupId --historical-signed | ConvertFrom-Json
            if ($signedOld.status -ne 'verified' -or $head -ne (Get-FileHash -LiteralPath (Join-Path $env:CCS_BACKUP_CHECKPOINT_DIR 'backup.json')).Hash) {throw 'Historical approval changed current trust.'}
            if ((runDocker exec $run psql -XAt -U ccs -d $oldDb -c "SELECT count(*) FROM ccs.audit_events WHERE action='historicalRestore' AND outcome='verified'") -ne '1') {throw 'Signed historical recovery audit missing.'}
        } finally {
            if ($later -and $later.backupId -match '^\d{8}T\d{6}Z-[a-f0-9-]{36}$') {
                $laterArchive=Join-Path $laterDir.FullName $later.backupId
                foreach ($part in 'database','keys','recipient','manifest.json','manifest.cms') {
                    $path=Join-Path $laterArchive $part
                    if (Test-Path -LiteralPath $path) {Remove-Item -LiteralPath $path}
                }
                [IO.Directory]::Delete($laterArchive)
            }
            [IO.Directory]::Delete($laterDir.FullName)
            Remove-Item -LiteralPath $retained
        }
        $history=Join-Path $recipientDir.FullName 'historical'
        $sample=Join-Path $history $backup.backupId
        [IO.Directory]::CreateDirectory($sample) | Out-Null
        $hashes=[ordered]@{}
        $inventory=Join-Path $history 'inventory.json'
        try {
            foreach ($part in 'database','keys','recipient') {
                $path=Join-Path $sample $part
                Copy-Item -LiteralPath (Join-Path (Join-Path $verifyDir $backup.backupId) $part) -Destination $path
                $hashes[$part]=(Get-FileHash -LiteralPath $path -Algorithm SHA512).Hash.ToLowerInvariant()
            }
            [IO.File]::WriteAllText($inventory,([ordered]@{backupId=$backup.backupId;files=$hashes} | ConvertTo-Json).Replace("`r`n","`n"))
            $historicalDb='ccs_restore_historical'
            runDocker exec $run createdb -U ccs $historicalDb
            $historicalArgs=$restoreArgs + @('-e',"PGDATABASE=$historicalDb",'-e',"CCS_DSN=pgsql:host=restore-db;dbname=$historicalDb",
                '-e','CCS_BACKUP_DIR=/history','-e','CCS_HISTORICAL_INVENTORY_FILE=/history/inventory.json','-v',("${history}:/history:ro"))
            runDocker @historicalArgs $Image sh -c 'php bin/backup.php verify "$1" 2>/dev/null; test $? -eq 1' probe $backup.backupId
            $trustedInventory=[IO.File]::ReadAllText($inventory)
            [IO.File]::WriteAllText($inventory,$trustedInventory.Replace($hashes['database'],('0'*128)))
            runDocker @historicalArgs $Image sh -c 'php bin/backup.php verify "$1" --legacy-isolated 2>/dev/null; test $? -eq 1' probe $backup.backupId
            if ((runDocker exec $run psql -XAt -U ccs -d $historicalDb -c "SELECT to_regnamespace('ccs') IS NULL") -ne 't') {throw 'Rejected archive affected the restore database.'}
            [IO.File]::WriteAllText($inventory,$trustedInventory)
            $legacy=runDocker @historicalArgs $Image php bin/backup.php verify $backup.backupId --legacy-isolated | ConvertFrom-Json
            if ($legacy.status -ne 'verified' -or $legacy.versionsDecrypted -ne $result.versionsDecrypted) {throw 'Historical archive verification failed.'}
            # The old two-file format uses the escrowed stream key directly.
            $derive=@'
<?php
require '/app/bootstrap.php';
$id=$argv[1];
$key=CCS\Recovery\Recipient::recover(file_get_contents('/recipient'),file_get_contents("/history/$id/recipient"),$id);
if (file_put_contents('/history/escrow',base64_encode($key)) === false) {exit(1);}
'@
            $derive | & docker run --rm -i --network none -v ("${history}:/history") -v ("${priv}:/recipient:ro") $Image php -- $backup.backupId
            if ($LASTEXITCODE) {throw 'Historical test key fixture failed.'}
            [IO.File]::Delete((Join-Path $sample 'recipient'))
            $hashes.Remove('recipient')
            [IO.File]::WriteAllText($inventory,([ordered]@{backupId=$backup.backupId;files=$hashes} | ConvertTo-Json).Replace("`r`n","`n"))
            $olderDb='ccs_restore_symmetric'
            runDocker exec $run createdb -U ccs $olderDb
            $olderArgs=$historicalArgs + @('-e',"PGDATABASE=$olderDb",'-e',"CCS_DSN=pgsql:host=restore-db;dbname=$olderDb",'-e','CCS_BACKUP_KEY_FILE=/history/escrow')
            $older=runDocker @olderArgs $Image php bin/backup.php verify $backup.backupId --legacy-isolated | ConvertFrom-Json
            if ($older.status -ne 'verified' -or $older.versionsDecrypted -ne $result.versionsDecrypted) {throw 'Two-file historical verification failed.'}
            $result | Add-Member -NotePropertyName historicalSymmetricRestoreVerified -NotePropertyValue $true
            $result | Add-Member -NotePropertyName fencedHistoricalInventoryVerified -NotePropertyValue $true
            $result | Add-Member -NotePropertyName oldWrapBudgetsRetired -NotePropertyValue $true
        } finally {
            foreach ($part in 'database','keys','recipient') {[IO.File]::Delete((Join-Path $sample $part))}
            [IO.File]::Delete($inventory)
            [IO.File]::Delete((Join-Path $history 'escrow'))
            [IO.Directory]::Delete($sample)
            [IO.Directory]::Delete($history)
        }
    }
    if ($Pg18Migration) {
        runDocker stop $run | Out-Null
        $sealed | & docker compose -p $Project run --rm -T --no-deps -e CCS_FAULT_FIXTURE=disposable -v "${PWD}/tests:/app/tests:ro" api php tests/Recovery/restored-access.php fallback
        if ($LASTEXITCODE) {throw 'Fenced return to the original version 17 database failed.'}
        $result.migration['rehearsalTargetStoppedBeforeSourceWrite'] = $true
        if ($WindowsInstaller) {$result.migration['installerPromotionAndRepeatVerified'] = $true}
    }
    $report = if ($MinioBinary) {'s3-restore'} else {'restore'}
    if ($ReportFile -or $CoverageDirectory) {
        $reportPath = if ($ReportFile) {$ReportFile} else {Join-Path (Split-Path -Parent $CoverageDirectory) ($report+'.json')}
        [IO.File]::WriteAllText($reportPath,($result | ConvertTo-Json -Depth 8).Replace("`r`n","`n"))
    } else {
        & ./scripts/write-report.ps1 $report $result
    }
    $result
} finally {
    # The standalone migration wrapper always tears down its disposable source.
    # Only its explicit, target-fenced fallback above may resume source writes.
    if ($pauseRequested -and !$Pg18Migration) {
        if ($deferredId) {
            runDocker compose -p $Project exec -T postgres psql -U ccs -d ccs -v ON_ERROR_STOP=1 -c "UPDATE ccs.operations SET retry_after=NULL WHERE id='$deferredId'" | Out-Null
        }
        runDocker compose -p $Project start dispatcher worker notifier | Out-Null
    }
    & docker rm -f $run > $null
    & docker network rm $run > $null
    # Only files explicitly created in this unique temporary directory are removed.
    if ($backup -and $backup.backupId -match '^\d{8}T\d{6}Z-[a-f0-9-]{36}$') {
        $archive = Join-Path $backupDir.FullName $backup.backupId
        foreach ($name in 'database','keys','recipient','manifest.json','manifest.cms') {
            $file = Join-Path $archive $name
            if (Test-Path -LiteralPath $file) { Remove-Item -LiteralPath $file }
        }
        [IO.Directory]::Delete($archive)
        if ($download -and (Test-Path -LiteralPath $download.FullName)) {
            $copyDir = Join-Path $download.FullName $backup.backupId
            foreach ($name in 'database','keys','recipient','manifest.json','manifest.cms') {
                $file = Join-Path $copyDir $name
                if (Test-Path -LiteralPath $file) { Remove-Item -LiteralPath $file }
            }
            if (Test-Path -LiteralPath $copyDir) { [IO.Directory]::Delete($copyDir) }
            [IO.Directory]::Delete($download.FullName)
        }
        [IO.Directory]::Delete($backupDir.FullName)
    }
    foreach ($name in 'public','private') {
        $file = Join-Path $recipientDir.FullName "recipient/$name"
        if (Test-Path -LiteralPath $file) { Remove-Item -LiteralPath $file }
    }
    if (Test-Path -LiteralPath (Join-Path $recipientDir.FullName 'recipient')) {
        [IO.Directory]::Delete((Join-Path $recipientDir.FullName 'recipient'))
    }
    removeCustodyFixture $recipientDir.FullName
    [IO.Directory]::Delete($recipientDir.FullName)
}
