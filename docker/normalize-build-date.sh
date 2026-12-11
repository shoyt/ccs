#!/bin/sh
# The locked klogd system account uses the original build day (2026-12-10, UTC).
# This hook runs only inside the service image build.
set -eu
[ "$1" = post-commit ] || exit 0
sed -Ei '/^klogd:[!*]+:[0-9]+:/s/^([^:]+:[!*]+:)[0-9]+:/\120797:/' /etc/shadow
