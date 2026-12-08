#!/bin/sh
# Run in a disposable test service derived from the candidate and using only ccs_test.
set -eu
umask 077
root=${1:?Supply a new coverage output directory}
case "${2:-}" in ''|--collect) ;; *) exit 2;; esac
mkdir "$root"
mkdir "$root/inventory" "$root/runs" "$root/ini"
case "$root" in /*) ;; *) echo 'Use an absolute output path.' >&2; exit 2;; esac
printf '%s\n' 'auto_prepend_file=/app/tests/coverage/collect.php' 'memory_limit=512M' > "$root/ini/record.ini"
export PHP_INI_SCAN_DIR="/usr/local/etc/php/conf.d:$root/ini"
CCS_COVERAGE_DIR="$root/inventory" php -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.optimization_level=0 tests/coverage/inventory.php
CCS_COVERAGE_DIR="$root/runs" php tests/run.php
CCS_COVERAGE_DIR="$root/runs" sh tests/Security/signed-bundles.sh
CCS_COVERAGE_DIR="$root/runs" sh tests/Recovery/provider-interop.sh
if [ "${2:-}" = --collect ]; then
    echo 'Process receipts captured. System collection and threshold evaluation are pending.'
    exit 0
fi
php tests/coverage/report.php "$root/inventory" "$root/runs" "$root/report"
