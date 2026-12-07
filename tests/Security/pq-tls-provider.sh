#!/bin/sh
# Run only inside the isolated test container. Keys live on its disposable tmpfs.
set -eu
umask 077
cd "$(mktemp -d /tmp/ccs-tls.XXXXXXXX)"
openssl req -x509 -newkey ML-DSA-65 -nodes -days 1 -subj /CN=CCS-Test-Root \
    -addext basicConstraints=critical,CA:TRUE,pathlen:0 -addext keyUsage=critical,keyCertSign \
    -keyout ca.key -out ca.crt >/dev/null 2>&1
openssl req -new -newkey ML-DSA-65 -nodes -subj /CN=ccs.invalid \
    -keyout server.key -out server.csr >/dev/null 2>&1
printf '%s\n' 'basicConstraints=critical,CA:FALSE' 'keyUsage=critical,digitalSignature' \
    'extendedKeyUsage=serverAuth' 'subjectAltName=DNS:ccs.invalid' > leaf.ext
openssl x509 -req -in server.csr -CA ca.crt -CAkey ca.key -set_serial 2 \
    -days 1 -extfile leaf.ext -out server.crt >/dev/null 2>&1
openssl s_server -accept 127.0.0.1:19443 -cert server.crt -key server.key -www \
    -tls1_3 -groups X25519MLKEM768 -sigalgs mldsa65 -no_ticket >server.log 2>&1 &
server=$!
trap 'kill "$server" 2>/dev/null || true; wait "$server" 2>/dev/null || true' EXIT
probe() {
    openssl s_client -connect 127.0.0.1:19443 -servername ccs.invalid -CAfile ca.crt \
        -verify_return_error -brief -tls1_3 "$@" </dev/null >handshake.log 2>&1
}
attempt=0
until probe -verify_hostname ccs.invalid -groups X25519MLKEM768 -sigalgs mldsa65; do
    attempt=$((attempt+1))
    if [ "$attempt" -ge 5 ]; then cat handshake.log >&2; exit 1; fi
    sleep 1
done
grep -iq 'TLSv1.3' handshake.log
grep -iq 'X25519MLKEM768' handshake.log
grep -Ei 'signature (type|algorithm):.*(ml-dsa-65|mldsa65)' handshake.log >/dev/null
grep -iq 'Verification: OK' handshake.log
reject() {
    reason=$1
    shift
    if probe "$@"; then echo 'Unexpected TLS acceptance.' >&2; exit 1; fi
    grep -Ei "$reason" handshake.log >/dev/null || { cat handshake.log >&2; exit 1; }
}
reject 'handshake failure|no suitable key share' -verify_hostname ccs.invalid -groups X25519 -sigalgs mldsa65
reject 'handshake failure|no suitable signature' -verify_hostname ccs.invalid -groups X25519MLKEM768 -sigalgs ecdsa_secp256r1_sha256
reject 'hostname mismatch' -verify_hostname wrong.invalid -groups X25519MLKEM768 -sigalgs mldsa65
printf '%s\n' 'Verified TLS 1.3, hybrid group, ML-DSA-65 peer signature and test trust chain. Rejected classical-only group, classical-only signature and wrong hostname.'
