#!/usr/bin/env bash
# Ubuntu/amd64. All state and credentials are disposable synthetic staging fixtures.
set -euo pipefail
umask 077
fail() { printf '%s\n' "$*" >&2; exit 1; }
repo=$(realpath "$(dirname "$0")/..")
cd "$repo"
case ${1:-} in prepare|capture|restore|fence) ;; *) fail 'Expected prepare, capture, fence or restore.';; esac
[[ $EUID == 0 && $(uname -sm) == 'Linux x86_64' ]] || fail 'Run with sudo -H on Ubuntu amd64.'
[[ $(docker context inspect --format '{{.Endpoints.docker.Host}}') == unix:///* && -z ${DOCKER_HOST:-} ]] || fail 'Use the local Unix Docker socket.'
state=/var/lib/ccs-qualification-rc2
project=ccs-system-qualification-rc2
[[ ! -L $state ]] || fail 'Invalid staging state path.'
if [[ ! -d $state ]]; then mkdir -m 700 "$state"; fi
[[ $(stat -c '%u:%a' "$state") == 0:700 ]] || fail 'Staging state must be root-owned mode 0700.'
exec 9>"$state/operator.lock"
flock -n 9 || fail 'Another qualification operation is active.'
digest=sha256:43b8f61e26cc7da0e4909eba2c2590d6df4f87786be30ec205db985517571af7
app=stevenhoyt/ccs@$digest
if ! docker image inspect "$app" >/dev/null 2>&1; then docker pull "$app"; fi
checkImage() {
    [[ $(docker image inspect -f '{{.Os}}/{{.Architecture}} {{.Descriptor.digest}}' "$1") == "linux/amd64 $2" ]] || fail "Image manifest mismatch for $1. Load the exact evaluation service images."
}
checkImage "$app" "$digest"
value() {
    docker run --rm -i --pull never --network none "$app" php -r '
        $v=json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR);
        foreach(array_slice($argv,1) as $key){$v=$v[$key];}
        if(!is_string($v)){exit(1);} echo $v;
    ' -- "$@"
}
receipt=docs/qualification/hardening/repeat-build.json
serviceImage() {
    local role=$1 ref hash base
    ref=$(value images "$role" localImage <"$receipt")
    hash=$(value images "$role" manifests 0 <"$receipt")
    if ! docker image inspect "$ref" >/dev/null 2>&1; then
        base=$(docker compose --env-file /dev/null -f compose.yaml config --format json | value services "$role" build args SERVICE_BASE)
        [[ $base =~ @sha256:[0-9a-f]{64}$ ]] || fail 'Missing pinned service base.'
        docker buildx build --platform linux/amd64 --provenance=false --build-arg SOURCE_DATE_EPOCH=0 \
            --output "type=docker,oci-mediatypes=true,name=$ref,rewrite-timestamp=true" --build-arg "SERVICE_BASE=$base" \
            --target "$role" -f docker/service.Dockerfile docker >&2
    fi
    checkImage "$ref" "$hash"
    printf '%s\n' "$ref"
}
pg=$(serviceImage postgres)
dir=$state/secrets
snapshot=$state/archive
trust=$state/trust
escrow=$state/recipient
if [[ $1 == restore ]]; then
    [[ $# == 4 ]] || fail 'Supply archive, independent trust and recipient escrow directories.'
    snapshot=$(realpath "$2"); trust=$(realpath "$3"); escrow=$(realpath "$4")
    [[ -s $trust/backup.json && -s $trust/backup.crt && -s $escrow/private && -s $snapshot/access.sealed ]] || fail 'Missing recovery custody inputs.'
    id=$(value artifact <"$trust/backup.json")
    [[ $id =~ ^[0-9]{8}T[0-9]{6}Z-[0-9a-f-]{36}$ && -d $snapshot/$id ]] || fail 'Missing authorized archive.'
    started=$(date -u +%FT%TZ)
    run=$project-restore-$(openssl rand -hex 8)
    work=$(mktemp -d "$state/restore.XXXXXXXX")
    openssl rand -hex 32 >"$work/password"
    chmod 0444 "$work/password"
    docker network create --internal "$run" >/dev/null
    cleanup() {
        docker rm -f "$run" >/dev/null 2>&1 || true
        docker network rm "$run" >/dev/null 2>&1 || true
        rm -f -- "$work/password"
    }
    trap cleanup EXIT
    docker run -d --pull never --name "$run" --network "$run" --network-alias restore-db \
        --tmpfs /var/lib/postgresql/data:uid=70,gid=70,mode=0700 \
        -v "$work/password:/password:ro" -e POSTGRES_DB=ccs_restore_verify -e POSTGRES_USER=ccs \
        -e POSTGRES_PASSWORD_FILE=/password "$pg" >/dev/null
    for ((i=0;i<60;i++)); do docker exec "$run" pg_isready -qh 127.0.0.1 -U ccs && break; sleep 1; done
    docker exec "$run" pg_isready -qh 127.0.0.1 -U ccs
    docker run --rm -i --pull never --network "$run" --read-only --cap-drop ALL \
        --tmpfs /tmp --tmpfs /restore:uid=10001,gid=10001,mode=0700 \
        -v "$snapshot:/backups:ro" -v "$trust/backup.crt:/cert:ro" -v "$trust/backup.json:/checkpoint:ro" \
        -v "$escrow/private:/recipient:ro" -v "$work/password:/password:ro" -v "$repo/tests:/app/tests:ro" \
        -e CCS_BACKUP_SCOPE=qualification-rc2 -e CCS_BACKUP_CERT_FILE=/cert -e CCS_BACKUP_CHECKPOINT_FILE=/checkpoint \
        -e CCS_BACKUP_PRIVATE_FILE=/recipient -e CCS_RESTORE_ISOLATED=1 -e CCS_KEY_DIR=/restore/keys \
        -e PGHOST=restore-db -e PGUSER=ccs -e PGDATABASE=ccs_restore_verify -e PGPASSWORD_FILE=/password \
        -e 'CCS_DSN=pgsql:host=restore-db;dbname=ccs_restore_verify' -e CCS_DB_USER=ccs -e CCS_DB_PASSWORD_FILE=/password \
        "$app" php tests/Recovery/restored-access.php verify "$id" <"$snapshot/access.sealed" | tee "$work/result.json"
    generations=$(docker exec "$run" psql -XAt -v ON_ERROR_STOP=1 -U ccs -d ccs_restore_verify -c \
        'SELECT count(*) FILTER (WHERE NOT retired),count(*) FILTER (WHERE retired) FROM ccs.wrap_usage')
    [[ $generations =~ ^1\|[1-9][0-9]*$ ]] || fail 'Fresh wrapping generation or retired historical budget missing.'
    printf '%s\n' "$started" "$(date -u +%FT%TZ)" >"$work/restore-window.utc"
    printf '%s\n' "$digest" >"$work/application-digest"
    git rev-parse HEAD >"$work/source-revision"
    echo "Restore evidence: $work/result.json"
    exit 0
fi
[[ $# == 1 ]] || fail 'Unexpected arguments.'
rabbit=$(serviceImage rabbitmq)
export CCS_FPM_PORT=0 CCS_DB_SECRET_PATH="$dir/admin" CCS_RUNTIME_SECRET_PATH="$dir/runtime"
export CCS_BACKUP_SECRET_PATH="$dir/backup" CCS_BROKER_SECRET_PATH="$dir/broker"
stack=(docker compose --env-file /dev/null -p "$project" -f compose.yaml -f deploy/compose.production.yaml -f "$state/images.yaml")
if [[ $1 == prepare ]]; then
    if [[ ! -e $dir ]]; then
        [[ -z $(docker volume ls -q --filter "label=com.docker.compose.project=$project") &&
           -z $(docker ps -aq --filter "label=com.docker.compose.project=$project") ]] || fail 'Existing project requires original secrets.'
        scratch=$(mktemp -d "$state/provision.XXXXXXXX")
        for n in admin runtime backup broker; do openssl rand -hex 32 >"$scratch/$n"; chmod 0444 "$scratch/$n"; done
        mv -T "$scratch" "$dir"
    fi
    [[ ! -e $state/fenced ]] || fail 'This fixture has been fenced. Preserve it for recovery.'
    {
        printf 'services:\n'
        for role in init api worker notifier dispatcher maintenance postgres rabbitmq; do
            case $role in postgres) image=$pg;; rabbitmq) image=$rabbit;; *) image=$app;; esac
            printf '  %s:\n    image: "%s"\n    pull_policy: never\n' "$role" "$image"
        done
    } >"$state/images.yaml"
    "${stack[@]}" up --no-build --pull never -d --wait --wait-timeout 180
    "${stack[@]}" port api 9000
    exit 0
fi
[[ -s $state/images.yaml && -d $dir ]] || fail 'Prepare the disposable project first.'
if [[ $1 == fence ]]; then
    [[ -s $trust/backup.json ]] || fail 'Capture and escrow the archive first.'
    "${stack[@]}" down
    date -u +%FT%TZ >"$state/fenced"
    echo 'Disposable source stopped and removed. Named volumes retained.'
    exit 0
fi
[[ ! -e $snapshot && ! -e $trust && ! -e $escrow && ! -e $state/fenced ]] || fail 'Capture requires a fresh fixture. Preserve existing evidence.'
api=$("${stack[@]}" ps -q api)
[[ -n $api && $(docker inspect -f '{{.ImageManifestDescriptor.digest}}' "$api") == "$digest" ]] || fail 'Wrong source image.'
mkdir -m 700 "$snapshot" "$trust"
# The image runs as uid 10001. The root-only parent protects synthetic recovery files from other host users.
chown 10001:10001 "$snapshot" "$trust"
keyScratch=$(mktemp -d "$state/recipient-setup.XXXXXXXX")
chown 10001:10001 "$keyScratch"
docker run --rm --pull never --network none --cap-drop ALL -v "$keyScratch:/fixture" "$app" php bin/backup.php recipient:init /fixture/recipient
mv -T "$keyScratch/recipient" "$escrow"
rmdir "$keyScratch"
openssl req -new -x509 -newkey ML-DSA-65 -noenc -days 7 -subj /CN=CCS-Qualification-Backup \
    -addext keyUsage=critical,digitalSignature -keyout "$dir/writer.key" -out "$trust/backup.crt"
chmod 0444 "$escrow/private" "$escrow/public" "$trust/backup.crt" "$dir/writer.key"
"${stack[@]}" stop worker dispatcher notifier maintenance
trap '"${stack[@]}" start worker dispatcher notifier maintenance >/dev/null' EXIT
"${stack[@]}" run --rm -T --no-deps -e CCS_FAULT_FIXTURE=disposable -v "$repo/tests:/app/tests:ro" api \
    php tests/Recovery/restored-access.php seed >"$snapshot/access.sealed"
date -u +%FT%TZ >"$state/seed-completed.utc"
git rev-parse HEAD >"$state/source-revision"
docker run --rm --pull never --network "${project}_default" --tmpfs /tmp \
    -v "${project}_keys:/run/ccs:ro" -v "$snapshot:/backups" -v "$dir/backup:/password:ro" \
    -v "$dir/writer.key:/signer:ro" -v "$trust/backup.crt:/cert:ro" -v "$escrow/public:/recipient:ro" \
    -e PGHOST=postgres -e PGDATABASE=ccs -e PGUSER=ccs_backup -e PGPASSWORD_FILE=/password \
    -e CCS_BACKUP_SCOPE=qualification-rc2 -e CCS_BACKUP_CERT_FILE=/cert -e CCS_BACKUP_SIGNER_FILE=/signer \
    -e CCS_BACKUP_PUBLIC_FILE=/recipient "$app" php bin/backup.php create >"$state/capture.json"
id=$(value backupId <"$state/capture.json")
docker run --rm --pull never --network none -v "$snapshot:/archives:ro" -v "$trust:/trust" "$app" \
    php bin/artifact.php enroll backup qualification-rc2 "/archives/$id" /trust/backup.crt /trust/backup.json
echo "Captured synthetic backup. Archive: $snapshot  Trust: $trust  Recipient: $escrow"
