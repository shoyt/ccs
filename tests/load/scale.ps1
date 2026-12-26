param([Parameter(Mandatory=$true)][ValidatePattern('^ccs-system-[a-z0-9-]+$')][string]$Project)
$ErrorActionPreference = 'Stop'
$scaled = @('compose','-p',$Project,'-f','compose.yaml','-f','deploy/compose.scale.yaml')
function runDocker {
    & docker @args
    if ($LASTEXITCODE) {throw 'Replica comparison failed.'}
}
$currentApi = @(& docker compose -p $Project ps -q api)
$currentWorker = @(& docker compose -p $Project ps -q worker)
if ($currentApi.Count -ne 1 -or $currentWorker.Count -ne 1) {throw 'Start with one API and one worker in a disposable stack.'}
try {
    $env:CCS_SECONDS='10'
    $env:CCS_BYTES='1024'
    $env:CCS_CLIENTS='0'
    foreach ($replicas in 1,2) {
        runDocker @scaled up -d --no-build --scale "api=$replicas" --scale "worker=$replicas" api worker
        foreach ($scenario in 'read','write') {
            $env:CCS_SCENARIO=$scenario
            $env:CCS_VUS=if ($scenario -eq 'read') {'10'} else {'5'}
            $env:CCS_REPORT=if ($scenario -eq 'read') {"scale-$replicas"} else {"scale-write-$replicas"}
            runDocker @scaled -f deploy/compose.load.yaml run --rm -T --no-deps k6
        }
    }
} finally {
    # Restore the original published loopback endpoint after reducing replicas.
    & docker @scaled up -d --no-build --scale api=1 --scale worker=1 api worker
    & docker compose -p $Project up -d --no-build api worker
}
