#!/usr/bin/env bash
# Run from the unpacked diagnostic kit as the Ubuntu staging operator.
set -euo pipefail
umask 077
repo=${1:?Supply the existing rc.2 staging checkout}
case $# in
    1) mode=preflight ;;
    3) [[ $2 == --full-after ]] || exit 2; mode=full; prior=$(realpath "$3") ;;
    *) echo 'Expected CHECKOUT [--full-after PASSED_PREFLIGHT_DIRECTORY].' >&2; exit 2 ;;
esac
project=ccs-system-qualification-rc2
state=/var/lib/ccs-qualification-rc2
base=sha256:43b8f61e26cc7da0e4909eba2c2590d6df4f87786be30ec205db985517571af7
image=ccs-notifier-review:b-e945ef20
digest=sha256:979cdd825177db00fd8c5e07c5043366f426b73c0704acbad67531e1364e9480
kit=$(realpath "$(dirname "$0")/../..")
repo=$(realpath "$repo")
roles=(api worker dispatcher maintenance notifier)
[[ $EUID != 0 && $(git -C "$repo" rev-parse HEAD) == a8d7682dd252edbb438bdf07f96329f628635481 ]]
git -C "$repo" diff --quiet HEAD -- compose.yaml deploy/compose.production.yaml
[[ $(sudo docker context inspect --format '{{.Endpoints.docker.Host}}') == unix:///* ]]
sudo test -f "$state/images.yaml"
if sudo test -e "$state/fenced"; then echo 'Staging is fenced.' >&2; exit 1; fi
checkRoles() {
    local expected=$1 role id
    for role in "${roles[@]}"; do
        id=$(sudo docker ps -q --filter "label=com.docker.compose.project=$project" --filter "label=com.docker.compose.service=$role")
        [[ $id =~ ^[0-9a-f]{12}$ && $(sudo docker inspect -f '{{.ImageManifestDescriptor.digest}}' "$id") == "$expected" ]] || return 1
    done
}
checkRoles "$base" || { echo 'Expected five running rc.2 staging services.' >&2; exit 1; }
sudo docker load -i "$kit/image.tar"
[[ $(sudo docker image inspect -f '{{.Os}}/{{.Architecture}} {{.Descriptor.digest}}' "$image") == "linux/amd64 $digest" ]]
run=$(mktemp -d "$HOME/ccs-startup-$mode.XXXXXXXX")
echo "Results: $run"
policy="$kit/policy.json"
if [[ $mode == full ]]; then
    # Compare against the actual workload and collector used in the accepted run.
    expected=37f3c3cdd8c1f9370477a33fcd095939022b4cfcc449c44815b860c6993f9dd1
    printf '%s  %s\n' "$expected" "$policy" | sha256sum -c -
    sudo cmp "$policy" "$prior/policy.json"
    sudo cmp "$prior/services.txt" "$prior/services-after.txt"
    sudo cmp "$kit/docs/qualification/hardening/repeat-build.json" "$prior/repeat-build.json"
    sudo cut -d' ' -f1 "$prior/inputs.sha256" >"$run/preflight-hashes"
    sha256sum "$kit/tests/load/strict-soak.php" "$kit/tests/load/strict-soak.sh" "$kit/tests/load/database-sample.php" \
        "$kit/tests/System/apache-strict-staging.sh" "$policy" | cut -d' ' -f1 | cmp "$run/preflight-hashes" -
    # Recheck the previous workload and authoritative count reconciliation before switching services.
    sudo docker run --rm --pull never --network none --read-only --user 0:0 \
        -v "$prior:/prior:ro" "$image" php -r '
        $read = static fn($path) => json_decode(file_get_contents("/prior/$path"),true,flags:JSON_THROW_ON_ERROR);
        $s = $read("workload/summary.json");
        $collection = $read("collector.json");
        $p = $read("policy.json");
        $rows = file("/prior/database.jsonl", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $first = json_decode(reset($rows),true,flags:JSON_THROW_ON_ERROR);
        $last = json_decode(end($rows),true,flags:JSON_THROW_ON_ERROR);
        $writes = $s["counts"]["committed"];
        if (($collection["passedCollection"] ?? null) !== true || $s["kind"] !== "preflight" ||
            $s["passedWorkload"] !== true || $s["policySha256"] !== $argv[1] ||
            $p["image"] !== $argv[2] || $p["seconds"] !== 60 || !is_int($writes) || $writes <= 0 ||
            $writes !== $s["counts"]["accepted"] || $first["outbox"] !== 0 || $last["outbox"] !== 0 ||
            $last["operations"]-$first["operations"] !== $writes+$p["clients"] ||
            $last["versions"]-$first["versions"] !== $writes+$p["clients"]) {
            fwrite(STDERR,"Prior preflight evidence does not match.\n"); exit(1);
        }
        $p["seconds"] = 86400;
        echo json_encode($p, JSON_THROW_ON_ERROR), PHP_EOL;
    ' -- "$expected" "$digest" >"$run/policy.json"
    policy="$run/policy.json"
    printf '%s\n' "$prior" >"$run/preflight-source"
    sha256sum "$policy"
fi
{
    echo 'services:'
    for role in "${roles[@]}"; do printf '  %s:\n    image: "%s"\n' "$role" "$image"; done
} >"$run/override.yaml"
composeUp() {
    sudo flock -n "$state/operator.lock" env CCS_FPM_PORT=0 CCS_DB_SECRET_PATH="$state/secrets/admin" \
        CCS_RUNTIME_SECRET_PATH="$state/secrets/runtime" CCS_BACKUP_SECRET_PATH="$state/secrets/backup" \
        CCS_BROKER_SECRET_PATH="$state/secrets/broker" docker compose --env-file /dev/null -p "$project" \
        -f "$repo/compose.yaml" -f "$repo/deploy/compose.production.yaml" -f "$state/images.yaml" "$@" \
        up --no-build --pull never --no-deps -d --wait --wait-timeout 180 "${roles[@]}"
}
restore() {
    local result=$?
    trap - EXIT
    if composeUp && checkRoles "$base"; then echo 'Verified the original five rc.2 staging images after the comparison.'
    else echo "Restoring staging failed. From $repo run sudo -H bash scripts/ubuntu-qualification.sh prepare." >&2; exit 1; fi
    exit "$result"
}
trap restore EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
composeUp -f "$run/override.yaml"
checkRoles "$digest"
bash "$kit/tests/System/apache-strict-staging.sh" --soak "$project" "$policy" "$run/$mode"
