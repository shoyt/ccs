param([Parameter(Mandatory=$true)][ValidatePattern('^ccs-(test|system)-[a-z0-9-]+$')][string]$Project)
$ErrorActionPreference = 'Stop'
function compose { & docker compose -p $Project @args; if ($LASTEXITCODE) {throw 'Compose failure.'} }
function getApiUrl {
    $address = (compose port api 8080).Trim()
    if (!$address.StartsWith('127.0.0.1:')) {throw 'A disposable loopback API is required.'}
    return 'http://' + $address + '/api/v1'
}
$url = getApiUrl
$apiContainer = (compose ps -q api).Trim()
function post($route,$body) {Invoke-RestMethod -Method Post -Uri "$url/$route" -ContentType 'application/json' -Body ($body|ConvertTo-Json -Depth 8) -TimeoutSec 10}
$body=@{configuration=@{marker='synthetic-fault-test'}; idempotencyKey=[guid]::NewGuid().ToString()}
try {
    compose kill worker | Out-Null
    $first=post put $body
    if ($first.status -ne 'accepted') {throw 'Acceptance failed.'}
    compose kill dispatcher api | Out-Null
    compose stop postgres | Out-Null
    & docker start $apiContainer | Out-Null
    if ($LASTEXITCODE) {throw 'Could not restart isolated API.'}
    $url = getApiUrl
    $rejected=$false
    for ($i=0;$i -lt 10 -and !$rejected;$i++) {
        try {post put $body | Out-Null} catch {$rejected=([int]$_.Exception.Response.StatusCode -eq 503)}
        if (!$rejected) {Start-Sleep -Milliseconds 200}
    }
    if (!$rejected) {throw 'Expected an unavailable API during database outage.'}
} finally {
    compose start postgres dispatcher worker api | Out-Null
}
$url = getApiUrl
for ($i=0;$i -lt 60;$i++) {
    try {$same=post put $body; break} catch {Start-Sleep -Seconds 1}
}
if ($same.operationId -ne $first.operationId -or $same.ownerCredential) {throw 'Replay did not preserve operation identity.'}
$identity=@{appId=$first.appId;ownerId=$first.ownerId;credential=$first.ownerCredential}
for ($i=0;$i -lt 180;$i++) {
    $status=post ('operations/'+$first.operationId+'/lookup') $identity
    if ($status.status -eq 'completed') {break}
    Start-Sleep -Seconds 1
}
if ($status.version -ne 1) {throw 'Recovery did not produce a single committed version.'}
compose restart worker | Out-Null
$again=post put $body
if ($again.operationId -ne $first.operationId -or $again.status -ne 'completed') {throw 'Terminal operation changed.'}
& ./scripts/write-report.ps1 restart @{databaseOutageHttp=503;acknowledged=1;replayed=1;committedVersion=$status.version;reissuedSecrets=0}
