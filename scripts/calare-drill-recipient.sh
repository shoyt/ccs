#!/usr/bin/env bash
# Prepare independent target custody for the disposable rc.8 drill in the operator's terminal.
set -euo pipefail
umask 077
[[ $# == 0 && $EUID != 0 ]] || { echo 'Run as the ordinary staging login without arguments.' >&2; exit 2; }
image='stevenhoyt/ccs@sha256:d1ea4ab267741f4667f198e8eaea6af508c306ffab6831b0cab557cf46313335'
docker=(sudo -- /usr/bin/docker --host unix:///var/run/docker.sock)
target=$(mktemp -d "$HOME/ccs-rc8-recipient.XXXXXXXX")
"${docker[@]}" pull --platform linux/amd64 "$image"
"${docker[@]}" run --rm --pull never --network none --read-only --cap-drop ALL \
    --security-opt no-new-privileges --memory 96m --pids-limit 32 \
    --user "$(id -u):$(id -g)" --mount "type=bind,src=$target,dst=/custody" \
    "$image" sh -ec 'umask 077; php bin/backup.php recipient:init /custody/recipient'
[[ $(stat -c '%a:%u' "$target/recipient/private") == "600:$(id -u)" ]] || { echo 'Check target key permissions.' >&2; exit 1; }
sha256sum "$target/recipient/public" > "$target/public.sha256"
printf 'Target custody ready. Public receipt: %s/public.sha256\n' "$target"
