param([Parameter(Mandatory=$true)][string]$Image,
      [ValidateSet('both','postgres','rabbitmq')][string]$Service = 'both',
      [string]$CoverageDirectory,
      [string]$BrokerImage,
      [switch]$Postgres18,
      [switch]$CompareDefaultCurve,
      [switch]$CompareCurveList,
      [switch]$PatchedPostgres18,
      [switch]$CompareDirectTls,
      [ValidateSet(17,18,19)][int]$PostgresMajor = 17)
$ErrorActionPreference = 'Stop'
if ($Postgres18) {
    if ($PSBoundParameters.ContainsKey('PostgresMajor')) { throw 'Specify one PostgreSQL version.' }
    $PostgresMajor = 18
}
if (($CompareDefaultCurve -or $CompareCurveList) -and ($PostgresMajor -ne 17 -or $Service -ne 'postgres')) {
    throw 'Curve comparisons require the isolated PostgreSQL 17 probe.'
}
if ($CompareDefaultCurve -and $CompareCurveList) { throw 'Select one curve comparison per run.' }
if ($PatchedPostgres18 -and ($PostgresMajor -ne 18 -or $Service -ne 'postgres')) {
    throw 'The patched PostgreSQL comparison requires the isolated PostgreSQL 18 probe.'
}
if ($CompareDirectTls -and ($PostgresMajor -ne 18 -or $Service -ne 'postgres')) {
    throw 'The direct TLS comparison requires the isolated PostgreSQL 18 probe.'
}
function dockerStep {
    & docker @args
    if ($LASTEXITCODE -ne 0) { throw "Docker $($args[0]) failed ($LASTEXITCODE)." }
}
$repo = (Resolve-Path "$PSScriptRoot/../..").Path
$project = 'ccs-test-transport-' + [Guid]::NewGuid().ToString('N').Substring(0,12)
$volume = "$project-pki"
$saved = @{}
foreach ($key in 'CCS_SERVICE_PKI_VOLUME','CCS_DB_PASSWORD','CCS_BROKER_PASSWORD') {
    $saved[$key] = [Environment]::GetEnvironmentVariable($key)
}
$override = [IO.Path]::GetTempFileName()
function setIdentities([string]$Caller, [string]$Server, [string]$Database = 'postgres') {
    $services = [ordered]@{}
    foreach ($entry in @{worker=$Caller; rabbitmq=$Server; postgres=$Database}.GetEnumerator()) {
        $services[$entry.Key] = @{volumes=@(@{type='volume';source='service-pki';target='/run/ccs-tls';read_only=$true;volume=@{nocopy=$true;subpath=$entry.Value}})}
    }
    $services.worker.image = $Image
    if ($CompareDirectTls) { $services.worker.environment = @{PGSSLNEGOTIATION='direct'} }
    if ($CompareDefaultCurve -or $CompareCurveList) {
        # Diagnostic control. The OpenSSL policy and all client-side assertions still require hybrid TLS.
        $curve = if ($CompareCurveList) { 'X25519:prime256v1:secp384r1' } else { 'prime256v1' }
        $services.postgres.command = @('postgres','-c','config_file=/etc/ccs-transport/postgres.conf','-c',"ssl_ecdh_curve=$curve")
    }
    if ($PatchedPostgres18) {
        $services.postgres.image = 'sha256:6f30542618c47a79a3ec44f0fd92c7ebcd39960d19bdb9da8ee87bde96714413'
    }
    $services.rabbitmq.hostname = 'rabbitmq'
    if ($BrokerImage) { $services.rabbitmq.image = $BrokerImage }
    $services.worker.tmpfs = @('/tmp')
    $model = @{services=$services;networks=@{default=@{internal=$true}}}
    [IO.File]::WriteAllText($override, ($model | ConvertTo-Json -Depth 9).Replace("`r`n","`n"))
}
Push-Location $repo
try {
    $env:CCS_SERVICE_PKI_VOLUME = $volume
    $env:CCS_DB_PASSWORD = [guid]::NewGuid().ToString('N')
    $env:CCS_BROKER_PASSWORD = [guid]::NewGuid().ToString('N')
    if ($Image -notmatch '^[a-zA-Z0-9./_:@-]+$') { throw 'Invalid image reference.' }
    setIdentities worker rabbitmq
    $stack = @('compose','-p',$project,'-f','compose.yaml','-f','deploy/compose.backup.yaml','-f','deploy/compose.transport.yaml')
    if ($PostgresMajor -ge 18) { $stack += @('-f',"tests/System/postgres$PostgresMajor.compose.yaml") }
    $stack += @('-f',$override)
    dockerStep volume create $volume
    dockerStep run --rm --network none --pull never --user 0 --tmpfs /tmp -v "${volume}:/fixture" -v "${repo}/tests/System:/test:ro" $Image sh /test/service-pki.sh
    [string[]]$services = if ($Service -eq 'both') { 'postgres','rabbitmq' } else { $Service }
    dockerStep @stack up -d --no-build --pull never --wait --wait-timeout 100 @services
    $client = @('run','--no-deps','--pull','never','--rm','-T','-v',"${repo}/tests/System:/test:ro")
    if ($CoverageDirectory) {
        $receipts = (Resolve-Path -LiteralPath $CoverageDirectory).Path
        $client += @('-e','CCS_COVERAGE_DIR=/coverage','-v',"${receipts}:/coverage")
    }
    foreach ($peer in $services) {
        dockerStep @stack @client worker sh /test/service-tls.sh $peer
    }
    foreach ($case in 'revoked','revoked-servers','missing-crl','missing-client') {
        setIdentities $case rabbitmq
        Write-Output "Testing $case"
        dockerStep @stack @client worker php /test/service-transport.php $Service $case
    }
    setIdentities worker rabbitmq
    if ($PostgresMajor -ge 18 -and $Service -eq 'postgres') {
        setIdentities worker-next rabbitmq postgres-next
        dockerStep @stack up -d --no-build --pull never --wait --wait-timeout 100 postgres
        dockerStep @stack @client worker sh /test/service-tls.sh postgres
        setIdentities worker rabbitmq postgres-next
        dockerStep @stack @client worker php /test/service-transport.php postgres revoked
        setIdentities worker-next rabbitmq postgres-next
        Write-Output 'PASS replacement PostgreSQL certificate and revocation of the retired worker'
        # Compare the public leaf loaded from the server mount with the first certificate sent to this client.
        $digestLine = dockerStep @stack exec -T postgres sha256sum /run/ccs-tls/leaf.crt
        $expectedLeaf = ($digestLine -split '\s+')[0]
        if ($expectedLeaf -notmatch '^[a-f0-9]{64}$') { throw 'Missing server certificate digest.' }
        dockerStep @stack @client worker sh /test/pg-served-leaf.sh $expectedLeaf
    }
    dockerStep @stack @client worker php /test/service-transport.php $Service
    if ($services -contains 'rabbitmq') {
        dockerStep @stack @client worker php /test/broker-verifier-faults.php
        setIdentities worker-next rabbit-next
        dockerStep @stack up -d --no-build --pull never --wait --wait-timeout 100 rabbitmq
        dockerStep @stack @client worker php /test/service-transport.php rabbitmq
        setIdentities worker rabbit-next
        dockerStep @stack @client worker php /test/service-transport.php rabbitmq revoked
        Write-Output 'PASS replacement broker and worker identities and rejection of the retired worker'
    }
} catch {
    & docker @stack logs --tail 25 postgres rabbitmq
    throw
} finally {
    try {
        dockerStep @stack down --volumes
        dockerStep volume rm $volume
    } finally {
        Remove-Item -LiteralPath $override
        foreach ($key in $saved.Keys) { [Environment]::SetEnvironmentVariable($key, $saved[$key]) }
        Pop-Location
    }
}
