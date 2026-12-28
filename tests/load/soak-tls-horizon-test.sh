#!/usr/bin/env bash
set -euo pipefail
umask 077
source "$(dirname "$0")/soak-tls-horizon.sh"
tmp=$(mktemp -d)
trap 'rm -r -- "$tmp"' EXIT
cd "$tmp"
# ML-DSA on the staging host. The generic path also runs with Ubuntu CI's OpenSSL.
key=(-newkey ec -pkeyopt ec_paramgen_curve:P-256)
if [[ ${1:-} == staging ]]; then key=(-newkey ML-DSA-65); fi
openssl req -new -x509 "${key[@]}" -noenc -subj /CN=Fixture -days 7 -keyout ca.key -out ca.crt \
    -addext basicConstraints=critical,CA:TRUE -addext keyUsage=critical,keyCertSign,cRLSign
openssl req -new "${key[@]}" -noenc -subj /CN=postgres -keyout leaf.key -out leaf.csr
printf '%s\n' 'subjectAltName=DNS:postgres' 'extendedKeyUsage=serverAuth' >leaf.ext
for days in 1 3; do
    openssl x509 -req -in leaf.csr -CA ca.crt -CAkey ca.key -set_serial "$days" -days "$days" -extfile leaf.ext -out "$days.crt"
done
: >index
cat >ca.conf <<'EOF'
[ca]
default_ca=issuer
[issuer]
database=index
certificate=ca.crt
private_key=ca.key
default_md=default
EOF
for days in 1 3; do openssl ca -batch -config ca.conf -gencrl -crldays "$days" -out "$days.crl"; done
now=$(date +%s)
end=$((now+90000))
verifyPeer ca.crt 3.crl 3.crt sslserver postgres "$now" "$end"
reject() {
    local reason=$1
    shift
    if verifyPeer "$@" >error.log 2>&1; then echo "Unexpected acceptance: $reason" >&2; exit 1; fi
    grep -Fi "$reason" error.log
}
reject 'certificate has expired' ca.crt 3.crl 1.crt sslserver postgres "$now" "$end"
reject 'CRL has expired' ca.crt 1.crl 3.crt sslserver postgres "$now" "$end"
reject 'hostname mismatch' ca.crt 3.crl 3.crt sslserver rabbitmq "$now" "$end"
reject 'unsuitable certificate purpose' ca.crt 3.crl 3.crt sslclient postgres "$now" "$end"
openssl ca -batch -config ca.conf -revoke 3.crt
openssl ca -batch -config ca.conf -gencrl -crldays 3 -out revoked.crl
reject 'certificate revoked' ca.crt revoked.crl 3.crt sslserver postgres "$now" "$end"
echo 'Soak horizon accepted the valid fixture and rejected all five negative controls.'
