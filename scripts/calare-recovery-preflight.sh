#!/usr/bin/env bash
# The staging operator runs this once in their own terminal. Read-only preflight.
set -euo pipefail
[[ $# == 0 && $EUID != 0 ]] || { echo 'Run as the staging login with no arguments.' >&2; exit 2; }
umask 077
receipt=$(mktemp "$HOME/ccs-rc8-docker-preflight.XXXXXXXX")
{
    printf 'host='
    hostname
    printf 'machineFingerprint='
    sha256sum </etc/machine-id | cut -d' ' -f1
    sudo -- /usr/bin/docker --host unix:///var/run/docker.sock info --format 'daemon={{.ID}} server={{.ServerVersion}} platform={{.OSType}}/{{.Architecture}}'
    sudo -- /usr/bin/docker --host unix:///var/run/docker.sock ps --format 'container={{.Names}} image={{.Image}}'
    df -Pk /var/lib/docker || df -Pk /
    awk '/^MemAvailable:/ {print}' /proc/meminfo
} >"$receipt"
printf 'Preflight receipt: %s\n' "$receipt"
