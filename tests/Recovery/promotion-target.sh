#!/usr/bin/env bash
# Run once in the operator's tmux session. No credentials leave the staging host.
set -euo pipefail
umask 077
[[ $# == 2 && $EUID != 0 && -s $2/recipient/private ]] || exit 2
repo=$(cd "$(dirname "$0")/../.." && pwd -P)
work=$(realpath "$1")
[[ -d $work && $(stat -c '%u:%a' "$work") == "$(id -u):700" && ! -e $work/armed ]] || exit 2
exec 8>"$work/operator.lock"
flock -n 8
trap 'rc=$?; if ((rc)); then printf "%s\n" "$rc" >"$work/failed"; fi' EXIT
source "$repo/tests/Recovery/promotion-standby-access.sh"
check_empty
for service in postgres rabbitmq; do
    id=$("${stack[@]}" ps -q "$service")
    [[ $(sudo -- /usr/bin/docker inspect -f '{{.State.Health.Status}}' "$id") == healthy &&
        -z $(sudo -- /usr/bin/docker port "$id") ]]
done
ln -s "$(realpath "$2/recipient")" "$work/recipient"
: >"$work/armed"
echo 'Warm target checked. Waiting for fresh signed shipment and source fence.'
for ((i=0;i<600;i++)); do
    [[ ! -e $work/abort ]] || exit 1
    if [[ -s $work/shipment.sha256 && -s $work/signer.sha256 && ! -e $work/received ]]; then
        (cd "$work"; sha256sum -c shipment.sha256; sha256sum -c signer.sha256)
        : >"$work/received"
    fi
    if [[ -e $work/fenced && -e $work/received ]]; then
        bash "$repo/tests/Recovery/two-host-fixture.sh" target-promote "$operational-verify" "$work"
        exit
    fi
    sleep 1
done
echo 'Observer or source fence timed out.' >&2; exit 1
