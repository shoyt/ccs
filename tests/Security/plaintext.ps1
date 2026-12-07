param([Parameter(Mandatory=$true)][ValidatePattern('^ccs-system-[a-z0-9-]+$')][string]$Project)
$ErrorActionPreference = 'Stop'
function compose { & docker compose -p $Project @args; if ($LASTEXITCODE) {throw 'Disposable system command failed.'} }
$address = (compose port api 8080).Trim()
if (!$address.StartsWith('127.0.0.1:')) {throw 'Expected a disposable loopback API.'}
$base = 'http://'+$address+'/api/v1/'
function post($route,$value,$headers = @{}) {
    Invoke-RestMethod -Method Post -Uri ($base+$route) -ContentType 'application/json' -Headers $headers -Body ($value | ConvertTo-Json -Depth 8) -TimeoutSec 10
}
function inspectLine([string]$line) {
    foreach ($needle in $needles) {
        if ($line.Contains($needle)) {throw 'An exact synthetic secret appeared in the database or service logs.'}
    }
}
function inspectDatabase {
    & docker compose -p $Project exec -T postgres pg_dump -U ccs --schema=ccs --data-only --no-owner ccs | ForEach-Object {inspectLine $_}
    if ($LASTEXITCODE) {throw 'Could not check the database dump.'}
}
$marker = 'ccs-private-fixture-'+[guid]::NewGuid().ToString('N')
$start = [DateTime]::UtcNow.AddSeconds(-1).ToString('o')
try {
    compose stop worker | Out-Null
    $initial = post put @{configuration=@{synthetic=$marker;clientIds=@{test=@{}}}}
    $needles = @($marker,$initial.ownerCredential)
    if (!$initial.ownerCredential) {throw 'Missing fixture owner credential.'}
    inspectDatabase
} finally {
    compose start worker | Out-Null
}
$identity = @{appId=$initial.appId;ownerId=$initial.ownerId;credential=$initial.ownerCredential}
for ($i=0;$i -lt 80;$i++) {
    $result = post ('operations/'+$initial.operationId+'/lookup') $identity
    if ($result.status -eq 'completed') {break}
    Start-Sleep -Milliseconds 250
}
if ($result.status -ne 'completed') {throw 'Fixture registration did not commit.'}
$token = (post 'auth/token' $identity).accessToken
$headers = @{Authorization=('Bearer '+$token)}
$client = Invoke-RestMethod -Uri ($base+'credential-results/'+$result.credentialResults[0].resultId) -Headers $headers
$read = post get @{appId=$initial.appId;path='/synthetic'} $headers
if (!$token -or !$client.credential -or $read.configuration -ne $marker) {throw 'The fixture must exercise secret-bearing responses.'}
$needles += $token,$client.credential
inspectDatabase
& docker compose -p $Project logs --since $start --no-color api worker dispatcher notifier maintenance postgres rabbitmq 2>&1 | ForEach-Object {inspectLine ([string]$_)}
if ($LASTEXITCODE) {throw 'Could not check service logs.'}
& ./scripts/write-report.ps1 plaintext @{syntheticValues=$needles.Count;databasePhases=2;serviceLogsChecked=7;matches=0}
