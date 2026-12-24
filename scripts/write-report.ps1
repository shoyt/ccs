param(
    [Parameter(Mandatory=$true)][ValidatePattern('^[a-z0-9-]+$')][string]$Name,
    [Parameter(Mandatory=$true)][object]$Data
)
$path = Join-Path (Split-Path $PSScriptRoot -Parent) "docs/test-results/$Name.json"
[IO.File]::WriteAllText($path, (ConvertTo-Json -InputObject $Data -Depth 8).Replace("`r`n","`n")+"`n")
