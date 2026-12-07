#!/bin/sh
# Design feasibility only. Use an isolated test container with disposable /tmp.
set -eu
umask 077
cd "$(mktemp -d /tmp/ccs-cms.XXXXXXXX)"
for role in backup release; do
    openssl req -new -x509 -newkey ML-DSA-65 -nodes -days 1 -subj "/CN=CCS synthetic $role" \
        -addext basicConstraints=critical,CA:FALSE -addext keyUsage=critical,digitalSignature \
        -keyout "$role.key" -out "$role.crt" >/dev/null 2>&1
done
printf '%s\n' '{"format":1,"purpose":"ccs-backup","sequence":12}' >manifest
openssl cms -sign -binary -in manifest -signer backup.crt -inkey backup.key -md sha512 \
    -nocerts -nosmimecap -outform DER -out signature
check() {
    openssl cms -verify -binary -inform DER -in signature -content "$2" -nointern \
        -certfile "$1.crt" -CAfile "$1.crt" -no-CApath -no-CAstore -partial_chain \
        -verify_retcode -out /dev/null 2>/dev/null
}
check backup manifest
if check release manifest; then echo 'Wrong signing role accepted.' >&2; exit 1; fi
printf ' ' >>manifest
if check backup manifest; then echo 'Modified manifest accepted.' >&2; exit 1; fi
echo 'Verified detached ML-DSA-65 CMS with an external role certificate. Rejected wrong role and changed manifest bytes.'
