# Run on Windows with three locally loaded, single-platform qualification images.
param([Parameter(Mandatory=$true)][string]$Application,
    [Parameter(Mandatory=$true)][string]$Postgres,
    [Parameter(Mandatory=$true)][string]$Rabbitmq,
    [switch]$VerifyRc6Staging, [string]$ApplicationReceipt)
$ErrorActionPreference='Stop'
$repository=(Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
. (Join-Path $PSScriptRoot 'custody-fixture.ps1')
$project='ccs-system-signed-'+[guid]::NewGuid().ToString('N')
$parent=[IO.Path]::GetFullPath([IO.Path]::GetTempPath()).TrimEnd('\')
$root=Join-Path $parent $project
if (Test-Path -LiteralPath $root) {throw 'A new fixture is required.'}
function checkStep {
    if ($LASTEXITCODE) {throw "Signed installation fixture failed at $args."}
}
foreach ($kind in 'container','network','volume') {
    $list=if ($kind -eq 'container') {@('ls','-aq')} else {@('ls','-q')}
    $prior=& docker $kind @list --filter "label=com.docker.compose.project=$project"
    checkStep 'preflight'
    if ($prior) {throw 'The test project already exists.'}
}
[IO.Directory]::CreateDirectory($root) | Out-Null
$src=[IO.Directory]::CreateDirectory((Join-Path $root 'checkout')).FullName
$bundle=[IO.Directory]::CreateDirectory((Join-Path $root 'bundle')).FullName
$out=Join-Path $root 'output'
try {
    $images=[ordered]@{}
    foreach ($pair in @(@('application',$Application),@('postgres',$Postgres),@('rabbitmq',$Rabbitmq))) {
        $descriptor=(& docker image inspect --format '{{json .Descriptor}}' $pair[1]) | ConvertFrom-Json
        checkStep 'local image digest'
        if ($descriptor.mediaType -notin 'application/vnd.oci.image.manifest.v1+json','application/vnd.docker.distribution.manifest.v2+json' -or $descriptor.digest -cnotmatch '^sha256:[a-f0-9]{64}$') {
            throw "Supply the single-platform qualification image for $($pair[0])."
        }
        $images[$pair[0]]=$descriptor.digest
    }
    newCustodyFixture $root $Application
    newTransportFixture $project $Application $repository
    # Only the installer and its public templates are needed for this end-to-end fixture.
    foreach ($file in 'install.ps1','compose.yaml','compose.production.yaml','compose.backup.yaml','compose.backup.production.yaml','compose.certificate.yaml','docker') {
        Copy-Item -LiteralPath (Join-Path $repository $file) -Destination $src -Recurse
    }
    & git -C $src init -q -b main
    checkStep 'test checkout'
    & git -C $src -c core.autocrlf=false add -- .
    checkStep 'test source files'
    & git -C $src -c user.name=Fixture -c user.email=fixture@example.invalid -c commit.gpgsign=false commit -qm fixture
    checkStep 'test revision'
    $commit=& git -C $src rev-parse HEAD
    checkStep 'commit identity'
    & git -C $src bundle create (Join-Path $bundle 'source.bundle') --all
    checkStep 'source export'
    Copy-Item -LiteralPath (Join-Path $src 'install.ps1') -Destination (Join-Path $bundle 'installer.ps1')
    & docker save --output (Join-Path $bundle 'images.tar') $Application $Postgres $Rabbitmq
    checkStep 'image export'
    foreach ($name in 'sbom.json','cbom.json','provenance.json','qualification.json','migration.tar','recovery.tar') {
        [IO.File]::WriteAllText((Join-Path $bundle $name),'synthetic inventory fixture')
    }
    $meta=[ordered]@{version='1.0.0-beta.1';sourceCommit=$commit;platform='linux/amd64';images=$images}
    [IO.File]::WriteAllText((Join-Path $root 'meta.json'),($meta | ConvertTo-Json -Depth 4))
    $sign='openssl req -x509 -newkey ML-DSA-65 -noenc -days 1 -subj /CN=Disposable-Release -keyout /tmp/test.key -out /work/release.crt && php bin/artifact.php sign-release release evaluation /work/bundle /work/release.crt 1 /work/meta.json /tmp/test.key && php bin/artifact.php enroll release evaluation /work/bundle /work/release.crt /work/checkpoint'
    & docker run --rm --pull never --network none --tmpfs /tmp -v ("${root}:/work") $Application sh -ec $sign
    checkStep 'release fixture signing'
    $verifier=$Application.Split('@')[0] -replace ':[^/:]+$',''
    $verify=@{Bundle=$bundle;Destination=$out;VerifierImage=($verifier+'@'+$images.application);Certificate=(Join-Path $root 'release.crt');Checkpoint=(Join-Path $root 'checkpoint');Channel='evaluation'}
    & (Join-Path $repository 'scripts/verify-release.ps1') @verify -Install -Project $project -FpmPort 0
    foreach ($service in 'api','backup','verifier','postgres','rabbitmq') {
        $role=if ($service -in 'postgres','rabbitmq') {$service} else {'application'}
        $actual=& docker inspect --format '{{json .ImageManifestDescriptor}}' ($project+'-'+$service+'-1') | ConvertFrom-Json
        checkStep 'installed manifest'
        if ($actual.digest -cne $images[$role]) {throw "Unexpected platform digest for $service."}
    }
    if ($VerifyRc6Staging -or $ApplicationReceipt) {& "$repository/scripts/verify-rc6-staging.ps1" -Project $project -ApplicationReceipt $ApplicationReceipt}
    $probe=& docker run --rm --pull never --network ($project+'_default') -v ($repository+'/tests:/app/tests:ro') $Application php tests/System/fastcgi-smoke.php
    checkStep 'authenticated read'
    if (($probe | ConvertFrom-Json).readVersion -ne 1) {throw 'Signed installation did not serve the registered configuration.'}
    Write-Output 'Verified signed installation, exact service digests and authenticated FastCGI access.'
} finally {
    $source=Join-Path $out 'source'
    if (Test-Path -LiteralPath (Join-Path $source 'compose.yaml')) {
        Push-Location $source
        try {
            & docker compose -p $project -f compose.yaml -f compose.production.yaml -f compose.backup.yaml -f compose.backup.production.yaml -f compose.certificate.yaml --profile backup down --volumes
            checkStep 'disposable teardown'
        } finally {Pop-Location}
    }
    foreach ($name in 'db','broker','restore') {
        $volume = "$project-$name"
        if (& docker volume ls -q --filter "name=^$volume$") {& docker volume rm $volume | Out-Null; checkStep 'fixture PKI cleanup'}
    }
    $resolved=(Resolve-Path -LiteralPath $root).Path
    if ([IO.Path]::GetDirectoryName($resolved) -ne $parent -or [IO.Path]::GetFileName($resolved) -ne $project) {throw 'Unexpected fixture cleanup path.'}
    Remove-Item -LiteralPath $resolved -Recurse -Force
}
