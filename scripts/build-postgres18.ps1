# Build the supported non-root database service and verify the exact platform manifest.
param([ValidatePattern('^[a-z0-9][a-z0-9._-]*:[a-z0-9][a-z0-9._-]*$')][string]$Tag='ccs-postgres:18.7')
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path "$PSScriptRoot/..").Path
$base = 'postgres@sha256:68e33adb18d9962952f00d5e3b8644305e10e375f98dd652bf6ee6a1836314ba'
$expected = 'sha256:6f30542618c47a79a3ec44f0fd92c7ebcd39960d19bdb9da8ee87bde96714413'
$archive = Join-Path ([IO.Path]::GetTempPath()) ('ccs-postgres18-'+[guid]::NewGuid().ToString('N')+'.tar')
try {
    & docker buildx build --no-cache --platform linux/amd64 --provenance=false --build-arg SOURCE_DATE_EPOCH=0 `
        --output "type=docker,oci-mediatypes=true,name=$Tag,rewrite-timestamp=true,dest=$archive" --build-arg "SERVICE_BASE=$base" --target postgres -f "$root/docker/service.Dockerfile" "$root/docker"
    if ($LASTEXITCODE) {throw 'PostgreSQL service build failed.'}
    & docker image load --input $archive
    if ($LASTEXITCODE) {throw 'PostgreSQL service image load failed.'}
} finally {
    if ([IO.File]::Exists($archive)) {[IO.File]::Delete($archive)}
}
$actual = & docker image inspect --format '{{.Descriptor.digest}}' $Tag
if ($LASTEXITCODE -or $actual -cne $expected) {throw "PostgreSQL rebuild produced $actual. Expected $expected. Compare the package inventory, filesystem layers and builder metadata before changing the pin."}
