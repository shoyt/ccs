#!/usr/bin/env bash
# Run in PuTTY as the regular staging operator. The privileged collector uses the local Docker daemon.
set -euo pipefail
umask 077
repo=$(realpath "$(dirname "$0")/..")
project=ccs-system-qualification-rc2
image=sha256:43b8f61e26cc7da0e4909eba2c2590d6df4f87786be30ec205db985517571af7
receipt="$repo/docs/qualification/hardening/repeat-build.json"
[[ $EUID != 0 ]] || { echo 'Run as your ordinary staging user.' >&2; exit 1; }
if [[ $# == 3 || $# == 4 ]]; then
    [[ $3 =~ ^ccs-system-[a-z0-9-]+$ && $3 != "$project" ]] || { echo 'Supply a separate staging project name beginning with ccs-system-.' >&2; exit 2; }
    project=$3
    image=sha256:c2f8a1f3cb44bd56f212f2afd4ed3768e943fa063bfcab13a9419456989e9788
    receipt="$repo/docs/qualification/rc6/build.json"
    if [[ $# == 4 ]]; then
        [[ $4 == owner-recovery-preview-2 ]] || { echo 'Unknown soak candidate.' >&2; exit 2; }
        image=sha256:e612e63bbb534f4030db1a70d472f1d10058978e4e1025d576a4b66b1023e429
        receipt="$repo/docs/qualification/owner-recovery/soak-build.json"
    fi
elif [[ $# != 2 ]]; then
    echo 'Expected preflight or full, a results directory and optionally PROJECT [owner-recovery-preview-2].' >&2
    exit 2
fi
case ${1:-} in
    preflight)
        [[ ! -e $2 ]] || { echo 'Supply a new results directory.' >&2; exit 2; }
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
        printf '%s\n' "$project" >"$out/project"
        printf '%s\n' "$image" >"$out/application-manifest"
        (cd "$out" && sha256sum 60.json 86400.json revision project application-manifest >inputs.sha256)
        bash "$repo/tests/System/apache-strict-staging.sh" --soak "$project" "$out/60.json" "$out/preflight" "$receipt"
        touch "$out/preflight-passed"
        ;;
    full)
        [[ -f $2/preflight-passed ]] || { echo 'Run and pass preflight in this directory first.' >&2; exit 1; }
        out=$(realpath "$2")
        (cd "$out" && sha256sum -c inputs.sha256)
        [[ $(cat "$out/revision") == "$(git -C "$repo" rev-parse HEAD)" ]] || { echo 'Checkout changed after preflight.' >&2; exit 1; }
        if [[ -f $out/application-manifest && $(cat "$out/application-manifest") != "$image" ]]; then
            echo 'Candidate changed after preflight.' >&2
            exit 1
        fi
        if [[ -f $out/project ]]; then
            [[ $(cat "$out/project") == "$project" ]] || { echo 'Project changed after preflight.' >&2; exit 1; }
        elif [[ $project != ccs-system-qualification-rc2 ]]; then
            echo 'Run preflight on this project first.' >&2
            exit 1
        fi
        bash "$repo/tests/System/apache-strict-staging.sh" --soak "$project" "$out/86400.json" "$out/full" "$receipt"
        ;;
    *) echo 'Expected preflight or full, followed by a results directory.' >&2; exit 2;;
esac
