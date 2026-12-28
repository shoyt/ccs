#!/usr/bin/env bash
# Prepare only the empty database and broker for an isolated, warm-target promotion drill.
set -euo pipefail
umask 077
[[ $# == 2 && $1 =~ ^(ccs-test-tier1-|ccs-system-rc8-soak-)[a-z0-9-]+$ ]] || {
    echo 'Supply a fresh drill or ccs-system-rc8-soak-* project and a new private work directory.' >&2; exit 2;
}
project=$1
repo=$(cd "$(dirname "$0")/../.." && pwd -P)
mkdir -m 700 -- "$2"
work=$(cd "$2" && pwd -P)
[[ $work =~ ^[a-zA-Z0-9_./:-]+$ ]] || { echo 'Use a work path without spaces or shell metacharacters.' >&2; exit 2; }
app=stevenhoyt/ccs@sha256:705b6f007adf700913d0773bba16abef2864d749e1486326648dec836ddc5acb
pg=stevenhoyt/ccs@sha256:44661ac4d868156ec9b0c6a4cf1331a0906a462f4f87e7324feafa46b0db756f
broker=stevenhoyt/ccs@sha256:3caacb85918639fc1c03c8a07eafa537d084e62f569dd8bb8474a34ae4e90fc5
if command -v cygpath >/dev/null; then
    # Local Docker Desktop regression run. Compose resolves checkout-relative bind sources.
    engine=(docker)
    workpath=$(cygpath -am "$work")
    export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'
else
    [[ $EUID != 0 && $(stat -c '%u:%a' "$work") == "$(id -u):700" ]] || exit 2
    engine=(sudo -- /usr/bin/docker --host unix:///var/run/docker.sock)
    workpath=$work
fi
d() { "${engine[@]}" "$@"; }
cd "$repo"
for ref in "$app" "$pg" "$broker"; do
    d image inspect "$ref" >/dev/null 2>&1 || d pull --platform linux/amd64 "$ref"
    [[ $(d image inspect --format '{{.Os}}/{{.Architecture}} {{.Descriptor.digest}}' "$ref") == "linux/amd64 ${ref##*@}" ]]
done
# Docker binds the public policy files with their host permissions. A private
# extraction umask can make them unreadable to the services inside the mount.
policy_dir="$repo/docker"
if command -v cygpath >/dev/null; then policy_dir=$(cygpath -am "$policy_dir"); fi
for service in postgres rabbitmq; do
    case $service in
        postgres) image=$pg; files=(transport/postgres18.conf transport/main.hba transport/main.ident transport/restore.hba transport/restore.ident transport/openssl.cnf);;
        rabbitmq) image=$broker; files=(enabled_plugins transport/rabbitmq.conf transport/advanced.config transport/openssl.cnf);;
    esac
    d run --rm --pull never --network none --read-only --cap-drop ALL --user "$service" --entrypoint sh \
        --mount "type=bind,source=$policy_dir,target=/policy,readonly" "$image" -ec '
        for file do
            test -s "/policy/$file" && test -r "/policy/$file" || { echo "Unreadable service policy: $file" >&2; exit 1; }
        done' sh "${files[@]}"
done
label="label=com.docker.compose.project=$project"
[[ -z $(d ps -aq --filter "$label") && -z $(d volume ls -q --filter "$label") && -z $(d network ls -q --filter "$label") ]] || {
    echo 'Use a fresh project. Existing project resources found.' >&2; exit 1;
}
pki=()
stack_started=false
ready=false
cleanup() {
    if [[ $ready == true ]]; then return; fi
    if [[ $stack_started == true ]]; then "${stack[@]}" down --volumes >/dev/null; fi
    if (( ${#pki[@]} )); then d volume rm "${pki[@]}" >/dev/null; fi
}
trap cleanup EXIT
pkiArgs=()
if [[ $project == ccs-system-rc8-soak-* ]]; then pkiArgs=(soak); fi
for trust in db restore broker; do
    volume="$project-$trust-pki"
    if d volume inspect "$volume" >/dev/null 2>&1; then echo "Existing volume $volume" >&2; exit 1; fi
    d volume create --label "ccs.drill=$project" "$volume" >/dev/null
    pki+=("$volume")
    d run --rm -i --pull never --network none --read-only --tmpfs /tmp --user 0 \
        -v "$volume:/fixture" "$app" sh -s -- "${pkiArgs[@]}" <tests/System/service-pki.sh
done
for secret in db broker restore; do
    openssl rand -hex 32 | tr -d '\r' >"$work/$secret.password"
    chmod 0444 "$work/$secret.password"
done
cat >"$work/standby.env" <<EOF
CCS_DB_PKI_VOLUME=$project-db-pki
CCS_RESTORE_PKI_VOLUME=$project-restore-pki
CCS_BROKER_PKI_VOLUME=$project-broker-pki
CCS_DB_SECRET_PATH=$workpath/db.password
CCS_BROKER_SECRET_PATH=$workpath/broker.password
CCS_RESTORE_SECRET_PATH=$workpath/restore.password
CCS_FPM_PORT=0
EOF
{
    echo 'services:'
    for role in init api worker dispatcher notifier maintenance backup verifier postgres restore-db rabbitmq; do
        case $role in postgres|restore-db) ref=$pg;; rabbitmq) ref=$broker;; *) ref=$app;; esac
        printf '  %s:\n    image: "%s"\n    pull_policy: never\n' "$role" "$ref"
        if [[ $role == rabbitmq ]]; then
            # A cold broker and its CLI compete for the single staging CPU during boot.
            printf '    healthcheck:\n      start_period: 180s\n      start_interval: 30s\n'
        fi
    done
    # All application traffic remains private during rehearsal.
    printf 'networks:\n  default:\n    internal: true\n'
} >"$work/standby.yaml"
stack=("${engine[@]}" compose --env-file "$workpath/standby.env" -p "$project" -f compose.yaml -f deploy/compose.production.yaml
    -f deploy/compose.backup.yaml -f deploy/compose.backup.production.yaml -f deploy/compose.certificate.yaml -f "$workpath/standby.yaml" --profile backup)
"${stack[@]}" config --quiet
stack_started=true
# Serialize cold starts on the single-CPU rehearsal target. Both services
# must still be simultaneously healthy before publishing a standby receipt.
for service in postgres rabbitmq; do
    if ! "${stack[@]}" up -d --no-deps --no-build --pull never --wait --wait-timeout 300 "$service"; then
        for component in postgres rabbitmq; do
            id=$("${stack[@]}" ps --all --quiet "$component")
            [[ -n $id ]] || continue
            d inspect --format '{{json .State.Health}}' "$id" >"$work/$component-health.json"
            d inspect --format "$component status={{.State.Status}} oomKilled={{.State.OOMKilled}} exit={{.State.ExitCode}}" "$id" >&2
            d logs --tail 150 "$id" >"$work/$component-startup.log" 2>&1
        done
        echo "Standby failed while starting $service. See private diagnostics in $work." >&2
        exit 1
    fi
done
[[ $("${stack[@]}" ps --services --status running | sort) == $'postgres\nrabbitmq' ]]
for service in postgres rabbitmq; do
    id=$("${stack[@]}" ps -q "$service")
    [[ $(d inspect --format '{{.State.Health.Status}}' "$id") == healthy && -z $(d port "$id") ]]
done
# Use the initializer certificate to confirm the target database has no application schema.
if ! "${stack[@]}" run --no-deps --rm -T --pull never init sh -ec '
    for i in $(seq 1 60); do
        if PGCONNECT_TIMEOUT=2 psql -XqtA -h postgres -d ccs -U ccs -c "SELECT 1" >/dev/null 2>&1; then break; fi
        sleep 1
    done
    exec php -r "$1"
' sh '
    require "/app/bootstrap.php";
    $row=CCS\Runtime::db()->row("SELECT current_database() AS db, current_user AS role,
        to_regnamespace(?) IS NULL AS empty, system_user LIKE ? AS cert, version, client_dn
        FROM pg_stat_ssl WHERE pid=pg_backend_pid()", ["ccs","cert:%"]);
    if ($row !== ["db"=>"ccs","role"=>"ccs","empty"=>true,"cert"=>true,"version"=>"TLSv1.3","client_dn"=>"/CN=init"]) exit(1);
'; then "${stack[@]}" logs --tail 24 postgres >&2; echo 'Fenced database identity or empty-schema check failed.' >&2; exit 1; fi
printf '{"project":"%s","status":"standby","healthy":["postgres","rabbitmq"],"ingressPublished":false}\n' "$project" >"$work/.standby.tmp"
mv "$work/.standby.tmp" "$work/standby.json"
ready=true
printf 'Empty operational target ready: %s/standby.json\n' "$work"
