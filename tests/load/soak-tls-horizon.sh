#!/usr/bin/env bash
# Run as a subprocess of the collector before either workload starts.
verifyPeer() {
    local ca=$1 crl=$2 leaf=$3 purpose=$4 peer=$5 now=$6 deadline=$7 when
    for when in "$now" "$deadline"; do
        openssl verify -attime "$when" -no-CApath -no-CAstore -CAfile "$ca" -CRLfile "$crl" \
            -crl_check -purpose "$purpose" -verify_hostname "$peer" "$leaf" || return 1
    done
}
[[ ${BASH_SOURCE[0]} == "$0" ]] || return 0
set -euo pipefail
umask 077
project=$1
trust=$2
now=$(date +%s)
# Even the one-minute rehearsal must have enough runway for the entire qualification.
deadline=$((now + 86400 + 3600))
work=$(mktemp -d)
trap 'rm -r -- "$work"' EXIT
cd "$work"
getIdentity() {
    local role=$1 dir=$2 label=$3 crl=$4 hash id
    id=$(docker ps -q --filter "label=com.docker.compose.project=$project" --filter "label=com.docker.compose.service=$role")
    [[ -n $id && $id != *$'\n'* ]]
    docker exec "$id" cat "$dir/leaf.crt" >"$label.crt"
    docker exec "$id" cat "$dir/ca.crt" >"$label.ca"
    if [[ $crl == hashed ]]; then
        hash=$(openssl x509 -in "$label.ca" -noout -hash)
        crl="crls/$hash.r0"
    fi
    docker exec "$id" cat "$dir/$crl" >"$label.crl"
}
printf 'Checking transport trust at %s and through %s UTC\n' "$(date -ud "@$now" -Iseconds)" "$(date -ud "@$deadline" -Iseconds)"
verifyPeer "$trust/ca.crt" "$trust/current.crl" "$trust/active/leaf.crt" sslserver calare.org "$now" "$deadline"
getIdentity postgres /run/ccs-tls postgres ca.crl
getIdentity rabbitmq /run/ccs-tls rabbitmq hashed
for role in api worker dispatcher notifier maintenance; do
    getIdentity "$role" /run/ccs-db "db-$role" hashed
    verifyPeer "db-$role.ca" "db-$role.crl" postgres.crt sslserver postgres "$now" "$deadline"
    verifyPeer postgres.ca postgres.crl "db-$role.crt" sslclient "$role" "$now" "$deadline"
done
for role in worker dispatcher; do
    getIdentity "$role" /run/ccs-tls "broker-$role" ca.crl
    verifyPeer "broker-$role.ca" "broker-$role.crl" rabbitmq.crt sslserver rabbitmq "$now" "$deadline"
    verifyPeer rabbitmq.ca rabbitmq.crl "broker-$role.crt" sslclient "$role" "$now" "$deadline"
done
echo 'Verified all 15 directional peer checks at both instants.'
