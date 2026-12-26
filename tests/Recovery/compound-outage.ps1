param(
    [Parameter(Mandatory=$true)][string]$Image,
    [Parameter(Mandatory=$true)][string]$Postgres,
    [Parameter(Mandatory=$true)][string]$Rabbitmq,
    [Parameter(Mandatory=$true)][string]$Report,
    [switch]$Postgres18
)
$ErrorActionPreference='Stop'
$repo=(Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$project='ccs-system-compound-'+[guid]::NewGuid().ToString('N')
$reportPath=[IO.Path]::GetFullPath($Report)
if (Test-Path -LiteralPath $reportPath) {throw 'Choose a new evidence file.'}
$override=Join-Path ([IO.Path]::GetTempPath()) ($project+'.json')
$services=[ordered]@{postgres=@{image=$Postgres};rabbitmq=@{image=$Rabbitmq}}
foreach ($role in 'api','init','dispatcher','worker','maintenance','notifier') {$services[$role]=@{image=$Image}}
$env:CCS_DB_PASSWORD=[guid]::NewGuid().ToString('N')
$env:CCS_BROKER_PASSWORD=[guid]::NewGuid().ToString('N')
$env:CCS_LOCAL_PORT='0'
$composeFiles=@('-f',(Join-Path $repo 'compose.yaml'))
if ($Postgres18) {
    $composeFiles+=@('-f',(Join-Path $repo 'tests/Recovery/compound-pg18.yaml'))
}
function compose {
    $value=& docker compose -p $project @composeFiles -f $override @args
    if ($LASTEXITCODE) {throw 'Disposable compound outage command failed.'}
    return $value
}
function post([string]$route,$data) {
    Invoke-RestMethod -TimeoutSec 15 -Method Post -Uri "$base/api/v1/$route" -ContentType 'application/json' -Body ($data|ConvertTo-Json -Depth 5)
}
function apiAddress {
    $address=(compose port api 8080).Trim()
    if ($address -notmatch '^127\.0\.0\.1:[0-9]+$') {throw 'Expected a disposable loopback API.'}
    return 'http://'+$address
}
$images=[ordered]@{}
foreach($pair in @(@('application',$Image),@('postgres',$Postgres),@('rabbitmq',$Rabbitmq))) {
    $images[$pair[0]]=(& docker image inspect --format '{{.Descriptor.digest}}' $pair[1])
    if ($LASTEXITCODE -or $images[$pair[0]] -notmatch '^sha256:[a-f0-9]{64}$') {throw 'Load the test image first.'}
}
[IO.File]::WriteAllText($override,(@{services=$services}|ConvertTo-Json -Depth 5).Replace("`r`n","`n"))
try {
    compose up -d --no-build --pull never --wait --wait-timeout 150 | Out-Null
    $base=apiAddress
    compose stop dispatcher worker | Out-Null
    $body=@{idempotencyKey=[guid]::NewGuid().ToString();configuration=@{marker='compound-outage'}}
    $first=post put $body
    $id=$first.operationId
    if ($id -cnotmatch '^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$' -or !$first.ownerCredential) {throw 'Expected one durable registration.'}
    compose stop postgres rabbitmq | Out-Null
    compose restart --no-deps api | Out-Null
    $base=apiAddress
    # Liveness does not require the database. Wait for the restarted HTTP process before testing a rejected write.
    $limit=[datetime]::UtcNow.AddSeconds(30)
    do {
        try {$live=Invoke-RestMethod -TimeoutSec 2 -Uri "$base/health/live"; if($live.status -eq 'live'){break}} catch {}
        Start-Sleep -Milliseconds 250
    } while ([datetime]::UtcNow -lt $limit)
    if ($live.status -ne 'live') {throw 'Restarted API did not become live.'}
    try {
        post put $body | Out-Null
        throw 'A write was accepted with the database unavailable.'
    } catch {
        if ([int]$_.Exception.Response.StatusCode -ne 503) {throw}
    }
    $recovery=[Diagnostics.Stopwatch]::StartNew()
    compose up -d --no-build --pull never --wait --wait-timeout 90 postgres | Out-Null
    $replay=post put $body
    if ($replay.operationId -ne $id -or $replay.ownerCredential) {throw 'Replay after database restart violated the registration contract.'}
    compose up -d --no-build --pull never --wait --wait-timeout 150 --scale worker=2 | Out-Null
    $base=apiAddress
    $identity=@{appId=$first.appId;ownerId=$first.ownerId;credential=$first.ownerCredential}
    $limit=[datetime]::UtcNow.AddSeconds(90)
    do {
        $op=post ("operations/$id/lookup") $identity
        if ($op.status -eq 'completed') {break}
        Start-Sleep -Milliseconds 250
    } while ([datetime]::UtcNow -lt $limit)
    if ($op.status -ne 'completed' -or $op.version -ne 1) {throw 'Registered configuration did not recover.'}
    $token=post 'auth/token' $identity
    $view=Invoke-RestMethod -TimeoutSec 10 -Method Post -Uri "$base/api/v1/get" -ContentType 'application/json' -Headers @{Authorization=('Bearer '+$token.accessToken)} -Body (@{appId=$first.appId}|ConvertTo-Json)
    if ($view.version -ne 1 -or $view.configuration.marker -ne 'compound-outage') {throw 'Recovered configuration differs.'}
    $counts=compose exec -T postgres psql -XAt -v ON_ERROR_STOP=1 -U ccs -d ccs -c "SELECT (SELECT count(*) FROM ccs.configuration_versions WHERE configuration_id=o.configuration_id),(SELECT count(*) FROM ccs.audit_events WHERE operation_id=o.id) FROM ccs.operations o WHERE o.id='$id'"
    if ($counts -ne '1|1') {throw 'Expected one immutable version and one operation audit record.'}
    $recovery.Stop()
    $result=[ordered]@{images=$images;unavailableWrite=503;duplicateCredentialReturned=$false;workers=2;version=1;auditEvents=1;readVerified=$true;recoveryMilliseconds=$recovery.ElapsedMilliseconds}
    [IO.File]::WriteAllText($reportPath,($result|ConvertTo-Json -Depth 5).Replace("`r`n","`n"))
    Write-Output 'Verified database and broker interruption, API restart, replay and recovery with two workers.'
} finally {
    try {compose down --volumes | Out-Null} finally {Remove-Item -LiteralPath $override}
}
