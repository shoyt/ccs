#!/bin/sh
set -eu
umask 077
role=$1
case $role in
    rabbitmq) authority=rabbitmq:61614; set -- ;;
    postgres) authority=postgres:5432; set -- -starttls postgres ;;
    *) exit 2 ;;
esac
dir=$(mktemp -d)
trap 'rm -f "$dir/handshake" "$dir/session"; rmdir "$dir"' EXIT
probe() {
    timeout 8 openssl s_client -connect "$authority" -servername "$role" -verify_return_error \
        -CAfile /run/ccs-tls/ca.crt -CRL /run/ccs-tls/ca.crl -crl_check \
        -cert /run/ccs-tls/leaf.crt -key /run/ccs-tls/leaf.key "$@" >"$dir/handshake" 2>&1
}
probe "$@" -brief -verify_hostname "$role" </dev/null
grep -Fq 'Protocol version: TLSv1.3' "$dir/handshake"
grep -Fiq 'Signature type: mldsa65' "$dir/handshake"
grep -Fq 'Negotiated TLS1.3 group: X25519MLKEM768' "$dir/handshake"
grep -Fq 'Verification: OK' "$dir/handshake"
echo "PASS $role strict handshake"
reject() {
    reason=$1; shift
    if OPENSSL_CONF=/etc/ssl/openssl.cnf probe "$@" -brief </dev/null; then echo "Accepted invalid TLS policy: $reason" >&2; exit 1; fi
    if ! grep -Eiq "$reason" "$dir/handshake"; then
        echo "Unexpected rejection (expected $reason)" >&2
        grep -Ei 'error|alert|failed' "$dir/handshake" >&2 || true
        exit 1
    fi
}
reject 'handshake failure|insufficient security|no suitable key share' "$@" -groups X25519
reject 'handshake failure|insufficient security|no suitable signature' "$@" -sigalgs ecdsa_secp256r1_sha256
reject 'hostname mismatch' "$@" -verify_hostname wrong.invalid
reject 'protocol version|no protocols available|handshake failure' "$@" -tls1_2
echo "PASS $role rejects classical-only group, classical-only signature, wrong name and TLS 1.2"
if test "$role" = rabbitmq; then
    # Keep reading through the TLS 1.3 server alert after the client Finished.
    if printf 'DISCONNECT\n\n\000' | timeout 8 openssl s_client -connect "$authority" -servername "$role" \
        -verify_hostname "$role" -CAfile /run/ccs-tls/ca.crt -verify_return_error -tls1_3 -ign_eof \
        -brief >"$dir/handshake" 2>&1; then
        echo 'Broker accepted a peer without a client certificate' >&2
        exit 1
    fi
    grep -Eiq 'alert certificate required|alert bad certificate|handshake failure' "$dir/handshake"
    echo 'PASS RabbitMQ itself requires a client certificate'
fi
# Wait for post-handshake TLS 1.3 tickets before closing the socket. Never print session contents.
sleep 1 | probe "$@" -verify_hostname "$role" -sess_out "$dir/session"
if test -s "$dir/session"; then
    probe "$@" -verify_hostname "$role" -sess_in "$dir/session" </dev/null
    grep -Eq '^New, TLSv1\.3,' "$dir/handshake"
fi
echo "PASS $role produced no reusable session in the probe"
