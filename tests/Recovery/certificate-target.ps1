# Restore the original signed 17 archive on a separate certificate-only 18 verifier.
# Call only from the disposable migration runner, while the source is fenced.
function verifyCertificateTarget([string]$Project,[string]$Image,[string]$ArchiveRoot,
    [string]$PrivateRecipient,[string]$BackupId,[string]$Sealed) {
    if ($Project -cnotmatch '^ccs-test-pg18-[0-9a-f]{32}$') {throw 'Expected a disposable migration project.'}
    $name = $Project+'-certverify'
    $volume = $name+'-pki'
    $network = $name+'-net'
    $policy = "${PWD}/docker/transport:/etc/ccs-transport:ro"
    $tests = "${PWD}/tests:/app/tests:ro"
    $createdVolume = $false
    $createdNetwork = $false
    $serverStarted = $false
    try {
        runDocker volume create $volume | Out-Null
        $createdVolume = $true
        runDocker network create --internal $network | Out-Null
        $createdNetwork = $true
        runDocker run --rm --network none --tmpfs /tmp --user 0 -v "${volume}:/fixture" -v $tests $Image sh tests/System/service-pki.sh database | Out-Null
        $server = "type=volume,source=$volume,volume-subpath=restore-db,target=/run/ccs-tls,readonly"
        runDocker run -d --pull never --network $network --network-alias restore-db --name $name --user postgres --tmpfs '/var/lib/postgresql:uid=70,gid=70,mode=0700' `
            -e POSTGRES_USER=verify -e POSTGRES_DB=postgres -e ("POSTGRES_PASSWORD="+[guid]::NewGuid().ToString('N')) `
            -e OPENSSL_CONF=/etc/ccs-transport/openssl.cnf -v $policy --mount $server $DatabaseImage postgres -c config_file=/etc/ccs-transport/postgres18.conf `
            -c hba_file=/etc/ccs-transport/restore.hba -c ident_file=/etc/ccs-transport/restore.ident | Out-Null
        $serverStarted = $true
        $client = @('run','--rm','-i','--pull','never','--network',$network,'-v',$policy,'-v',$tests,
            '--env-file',"${PWD}/tests/System/pg-cert/client.env.example",'--mount',"type=volume,source=$volume,volume-subpath=verifier,target=/run/ccs-tls,readonly",
            '-e','PGHOST=restore-db','-e','PGUSER=verify','-e','CCS_DB_USER=verify')
        for ($i=0;$i -lt 60;$i++) {
            & docker exec $name pg_isready -h 127.0.0.1 -U verify -d postgres *> $null
            if (!$LASTEXITCODE) {break}
            Start-Sleep -Milliseconds 500
        }
        runDocker @client -e PGDATABASE=postgres $Image createdb ccs_restore_verify
        $output = $Sealed | & docker @client --tmpfs '/restore:uid=10001,gid=10001,mode=0700' `
            -e CCS_KEY_DIR=/restore/keys -e CCS_RESTORE_ISOLATED=1 -e PGDATABASE=ccs_restore_verify -e 'CCS_DSN=pgsql:host=restore-db;dbname=ccs_restore_verify' `
            -v "${ArchiveRoot}:/backups:ro" -v "${PrivateRecipient}:/recipient:ro" -e CCS_BACKUP_PRIVATE_FILE=/recipient `
            -v ($env:CCS_BACKUP_TRUST_PATH+':/cert:ro') -v ($env:CCS_BACKUP_CHECKPOINT_DIR+':/state:ro') `
            -e CCS_BACKUP_SCOPE -e CCS_BACKUP_CERT_FILE=/cert -e CCS_BACKUP_CHECKPOINT_FILE=/state/backup.json `
            $Image php tests/Recovery/restored-access.php verify $BackupId
        if ($LASTEXITCODE) {throw 'Certificate-only version 18 restore failed.'}
        $result = $output | ConvertFrom-Json
        if ($result.status -ne 'verified' -or $result.backupId -ne $BackupId -or $result.verifiedRestoredWrites -ne 1 -or $result.versionsDecrypted -lt 2) {
            throw 'Certificate-only target did not recover the original history and accept a write.'
        }
    } finally {
        if ($serverStarted) {runDocker rm -f $name | Out-Null}
        if ($createdNetwork) {runDocker network rm $network | Out-Null}
        if ($createdVolume) {runDocker volume rm $volume | Out-Null}
    }
}
