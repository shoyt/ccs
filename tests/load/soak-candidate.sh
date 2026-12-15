#!/usr/bin/env bash
# Exercise the launcher with a local collector stub. The fixture uses no staging services.
set -euo pipefail
repo=$(realpath "$(dirname "$0")/../..")
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
fixture="$work/checkout"
mkdir -p "$fixture/scripts" "$fixture/tests/System" "$fixture/docs/qualification/"{owner-recovery,rc6}
cp "$repo/scripts/ubuntu-soak.sh" "$fixture/scripts/"
cp "$repo/docs/qualification/owner-recovery/"{soak-build,build}.json "$fixture/docs/qualification/owner-recovery/"
cp "$repo/docs/qualification/rc6/build.json" "$fixture/docs/qualification/rc6/"
git init -q "$fixture"
git -C "$fixture" -c user.name=Fixture -c user.email=fixture@localhost commit -q --allow-empty -m fixture
cat >"$fixture/tests/System/apache-strict-staging.sh" <<'STUB'
set -euo pipefail
[[ $1 == --soak && $2 == ccs-system-fixture && -s $3 && -s $5 ]]
php -r '
    function read(string $path): array {return json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR);}
    $policy=read($argv[1]);
    $images=read($argv[2])["images"];
    $rc=read($argv[3]."/rc6/build.json")["images"];
    $expected=$rc;
    if ($argv[4]==="preview") {$expected["app"]=read($argv[3]."/owner-recovery/build.json")["images"]["app"];}
    foreach (["app","postgres","rabbitmq"] as $role) {
        if ($images[$role]["matched"]!==true || $images[$role]["manifests"]!==$expected[$role]["manifests"]) {exit(1);}
    }
    if ($policy["image"]!==$images["app"]["manifests"][0]) {exit(1);}
' "$3" "$5" "$(dirname "$0")/../../docs/qualification" "$EXPECTED_CANDIDATE"
mkdir "$4"
STUB
launcher="$fixture/scripts/ubuntu-soak.sh"
export EXPECTED_CANDIDATE=preview
printf '5\n250\n1500\n' | bash "$launcher" preflight "$work/preview" ccs-system-fixture owner-recovery-preview-2
if bash "$launcher" full "$work/preview" ccs-system-fixture; then exit 1; fi
[[ ! -e $work/preview/full ]]
bash "$launcher" full "$work/preview" ccs-system-fixture owner-recovery-preview-2
[[ -d $work/preview/full ]]
export EXPECTED_CANDIDATE=rc6
printf '5\n250\n1500\n' | bash "$launcher" preflight "$work/rc6" ccs-system-fixture
bash "$launcher" full "$work/rc6" ccs-system-fixture
[[ -d $work/rc6/full ]]
if bash "$launcher" preflight "$work/unknown" ccs-system-fixture unknown; then exit 1; fi
[[ ! -e $work/unknown ]]
