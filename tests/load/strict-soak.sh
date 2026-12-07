#!/usr/bin/env bash
# Run on the dedicated Ubuntu staging host while its loopback-only strict Apache listener is available.
set -euo pipefail
umask 077
if [[ $# != 4 || ! $1 =~ ^ccs-(test|system|auth-review)-[a-z0-9-]+$ ]]; then
    echo 'Expected disposable Compose project, policy.json, trust directory, new output directory.' >&2; exit 2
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
db=$(oneService postgres)
image=$(docker inspect -f '{{.Image}}' "$api")
worker=$(oneService worker)
[[ $(docker inspect -f '{{.Image}}' "$worker") == "$image" ]]
receipt="$repo/docs/qualification/hardening/repeat-build.json"
for role in api worker dispatcher notifier maintenance postgres rabbitmq; do
    id=$(oneService "$role")
    case $role in postgres|rabbitmq) imageRole=$role;; *) imageRole=app;; esac
    actual=$(docker inspect -f '{{.ImageManifestDescriptor.Digest}}' "$id")
    expected=$(docker run --rm --pull never --network none --read-only -v "$receipt:/expected:ro" "$image" php -r '
        $entry=json_decode(file_get_contents("/expected"),true,flags:JSON_THROW_ON_ERROR)["images"][$argv[1]];
        if (!$entry["matched"] || $entry["manifests"][0] !== $entry["manifests"][1]) {exit(1);}
        echo $entry["manifests"][0];
    ' -- "$imageRole")
    [[ $actual == "$expected" ]] || { echo "Wrong candidate image on $role." >&2; exit 1; }
done
mkdir -m 700 "$out"
mkdir -m 700 "$out/trust" "$out/workload"
callerUid=${SUDO_UID:-$(id -u)}
callerGid=${SUDO_GID:-$(id -g)}
for f in ca.crt current.crl leaf-public.pem; do cp -- "$trust/$f" "$out/trust/$f"; done
cp -- "$policy" "$out/policy.json"
chown "$callerUid:$callerGid" "$out/workload" "$out/policy.json" "$out/trust" "$out/trust/"*
digest=$(docker inspect -f '{{.ImageManifestDescriptor.Digest}}' "$api")
docker run --rm --pull never --network none --read-only -v "$out/policy.json:/policy:ro" "$image" php -r '
    $p=json_decode(file_get_contents("/policy"),true,flags:JSON_THROW_ON_ERROR);
    exit(preg_match("/^sha256:[0-9a-f]{64}$/D",$argv[1]) && ($p["image"] ?? null) === $argv[1] ? 0 : 1);
' -- "$digest"
docker inspect --format '{{.Name}} {{.Image}} {{.State.StartedAt}}' "${ids[@]}" >"$out/services.txt"
uname -sm >"$out/platform.txt"
docker info --format 'daemon={{.ServerVersion}} os={{.OSType}} arch={{.Architecture}} cpus={{.NCPU}} memoryBytes={{.MemTotal}} storageDriver={{.Driver}}' >>"$out/platform.txt"
docker compose version >>"$out/platform.txt"
docker inspect --format '{{.Name}} {{.ImageManifestDescriptor.Digest}} memoryBytes={{.HostConfig.Memory}} nanoCpus={{.HostConfig.NanoCpus}} cpuQuota={{.HostConfig.CpuQuota}} cpuPeriod={{.HostConfig.CpuPeriod}}' "${ids[@]}" >"$out/limits.txt"
sha256sum "$repo/tests/load/strict-soak.php" "$repo/tests/load/strict-soak.sh" "$repo/tests/System/apache-strict-staging.sh" "$out/policy.json" >"$out/inputs.sha256"
dbSample() {
    docker exec "$db" psql -XAt -v ON_ERROR_STOP=1 -U ccs -d ccs -c "
    SELECT json_build_object('time',clock_timestamp(),'connections',(SELECT count(*) FROM pg_stat_activity WHERE datname=current_database()),
    'bytes',pg_database_size(current_database()),'outbox',(SELECT count(*) FROM ccs.outbox_events),
    'oldestPendingSeconds',coalesce((SELECT extract(epoch FROM now()-min(o.accepted_at)) FROM ccs.operations o JOIN ccs.outbox_events e ON e.operation_id=o.id),0),
    'pendingCallbacks',(SELECT count(*) FROM ccs.notification_deliveries WHERE status='pending'),
    'operations',(SELECT count(*) FROM ccs.operations),'versions',(SELECT count(*) FROM ccs.configuration_versions))"
}
dbSample >"$out/database.jsonl"
name="$project-soak-$(date +%s)-$$"
# No Docker socket, database password, signing keys or application secrets are mounted into the caller.
docker run -d --name "$name" --pull never --network host --user "$callerUid:$callerGid" \
    --cap-drop ALL --security-opt no-new-privileges --read-only --tmpfs /tmp \
    -v "$repo/tests/load/strict-soak.php:/check.php:ro" -v "$out/trust:/trust:ro" \
    -v "$out/policy.json:/policy.json:ro" -v "$out/workload:/results" "$image" php /check.php /policy.json /results >/dev/null
trap 'docker rm -f "$name" >/dev/null' EXIT
while [[ $(docker inspect -f '{{.State.Running}}' "$name") == true ]]; do
    date -u +%FT%TZ >>"$out/resources.txt"
    docker stats --no-stream --format '{{.Name}} {{.CPUPerc}} {{.MemUsage}} {{.BlockIO}} {{.PIDs}}' "${ids[@]}" >>"$out/resources.txt"
    dbSample >>"$out/database.jsonl"
    for ((tick=0; tick<12; tick++)); do
        [[ $(docker inspect -f '{{.State.Running}}' "$name") == true ]] || break
        sleep 5
    done
done
dbSample >>"$out/database.jsonl"
docker logs "$name"
[[ $(docker inspect -f '{{.State.ExitCode}}' "$name") == 0 ]]
docker inspect --format '{{.Name}} {{.Image}} {{.State.StartedAt}}' "${ids[@]}" >"$out/services-after.txt"
cmp "$out/services.txt" "$out/services-after.txt"
docker run --rm --pull never --network none --read-only --user "$(id -u):$(id -g)" -v "$out:/evidence:ro" "$image" php -r '
    $rows=file("/evidence/database.jsonl",FILE_IGNORE_NEW_LINES);
    $first=json_decode(reset($rows),true,flags:JSON_THROW_ON_ERROR);
    $last=json_decode(end($rows),true,flags:JSON_THROW_ON_ERROR);
    $work=json_decode(file_get_contents("/evidence/workload/summary.json"),true,flags:JSON_THROW_ON_ERROR);
    $p=json_decode(file_get_contents("/evidence/policy.json"),true,flags:JSON_THROW_ON_ERROR);
    if ($first["outbox"]!==0 || $last["outbox"]!==0 ||
        $last["operations"]-$first["operations"]!==$p["clients"]+$work["counts"]["accepted"] ||
        $last["versions"]-$first["versions"]!==$p["clients"]+$work["counts"]["committed"]) {
        fwrite(STDERR,"Staging database reconciliation failed.\\n");exit(1);
    }
'
echo "Workload and telemetry saved under $out. Review resource trends and recovery evidence before signing."
