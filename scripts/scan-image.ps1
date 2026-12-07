param(
    [Parameter(Mandatory=$true)][string]$Image,
    [Parameter(Mandatory=$true)][ValidatePattern('^[a-z0-9-]+$')][string]$Report
)
$ErrorActionPreference = 'Stop'
$scanner = 'aquasec/trivy:0.77.0@sha256:6c905f47039ccead7e05e9c452b9a880e02d5a410d7eb6b70fa71fd9f7f54a36'
$archive = Join-Path ([IO.Path]::GetTempPath()) ('ccs-scan-' + [guid]::NewGuid().ToString('N') + '.tar')
try {
    $localId = & docker image inspect --format '{{.Id}}' $Image
    if ($LASTEXITCODE) {throw 'Local image is unavailable.'}
    & docker save --output $archive $Image
    if ($LASTEXITCODE) {throw 'Image export failed.'}
    $raw = & docker run --rm --network none -v ccs-scan-db:/cache -v "${archive}:/image.tar:ro" $scanner image --quiet --cache-dir /cache --skip-db-update --offline-scan --scanners vuln --format json --input /image.tar
    if ($LASTEXITCODE) {throw 'Offline scan failed. Populate the Trivy database volume before running.'}
    $data = ($raw -join [Environment]::NewLine) | ConvertFrom-Json
    if (!$data.Metadata.ImageID -or !@($data.Results | Where-Object Class -eq 'os-pkgs').Count) {throw 'Scanner did not report an OS package target.'}
    $findings = @($data.Results | ForEach-Object {$_.Vulnerabilities} | Where-Object VulnerabilityID | Select-Object VulnerabilityID,PkgName,InstalledVersion,FixedVersion,Severity)
    $summary = @{scanner='Trivy 0.77.0';image=$data.Metadata.ImageID;localImage=$localId;artifact=$Image;findings=$findings}
    & "$PSScriptRoot/write-report.ps1" $Report $summary
    $findings | Group-Object Severity | Select-Object Name,Count
    if (@($findings | Where-Object Severity -in 'HIGH','CRITICAL').Count -gt 0) {exit 1}
} finally {
    if (Test-Path -LiteralPath $archive) {Remove-Item -LiteralPath $archive}
}
