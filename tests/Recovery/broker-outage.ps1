param([Parameter(Mandatory=$true)][ValidatePattern('^ccs-(test|system)-[a-z0-9-]+$')][string]$Project)
$ErrorActionPreference = 'Stop'
function compose { & docker compose -p $Project @args; if ($LASTEXITCODE) {throw 'Compose command failed.'} }
$address = (compose port api 8080).Trim()
if (!$address.StartsWith('127.0.0.1:')) {throw 'Expected a disposable loopback API.'}
$url = 'http://' + $address + '/api/v1'
function post($route, $body) {
    Invoke-RestMethod -Method Post -Uri "$url/$route" -ContentType 'application/json' -Body ($body | ConvertTo-Json -Depth 8)
}
$key = [guid]::NewGuid().ToString()
$body = @{configuration=@{value='recovery-fixture'};idempotencyKey=$key}
try {
    compose stop rabbitmq | Out-Null
    $first = post 'put' $body
    $replay = post 'put' $body
    if ($first.operationId -ne $replay.operationId -or $replay.ownerCredential) {throw 'Idempotency failed during broker outage.'}
} finally {
    compose start rabbitmq | Out-Null
}
$identity = @{appId=$first.appId;ownerId=$first.ownerId;credential=$first.ownerCredential}
for ($i=0; $i -lt 180; $i++) {
    $status = post ('operations/' + $first.operationId + '/lookup') $identity
    if ($status.status -eq 'completed') {break}
    Start-Sleep -Seconds 1
}
if ($status.status -ne 'completed' -or $status.version -ne 1) {throw 'Accepted operation failed to recover.'}
& ./scripts/write-report.ps1 broker-outage @{outage='rabbitmq';accepted=1;deduplicated=1;committedVersion=$status.version}
