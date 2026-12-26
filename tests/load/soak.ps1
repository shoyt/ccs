param(
    [Parameter(Mandatory=$true)][ValidatePattern('^ccs-(test|system)-[a-z0-9-]+$')][string]$Project,
    [ValidateSet(1,24)][int]$Hours = 1
)
$ErrorActionPreference = 'Stop'
$env:CCS_SCENARIO='soak'
$env:CCS_VUS='2'
$env:CCS_SECONDS=[string]($Hours * 3600)
$env:CCS_BYTES='10240'
$env:CCS_WRITE_PERCENT='5'
$env:CCS_REPORT='mixed-soak'
$job = 'ccs-soak-'+[guid]::NewGuid().ToString('N')
$compose = @('compose','-p',$Project,'-f','compose.yaml','-f','deploy/compose.load.yaml')
& docker @compose run -d --no-deps --name $job k6 | Out-Null
if ($LASTEXITCODE) {throw 'Could not start k6.'}
$samples = [Collections.Generic.List[object]]::new()
$databaseSamples = [Collections.Generic.List[object]]::new()
try {
    while ((& docker inspect --format '{{.State.Running}}' $job) -eq 'true') {
        $ids = @(& docker compose -p $Project ps -q api worker dispatcher notifier postgres rabbitmq)
        $stats = & docker stats --no-stream --format '{{json .}}' @ids
        if ($LASTEXITCODE) {throw 'Resource sampling failed.'}
        foreach ($line in $stats) {
            $r = $line | ConvertFrom-Json
            $samples.Add([pscustomobject]@{utc=[DateTime]::UtcNow.ToString('o');service=$r.Name;cpu=$r.CPUPerc;memory=$r.MemUsage;pids=$r.PIDs})
        }
        & ./scripts/write-report.ps1 soak-resources $samples.ToArray()
        $databaseSample = & "$PSScriptRoot/sample-database.ps1" -Project $Project -Runner $job -Once
        if ($databaseSample) {
            $databaseSamples.Add($databaseSample)
            & ./scripts/write-report.ps1 soak-database $databaseSamples.ToArray()
        }
        Start-Sleep -Seconds 55
    }
    & docker logs $job
    if ((& docker inspect --format '{{.State.ExitCode}}' $job) -ne '0') {throw 'Soak failed.'}
} finally {
    & docker rm -f $job | Out-Null
}
