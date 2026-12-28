#!/usr/bin/env bash
# Run on the dedicated Ubuntu staging host while its loopback-only strict Apache listener is available.
finishCollection() {
    local workloadExit continuity reconciled summaryPassed=false passed=false
    workloadExit=$(docker inspect -f '{{.State.ExitCode}}' "$name") || return 1
    [[ $workloadExit =~ ^(0|[1-9][0-9]*)$ ]] || return 1
    continuity=false
    if docker inspect --format '{{.Name}} {{.Image}} {{if .State.Running}}{{.State.StartedAt}}{{else}}{{.State.Status}}{{end}}' "${ids[@]}" >"$out/services-after.txt" &&
        cmp "$out/services.txt" "$out/services-after.txt"; then
        continuity=true
    fi
    reconciled=false
    if [[ -s "$out/workload/summary.json" ]] &&
        summaryPassed=$(docker run --rm --pull never --network none --read-only --user "$(id -u):$(id -g)" -v "$out:/evidence:ro" "$image" php -r '
        $rows=file("/evidence/database.jsonl",FILE_IGNORE_NEW_LINES);
        if (count($rows)<2) {exit(1);}
        $first=json_decode(reset($rows),true,flags:JSON_THROW_ON_ERROR);
        $last=json_decode(end($rows),true,flags:JSON_THROW_ON_ERROR);
        $work=json_decode(file_get_contents("/evidence/workload/summary.json"),true,flags:JSON_THROW_ON_ERROR);
        $p=json_decode(file_get_contents("/evidence/policy.json"),true,flags:JSON_THROW_ON_ERROR);
        foreach ([$first,$last] as $sample) {
            foreach (["operations","versions","outbox"] as $field) {
                if (!is_int($sample[$field] ?? null) || $sample[$field]<0) {exit(1);}
            }
        }
        foreach (["accepted","committed"] as $field) {
            if (!is_int($work["counts"][$field] ?? null) || $work["counts"][$field]<0) {exit(1);}
        }
        if (!is_bool($work["passedWorkload"] ?? null) || !is_int($p["clients"] ?? null) || $p["clients"]<1 ||
            ($work["policySha256"] ?? null)!==hash_file("sha256","/evidence/policy.json") ||
            $first["outbox"]!==0 || $last["outbox"]!==0 ||
            $last["operations"]-$first["operations"]!==$p["clients"]+$work["counts"]["accepted"] ||
            $last["versions"]-$first["versions"]!==$p["clients"]+$work["counts"]["committed"]) {
            fwrite(STDERR,"Staging database reconciliation failed.\n");exit(1);
        }
        echo $work["passedWorkload"] && $work["counts"]["accepted"] === $work["counts"]["committed"] ? "true" : "false";
    '); then
        reconciled=true
    fi
    if [[ $workloadExit == 0 && $summaryPassed == true && $continuity == true && $reconciled == true ]]; then
        passed=true
    fi
    printf '{"workloadExitCode":%d,"serviceContinuity":%s,"databaseReconciled":%s,"passedCollection":%s}\n' \
        "$workloadExit" "$continuity" "$reconciled" "$passed" | tee "$out/collector.json"
    [[ $passed == true ]] || return 1
    echo "Workload and telemetry saved under $out. Review resource trends and recovery evidence before signing."
}
[[ ${BASH_SOURCE[0]} == "$0" ]] || return 0
set -euo pipefail
umask 077
if [[ ( $# != 4 && $# != 5 ) || ! $1 =~ ^ccs-(test|system|auth-review)-[a-z0-9-]+$ ]]; then
    echo 'Expected disposable Compose project, policy.json, trust directory, new output directory and optional repeat-build receipt.' >&2; exit 2
fi
project=$1
policy=$(realpath "$2")
if [[ $project == ccs-system-qualification-rc2 ]]; then
    exec 9>/var/lib/ccs-qualification-rc2/operator.lock
    flock -n 9 || { echo 'Another qualification operation is active.' >&2; exit 1; }
fi
trust=$(realpath "$3")
out=$(realpath -m "$4")
repo=$(realpath "$(dirname "$0")/../..")
[[ -s "$policy" && ! -e "$out" ]]
for f in ca.crt current.crl leaf-public.pem; do [[ -s "$trust/$f" && ! -L "$trust/$f" ]]; done
mapfile -t ids < <(docker ps --filter "label=com.docker.compose.project=$project" -q)
(( ${#ids[@]} >= 3 )) || { echo 'Staging project is unavailable.' >&2; exit 1; }
oneService() {
    local list
    mapfile -t list < <(docker ps --filter "label=com.docker.compose.project=$project" --filter "label=com.docker.compose.service=$1" -q)
    (( ${#list[@]} == 1 )) || { echo "Expected a single $1 in staging." >&2; return 1; }
    printf '%s\n' "${list[0]}"
}
api=$(oneService api)
image=$(docker inspect -f '{{.Image}}' "$api")
worker=$(oneService worker)
[[ $(docker inspect -f '{{.Image}}' "$worker") == "$image" ]]
receipt=$(realpath "${5:-$repo/docs/qualification/hardening/repeat-build.json}")
mkdir -m 700 "$out"
cp -- "$receipt" "$out/repeat-build.json"
for role in api worker dispatcher notifier maintenance postgres rabbitmq; do
    id=$(oneService "$role")
    case $role in postgres|rabbitmq) imageRole=$role;; *) imageRole=app;; esac
    actual=$(docker inspect -f '{{.ImageManifestDescriptor.digest}}' "$id")
    expected=$(docker run --rm -i --pull never --network none --read-only "$image" php -r '
        $entry=json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR)["images"][$argv[1]];
        if (($entry["matched"] ?? null) !== true || count($entry["manifests"] ?? []) !== 2 ||
            !preg_match("/^sha256:[a-f0-9]{64}$/D", $entry["manifests"][0]) ||
            $entry["manifests"][0] !== $entry["manifests"][1]) {exit(1);}
        echo $entry["manifests"][0];
    ' -- "$imageRole" <"$out/repeat-build.json")
    [[ $actual == "$expected" ]] || { echo "Wrong candidate image on $role." >&2; exit 1; }
done
mkdir -m 700 "$out/trust" "$out/workload"
callerUid=${SUDO_UID:-$(id -u)}
callerGid=${SUDO_GID:-$(id -g)}
for f in ca.crt current.crl leaf-public.pem; do cp -- "$trust/$f" "$out/trust/$f"; done
cp -- "$policy" "$out/policy.json"
chown "$callerUid:$callerGid" "$out/workload" "$out/policy.json" "$out/trust" "$out/trust/"*
digest=$(docker inspect -f '{{.ImageManifestDescriptor.digest}}' "$api")
docker run --rm -i --pull never --network none --read-only "$image" php -r '
    $p=json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR);
    exit(preg_match("/^sha256:[0-9a-f]{64}$/D",$argv[1]) && ($p["image"] ?? null) === $argv[1] ? 0 : 1);
' -- "$digest" <"$out/policy.json"
docker inspect --format '{{.Name}} {{.Image}} {{.State.StartedAt}}' "${ids[@]}" >"$out/services.txt"
uname -sm >"$out/platform.txt"
docker info --format 'daemon={{.ServerVersion}} os={{.OSType}} arch={{.Architecture}} cpus={{.NCPU}} memoryBytes={{.MemTotal}} storageDriver={{.Driver}}' >>"$out/platform.txt"
docker compose version >>"$out/platform.txt"
docker inspect --format '{{.Name}} {{.ImageManifestDescriptor.digest}} memoryBytes={{.HostConfig.Memory}} nanoCpus={{.HostConfig.NanoCpus}} cpuQuota={{.HostConfig.CpuQuota}} cpuPeriod={{.HostConfig.CpuPeriod}}' "${ids[@]}" >"$out/limits.txt"
sha256sum "$repo/tests/load/strict-soak.php" "$repo/tests/load/strict-soak.sh" "$repo/tests/load/database-sample.php" "$repo/tests/System/apache-strict-staging.sh" "$out/policy.json" >"$out/inputs.sha256"
dbSample() {
    docker exec -i "$api" php <"$repo/tests/load/database-sample.php"
}
if [[ $project == ccs-system-rc8-soak-* ]]; then
    sha256sum "$repo/tests/load/soak-tls-horizon.sh" >>"$out/inputs.sha256"
    bash "$repo/tests/load/soak-tls-horizon.sh" "$project" "$trust" | tee "$out/tls-horizon.txt"
fi
dbSample | tee "$out/database.jsonl"
name="$project-soak-$(date +%s)-$$"
# No Docker socket, database password, signing keys or application secrets are mounted into the caller.
docker run -d --name "$name" --pull never --network host --user "$callerUid:$callerGid" \
    --cap-drop ALL --security-opt no-new-privileges --read-only --tmpfs /tmp \
    -v "$repo/tests/load/strict-soak.php:/check.php:ro" -v "$out/trust:/trust:ro" \
    -v "$out/policy.json:/policy.json:ro" -v "$out/workload:/results" "$image" php /check.php /policy.json /results >/dev/null
cleanupCaller() {
    local status=$?
    if (( status != 0 )); then
        docker inspect -f 'running={{.State.Running}} exit={{.State.ExitCode}} oom={{.State.OOMKilled}}' "$name" >"$out/caller-state.txt" || true
        docker logs "$name" >"$out/caller.log" 2>&1 || true
        echo "Collection exited $status. Caller diagnostics saved under $out." >&2
    fi
    docker rm -f "$name" >/dev/null
}
trap cleanupCaller EXIT
while [[ $(docker inspect -f '{{.State.Running}}' "$name") == true ]]; do
    {
        date -u +%FT%TZ
        docker stats --no-stream --format '{{.Name}} {{.CPUPerc}} {{.MemUsage}} {{.BlockIO}} {{.PIDs}}' "${ids[@]}"
    } | tee -a "$out/resources.txt"
    dbSample | tee -a "$out/database.jsonl"
    for progress in "$out"/workload/progress-[0-9]*; do
        [[ $progress == *.tmp || ! -f $progress ]] || cat "$progress"
    done
    for ((tick=0; tick<12; tick++)); do
        [[ $(docker inspect -f '{{.State.Running}}' "$name") == true ]] || break
        sleep 5
    done
done
dbSample | tee -a "$out/database.jsonl"
docker logs "$name"
finishCollection
