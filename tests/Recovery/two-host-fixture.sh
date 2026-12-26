#!/usr/bin/env bash
# Synthetic PostgreSQL 18.7 fixture. Transfer only the protected exchange directory.
set -euo pipefail
umask 077
[[ $# == 3 && $2 =~ ^ccs-test-tier1-[a-z0-9-]+$ && -d $3 ]] || {
    echo 'Supply source or target, a unique ccs-test-tier1-* name and a private directory.' >&2; exit 2;
}
mode=$1
project=$2
work=$(cd "$3" && pwd -P)
repo=$(cd "$(dirname "$0")/../.." && pwd -P)
app=stevenhoyt/ccs:1.0.0-rc.8-efca3f1@sha256:d1ea4ab267741f4667f198e8eaea6af508c306ffab6831b0cab557cf46313335
pg=stevenhoyt/ccs@sha256:6f30542618c47a79a3ec44f0fd92c7ebcd39960d19bdb9da8ee87bde96714413
engine=(docker)
timed=false
if [[ $mode == source-timed ]]; then timed=true; mode=source; fi
if [[ $mode == target-promote ]]; then timed=true; mode=target; fi
if [[ $timed == true ]]; then
    # The external observer releases each barrier only after recording its event.
    barrier() {
        : >"$work/$1.ready"
        for ((waited=0;waited<900;waited++)); do
            [[ ! -e $work/abort ]] || return 1
            [[ ! -e $work/$1.go ]] || return 0
            sleep 1
        done
        echo "Observer timeout at $1" >&2; return 1
    }
fi
if [[ $mode == target ]]; then
    [[ $EUID != 0 && -s $work/recipient/private && -s $work/signer.sha256 ]] || exit 2
    (cd "$work" && sha256sum -c shipment.sha256 && sha256sum -c signer.sha256)
    [[ ! -s $work/restore-result.json ]] || { echo 'This shipment already has a restore receipt.' >&2; exit 1; }
    engine=(sudo -- /usr/bin/docker --host unix:///var/run/docker.sock)
elif [[ $mode != source || ! -s $work/recipient.pub ]]; then
    exit 2
fi
d() { "${engine[@]}" "$@"; }
hostpath() { if command -v cygpath >/dev/null; then cygpath -am "$1"; else printf '%s\n' "$1"; fi; }
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'
tests=$(hostpath "$repo/tests")
transport=$(hostpath "$repo/docker/transport")
envfile=$(hostpath "$repo/tests/System/pg-cert/client.env.example")
mounts=(-v "$tests:/app/tests:ro" -v "$transport:/etc/ccs-transport:ro")
state="$project-state"
net="$project-net"
db="$project-db"
volumes=()
network_created=false
db_created=false
partial_receipt=
cleanup() {
    if [[ -n $partial_receipt ]]; then rm -f -- "$partial_receipt"; fi
    if [[ $db_created == true ]]; then d rm -f "$db" >/dev/null; fi
    if [[ $network_created == true ]]; then d network rm "$net" >/dev/null; fi
    if (( ${#volumes[@]} )); then d volume rm "${volumes[@]}" >/dev/null; fi
}
trap cleanup EXIT
for image in "$app" "$pg"; do
    d image inspect "$image" >/dev/null 2>&1 || d pull --platform linux/amd64 "$image"
done
requested_volumes=("$state" "$project-pki" "$project-data")
testmount=(-v "$tests:/app/tests:ro")
configmount=(-v "$transport:/etc/ccs-transport:ro")
if [[ $mode == target ]]; then requested_volumes+=("$project-kit"); fi
for v in "${requested_volumes[@]}"; do
    if d volume inspect "$v" >/dev/null 2>&1; then echo "Fixture already exists: $v" >&2; exit 1; fi
    d volume create --label "ccs.drill=$project" "$v" >/dev/null
    volumes+=("$v")
done
if [[ $mode == target ]]; then
    # The private host directory stays 0700. Mount only the shipped public test
    # sources and database configuration into isolated containers.
    d run --rm -i --network none --pull never --user 0 -v "$project-kit:/kit" "$app" \
        sh -ec 'umask 022; tar -xzf - -C /kit' <"$work/fixture.tar.gz"
    testmount=(--mount "type=volume,source=$project-kit,volume-subpath=tests,target=/app/tests,readonly")
    configmount=(--mount "type=volume,source=$project-kit,volume-subpath=docker/transport,target=/etc/ccs-transport,readonly")
fi
mounts=("${testmount[@]}" "${configmount[@]}")
d network create --internal "$net" >/dev/null
network_created=true
d run --rm --network none --pull never --tmpfs /tmp --user 0 "${testmount[@]}" -v "$project-pki:/fixture" "$app" sh /app/tests/System/service-pki.sh database
submount() { printf 'type=volume,source=%s,volume-subpath=%s,target=%s,readonly\n' "$project-pki" "$1" "$2"; }
offline() { d run --rm -i --pull never --network none -v "$state:/state" "$@" ; }
offline --user 0 "$app" sh -ec 'mkdir /state/keys /state/archives /state/writer /state/checkpoint; chown -R 10001 /state'
host=postgres
admin=ccs
database=ccs
profile=main
if [[ $mode == target ]]; then host=restore-db; admin=verify; database=postgres; profile=restore; fi
d run -d --pull never --name "$db" --network "$net" --network-alias "$host" --user postgres \
    -e "POSTGRES_PASSWORD=$(openssl rand -hex 32)" -e "POSTGRES_USER=$admin" -e "POSTGRES_DB=$database" \
    -e OPENSSL_CONF=/etc/ccs-transport/openssl.cnf "${configmount[@]}" \
    --mount "$(submount "$host" /run/ccs-tls)" -v "$project-data:/var/lib/postgresql" \
    "$pg" postgres -c config_file=/etc/ccs-transport/postgres18.conf \
    -c "hba_file=/etc/ccs-transport/$profile.hba" -c "ident_file=/etc/ccs-transport/$profile.ident" >/dev/null
db_created=true
for ((i=0;i<60;i++)); do
    if d exec "$db" pg_isready -h 127.0.0.1 -U "$admin" -d "$database" >/dev/null; then break; fi
    sleep 1
done
client() {
    local identity=$1 role=$2 name=$3
    shift 3
    d run --rm -i --pull never --network "$net" --env-file "$envfile" "${mounts[@]}" \
        --mount "$(submount "$identity" /run/ccs-tls)" -v "$state:/state" -e CCS_KEY_DIR=/state/keys/active \
        -e "PGHOST=$host" -e "PGDATABASE=$name" -e "PGUSER=$role" -e "CCS_DB_USER=$role" \
        -e "CCS_DSN=pgsql:host=$host;dbname=$name" -e CCS_FAULT_FIXTURE=disposable \
        -e CCS_BACKUP_DIR=/state/archives -e CCS_BACKUP_SCOPE=fixture "$@"
}
if [[ $mode == source ]]; then
    mkdir "$work/exchange"
    offline "$app" sh -ec 'cat >/state/writer/public' <"$work/recipient.pub"
    offline "$app" openssl req -x509 -newkey ML-DSA-65 -noenc -days 2 -subj /CN=DisposableDrillSigner \
        -addext keyUsage=critical,digitalSignature -keyout /state/writer/key -out /state/writer/cert
    offline "$app" cat /state/writer/cert >"$work/exchange/signer.crt"
    client init ccs ccs -e CCS_PROVISION_ROLES=1 "$app" php bin/initialize.php
    if [[ $timed == true ]]; then
        client api ccs_runtime ccs "$app" php tests/Recovery/receiver-ledger.php capture >"$work/exchange/receiver.json"
    fi
    writebackup() {
        client backup ccs_backup ccs -e CCS_BACKUP_PUBLIC_FILE=/state/writer/public -e CCS_BACKUP_CERT_FILE=/state/writer/cert \
            -e CCS_BACKUP_SIGNER_FILE=/state/writer/key "$app" php bin/backup.php create --local-only
    }
    client api ccs_runtime ccs "$app" sh -ec 'php tests/Recovery/restored-access.php seed-deferred >/state/seed.sealed'
    writebackup >"$work/exchange/before.json"
    if [[ $timed == true ]]; then
        before=$(php -r 'echo json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR)["backupId"];' <"$work/exchange/before.json")
        offline "$app" php bin/artifact.php enroll backup fixture "/state/archives/$before" /state/writer/cert /state/checkpoint/latest
        barrier backup
    fi
    client api ccs_runtime ccs "$app" sh -ec 'php tests/Recovery/restored-access.php change-owner </state/seed.sealed >/state/current.sealed'
    if [[ $timed == true ]]; then
        barrier credential
        client api ccs_runtime ccs "$app" sh -ec 'php tests/Recovery/promotion-watermark.php create </state/current.sealed >/state/watermark.sealed'
        offline "$app" cat /state/watermark.sealed >"$work/exchange/watermark.sealed"
        offline "$app" cat /state/watermark.sha256 >"$work/exchange/watermark.sha256"
        barrier watermark
    fi
    client backup ccs_backup ccs "$app" php bin/recovery-witness.php capture >"$work/exchange/witness.json"
    writebackup >"$work/exchange/after.json"
    offline "$app" cat /state/current.sealed >"$work/exchange/current.sealed"
    offline "$app" tar -C /state/archives -cf - . >"$work/exchange/archives.tar"
    if [[ $timed == true ]]; then barrier shipment; fi
    d stop "$db" >/dev/null
    [[ $(d inspect --format '{{.State.Running}}' "$db") == false ]]
    if [[ $timed == true ]]; then : >"$work/fenced.ready"; fi
    echo 'Source database fenced. Two signed encrypted archives are ready.'
else
    exchange="$work/exchange"
    backupid() { php -r '$v=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR)["backupId"]; if (!preg_match("/^[0-9]{8}T[0-9]{6}Z-[0-9a-f-]{36}$/D",$v)) exit(1); echo $v;' "$1"; }
    before=$(backupid "$exchange/before.json")
    after=$(backupid "$exchange/after.json")
    [[ $before != "$after" ]]
    # Unpack in a disposable container as the unprivileged application identity.
    offline "$app" tar -C /state/archives -xf - <"$exchange/archives.tar"
    offline "$app" sh -ec 'cat >/state/cert' <"$exchange/signer.crt"
    offline "$app" sh -ec 'cat >/state/witness' <"$exchange/witness.json"
    for spec in "enroll $before" "advance $after"; do
        read -r action id <<<"$spec"
        offline "$app" php bin/artifact.php "$action" backup fixture "/state/archives/$id" /state/cert /state/checkpoint/latest
    done
    # This copy is restricted to the short-lived target volume. The source never holds a recipient private key.
    offline "$app" sh -ec 'umask 077; cat >/state/private' <"$work/recipient/private"
    client verifier verify postgres "$app" createdb ccs_restore_verify
    partial_receipt=$(mktemp "$work/.restore-result.XXXXXXXX")
    client verifier verify ccs_restore_verify -e CCS_BACKUP_PRIVATE_FILE=/state/private -e CCS_BACKUP_CERT_FILE=/state/cert \
        -e CCS_BACKUP_CHECKPOINT_FILE=/state/checkpoint/latest -e CCS_RECOVERY_WITNESS_FILE=/state/witness -e CCS_RESTORE_ISOLATED=1 \
        "$app" php tests/Recovery/restored-access.php verify "$after" --tier1 <"$exchange/current.sealed" >"$partial_receipt"
    if [[ $timed == true ]]; then
        client verifier verify ccs_restore_verify "$app" php tests/Recovery/receiver-ledger.php reconcile \
            <"$exchange/receiver.json" >"$work/receiver-reconciled.json"
    fi
    mv -- "$partial_receipt" "$work/restore-result.json"
    partial_receipt=
    if [[ $timed == true ]]; then
        # The same database and rekeyed files that passed verification feed the operational project.
        source "$repo/tests/Recovery/promotion-import.sh"
    fi
    echo "Off-host isolated restore receipt: $work/restore-result.json"
fi
