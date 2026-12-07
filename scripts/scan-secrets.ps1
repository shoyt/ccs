$ErrorActionPreference = 'Stop'
$scanner = 'aquasec/trivy:0.77.0@sha256:6c905f47039ccead7e05e9c452b9a880e02d5a410d7eb6b70fa71fd9f7f54a36'
# Keep raw matches, which may contain secrets, out of the log and saved report.
$raw = & docker run --rm --network none -v "${PWD}:/src:ro" $scanner fs --quiet --offline-scan --scanners secret --format json /src
if ($LASTEXITCODE) {throw 'Local working-tree scan failed.'}
$data = ($raw -join [Environment]::NewLine) | ConvertFrom-Json
$findings = @($data.Results | ForEach-Object {
    $target = $_.Target
    foreach ($item in $_.Secrets) {
        [pscustomobject]@{file=$target; rule=$item.RuleID; line=$item.StartLine}
    }
})
& "$PSScriptRoot/write-report.ps1" secret-scan @{scanner='Trivy 0.77.0'; findings=$findings}
Write-Output "Local secret scan reported $($findings.Count) findings."
if ($findings.Count) {exit 1}
