#!/usr/bin/env bash
# Reconstruct only the locked build context from the distribution's public artifacts.
set -euo pipefail
[[ $# == 1 && -d $1 ]] || { echo 'Supply an empty build-input directory.' >&2; exit 2; }
lock=$(cd "$(dirname "$0")/../docs/qualification/rc8" && pwd -P)/refresh-inputs.sha256
cd "$1"
[[ -z $(ls -A) ]] || { echo 'Build-input directory must be empty.' >&2; exit 2; }
mkdir -p main/x86_64 community/x86_64
printf '/ccs-apks/main\n/ccs-apks/community\n' >repositories
while read -r digest path; do
    [[ $digest =~ ^[a-f0-9]{64}$ ]] || exit 1
    if [[ $path != repositories ]]; then
        [[ $path =~ ^(main|community)/x86_64/(APKINDEX\.tar\.gz|[a-zA-Z0-9_+.~-]+\.apk)$ ]] || exit 1
        curl --proto '=https' --fail --silent --show-error --retry 3 \
            "https://dl-cdn.alpinelinux.org/alpine/v3.24/$path" -o "$path"
    fi
    printf '%s  %s\n' "$digest" "$path" | sha256sum --strict --check --status || {
        echo "Upstream differs from the candidate lock at $path. Supply the pinned input image." >&2
        exit 1
    }
done <"$lock"
