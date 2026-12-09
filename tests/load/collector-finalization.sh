#!/usr/bin/env bash
# Exercises the shipped finalizer with local evidence files. No workload or containers are started.
set -euo pipefail
source "$(dirname "$0")/strict-soak.sh"
php -r '
    require $argv[1];
    $counts = ["accepted"=>31763,"committed"=>31763];
    $policy = ["minReadsPerSecond"=>5,"readP95Ms"=>250,"completionP99Ms"=>1500];
    $latencies = ["read"=>["p95"=>266],"completion"=>["p99"=>1386]];
    if (failedWorkloadChecks(true,$counts,7.351935,$latencies,$policy) !== ["readP95Ms"]) {exit(1);}
    $latencies = ["read"=>["p95"=>250],"completion"=>["p99"=>1500]];
    if (failedWorkloadChecks(true,$counts,5,$latencies,$policy) !== []) {exit(1);}
    $counts["committed"]--;
    if (failedWorkloadChecks(false,$counts,4,[],$policy) !==
        ["callersCompletedDuration","allAcceptedWritesCommitted","minReadsPerSecond","readP95Ms","completionP99Ms"]) {exit(1);}
' -- "$(dirname "$0")/strict-soak.php"
out=$(mktemp -d)
trap 'rm -rf -- "$out"' EXIT
mkdir "$out/workload"
ids=(api)
name=caller
image=fixture
before='api image start'
after=$before
printf '%s\n' "$before" >"$out/services.txt"
printf '%s\n' '{"clients":2}' >"$out/policy.json"
digest=$(cd "$out" && php -r 'echo hash_file("sha256","policy.json");')
summary=$(printf '{"passedWorkload":true,"policySha256":"%s","counts":{"accepted":10,"committed":10}}' "$digest")
printf '%s\n' "$summary" >"$out/workload/summary.json"
printf '%s\n' '{"operations":100,"versions":99,"outbox":0}' '{"operations":112,"versions":111,"outbox":0}' >"$out/database.jsonl"

docker() {
    case "$1 $2" in
        'inspect -f') printf '%s\n' "$workloadStatus" ;;
        'inspect --format') printf '%s\n' "$after" ;;
        'run --rm')
            # Run the collector's actual PHP with its read-only mount mapped to the fixture.
            local program=${!#}
            (cd "$out" && php -r "${program//\/evidence\//.\/}")
            ;;
        *) return 2 ;;
    esac
}

check() {
    local expectedExit=$1 expectedContinuity=$2 expectedCounts=$3 actual=0
    finishCollection || actual=$?
    [[ $actual == "$expectedExit" ]]
    local passed=false
    if [[ $expectedExit == 0 ]]; then passed=true; fi
    [[ $(cat "$out/collector.json") == "{\"workloadExitCode\":$workloadStatus,\"serviceContinuity\":$expectedContinuity,\"databaseReconciled\":$expectedCounts,\"passedCollection\":$passed}" ]]
}
workloadStatus=0
check 0 true true
workloadStatus=1
printf '%s\n' "${summary/true/false}" >"$out/workload/summary.json"
check 1 true true
workloadStatus=0
check 1 true true
printf '%s\n' "$summary" >"$out/workload/summary.json"
after='api image stopped'
check 1 false true
after=$before
printf '%s\n' '{"operations":111,"versions":111,"outbox":0}' >>"$out/database.jsonl"
check 1 true false
printf '%s\n' '{}' >"$out/workload/summary.json"
check 1 true false
rm -- "$out/workload/summary.json"
workloadStatus=2
check 1 true false
echo 'Seven collector outcomes verified.'
