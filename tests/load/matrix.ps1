param([Parameter(Mandatory=$true)][ValidatePattern('^ccs-(test|system)-[a-z0-9-]+$')][string]$Project)
$ErrorActionPreference = 'Stop'
function runLoad([string]$Scenario,[int]$Vus,[int]$Bytes,[int]$WritePercent,[string]$Report) {
    $env:CCS_SCENARIO=$Scenario
    $env:CCS_VUS="$Vus"
    $env:CCS_BYTES="$Bytes"
    $env:CCS_SECONDS='10'
    $env:CCS_WRITE_PERCENT="$WritePercent"
    $env:CCS_REPORT=$Report
    & docker compose -p $Project -f compose.yaml -f deploy/compose.load.yaml run --rm -T --no-deps k6
    if ($LASTEXITCODE) {throw "Load scenario failed: $Report"}
}
foreach ($bytes in 1024,10240,102400,1048576) {
    foreach ($vus in 1,10,100) {
        runLoad read $vus $bytes 5 "read-$vus-$bytes"
    }
}
foreach ($percent in 5,20) {
    $env:CCS_CLIENTS = if ($percent -eq 5) {'4'} else {'12'}
    runLoad mixed 5 10240 $percent "mixed-$percent"
}
$env:CCS_CLIENTS='0'
runLoad write 3 1024 5 'independent-writes'
runLoad contention 10 1024 5 'hot-app'
