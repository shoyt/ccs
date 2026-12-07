#!/bin/sh
# Inside the workstation's review image, via a local PuTTY forward.
set -eu
umask 077
pin=${1:-}
case "$pin" in ''|*[!0-9a-fA-F]*) echo 'Expected the hex certificate fingerprint from PuTTY.' >&2; exit 2;; esac
[ "${#pin}" -eq 64 ] || { echo 'Expected 64 hex characters.' >&2; exit 2; }
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
cd "$work"
peer=host.docker.internal:29443
host=calare.org
# The first handshake only obtains the public leaf. Its bytes must match the
# separate authenticated SSH session before it can be trusted for a request.
timeout 12 openssl s_client -connect "$peer" -servername "$host" -tls1_3 \
    -groups X25519MLKEM768 -sigalgs mldsa65 -showcerts </dev/null >offered 2>fetch.log || {
    cat fetch.log >&2
    echo 'Could not obtain the staging certificate over the tunnel.' >&2; exit 1;
}
openssl x509 -in offered -out leaf.pem
openssl x509 -in leaf.pem -outform DER -out leaf.der
expected=$(printf '%s' "$pin" | tr A-F a-f)
printf '%s  leaf.der\n' "$expected" | sha256sum -c - || { echo 'Certificate fingerprint mismatch.' >&2; exit 1; }
printf 'GET /health/ready HTTP/1.0\r\nHost: %s\r\nConnection: close\r\n\r\n' "$host" >request
if ! timeout 15 openssl s_client -brief -ign_eof -connect "$peer" -servername "$host" \
    -tls1_3 -groups X25519MLKEM768 -sigalgs mldsa65 -verify_hostname "$host" \
    -verify_return_error -CAfile leaf.pem -partial_chain -no-CApath -no-CAstore \
    <request >response 2>handshake; then cat handshake >&2; exit 1; fi
cat handshake
grep -Fiq 'Verification: OK' handshake
grep -Fiq 'Negotiated TLS1.3 group: X25519MLKEM768' handshake
grep -Eiq 'signature (type|algorithm):.*(ml-dsa-65|mldsa65)' handshake
tr -d '\r' <response >http
head -n 1 http
head -n 1 http | grep -Eq '^HTTP/1\.[01] 200( |$)'
sed '/^$/q' http | grep -Eiq '^Cache-Control:[[:space:]]*no-store[[:space:]]*$'
[ "$(sed '1,/^$/d' http)" = '{"status":"ready"}' ]
echo 'PASS: workstation verified the pinned staging certificate, strict TLS and CCS readiness'
if [ "${2:-}" = --authenticated-read ]; then
    openssl x509 -in leaf.pem -pubkey -noout >leaf-public.pem
    php -d display_errors=0 -d zend.exception_ignore_args=1 "$(dirname "$0")/authenticated-read.php"
fi
