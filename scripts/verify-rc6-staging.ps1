# Read-only checks on the running services of the named staging project.
param([Parameter(Mandatory=$true)][ValidatePattern('^ccs-system-[a-z0-9-]+$')][string]$Project,
    [string]$ApplicationReceipt)
$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent
$build = Get-Content -LiteralPath "$root/docs/qualification/rc6/build.json" -Raw | ConvertFrom-Json
if ($ApplicationReceipt) {
    $appBuild = Get-Content -LiteralPath $ApplicationReceipt -Raw | ConvertFrom-Json
    if ($appBuild.platform -cne $build.platform) {throw 'Application receipt platform mismatch.'}
    $build.images.app = $appBuild.images.app
}
$sessionProbe = Get-Content -LiteralPath "$root/tests/System/staging-session.php" -Raw
foreach ($service in 'postgres','rabbitmq','api','worker','dispatcher','notifier','maintenance') {
    $ids = @(& docker ps -q --filter "label=com.docker.compose.project=$Project" --filter "label=com.docker.compose.service=$service")
    if ($LASTEXITCODE -or !$ids.Count) {throw "Missing running service: $service."}
    $role = if ($service -in 'postgres','rabbitmq') {$service} else {'app'}
    $entry = $build.images.$role
    if ($entry.matched -ne $true -or $entry.manifests.Count -ne 2 -or $entry.manifests[0] -cne $entry.manifests[1] -or
        $entry.manifests[0] -cnotmatch '^sha256:[a-f0-9]{64}$') {throw "Invalid build receipt for $role."}
    foreach ($id in $ids) {
        $digest = & docker inspect --format '{{.ImageManifestDescriptor.digest}}' $id
        if ($LASTEXITCODE -or $digest -cne $entry.manifests[0]) {throw "Unexpected image on $service ($id)."}
        if ($role -eq 'app') {
            $sessionProbe | & docker exec -i $id php -- $service
            if ($LASTEXITCODE) {throw "Staging certificate session check failed on $service ($id)."}
        }
        Write-Output "$service $id $digest"
    }
}
