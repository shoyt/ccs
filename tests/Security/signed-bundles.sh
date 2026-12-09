#!/bin/sh
# Use the candidate runtime with a private tmpfs, no network and synthetic keys.
set -eu
umask 077
dir=$(mktemp -d /tmp/ccs-signing.XXXXXXXX)
trap 'rm -rf -- "$dir"' EXIT
cd "$dir"
for role in backup release; do
    openssl req -x509 -newkey ML-DSA-65 -noenc -days 1 -subj "/CN=fixture-$role" \
        -addext keyUsage=critical,digitalSignature -keyout "$role.key" -out "$role.crt" >/dev/null 2>&1
done
reject() {
    if "$@" >/dev/null 2>&1; then echo 'Unexpected acceptance' >&2; exit 1; fi
}
run() { php /app/bin/artifact.php "$@"; }
mkdir one two
for file in source.bundle installer.ps1 images.tar sbom.json cbom.json provenance.json migration.tar recovery.tar qualification.json; do
    printf 'fixture %s\n' "$file" >"one/$file"
    printf 'next %s\n' "$file" >"two/$file"
done
digest=sha256:$(printf 1 | sha256sum | cut -d' ' -f1)
printf '{"version":"1.0.0-beta.1","sourceCommit":"%040d","platform":"linux/amd64","images":{"application":"%s","postgres":"%s","rabbitmq":"%s"}}' 1 "$digest" "$digest" "$digest" >meta
sed 's/1.0.0-beta.1/1.0.0/' meta >stable-meta
printf 'null' >invalid-meta
for seq in 0 invalid; do
    reject run sign-release release evaluation one release.crt "$seq" meta release.key
    test ! -e one/manifest.cms
    test ! -e one/manifest.json
done
reject run sign-release release evaluation one release.crt 1 invalid-meta release.key
test ! -e one/manifest.cms
test ! -e one/manifest.json
reject run sign-release release evaluation one release.crt 1 stable-meta release.key
test ! -e one/manifest.cms && test ! -e one/manifest.json
openssl rand -hex 32 >unlock
openssl pkcs8 -topk8 -in release.key -out encrypted.key -v2 aes-256-cbc -passout file:unlock
mv one/recovery.tar saved-recovery
reject run sign-release release evaluation one release.crt 1 meta release.key
test ! -e one/manifest.cms && test ! -e one/manifest.json
mv saved-recovery one/recovery.tar
CCS_SIGNER_PASSPHRASE_FILE="$dir/unlock" run sign-release release evaluation one release.crt 1 meta encrypted.key
run sign-release release evaluation two release.crt 2 meta release.key
reject run verify release evaluation one release.crt checkpoint installed
reject run enroll release evaluation one backup.crt checkpoint
reject run enroll release another one release.crt checkpoint
run enroll release evaluation one release.crt checkpoint
cp checkpoint before-publication
long_name=$(printf '%0260d' 0)
reject run verify release evaluation one release.crt checkpoint "$long_name"
cmp before-publication checkpoint
test -z "$(find . -maxdepth 1 -name '.ccs-artifact-*' -print)"
php /app/tests/Recovery/signed-io-failures.php
run verify release evaluation one release.crt checkpoint installed
cmp one/source.bundle installed/source.bundle
cp checkpoint enrolled
printf 'operator-owned\n' >installed/keep
reject run verify release evaluation one release.crt checkpoint installed
cmp enrolled checkpoint
cmp one/source.bundle installed/source.bundle
test "$(cat installed/keep)" = operator-owned
test -z "$(find . -maxdepth 1 -name '.ccs-artifact-*' -print)"
run advance release evaluation two release.crt checkpoint
run advance release evaluation two release.crt checkpoint
reject run advance release evaluation one release.crt checkpoint
reject run verify release evaluation one release.crt checkpoint old
cp two/manifest.cms valid
reject run verify backup evaluation two release.crt checkpoint wrong-role
reject run verify release evaluation two backup.crt checkpoint wrong-pin
mv two/manifest.cms absent.cms
reject run verify release evaluation two release.crt checkpoint missing
mv absent.cms two/manifest.cms
cp two/manifest.json valid.json
sed 's/"format":1/"format":1,"format":1/' valid.json >two/manifest.json
openssl cms -sign -binary -md sha512 -nocerts -nosmimecap -signer release.crt -inkey release.key -in two/manifest.json -outform DER -out two/manifest.cms
reject run enroll release evaluation two release.crt duplicate-fields
cp valid.json two/manifest.json
openssl cms -sign -binary -md sha512 -nosmimecap -signer release.crt -inkey release.key -in two/manifest.json -outform DER -out two/manifest.cms
reject run enroll release evaluation two release.crt embedded-cert
openssl cms -sign -binary -md sha512 -nocerts -nosmimecap -signer release.crt -inkey release.key -signer backup.crt -inkey backup.key -in two/manifest.json -outform DER -out two/manifest.cms
reject run enroll release evaluation two release.crt multiple-signers
openssl cms -sign -binary -nodetach -md sha512 -nocerts -nosmimecap -signer release.crt -inkey release.key -in two/manifest.json -outform DER -out two/manifest.cms
reject run verify release evaluation two release.crt checkpoint embedded
cp valid two/manifest.cms
printf x >>two/manifest.cms
reject run verify release evaluation two release.crt checkpoint trailing
cp valid two/manifest.cms
touch two/unlisted
reject run verify release evaluation two release.crt checkpoint extra
rm two/unlisted
printf x >>two/source.bundle
reject run verify release evaluation two release.crt checkpoint changed
mkdir successor
for file in source.bundle installer.ps1 images.tar sbom.json cbom.json provenance.json migration.tar recovery.tar qualification.json; do
    cp "one/$file" "successor/$file"
done
openssl req -x509 -newkey ML-DSA-65 -noenc -days 1 -subj /CN=renewed-release -addext keyUsage=critical,digitalSignature -keyout next.key -out next.crt >/dev/null 2>&1
run sign-release release evaluation successor next.crt 3 meta next.key
reject run advance release evaluation successor release.crt checkpoint
run advance release evaluation successor next.crt checkpoint
run verify release evaluation successor next.crt checkpoint after-key-change
reject run verify release evaluation one next.crt checkpoint old-key
echo 'Verified signing, pinned roles, exact bytes, checkpoint enrollment, advance, replay refusal and isolated release verification.'
