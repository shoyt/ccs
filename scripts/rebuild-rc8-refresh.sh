#!/usr/bin/env bash
# Rebuild the December 26 Linux/amd64 subjects from the archived APK input directory.
set -euo pipefail
umask 077
[[ $# == 2 || ( $# == 3 && $3 == --current ) ]] || {
    echo 'Usage: rebuild-rc8-refresh.sh FROZEN_INPUT_DIRECTORY NEW_OUTPUT_DIRECTORY [--current]' >&2; exit 2;
}
root=$(git rev-parse --show-toplevel)
inputs=$(cd "$1" && pwd -P)
mkdir -- "$2"
out=$(cd "$2" && pwd -P)
source_commit=efca3f1ca1c9a113bf6aa7c4c858777e0a613537
app_manifest=60612986c14bf2a9354a6f1537a359b401521a68be034142c7460ede44f78956
if [[ ${3:-} == --current ]]; then
    source_commit=$(git -C "$root" rev-parse HEAD)
    app_manifest=705b6f007adf700913d0773bba16abef2864d749e1486326648dec836ddc5acb
fi
lock=$root/docs/qualification/rc8/refresh-inputs.sha256
(cd "$inputs" && sha256sum --strict -c "$lock" >/dev/null)
mkdir "$out/source" "$out/frozen"
# Stage only files in the verified manifest. Unlisted APKs must never reach the solver.
while read -r digest path; do
    mkdir -p -- "$(dirname "$out/frozen/$path")"
    cp -- "$inputs/$path" "$out/frozen/$path"
done <"$lock"
(cd "$out/frozen" && sha256sum --strict -c "$lock" >/dev/null)
git -C "$root" -c core.autocrlf=false archive "$source_commit" | tar -xf - -C "$out/source"
docker_path() {
    if [[ $OSTYPE == msys* ]]; then cygpath -am "$1"; else printf '%s\n' "$1"; fi
}
for role in app postgres rabbitmq; do
    flags=()
    case "$role" in
        app)
            context=$out/source
            spec=$context/docker/Dockerfile
            expected=$app_manifest
            ;;
        postgres|rabbitmq)
            context=$out/source/docker
            spec=$context/service.Dockerfile
            if [[ $role == postgres ]]; then
                base=postgres@sha256:68e33adb18d9962952f00d5e3b8644305e10e375f98dd652bf6ee6a1836314ba
                expected=44661ac4d868156ec9b0c6a4cf1331a0906a462f4f87e7324feafa46b0db756f
            else
                base=rabbitmq:4-alpine@sha256:c71e1fed771e837b535e8dc6f54f09b6048190b71e85003d02afc07e6542f0df
                expected=3caacb85918639fc1c03c8a07eafa537d084e62f569dd8bb8474a34ae4e90fc5
            fi
            flags=(--target "$role" --build-arg "SERVICE_BASE=$base")
            ;;
    esac
    awk '/^FROM .* AS ccs_apks$/ {
        print "FROM scratch AS ccs_apks"
        print "COPY --from=frozen /main/ /main/"
        print "COPY --from=frozen /community/ /community/"
        print "COPY --from=frozen /repositories /repositories"
        matches++; next
    } {print} END {if (matches != 1) exit 1}' "$spec" >"$out/$role.Dockerfile"
    docker buildx build --no-cache --platform linux/amd64 --provenance=false --build-arg SOURCE_DATE_EPOCH=0 \
        --build-context "frozen=$(docker_path "$out/frozen")" "${flags[@]}" -f "$(docker_path "$out/$role.Dockerfile")" \
        --output "type=docker,oci-mediatypes=true,name=ccs-local:rc8-frozen-$role-a,rewrite-timestamp=true,dest=$(docker_path "$out/$role.tar")" "$(docker_path "$context")"
    tar -xOf "$out/$role.tar" index.json | php -r '
        $m=json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR)["manifests"];
        if (count($m)!==1 || $m[0]["digest"]!=="sha256:".$argv[1] ||
            $m[0]["platform"]["architecture"]!=="amd64" || $m[0]["platform"]["os"]!=="linux") exit(1);
    ' "$expected"
    actual=$(tar -xOf "$out/$role.tar" "blobs/sha256/$expected" | sha256sum)
    [[ ${actual%% *} == "$expected" ]]
    echo "$role sha256:$expected"
done
