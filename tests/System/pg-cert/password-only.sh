#!/bin/sh
set -eu
umask 077
if psql -X -w -c 'SELECT 1' >/dev/null 2>/tmp/refusal; then
    echo 'Unexpected password-only database login' >&2
    exit 1
fi
grep -Eiq 'requires a valid client certificate|certificate required' /tmp/refusal
echo 'PASS database rejected password-only login'
