# Exercise duration and reconciliation checks using synthetic reports and container metadata.
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$fixture = Join-Path ([IO.Path]::GetTempPath()) ('ccs-soak-duration-'+[guid]::NewGuid().ToString('N'))
$scripts = [IO.Directory]::CreateDirectory((Join-Path $fixture 'scripts')).FullName
$reports = [IO.Directory]::CreateDirectory((Join-Path $fixture 'docs/test-results')).FullName
$started = [datetimeoffset]::UtcNow.AddHours(-25)
$digest = 'sha256:'+('a'*64)
function docker {
    $global:LASTEXITCODE = 0
    if ($args[0] -eq 'image') {return $digest}
    if ($args[0] -eq 'inspect') {
        if ($args[2] -eq '{{.Image}}') {return $digest}
        if ($args[2] -eq '{{.State.StartedAt}}') {return $started.AddHours(-1).ToString('o')}
    }
    if ($args[0] -eq 'compose' -and $args[3] -eq 'ps') {return 'fixture-container'}
    if ($args[0] -eq 'compose' -and $args[3] -eq 'exec') {
        return '{"operations":3,"committed":1,"conflicts":1,"outstanding":0,"missing_trace":0}'
    }
    throw 'Unexpected fixture command.'
}
function verifyDuration([int]$hours, [long]$durationMs, [int]$fileHours, [string]$expectedFailure) {
    $report = @{
        state=@{testRunDurationMs=$durationMs}
        metrics=@{checks=@{values=@{rate=1; passes=8; fails=0}}; http_req_failed=@{values=@{rate=0}}
            ccs_writes_accepted=@{values=@{count=2}}; ccs_writes_committed=@{values=@{count=1}}
            ccs_version_conflicts=@{values=@{count=1}}}
    }
    $inputPath = Join-Path $reports 'mixed-soak.json'
    [IO.File]::WriteAllText($inputPath,($report|ConvertTo-Json -Depth 5).Replace("`r`n","`n"))
    [IO.File]::SetLastWriteTimeUtc($inputPath,$started.UtcDateTime.AddHours($fileHours))
    try {
        & (Join-Path $scripts 'verify-release-soak.ps1') -Project ccs-system-fixture -ReleaseImage $digest -StartedAt $started -Hours $hours
    } catch {
        if ($expectedFailure -and $_.Exception.Message -eq $expectedFailure) {return}
        throw
    }
    if ($expectedFailure) {throw 'Accepted an incomplete synthetic soak.'}
    $result = Get-Content -Raw -LiteralPath (Join-Path $reports 'release-verification.json') | ConvertFrom-Json
    if ($result.requiredHours -ne $hours -or $result.durationMs -ne $durationMs) {throw 'Incorrect qualification receipt.'}
}
try {
    foreach ($file in 'verify-release-soak.ps1','write-report.ps1') {
        Copy-Item -LiteralPath (Join-Path $root "scripts/$file") -Destination $scripts
    }
    verifyDuration 1 3600000 1 ''
    verifyDuration 24 86400000 24 ''
    verifyDuration 24 3600000 24 'Mixed soak acceptance criteria failed.'
    verifyDuration 24 86400000 1 'Missing completed 24-hour report.'
    Write-Output 'Verified one-hour and 24-hour duration gates with synthetic reports.'
} finally {
    foreach ($file in 'mixed-soak.json','release-verification.json') {[IO.File]::Delete((Join-Path $reports $file))}
    foreach ($file in 'verify-release-soak.ps1','write-report.ps1') {[IO.File]::Delete((Join-Path $scripts $file))}
    [IO.Directory]::Delete($reports)
    [IO.Directory]::Delete((Join-Path $fixture 'docs'))
    [IO.Directory]::Delete($scripts)
    [IO.Directory]::Delete($fixture)
}
