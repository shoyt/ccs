param(
    [Parameter(Mandatory=$true)][string]$Receipt,
    [Parameter(Mandatory=$true)][string]$OutputDirectory
)
$ErrorActionPreference = 'Stop'
$build = Get-Content -LiteralPath $Receipt -Raw | ConvertFrom-Json
$scanner = 'aquasec/trivy:0.77.0@sha256:6c905f47039ccead7e05e9c452b9a880e02d5a410d7eb6b70fa71fd9f7f54a36'
$out = [IO.Directory]::CreateDirectory($OutputDirectory).FullName
$index = [ordered]@{receiptSha256=(Get-FileHash -LiteralPath $Receipt).Hash.ToLowerInvariant(); scanner=$scanner; images=[ordered]@{}}
foreach ($role in 'app','postgres','rabbitmq') {
    $entry = $build.images.$role
    $digests = @($entry.manifests)
    if ($digests.Count -ne 2 -or $digests[0] -cnotmatch '^sha256:[a-f0-9]{64}$' -or $digests[1] -cne $digests[0] -or
        $entry.localImage -cnotmatch ('^ccs-rebuild-[a-f0-9]{32}:'+ $role +'-b$')) { throw "Invalid build receipt for $role." }
    $ref = $entry.localImage.Split(':')[0] + '@' + $digests[0]
    $actual = & docker image inspect --format '{{.Descriptor.digest}}' $ref
    if ($LASTEXITCODE -or $actual -cne $digests[0]) { throw "Load the recorded $role image first." }
    $archive = Join-Path ([IO.Path]::GetTempPath()) ('ccs-sbom-'+[guid]::NewGuid().ToString('N')+'.tar')
    try {
        & docker image save --output $archive $ref
        if ($LASTEXITCODE) { throw "Image export failed for $role." }
        $raw = & docker run --rm --pull never --network none -v "${archive}:/image.tar:ro" $scanner image --quiet --offline-scan --format cyclonedx --input /image.tar
        if ($LASTEXITCODE) { throw "SBOM scan failed for $role." }
        $json = $raw -join "`n"
        $bom = $json | ConvertFrom-Json
        if ($bom.bomFormat -cne 'CycloneDX' -or @($bom.components | Where-Object { $_.purl -like 'pkg:apk/*' }).Count -lt 1) { throw "Incomplete inventory for $role." }
        $file = "$role.cdx.json"
        $path = Join-Path $out $file
        [IO.File]::WriteAllText($path,$json+"`n",[Text.UTF8Encoding]::new($false))
        $index.images[$role] = [ordered]@{manifest=$actual; file=$file; sha256=(Get-FileHash $path).Hash.ToLowerInvariant(); components=@($bom.components).Count}
    } finally {
        if ([IO.File]::Exists($archive)) { [IO.File]::Delete($archive) }
    }
}
[IO.File]::WriteAllText((Join-Path $out 'index.json'), ($index | ConvertTo-Json -Depth 5).Replace("`r`n","`n")+"`n",[Text.UTF8Encoding]::new($false))
