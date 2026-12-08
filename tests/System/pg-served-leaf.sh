#!/bin/sh
# Run inside the disposable SCRAM client with the public leaf digest from the server mount.
set -eu
umask 077
dir=$(mktemp -d)
trap 'rm -f "$dir/handshake" "$dir/first.pem" "$dir/details"; rmdir "$dir"' EXIT
expectedLeaf=$1
if test "${PGSSLNEGOTIATION:-postgres}" = direct; then set -- -alpn postgresql; else set -- -starttls postgres; fi
timeout 8 openssl s_client "$@" -connect postgres:5432 -servername postgres \
    -verify_return_error -verify_hostname postgres -CAfile /run/ccs-tls/ca.crt \
    -crl_check -CRL /run/ccs-tls/ca.crl -cert /run/ccs-tls/leaf.crt -key /run/ccs-tls/leaf.key \
    -tls1_3 -groups X25519MLKEM768 -sigalgs mldsa65 -showcerts </dev/null >"$dir/handshake" 2>&1
openssl x509 -in "$dir/handshake" -out "$dir/first.pem"
printf '%s  %s\n' "$expectedLeaf" "$dir/first.pem" | sha256sum -c - >/dev/null
if test "${PGSSLNEGOTIATION:-postgres}" = direct; then
    grep -Fqx 'ALPN protocol: postgresql' "$dir/handshake"
    echo 'PASS direct TLS negotiated PostgreSQL ALPN'
fi
openssl verify -CAfile /run/ccs-tls/ca.crt -CRLfile /run/ccs-tls/ca.crl -crl_check \
    -purpose sslserver -verify_hostname postgres "$dir/first.pem"
openssl x509 -in "$dir/first.pem" -text -noout >"$dir/details"
grep -Eq 'CA:FALSE' "$dir/details"
grep -Eiq 'Signature Algorithm: ML-DSA-65' "$dir/details"
php --ri pdo_pgsql
php -r 'foreach (file("/proc/self/maps") as $line) { if (preg_match("~ (/[^ ]*/libpq[.]so[^ ]*)$~", trim($line), $m)) { echo "Loaded libpq: ", $m[1], PHP_EOL; exit(0); } } exit(1);'
echo 'PASS first certificate on the wire matches the configured PostgreSQL ML-DSA-65 server leaf'
