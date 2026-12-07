$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Net.Http
$project = 'ccs-system-burst-'+[guid]::NewGuid().ToString('N')
$env:CCS_DB_PASSWORD = [guid]::NewGuid().ToString('N')
$env:CCS_BROKER_PASSWORD = [guid]::NewGuid().ToString('N')
$env:CCS_LOCAL_PORT='0'
$env:CCS_MAX_PENDING='3'
$env:CCS_RATE_WRITE='6'
function compose {
    $answer = & docker compose -p $project @args
    if ($LASTEXITCODE) {throw 'Disposable burst stack failed.'}
    return $answer
}
$client = [Net.Http.HttpClient]::new()
$client.Timeout=[TimeSpan]::FromSeconds(30)
try {
    compose up --no-build -d | Out-Null
    compose stop worker | Out-Null
    $address=(compose port api 8080).Trim()
    if (!$address.StartsWith('127.0.0.1:')) {throw 'Expected a disposable loopback API.'}
    $url='http://'+$address+'/api/v1/'
    # Keep the burst inside a single rate-limit bucket on slower hosts.
    if ([DateTime]::UtcNow.Second -gt 45) {Start-Sleep -Seconds (61-[DateTime]::UtcNow.Second)}
    $accepted=@()
    $full=0
    $limited=0
    $jobs=@(1..30 | ForEach-Object {
        $content=[Net.Http.StringContent]::new('{"configuration":null}',[Text.Encoding]::UTF8,'application/json')
        $client.PostAsync(($url+'put'),$content)
    })
    foreach ($job in $jobs) {
        $response=$job.GetAwaiter().GetResult()
        try {
            switch ([int]$response.StatusCode) {
                202 {$accepted+=($response.Content.ReadAsStringAsync().GetAwaiter().GetResult() | ConvertFrom-Json)}
                503 {$full++}
                429 {$limited++}
                default {throw 'Unexpected burst status.'}
            }
        } finally {$response.Dispose()}
    }
    if ($accepted.Count -ne 3 -or $full -ne 3 -or $limited -ne 24) {throw 'Admission did not respect the configured limits.'}
    compose start worker | Out-Null
    $versions=@()
    foreach ($ticket in $accepted) {
        $identity=@{appId=$ticket.appId;ownerId=$ticket.ownerId;credential=$ticket.ownerCredential} | ConvertTo-Json
        for ($i=0;$i -lt 100;$i++) {
            $out=Invoke-RestMethod -Uri ($url+'operations/'+$ticket.operationId+'/lookup') -Method Post -ContentType 'application/json' -Body $identity -TimeoutSec 5
            if ($out.status -eq 'completed') {break}
            Start-Sleep -Milliseconds 200
        }
        if ($out.version -ne 1) {throw 'Accepted burst write did not commit exactly once.'}
        $versions+=$out.version
    }
    & ./scripts/write-report.ps1 burst @{submitted=30;accepted=$accepted.Count;overCapacity503=$full;rateLimited429=$limited;committed=$versions.Count}
} finally {
    $client.Dispose()
    & docker compose -p $project down --volumes | Out-Null
}
