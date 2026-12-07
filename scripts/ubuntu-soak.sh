#!/usr/bin/env bash
# Run in PuTTY as the regular staging operator. The privileged collector uses the local Docker daemon.
set -euo pipefail
umask 077
repo=$(realpath "$(dirname "$0")/..")
project=ccs-system-qualification-rc2
image=sha256:43b8f61e26cc7da0e4909eba2c2590d6df4f87786be30ec205db985517571af7
[[ $EUID != 0 ]] || { echo 'Run as your ordinary staging user.' >&2; exit 1; }
case ${1:-} in
    preflight)
        [[ $# == 2 && ! -e $2 ]] || { echo 'Supply a new results directory.' >&2; exit 2; }
        read -rp 'Minimum completed configuration reads per second: ' rate
        read -rp 'Maximum p95 read latency, milliseconds: ' reads
        read -rp 'Maximum p99 committed write latency, milliseconds: ' writes
        [[ $rate =~ ^(0|[1-9][0-9]*)([.][0-9]+)?$ && $reads =~ ^[1-9][0-9]{0,4}$ && $writes =~ ^[1-9][0-9]{0,4}$ ]]
        awk -v n="$rate" 'BEGIN {exit !(n>0)}'
        (( reads <= 10000 && writes <= 60000 ))
        mkdir -m 700 "$2"
        out=$(realpath "$2")
        for seconds in 60 86400; do
            cat >"$out/$seconds.json" <<EOF
{"host":"calare.org","port":19447,"image":"$image","seconds":$seconds,"clients":2,"bytes":10240,"writeEvery":20,"intervalMs":250,"minReadsPerSecond":$rate,"readP95Ms":$reads,"completionP99Ms":$writes,"objectiveBasis":"Operator supplied staging objectives recorded before the one-minute preflight"}
EOF
        done
        git -C "$repo" rev-parse HEAD >"$out/revision"
        (cd "$out" && sha256sum 60.json 86400.json revision >inputs.sha256)
        bash "$repo/tests/System/apache-strict-staging.sh" --soak "$project" "$out/60.json" "$out/preflight"
        touch "$out/preflight-passed"
        ;;
    full)
        [[ $# == 2 && -f $2/preflight-passed ]] || { echo 'Run and pass preflight in this directory first.' >&2; exit 1; }
        out=$(realpath "$2")
        (cd "$out" && sha256sum -c inputs.sha256)
        [[ $(cat "$out/revision") == "$(git -C "$repo" rev-parse HEAD)" ]] || { echo 'Checkout changed after preflight.' >&2; exit 1; }
        bash "$repo/tests/System/apache-strict-staging.sh" --soak "$project" "$out/86400.json" "$out/full"
        ;;
    *) echo 'Expected preflight or full, followed by a results directory.' >&2; exit 2;;
esac
