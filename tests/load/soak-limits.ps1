# Verify the actual staging telemetry template against the seven qualified service manifests.
param([string]$Receipt = (Join-Path $PSScriptRoot '../../docs/qualification/hardening/repeat-build.json'))
$ErrorActionPreference = 'Stop'
$build = Get-Content -LiteralPath $Receipt -Raw | ConvertFrom-Json
$scriptText = [IO.File]::ReadAllText((Join-Path $PSScriptRoot 'strict-soak.sh'))
$format = [regex]::Match($scriptText,"(?m)^docker inspect --format '([^']+)' [^\r\n]+limits\.txt").Groups[1].Value
if (!$format) {throw 'Staging limits template unavailable.'}
$ids = @()
$digests = @()
try {
    foreach ($role in 'app','app','app','app','app','postgres','rabbitmq') {
        $image = $build.images.$role
        $id = docker create --network none --pull never --memory=128m --cpus=0.25 $image.localImage
        if ($LASTEXITCODE) {throw "Could not create the $role inspection fixture."}
        $ids += $id
        $digests += $image.manifests[0]
    }
    $records = @(docker inspect --format $format @ids)
    if ($LASTEXITCODE -or $records.Count -ne $ids.Count) {throw 'Incomplete staging resource limits.'}
    for ($i = 0; $i -lt $ids.Count; $i++) {
        $expected = ' '+$digests[$i]+' memoryBytes=134217728 nanoCpus=250000000 cpuQuota=0 cpuPeriod=0'
        if (!$records[$i].EndsWith($expected)) {throw 'Incorrect staging manifest or resource limit.'}
    }
    Write-Output 'Verified manifest digest and resource limits for seven containers.'
} finally {
    if ($ids.Count) {
        docker rm @ids | Out-Null
        if ($LASTEXITCODE) {throw 'Could not remove the inspection fixtures.'}
    }
}
