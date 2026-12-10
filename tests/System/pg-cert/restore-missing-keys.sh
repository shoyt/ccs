#!/bin/sh
# Run in the disposable certificate fixture after enrolling a valid signed backup.
set -eu
test "$PGDATABASE" = ccs_restore_missing_keys
test "$CCS_KEY_DIR" = /tmp/missing-parent/keys
test ! -e /tmp/missing-parent
result=0
php bin/backup.php verify "$1" >/tmp/verify-out 2>/tmp/verify-err || result=$?
test "$result" -eq 1
test ! -s /tmp/verify-out
grep -q 'mkdir' /tmp/verify-err
test "$(psql -XAt -c "select to_regclass('ccs.configuration_versions') is not null")" = t
test ! -e "$CCS_KEY_DIR"
echo 'PASS restore refused completion when the key directory could not be created'
