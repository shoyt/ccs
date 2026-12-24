# Run in Windows PowerShell 5.1 or later from the CCS checkout.
[CmdletBinding()]
param()
$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent
$directory = Join-Path $root '.local'
$file = Join-Path $directory 'staging-handoff.json'

function askYes([string]$Question) {
    do {
        $answer = (Read-Host "$Question [y/N]").Trim()
        if ($answer -in '', 'n', 'no') { return $false }
        if ($answer -in 'y', 'yes') { return $true }
        Write-Host 'Enter y or n.'
    } while ($true)
}

Write-Host 'CCS staging handoff. Enter only staging details. Press Enter to skip unknowns.'
Write-Host 'Supply names and paths only. Keep passwords, keys, access tokens, webhook URLs and signed backup URLs out of this form.'
if ((Test-Path -LiteralPath $file) -and !(askYes 'Replace your previous staging answers?')) { return }

$data = [ordered]@{ environment = 'staging'; allowSyntheticWrite = $false; allowTestAlert = $false }
do {
    $address = (Read-Host 'Staging HTTPS base URL, such as https://ccs-staging.example.com (Enter if staging is missing or unknown)').Trim()
    if (!$address) { break }
    $uri = $null
    if ([uri]::TryCreate($address, [UriKind]::Absolute, [ref]$uri) -and $uri.Scheme -eq 'https' -and
        $uri.Host -and !$uri.UserInfo -and !$uri.Query -and !$uri.Fragment) {
        $data.stagingUrl = $uri.AbsoluteUri.TrimEnd('/')
        break
    }
    Write-Host 'Use an HTTPS base address without credentials, a query string or a fragment.'
} while ($true)

$data.proxy = Read-Host 'Proxy product or hosting service (for example IIS, nginx, or a managed load balancer)'
if ($address) {
    $data.network = Read-Host 'How does this workstation reach staging (public, office network, or VPN name)?'
    $data.publicCAPath = Read-Host 'Full path to the public CA certificate, only if staging uses a private CA'
    $data.proxyConfigPath = Read-Host 'Full local path to the redacted staging proxy configuration, if available'
    $data.proxyLogPath = Read-Host 'Full local path to a redacted staging proxy log sample, if available'
    $data.allowSyntheticWrite = askYes 'May CCS verification create one disposable configuration on this staging endpoint?'
    if (askYes 'Enter alert, recovery and reviewer details now?') {
        $data.alertDestination = Read-Host 'Staging alert destination NAME (for example a test channel name)'
        $data.alertWindow = Read-Host 'Test alert window, including date, time and time zone'
        if ($data.alertDestination -and $data.alertWindow) {
            $data.allowTestAlert = askYes 'May verification trigger one labeled staging test alert during that window?'
        }
        $data.backup = Read-Host 'Staging backup ID or object name'
        $data.restoreTarget = Read-Host 'Isolated restore host or Compose project name'
        $data.recoveryMount = Read-Host 'Recovery-key mount name or container path on the isolated verifier'
        $data.recoveryTargets = Read-Host 'Recovery targets, if defined (maximum downtime and maximum data loss)'
        $data.securityReview = Read-Host 'Security reviewer name or local path to the review record'
    }
}

[IO.Directory]::CreateDirectory($directory) | Out-Null
[IO.File]::WriteAllText($file, ($data | ConvertTo-Json).Replace("`r`n","`n"), [Text.UTF8Encoding]::new($false))
Write-Host "Saved $file"
Write-Host 'Return to the CCS chat and say: staging handoff ready.'
