#!/usr/bin/env bash
# Verify installer decisions locally without Docker or access to production resources.
set -euo pipefail
sourceDir=$(cd -- "$(dirname -- "$0")/../.." && pwd)
fixture=$(mktemp -d)
trap 'rm -rf -- "$fixture"' EXIT
mkdir -p "$fixture/bin" "$fixture/user"
export HOME="$fixture/user" PATH="$fixture/bin:$PATH"
unset DOCKER_HOST DOCKER_CONTEXT
cat >"$fixture/bin/docker" <<'SH'
#!/usr/bin/env bash
set -eu
case "$1 $2" in
    'context inspect') echo unix:///var/run/docker.sock;;
    'compose version') echo 'compose fixture';;
    'image inspect')
        ref=${!#}
        if [[ $ref == stevenhoyt/* && ${KIT_ONLY:-0} == 1 ]]; then exit 1; fi
        printf 'linux/amd64 %s\n' "${BAD_DIGEST:-${ref#*@}}";;
    'volume ls') if [[ -f $HOME/up ]]; then printf '%s\n' ccs-auth-review-v1_postgres ccs-auth-review-v1_keys; fi;;
    'ps -aq') ;;
    'run --pull')
        while [[ $1 != -v ]]; do shift; done
        dir=${2%:/fixture}
        mkdir -m 700 "$dir/recipient"
        printf 'synthetic' >"$dir/recipient/public"
        printf 'synthetic' >"$dir/recipient/private";;
    'compose --env-file')
        case " $* " in
            *' up -d --no-build --pull never '*) touch "$HOME/up";;
            *' port api 9000 '*) echo 127.0.0.1:19000;;
            *) exit 1;;
        esac;;
    *) exit 1;;
esac
SH
chmod +x "$fixture/bin/docker"
mkdir -p "$fixture/kit/docker"
touch "$fixture/kit/compose.backup.production.yaml" "$fixture/kit/docker/enabled_plugins"
if bash "$sourceDir/scripts/stage-ubuntu.sh" "$sourceDir" >/dev/null 2>&1; then
    echo 'Expected the old kit images to be rejected with the new migration.' >&2; exit 1
fi
run() { bash "$sourceDir/scripts/stage-ubuntu.sh" "$fixture/kit"; }
refuse() { if run > /dev/null 2>&1; then echo 'Expected installation refusal.' >&2; exit 1; fi; }
export BAD_DIGEST=incorrect
refuse
unset BAD_DIGEST
run
grep -q '^stevenhoyt/ccs@sha256:' "$HOME/.ccs-auth-review-v1/installed"
secret=$HOME/.ccs-auth-review-v1/secrets/runtime-password
before=$(sha256sum "$secret")
export KIT_ONLY=1
run
grep -q '^ccs-rebuild-87ca81fc56734b8c8de691587065a869@sha256:' "$HOME/.ccs-auth-review-v1/installed"
[[ $(sha256sum "$secret") == "$before" ]]
rm "$HOME/up"
refuse
touch "$HOME/up"
mv "$secret" "$secret.saved"
refuse
echo 'Verified Docker Hub and kit references, digest mismatch, preserved credentials, missing volumes and missing secret decisions.'
