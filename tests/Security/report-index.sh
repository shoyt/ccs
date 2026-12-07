#!/bin/sh
set -eu
umask 077
fixture=$(mktemp -d)
trap 'rm -rf -- "$fixture"' EXIT
mkdir -p "$fixture/tests/Security" "$fixture/docs/qualification"
cp tests/Security/report-containment.php "$fixture/tests/Security/"
cd "$fixture"
git init -q
file=docs/qualification/check.json
printf '%s\n' '{"ownerCredential":"synthetic-fixture"}' > "$file"
git add -- "$file"
printf '%s\n' '{"samples":1}' > "$file"
expectRejection() {
    status=0
    php tests/Security/report-containment.php || status=$?
    [ "$status" -eq 1 ]
}
expectRejection
git add -- "$file"
php tests/Security/report-containment.php
printf '%s\n' '{"signingKey":"synthetic-fixture"}' > docs/qualification/new.json
expectRejection
