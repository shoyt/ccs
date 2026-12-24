# Compare clean platform images on the qualification host. Use unique local names for every run.
param(
    [string]$ReportPath = 'docs/test-results/local-build-check.json',
    [ValidateSet('app','postgres','rabbitmq')][string[]]$Roles = @('app','postgres','rabbitmq'),
    [string]$ReferenceReceipt
)
$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent
$locked = Get-Content -Raw -LiteralPath (Join-Path $root 'docker/qualification-packages.json') | ConvertFrom-Json
$reference = if ($ReferenceReceipt) { Get-Content -Raw -LiteralPath $ReferenceReceipt | ConvertFrom-Json }
$group = 'ccs-rebuild-'+[guid]::NewGuid().ToString('N')
$report = [ordered]@{platform=$locked.platform; sourceDateEpoch=0; startedUtc=[datetime]::UtcNow.ToString('o'); images=[ordered]@{}}

function packageSet([string]$image) {
    $raw = (& docker run --pull never --rm --network none --entrypoint cat $image /lib/apk/db/installed) -join "`n"
    if ($LASTEXITCODE) { throw "Failed to read package inventory for $image." }
    $records = @(foreach ($block in ($raw.Trim() -split "\n\n")) {
        $fields = @{}
        foreach ($line in ($block -split "\n")) {
            if ($line -cmatch '^([PVC]):(.+)$') { $fields[$matches[1]] = $matches[2] }
        }
        if (!$fields.P -or !$fields.V -or !$fields.C) { throw 'Incomplete installed package metadata.' }
        $fields.P+' '+$fields.V+' '+$fields.C
    })
    [Array]::Sort($records,[StringComparer]::Ordinal)
    $sha = [Security.Cryptography.SHA256]::Create()
    try {
        $bytes = [Text.Encoding]::UTF8.GetBytes(($records -join "`n")+"`n")
        $digest = [BitConverter]::ToString($sha.ComputeHash($bytes)).Replace('-','').ToLowerInvariant()
    } finally { $sha.Dispose() }
    return [ordered]@{packages=$records.Count;sha256=$digest}
}

function checkPackages([string]$role,[string]$image) {
    $actual = packageSet $image
    if ($actual.sha256 -ne $locked.packages.$role.sha256 -or $actual.packages -ne $locked.packages.$role.packages) {
        throw "Package inputs changed for $role. Inspect the update and security scan before refreshing the lock."
    }
    return $actual
}

Push-Location $root
try {
    $model = (& docker compose -f compose.yaml config --format json) -join "`n" | ConvertFrom-Json
    if ($LASTEXITCODE) { throw 'Cannot resolve base image references.' }
    foreach ($role in $Roles) {
        $result = [ordered]@{manifests=@();matched=$false}
        $report.images[$role] = $result
        $runs = if ($ReferenceReceipt) { 'independent' } else { 'a','b' }
        foreach ($run in $runs) {
            $tag = "${group}:$role-$run"
            if ($role -eq 'postgres') {
                & "$PSScriptRoot/build-postgres18.ps1" -Tag $tag
            } else {
                $archive = Join-Path ([IO.Path]::GetTempPath()) ("$group-$role-$run.tar")
                $options = @('buildx','build','--no-cache','--platform',$locked.platform,'--provenance=false',
                    '--build-arg','SOURCE_DATE_EPOCH=0','--output',"type=docker,oci-mediatypes=true,name=$tag,rewrite-timestamp=true,dest=$archive")
                if ($role -eq 'app') {
                    $options += @('-f','docker/Dockerfile','.')
                } else {
                    $base = $model.services.$role.build.args.SERVICE_BASE
                    if ($base -notmatch '@sha256:[0-9a-f]{64}$') { throw "Unpinned base for $role." }
                    $options += @('--build-arg',"SERVICE_BASE=$base",'--target',$role,'-f','docker/service.Dockerfile','docker')
                }
                try {
                    & docker @options
                    if ($LASTEXITCODE) { throw "Clean build failed for $tag." }
                    & docker image load --input $archive
                    if ($LASTEXITCODE) { throw "Cannot load $tag." }
                } finally {
                    if ([IO.File]::Exists($archive)) { [IO.File]::Delete($archive) }
                }
            }
            if ($LASTEXITCODE) { throw "Clean build failed for $tag." }
            $descriptor = & docker image inspect --format '{{json .Descriptor}}' $tag | ConvertFrom-Json
            $digest = $descriptor.digest
            if ($LASTEXITCODE -or $descriptor.mediaType -notin 'application/vnd.oci.image.manifest.v1+json','application/vnd.docker.distribution.manifest.v2+json' -or
                $digest -notmatch '^sha256:[0-9a-f]{64}$') { throw 'Missing single-platform image manifest. Use the Docker containerd image store.' }
            $result.manifests += $digest
            $packageRole = if ($role -eq 'postgres') {'postgres18'} else {$role}
            $result.packageSet = checkPackages $packageRole $tag
            $result.localImage = $tag
            if ($role -eq 'app') {
                # Inspect the cached compiler stage used by the preceding clean build.
                & docker buildx build --platform $locked.platform --build-arg SOURCE_DATE_EPOCH=0 --target extensions --load -t "${group}:compiler" -f docker/Dockerfile .
                if ($LASTEXITCODE) { throw 'Cannot inspect compiler inputs.' }
                $result.compilerPackages = checkPackages compiler "${group}:compiler"
            }
        }
        if ($ReferenceReceipt) {
            $expected = @($reference.images.$role.manifests)
            if ($reference.platform -ne $locked.platform -or $expected.Count -ne 2 -or $expected[0] -cne $expected[1] -or $digest -cne $expected[0]) {
                throw "$role rebuild produced $digest. Expected the two matching $($locked.platform) manifests in $ReferenceReceipt ($expected)."
            }
            $result.matched = $true
            Write-Host "Verified independent $role rebuild $digest."
        } else {
            $result.matched = $result.manifests[0] -eq $result.manifests[1]
        }
        if (!$result.matched) { throw "Clean $role manifests differ. Inspect the two local images." }
    }
} finally {
    $report.finishedUtc = [datetime]::UtcNow.ToString('o')
    $destination = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($ReportPath)
    [IO.File]::WriteAllText($destination,($report | ConvertTo-Json -Depth 8).Replace("`r`n","`n")+"`n")
    Pop-Location
}
