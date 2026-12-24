#!/usr/bin/env bash
# Run on each Ubuntu staging machine inside its own certificate-only disposable Compose installation.
set -euo pipefail
umask 077
fail() { echo "$*" >&2; exit 1; }
[[ $# == 1 && -n ${COMPOSE_FILE:-} && ${COMPOSE_PROJECT_NAME:-} =~ ^ccs-test-tier1-[a-z0-9-]+$ ]] ||
    fail 'Set COMPOSE_FILE and the dedicated ccs-test-tier1-* Compose project.'
[[ -d ${CCS_DRILL_DIR:-} && ! -L $CCS_DRILL_DIR ]] || fail 'Supply a private staging evidence directory.'
dir=$(realpath "$CCS_DRILL_DIR")
[[ $(stat -c '%u:%a' "$dir") == "$(id -u):700" ]] || fail 'Evidence directory must be owned by the operator and mode 0700.'
repo=$(realpath "$(dirname "$0")/../..")
stack=(docker compose --project-name "$COMPOSE_PROJECT_NAME" --profile backup)
run=(run --no-deps --rm -T --pull never)
[[ -z ${DOCKER_HOST:-} && $(docker context inspect --format '{{.Endpoints.docker.Host}}') == unix:///* ]] || fail 'Use the local staging daemon.'
[[ ${CCS_DRILL_APP_DIGEST:-} =~ ^sha256:[0-9a-f]{64}$ ]] || fail 'Supply the qualified application manifest digest.'
for service in api backup verifier; do
    ref=$("${stack[@]}" config --format json | php -r '$s=json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR)["services"][$argv[1]]; if ($s["environment"]["CCS_DB_AUTH"]!=="certificate") exit(1); echo $s["image"];' "$service")
    [[ $(docker image inspect --format '{{.Descriptor.digest}}' "$ref") == "$CCS_DRILL_APP_DIGEST" ]] || fail "Wrong $service image."
done
app() {
    "${stack[@]}" "${run[@]}" -e CCS_FAULT_FIXTURE=disposable -e PGHOST=postgres \
        -v "$repo/tests:/app/tests:ro" api php tests/Recovery/restored-access.php "$@"
}
capture() {
    "${stack[@]}" "${run[@]}" backup php bin/backup.php create --local-only
}
exec 9>"$dir/stage.lock"
flock -n 9 || fail 'Another stage is active.'
case $1 in
    identity)
        sha256sum </etc/machine-id
        docker info --format '{{.ID}}' | sha256sum
        git -C "$repo" rev-parse HEAD
        ;;
    seed)
        [[ ! -e $dir/original.sealed && ! -e $dir/backup-before.json ]] || fail 'Use a fresh source evidence directory.'
        "${stack[@]}" stop dispatcher worker notifier maintenance backup verifier
        app seed-deferred >"$dir/original.sealed"
        capture >"$dir/backup-before.json"
        ;;
    advance)
        [[ -s $dir/original.sealed && ! -e $dir/current.sealed ]] || fail 'Supply the original sealed source fixture.'
        app change-owner <"$dir/original.sealed" >"$dir/current.sealed"
        "${stack[@]}" "${run[@]}" -e 'CCS_DSN=pgsql:host=postgres;dbname=ccs' -e CCS_DB_USER=ccs_backup backup php bin/recovery-witness.php capture >"$dir/witness.json"
        capture >"$dir/backup-after.json"
        id=$(php -r 'echo json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR)["backupId"];' "$dir/backup-after.json")
        [[ $id =~ ^[0-9]{8}T[0-9]{6}Z-[0-9a-f-]{36}$ ]] || fail 'Invalid backup identifier.'
        "${stack[@]}" "${run[@]}" backup tar -C /backups -cf - "$id" >"$dir/signed-archive.tar"
        ;;
    fence)
        [[ -s $dir/backup-after.json && -s $dir/witness.json ]] || fail 'Recovery preparations incomplete.'
        "${stack[@]}" stop
        [[ -z $(docker ps -q --filter "label=com.docker.compose.project=$COMPOSE_PROJECT_NAME") ]] || fail 'Source still has running containers.'
        ;;
    restore)
        [[ -s $dir/current.sealed && -s $dir/witness.json && -s $dir/backup-after.json ]] || fail 'Missing independently transferred fixture inputs.'
        [[ ${CCS_DRILL_ARCHIVES:-} == /* && -d $CCS_DRILL_ARCHIVES ]] || fail 'Supply the absolute incoming archive directory.'
        [[ -z $(docker ps -q --filter "label=com.docker.compose.project=$COMPOSE_PROJECT_NAME" --filter label=com.docker.compose.service=api) ]] || fail 'Fence target ingress before restore.'
        id=$("${stack[@]}" "${run[@]}" verifier php -r '$r=json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR); echo $r["backupId"];' <"$dir/backup-after.json")
        [[ $id =~ ^[0-9]{8}T[0-9]{6}Z-[0-9a-f-]{36}$ && -d $CCS_DRILL_ARCHIVES/$id ]] || fail 'Expected a signed archive.'
        # The independently provisioned verifier supplies the trusted signer, checkpoint and private recipient.
        # The private parent is mode 0700. The verifier must be able to read this individual bind mount.
        chmod 0444 "$dir/witness.json"
        "${stack[@]}" up -d --no-build --wait restore-db
        "${stack[@]}" "${run[@]}" verifier createdb ccs_restore_verify
        "${stack[@]}" "${run[@]}" -v "$repo/tests:/app/tests:ro" -v "$CCS_DRILL_ARCHIVES:/backups:ro" \
            -v "$dir/witness.json:/run/ccs-tier1-witness:ro" -e CCS_RECOVERY_WITNESS_FILE=/run/ccs-tier1-witness \
            -e PGDATABASE=ccs_restore_verify -e 'CCS_DSN=pgsql:host=restore-db;dbname=ccs_restore_verify' \
            -e CCS_KEY_DIR=/tmp/drill-keys verifier php tests/Recovery/restored-access.php verify "$id" --tier1 \
            <"$dir/current.sealed" >"$dir/isolated-restore.json"
        ;;
    *) fail 'Use identity, seed, advance, fence or restore.' ;;
esac
