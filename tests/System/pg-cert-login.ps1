param(
    [Parameter(Mandatory=$true)][string]$Image,
    [string]$CoverageDirectory,
    [switch]$MeasureReads,
    [string]$MinioBinary,
    [switch]$ExpiredResultFixture,
    [ValidatePattern('^sha256:[a-f0-9]{64}$')]
    [string]$Postgres='sha256:6f30542618c47a79a3ec44f0fd92c7ebcd39960d19bdb9da8ee87bde96714413'
)
# Disposable local PostgreSQL 18 qualification. The networks have no published ports.
$ErrorActionPreference='Stop'
$repo=(Resolve-Path "$PSScriptRoot/../..").Path
$project='ccs-test-pgcert-'+[guid]::NewGuid().ToString('N')
$config="${repo}/docker/transport:/etc/ccs-transport:ro"
$tests="${repo}/tests:/app/tests:ro"
$createdVolumes=@()
$createdNetworks=@()
$bootstrapPassword=[guid]::NewGuid().ToString('N')
$coverage=@()
$restoreSource='archives'
if ($MinioBinary) {
    $MinioBinary=(Resolve-Path -LiteralPath $MinioBinary).Path
    if ((Get-FileHash -LiteralPath $MinioBinary -Algorithm SHA256).Hash -ne '7c5bd8512c6e966455b1d198209358b2d191c77a83ab377c4073281065fb855f') {
        throw 'Unexpected MinIO digest.'
    }
}
if ($CoverageDirectory) {
    $path=(Resolve-Path -LiteralPath $CoverageDirectory).Path
    $coverage=@('-v',"${path}:/coverage",'-e','CCS_COVERAGE_DIR=/coverage')
}
function dockerStep {
    & docker @args
    if ($LASTEXITCODE) {throw "Docker $($args[0]) failed ($LASTEXITCODE)."}
}
function mountPart($volume,$part,$dest,$readOnly=$true) {
    $mount="type=volume,source=$project-$volume,volume-subpath=$part,target=$dest"
    if ($readOnly) {$mount+=',readonly'}
    return $mount
}
function startDatabase($cluster,$cert) {
    $name=if ($cluster -eq 'main') {'postgres'} else {'restore-db'}
    $user=if ($cluster -eq 'main') {'ccs'} else {'verify'}
    $db=if ($cluster -eq 'main') {'ccs'} else {'postgres'}
    dockerStep run -d --pull never --name "$project-$cluster" --network "$project-$cluster" --network-alias $name --user postgres `
        -e "POSTGRES_PASSWORD=$bootstrapPassword" -e "POSTGRES_USER=$user" -e "POSTGRES_DB=$db" `
        -e OPENSSL_CONF=/etc/ccs-transport/openssl.cnf -v $config `
        --mount (mountPart "$cluster-pki" $cert /run/ccs-tls) -v "${project}-$cluster-data:/var/lib/postgresql" `
        $postgres postgres -c config_file=/etc/ccs-transport/postgres18.conf -c "hba_file=/etc/ccs-transport/$cluster.hba" -c "ident_file=/etc/ccs-transport/$cluster.ident" | Out-Null
    for ($i=0;$i -lt 50;$i++) {
        & docker exec "$project-$cluster" pg_isready -h 127.0.0.1 -U $user -d $db | Out-Null
        if (!$LASTEXITCODE) {return}
        Start-Sleep -Milliseconds 400
    }
    throw "Database $cluster did not start."
}
function client($cluster,$identity,$role,$database,[array]$options,[array]$command) {
    $name=if ($cluster -eq 'main') {'postgres'} else {'restore-db'}
    dockerStep run --rm --pull never --network "$project-$cluster" --env-file "$PSScriptRoot/pg-cert/client.env.example" `
        -e "PGHOST=$name" -e "PGDATABASE=$database" -e "PGUSER=$role" -e "CCS_DB_USER=$role" `
        -e "CCS_DSN=pgsql:host=$name;dbname=$database" -v $config -v $tests `
        --mount (mountPart "$cluster-pki" $identity /run/ccs-tls) @coverage @options $Image @command
}
try {
    foreach ($vol in 'main-data','restore-data','main-pki','restore-pki','state') {
        dockerStep volume create "$project-$vol" | Out-Null
        $createdVolumes+="$project-$vol"
    }
    foreach ($cluster in 'main','restore') {
        dockerStep network create --internal "$project-$cluster" | Out-Null
        $createdNetworks+="$project-$cluster"
        dockerStep run --rm --network none --pull never --tmpfs /tmp --user 0 -v $tests -v "${project}-$cluster-pki:/fixture" `
            $Image sh /app/tests/System/service-pki.sh database
    }
    dockerStep run --rm --network none --pull never --user 0 -v $tests -v "${project}-state:/state" $Image sh /app/tests/System/pg-cert/custody.sh
    startDatabase main postgres
    startDatabase restore restore-db
    $keys=@('--mount',(mountPart state keys /run/ccs $false))
    $initialize=$keys+@('-e','CCS_PROVISION_ROLES=1')
    foreach ($i in 1,2) {client main init ccs ccs $initialize @('php','bin/initialize.php')}
    $receiver=client main api ccs_runtime ccs ($keys+@('-e','CCS_FAULT_FIXTURE=disposable')) @('php','tests/Recovery/receiver-ledger.php','capture')
    client main init ccs ccs $initialize @('php','tests/System/admin-rotation-guard.php')
    client main init ccs ccs @('-e','CCS_FAULT_FIXTURE=disposable') @('php','tests/System/pg-cert/grants.php')
    client main api ccs_runtime ccs @() @('php','tests/load/database-sample.php')
    foreach ($identity in 'init','api','worker','dispatcher','notifier','maintenance','backup','verifier') {
        $role=switch ($identity) {'init' {'ccs'} 'backup' {'ccs_backup'} 'verifier' {'unmapped'} default {'ccs_runtime'}}
        client main $identity $role ccs @() @('php','tests/System/pg-cert/check.php',$identity,$role)
    }
    client restore verifier verify postgres @() @('php','tests/System/pg-cert/check.php','verifier','verify')
    client main api ccs_runtime ccs @() @('php','tests/System/pg-cert/profile-errors.php')
    client main api ccs_runtime ccs ($keys+@('-e','CCS_RUNTIME_ROLE_REQUIRED=1')) @('php','tests/System/pg-cert/controller.php')
    client main api ccs_runtime postgres @() @('php','tests/System/pg-cert/check.php','api','unmapped')
    client restore worker ccs_runtime postgres @() @('php','tests/System/pg-cert/check.php','worker','unmapped')
    # Use libpq directly to verify the server refuses the real bootstrap password without a client certificate.
    $passwordOnly=@('-e','PGSSLCERTMODE=disable','-e',"PGPASSWORD=$bootstrapPassword")
    client main worker ccs ccs $passwordOnly @('sh','/app/tests/System/pg-cert/password-only.sh')
    client main worker ccs_runtime ccs @() @('sh','tests/System/service-tls.sh','postgres')
    foreach ($case in @(@('expired','/expired/i'),@('revoked','/revoked/i'),@('revoked-servers','/verify failed|revoked/i'),
        @('missing-client','/TLS material unavailable/'),@('missing-crl','/revocation information unavailable/'))) {
        client main $case[0] ccs_runtime ccs @() @('php','tests/System/pg-cert/rejection.php',$case[1])
    }
    $foreign=@('--mount',(mountPart restore-pki worker /foreign),'-e','PGSSLCERT=/foreign/leaf.crt','-e','PGSSLKEY=/foreign/leaf.key')
    client main worker ccs_runtime ccs $foreign @('php','tests/System/pg-cert/rejection.php','/unknown ca|certificate verify failed|valid client certificate/i')
    $exchange=@('--mount',(mountPart state exchange /exchange $false))
    client main api ccs_runtime ccs ($keys+$exchange+@('-e','CCS_RUNTIME_ROLE_REQUIRED=1','-e','CCS_FAULT_FIXTURE=disposable')) `
        @('sh','-ec','php tests/Recovery/restored-access.php seed-deferred >/exchange/sealed')
    if ($ExpiredResultFixture) {
        # Model elapsed shipment time on synthetic source data before signing and witness capture.
        $sql="UPDATE credential_results r SET expires_at=clock_timestamp()-interval '1 second' FROM credentials k JOIN clients c ON c.id=k.client_id WHERE r.credential_id=k.id AND c.client_id='reader' AND r.operation_id IS NULL AND r.consumed_at IS NULL RETURNING 1"
        $count=client main init ccs ccs @() @('psql','-XAtqw','-v','ON_ERROR_STOP=1','-c',$sql)
        if (@($count).Count -ne 1 -or $count -ne '1') {throw 'Expected exactly one pending rotation result.'}
    }
    $archives=@('--mount',(mountPart state archives /backups $false))
    $writer=@('--mount',(mountPart state writer /writer),'-e','CCS_BACKUP_PUBLIC_FILE=/writer/public',
        '-e','CCS_BACKUP_CERT_FILE=/writer/cert','-e','CCS_BACKUP_SIGNER_FILE=/writer/key','-e','CCS_BACKUP_SCOPE=fixture')
    $backup=client main backup ccs_backup ccs ($archives+$writer+@('--mount',(mountPart state keys /run/ccs))) @('php','bin/backup.php','create','--local-only')
    $id=($backup | ConvertFrom-Json).backupId
    if ($id -notmatch '^\d{8}T\d{6}Z-[0-9a-f-]{36}$') {throw 'Invalid backup result.'}
    $staleId=$id
    client main backup ccs_backup ccs ($archives+$writer+@('--mount',(mountPart state keys /run/ccs))) `
        @('php','tests/System/pg-cert/scheduled-backup.php')
    dockerStep run --pull never --rm --network none --mount (mountPart state archives /backups) --mount (mountPart state recovery /recovery) `
        --mount (mountPart state checkpoint /checkpoint $false) $Image php bin/artifact.php enroll backup fixture "/backups/$id" /recovery/cert /checkpoint/latest
    client main api ccs_runtime ccs ($keys+$exchange+@('-e','CCS_RUNTIME_ROLE_REQUIRED=1','-e','CCS_FAULT_FIXTURE=disposable')) `
        @('sh','-ec','php tests/Recovery/restored-access.php change-owner </exchange/sealed >/exchange/changed')
    client main backup ccs_backup ccs $exchange @('sh','-ec','php bin/recovery-witness.php capture >/exchange/witness')
    $backup=client main backup ccs_backup ccs ($archives+$writer+@('--mount',(mountPart state keys /run/ccs))) @('php','bin/backup.php','create','--local-only')
    $id=($backup | ConvertFrom-Json).backupId
    if ($id -eq $staleId -or $id -notmatch '^\d{8}T\d{6}Z-[0-9a-f-]{36}$') {throw 'Expected a second signed backup.'}
    if ($MinioBinary) {
        dockerStep run --pull never --rm --network none -v $tests -v "${MinioBinary}:/fixture/minio:ro" `
            --mount (mountPart state archives /source) --mount (mountPart state download /download $false) `
            @coverage $Image php tests/Recovery/minio.php $id
        $restoreSource='download'
        Write-Output 'PASS isolated HTTPS MinIO upload, download and archive byte verification'
    }
    $recover=@('--mount',(mountPart state $restoreSource /backups),'--mount',(mountPart state recovery /recovery),
        '--mount',(mountPart state checkpoint /checkpoint),'-e','CCS_BACKUP_PRIVATE_FILE=/recovery/recipient/private',
        '-e','CCS_BACKUP_CERT_FILE=/recovery/cert','-e','CCS_BACKUP_CHECKPOINT_FILE=/checkpoint/latest',
        '-e','CCS_BACKUP_SCOPE=fixture','-e','CCS_RESTORE_ISOLATED=1')
    $witness=$exchange+@('-e','CCS_RECOVERY_WITNESS_FILE=/exchange/witness')
    client restore verifier verify postgres $recover @('createdb','ccs_restore_stale')
    # Use the earlier checkpoint here so signature verification succeeds and the state comparison is exercised.
    $staleRecover=$recover.Clone()
    $staleRecover[1]=mountPart state archives /backups
    client restore verifier verify ccs_restore_stale ($staleRecover+$witness+@('-e','CCS_KEY_DIR=/tmp/stale-keys')) `
        @('sh','-ec','if php bin/backup.php verify "$1" --tier1 2>/tmp/result; then exit 1; fi; grep -q RecoveryStateMismatch /tmp/result && test ! -e /tmp/stale-keys','sh',$staleId)
    Write-Output 'PASS stale signed backup refused before key provisioning and replay after post-backup owner redemption'
    dockerStep run --pull never --rm --network none --mount (mountPart state archives /backups) --mount (mountPart state recovery /recovery) `
        --mount (mountPart state checkpoint /checkpoint $false) $Image php bin/artifact.php advance backup fixture "/backups/$id" /recovery/cert /checkpoint/latest
    client restore verifier verify postgres $recover @('createdb','ccs_restore_missing_keys')
    try {
        $missingKeys = $recover+@('-e','CCS_KEY_DIR=/tmp/missing-parent/keys')
        client restore verifier verify ccs_restore_missing_keys $missingKeys @('sh','tests/System/pg-cert/restore-missing-keys.sh',$id)
    } finally {
        client restore verifier verify postgres $recover @('dropdb','ccs_restore_missing_keys')
    }
    client restore verifier verify postgres $recover @('createdb','ccs_restore_verify')
    $verified=client restore verifier verify ccs_restore_verify ($recover+$witness+@('-e','CCS_KEY_DIR=/tmp/restore-keys')) `
        @('sh','-ec',"php tests/Recovery/restored-access.php verify $id --tier1 </exchange/changed")
    $expected=if ($ExpiredResultFixture) {'expired-and-rotated'} else {'consumed'}
    if (($verified | ConvertFrom-Json).clientResultDisposition -ne $expected) {throw "Expected client result disposition $expected."}
    Write-Output $verified
    $receiptId=($receiver | ConvertFrom-Json).deliveryId
    $receiptDigest=($receiver | ConvertFrom-Json).eventSha256
    if ($receiptId -notmatch '^[a-f0-9-]{36}$' -or $receiptDigest -notmatch '^[a-f0-9]{64}$') {throw 'Expected a receiver receipt.'}
    # Keep the receiver's original digest on the test host, outside the signed database archive.
    $encoded=[Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes([string]$receiver))
    client restore verifier verify ccs_restore_verify @('-e','CCS_FAULT_FIXTURE=disposable', '-e',"CCS_TEST_RECEIPT=$encoded") `
        @('sh','-ec','echo "$CCS_TEST_RECEIPT" | base64 -d | php tests/Recovery/receiver-ledger.php reconcile')
    client restore verifier verify postgres ($recover+@('-e','CCS_FAULT_FIXTURE=disposable')) @('php','tests/System/pg-cert/verifier-retry.php')
    dockerStep run -d --pull never --name "$project-live" --network "$project-main" --env-file "$PSScriptRoot/pg-cert/client.env.example" `
        -e PGHOST=postgres -e PGDATABASE=ccs -e PGUSER=ccs_runtime -e CCS_DB_USER=ccs_runtime -e 'CCS_DSN=pgsql:host=postgres;dbname=ccs' -e CCS_FAULT_FIXTURE=disposable `
        -v $tests -v $config --mount (mountPart main-pki worker /run/ccs-tls) @coverage $Image php tests/System/pg-cert/live-session.php | Out-Null
    for ($i=0;$i -lt 50;$i++) {
        if ((dockerStep logs "$project-live") -contains 'READY existing worker session') {break}
        if ($i -eq 49) {throw 'Worker did not open its pre-rotation session.'}
        Start-Sleep -Milliseconds 200
    }
    dockerStep stop "$project-main" | Out-Null
    if ((dockerStep wait "$project-live") -ne '0') {throw 'Retiring worker session failed its termination check.'}
    dockerStep logs "$project-live"
    dockerStep rm "$project-main" | Out-Null
    startDatabase main postgres-next
    client main worker-next ccs_runtime ccs @() @('sh','tests/System/service-tls.sh','postgres')
    client main worker-next ccs_runtime ccs @() @('php','tests/System/pg-cert/check.php','worker','ccs_runtime')
    client main worker-next ccs_runtime ccs ($keys+@('-e','CCS_RUNTIME_ROLE_REQUIRED=1','-e','CCS_FAULT_FIXTURE=disposable')) `
        @('php','tests/System/pg-cert/worker-row-contract.php')
    client main worker ccs_runtime ccs @() @('php','tests/System/pg-cert/rejection.php','/revoked/i')
    if ($MeasureReads) {
        client main api ccs_runtime ccs ($keys+@('-e','CCS_RUNTIME_ROLE_REQUIRED=1','-e','CCS_FAULT_FIXTURE=disposable')) `
            @('php','tests/load/database-read.php','--certificate-fixture')
    }
    client main api ccs_runtime ccs ($keys+$exchange+@('-e','CCS_RUNTIME_ROLE_REQUIRED=1','-e','CCS_FAULT_FIXTURE=disposable')) @('sh','-ec','php tests/Recovery/promoted-credential.php </exchange/changed')
    $post=client main backup ccs_backup ccs ($archives+$writer+@('--mount',(mountPart state keys /run/ccs))) @('php','bin/backup.php','create','--local-only') | ConvertFrom-Json
    if ($post.status -ne 'completed' -or $post.backupId -notmatch '^\d{8}T\d{6}Z-[0-9a-f-]{36}$') {throw 'Missing post-rotation archive.'}
    dockerStep run --rm --network none --mount (mountPart state archives /backups) --mount (mountPart state recovery /recovery) --mount (mountPart state checkpoint /checkpoint $false) $Image php bin/artifact.php enroll backup fixture "/backups/$($post.backupId)" /recovery/cert /checkpoint/post
    $postVerifier=$recover.Clone()
    $postVerifier[1]=mountPart state archives /backups
    client restore verifier verify postgres $postVerifier @('createdb','ccs_restore_post')
    $verified=client restore verifier verify ccs_restore_post ($postVerifier+@('-e','CCS_KEY_DIR=/tmp/post-keys','-e','CCS_BACKUP_CHECKPOINT_FILE=/checkpoint/post')) @('php','bin/backup.php','verify',$post.backupId) | ConvertFrom-Json
    if ($verified.status -ne 'verified' -or $verified.backupId -cne $post.backupId -or $verified.versionsDecrypted -lt 2) {throw 'Post-rotation archive failed independent database restore.'}
    Write-Output 'PASS fresh signed backup restored after the credential exercise'
    $faultWriter=$archives+$writer+@('--mount',(mountPart state keys /run/ccs))
    $faultPrimary=$keys+@('-e','CCS_FAULT_FIXTURE=disposable')
    $fixtureId=client main init ccs ccs $faultPrimary @('php','tests/System/pg-cert/archive-record.php','seed')
    foreach ($fault in 'version-column-id','version-column-version','version-column-document',
            'invalid-operation-envelope','unfinished-replay','missing-operation-payload','invalid-version-envelope') {
        $field=$null
        if ($fault.StartsWith('version-column-')) {
            $field=$fault.Substring('version-column-'.Length)
            client main init ccs ccs $faultPrimary @('php','tests/System/pg-cert/version-shape.php','stage',$field)
        } else {
            client main init ccs ccs $faultPrimary @('php','tests/System/pg-cert/archive-record.php',$fault,$fixtureId)
        }
        try {
            $faultArchive=(client main backup ccs_backup ccs $faultWriter @('php','bin/backup.php','create','--local-only') | ConvertFrom-Json).backupId
        } finally {
            if ($field) {client main init ccs ccs $faultPrimary @('php','tests/System/pg-cert/version-shape.php','restore',$field)}
        }
        if ($faultArchive -notmatch '^\d{8}T\d{6}Z-[0-9a-f-]{36}$') {throw 'Missing fixture archive.'}
        dockerStep run --rm --pull never --network none --mount (mountPart state archives /backups) --mount (mountPart state recovery /recovery) `
            --mount (mountPart state checkpoint /checkpoint $false) $Image php bin/artifact.php enroll backup fixture "/backups/$faultArchive" /recovery/cert "/checkpoint/$fault"
        $faultVerifier=$recover+@('--mount',(mountPart state archives /fault-archives),'-e','CCS_BACKUP_DIR=/fault-archives',
            '-e',"CCS_BACKUP_CHECKPOINT_FILE=/checkpoint/$fault",'-e','CCS_FAULT_FIXTURE=disposable')
        client restore verifier verify postgres $faultVerifier @('php','tests/System/pg-cert/verifier-retry.php','invalid-record')
        Write-Output "PASS signed archive rejected for $fault"
    }
    client restore verifier verify postgres ($recover+@('-e','CCS_FAULT_FIXTURE=disposable')) @('php','tests/System/pg-cert/verifier-retry.php')
    Write-Output 'PASS certificate database logins, role boundaries, signed restore and rotation'
} finally {
    if (& docker ps -aq --filter "name=^/$project-live$") {dockerStep rm -f "$project-live" | Out-Null}
    foreach ($cluster in 'main','restore') {
        $existing=& docker ps -aq --filter "name=^/$project-$cluster$"
        if ($existing) {dockerStep rm -f "$project-$cluster" | Out-Null}
    }
    foreach ($vol in $createdVolumes) {dockerStep volume rm $vol | Out-Null}
    foreach ($net in $createdNetworks) {dockerStep network rm $net | Out-Null}
}
