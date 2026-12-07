#!/usr/bin/env bash
# Install the token-migration review kit in a dedicated single-host staging project.
set -euo pipefail
umask 077
fail() { printf '%s\n' "$*" >&2; exit 1; }
[[ $(uname -sm) == 'Linux x86_64' ]] || fail 'This kit requires Linux x86_64.'
cd -- "${1:-$(dirname -- "$0")/..}"
[[ -f compose.backup.production.yaml && -f docker/enabled_plugins ]] || fail 'Pass the extracted CCS source directory.'
[[ ! -f database/migrations/010_wrap_usage.sql ]] || fail 'Use the matching published evaluation kit. Its images predate the signing and wrapping-key migration in this checkout.'
endpoint=${DOCKER_HOST:-$(docker context inspect --format '{{.Endpoints.docker.Host}}')}
if [[ -n ${DOCKER_CONTEXT:-} ]]; then endpoint=$(docker context inspect "$DOCKER_CONTEXT" --format '{{.Endpoints.docker.Host}}'); fi
[[ $endpoint == unix:///* ]] || fail 'Run on the staging host with a local Docker daemon.'
docker compose version
repo=ccs-rebuild-2ae550f8b3c944079697528aefc8ea71
appDigest=sha256:28ad71bbbcfe2bd44408a9c80eaab10841397b63cccf7c5eee295759d3952d0c
app=stevenhoyt/ccs@$appDigest
if ! docker image inspect "$app" >/dev/null 2>&1; then
    app=ccs-rebuild-87ca81fc56734b8c8de691587065a869@$appDigest
fi
postgres=$repo@sha256:8331cc60d461af277dc465b8cabe955fc059fed4866bc8d3873102172207dce0
rabbit=$repo@sha256:42e14221ceee0f071e31bb1341e1b0d45259e0707a66475f64b6d12443b15582
for ref in "$app" "$postgres" "$rabbit"; do
    [[ $(docker image inspect --format '{{.Os}}/{{.Architecture}} {{.Descriptor.digest}}' "$ref") == "linux/amd64 ${ref#*@}" ]] || fail 'Load the verified staging image TAR into the local image store first.'
done
state=$HOME/.ccs-auth-review-v1
[[ -d $state ]] || mkdir -m 700 -- "$state"
[[ ! -L $state && $(stat -c '%u:%a' -- "$state") == "$(id -u):700" ]] || fail 'The staging directory must be owned by this account and mode 0700.'
exec 9>"$state/install.lock"
flock -n 9 || fail 'Another staging install is running.'
project=ccs-auth-review-v1
dir=$state/secrets
volumes=$(docker volume ls -q --filter "label=com.docker.compose.project=$project")
containers=$(docker ps -aq --filter "label=com.docker.compose.project=$project")
if [[ ! -d $dir ]]; then
    [[ -z $volumes && -z $containers ]] || fail 'Existing staging resources require their original protected files.'
    scratch=$(mktemp -d "$state/new.XXXXXXXX")
    docker run --pull never --rm --network none --user "$(id -u):$(id -g)" -v "$scratch:/fixture" "$app" php bin/backup.php recipient:init /fixture/recipient >/dev/null
    for name in postgres runtime backup broker restore; do openssl rand -hex 32 >"$scratch/$name-password"; done
    # Compose file-backed secrets are bind mounts. Service UIDs differ. The 0700
    # parent restricts host access and each service receives only its named files.
    chmod 0444 "$scratch"/*-password "$scratch/recipient/private" "$scratch/recipient/public"
    mv -T -- "$scratch" "$dir"
fi
for d in "$dir" "$dir/recipient"; do
    [[ ! -L $d && $(stat -c '%u:%a' -- "$d") == "$(id -u):700" ]] || fail 'Invalid staging custody directory.'
done
for path in "$dir"/{postgres,runtime,backup,broker,restore}-password "$dir"/recipient/{public,private}; do
    [[ -f $path && -s $path && ! -L $path && $(stat -c '%u:%a:%h' -- "$path") == "$(id -u):444:1" ]] || fail 'Restore the original protected staging files.'
done
if [[ -f $state/installed || -n $volumes || -n $containers ]]; then
    for required in postgres keys; do
        grep -Fxq "${project}_$required" <<<"$volumes" || fail 'Existing staging project has missing persistent volumes.'
    done
fi
export CCS_DB_SECRET_PATH="$dir/postgres-password" CCS_RUNTIME_SECRET_PATH="$dir/runtime-password"
export CCS_BACKUP_SECRET_PATH="$dir/backup-password" CCS_BROKER_SECRET_PATH="$dir/broker-password"
export CCS_RESTORE_SECRET_PATH="$dir/restore-password" CCS_RECIPIENT_DIR="$dir/recipient" CCS_FPM_PORT=19000
# This disposable baseline uses local backups and synthetic data.
export CCS_S3_ENDPOINT='' CCS_S3_BUCKET='' CCS_S3_ACCESS_KEY='' CCS_S3_SECRET_KEY=''
overlay=$state/images.yaml
{
    printf 'services:\n'
    for service in init api worker dispatcher notifier maintenance backup verifier postgres restore-db rabbitmq; do
        case $service in postgres|restore-db) ref=$postgres;; rabbitmq) ref=$rabbit;; *) ref=$app;; esac
        printf '  %s:\n    image: "%s"\n    pull_policy: never\n' "$service" "$ref"
    done
} >"$overlay"
compose=(docker compose --env-file /dev/null -p "$project" -f compose.yaml -f compose.production.yaml -f compose.backup.yaml -f compose.backup.production.yaml -f "$overlay" --profile backup)
"${compose[@]}" up -d --no-build --pull never --wait --wait-timeout 180
[[ $("${compose[@]}" port api 9000) == 127.0.0.1:19000 ]] || fail 'Unexpected staging FastCGI binding.'
printf '%s\n' "$app" >"$state/installed"
printf '%s\n' 'Staging FastCGI is ready on 127.0.0.1:19000. Configure the existing local HTTPS proxy.'
