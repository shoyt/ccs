#!/bin/sh
# Disposable Docker test volume only. The issuer key lives on tmpfs for this invocation.
set -eu
umask 077
cd /tmp
test -z "$(ls -A /fixture)"
issuerDays=2
identityDays=1
if test "${1:-}" = soak; then issuerDays=7; identityDays=3; fi
openssl req -new -x509 -newkey ML-DSA-65 -noenc -days "$issuerDays" -subj /CN=CCS-Test-Issuer \
    -addext basicConstraints=critical,CA:TRUE,pathlen:0 -addext keyUsage=critical,keyCertSign,cRLSign \
    -keyout ca.key -out ca.crt
touch index.txt
echo 01 >crlnumber
cat >ca.conf <<EOF
[ca]
default_ca = issuer
[issuer]
database = index.txt
certificate = ca.crt
private_key = ca.key
default_md = default
default_crl_days = $identityDays
crlnumber = crlnumber
EOF
openssl ca -batch -config ca.conf -gencrl -out ca.crl
serial=10
extra=
if test "${1:-}" = database; then extra=expired; fi
for role in postgres restore-db rabbitmq init api worker dispatcher notifier maintenance backup verifier revoked rabbit-next worker-next postgres-next $extra; do
    serial=$((serial+1))
    case $role in
        postgres|postgres-next|restore-db) uid=70; purpose=serverAuth ;;
        rabbitmq|rabbit-next) uid=100; purpose=serverAuth ;;
        *) uid=10001; purpose=clientAuth ;;
    esac
    dir=/fixture/$role
    mkdir -p "$dir/crls"
    name=$role
    case $role in rabbit-next) name=rabbitmq ;; worker-next|expired) name=worker ;; postgres-next) name=postgres ;; esac
    openssl req -new -newkey ML-DSA-65 -noenc -subj "/CN=$name" -keyout "$dir/leaf.key" -out leaf.csr
    printf '%s\n' 'basicConstraints=critical,CA:FALSE' 'keyUsage=critical,digitalSignature' \
        "extendedKeyUsage=$purpose" "subjectAltName=DNS:$name" > leaf.ext
    set -- -days "$identityDays"
    if test "$role" = expired; then set -- -not_before 200101000000Z -not_after 200102000000Z; fi
    openssl x509 -req -in leaf.csr -CA ca.crt -CAkey ca.key -set_serial "$serial" \
        "$@" -extfile leaf.ext -out "$dir/leaf.crt"
    cp ca.crt "$dir/"
    chown -R "$uid" "$dir"
done
openssl ca -batch -config ca.conf -revoke /fixture/revoked/leaf.crt
openssl ca -batch -config ca.conf -gencrl -out ca.crl
hash=$(openssl crl -in ca.crl -hash -noout)
for dir in /fixture/*; do
    cp ca.crl "$dir/ca.crl"
    cp ca.crl "$dir/crls/$hash.r0"
    chmod 644 "$dir/ca.crl" "$dir/crls/$hash.r0"
done
# Alternate client trust stores exercise revocation of a still-running server.
for role in postgres rabbitmq; do
    openssl ca -batch -config ca.conf -revoke "/fixture/$role/leaf.crt"
done
cp -a /fixture/worker /fixture/revoked-servers
openssl ca -batch -config ca.conf -gencrl -out /fixture/revoked-servers/ca.crl
chmod 644 /fixture/revoked-servers/ca.crl
cp /fixture/revoked-servers/ca.crl "/fixture/revoked-servers/crls/$hash.r0"
cp -a /fixture/worker /fixture/missing-crl
rm /fixture/missing-crl/ca.crl "/fixture/missing-crl/crls/$hash.r0"
cp -a /fixture/worker /fixture/missing-client
rm /fixture/missing-client/leaf.key /fixture/missing-client/leaf.crt
openssl ca -batch -config ca.conf -revoke /fixture/worker/leaf.crt
openssl ca -batch -config ca.conf -gencrl -out rotation.crl
for role in rabbit-next worker-next postgres-next; do
    cp rotation.crl "/fixture/$role/ca.crl"
    cp rotation.crl "/fixture/$role/crls/$hash.r0"
    chmod 644 "/fixture/$role/ca.crl" "/fixture/$role/crls/$hash.r0"
done
