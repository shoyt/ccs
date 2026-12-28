#!/usr/bin/env bash
# Run as the staging operator on the Ubuntu host with CCS on loopback FastCGI.
set -euo pipefail
umask 077
case "${1:-}" in ''|--workstation|--authenticated-read|--certificate-lifecycle|--session-resumption|--strict-session-policy|--soak|--promotion) ;; *) echo 'Unknown staging probe mode.' >&2; exit 2;; esac
if [[ ${1:-} == --strict-session-policy && -z ${2:-} ]]; then
    policyFile=$(realpath "$(dirname "$0")/../../docker/apache-ccs-strict.conf")
fi
upstream=127.0.0.1:19000
if [[ ${1:-} == --promotion ]]; then
    [[ $# == 4 && $2 =~ ^127\.0\.0\.1:[0-9]+$ && -s $3 && -d $4 ]] || exit 2
    upstream=$2
    promotionClient=$(realpath "$(dirname "$0")/../Recovery/promotion-readback.php")
fi
if [[ ${1:-} == --soak ]]; then
    [[ $# == 4 || $# == 5 ]] || { echo 'Expected --soak PROJECT POLICY NEW-OUTPUT [REPEAT-BUILD-RECEIPT].' >&2; exit 2; }
    [[ $2 =~ ^ccs-system-[a-z0-9-]+$ ]] || { echo 'Expected an isolated qualification project.' >&2; exit 2; }
    api=$(sudo docker ps -q --filter "label=com.docker.compose.project=$2" --filter label=com.docker.compose.service=api)
    [[ $api =~ ^[0-9a-f]{12}$ ]] || { echo 'Expected one running staging API.' >&2; exit 1; }
    upstream=$(sudo docker port "$api" 9000/tcp)
    [[ $upstream =~ ^127\.0\.0\.1:[0-9]+$ ]] || { echo 'Expected a loopback FastCGI port.' >&2; exit 1; }
    soakRepo=$(realpath "$(dirname "$0")/../..")
    soakPolicy=$(realpath "$3")
    soakOutput=$(realpath -m "$4")
    soakReceipt=$(realpath "${5:-$soakRepo/docs/qualification/hardening/repeat-build.json}")
    [[ -f $soakReceipt && -r $soakReceipt ]]
fi
if (( EUID == 0 )); then echo 'Run this probe as your ordinary login user.' >&2; exit 1; fi
[[ $(stat -f -c %T /dev/shm) == tmpfs ]] || { echo 'A temporary memory filesystem is required.' >&2; exit 1; }
work=$(mktemp -d /dev/shm/ccs-apache.XXXXXXXX)
cd "$work"
apache=(/usr/sbin/apache2 -d "$work" -f "$work/probe.conf")
cleanup() {
    if [[ -s "$work/apache.pid" ]]; then "${apache[@]}" -k stop || true; fi
    cd /
    rm -rf -- "$work"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

host=calare.org
port=19443
if [[ ${1:-} == --promotion ]]; then port=19448; fi
caUsage=keyCertSign
days=1
crlDays=2
if [[ ${1:-} == --soak ]]; then port=19447; caUsage=keyCertSign,cRLSign; days=3; crlDays=3; fi
if [[ ${1:-} == --certificate-lifecycle || ${1:-} == --session-resumption || ${1:-} == --strict-session-policy ]]; then
    port=19444
    caUsage=keyCertSign,cRLSign
fi
if [[ ${1:-} == --session-resumption ]]; then port=19445; fi
if [[ ${1:-} == --strict-session-policy ]]; then port=19446; fi
openssl req -x509 -newkey ML-DSA-65 -noenc -days "$days" -subj /CN=CCS-Disposable-Probe-CA \
    -addext basicConstraints=critical,CA:TRUE,pathlen:0 -addext "keyUsage=critical,$caUsage" \
    -keyout ca.key -out ca.crt
printf '%s\n' 'basicConstraints=critical,CA:FALSE' 'keyUsage=critical,digitalSignature' \
    'extendedKeyUsage=serverAuth' "subjectAltName=DNS:$host" > leaf.ext
issueLeaf() {
    local generation=$1 serial=$2
    mkdir "$generation"
    openssl req -new -newkey ML-DSA-65 -noenc -subj "/CN=$host" \
        -keyout "$generation/leaf.key" -out "$generation/leaf.csr"
    openssl x509 -req -in "$generation/leaf.csr" -CA ca.crt -CAkey ca.key -set_serial "$serial" \
        -days "$days" -extfile leaf.ext -out "$generation/leaf.crt"
    openssl verify -CAfile ca.crt -purpose sslserver -verify_hostname "$host" "$generation/leaf.crt"
}
issueLeaf first 2
ln -s first active
if [[ $caUsage == keyCertSign ]]; then rm -- ca.key; fi

mkdir empty
for module in mpm_event authz_core authz_host socache_shmcb ssl proxy proxy_fcgi; do
    printf 'LoadModule %s_module /usr/lib/apache2/modules/mod_%s.so\n' "$module" "$module"
done > probe.conf
cat >> probe.conf <<EOF
Define CcsTestUpstream $upstream
ServerName $host
Listen 127.0.0.1:$port https
DefaultRuntimeDir "$work"
PidFile "$work/apache.pid"
ErrorLog "$work/error.log"
DocumentRoot "$work/empty"
User "#$(id -u)"
Group "#$(id -g)"
SSLEngine on
SSLProtocol -all +TLSv1.3
SSLOpenSSLConfCmd Groups X25519MLKEM768
SSLOpenSSLConfCmd SignatureAlgorithms mldsa65
SSLCertificateFile "$work/active/leaf.crt"
SSLCertificateKeyFile "$work/active/leaf.key"
ProxyRequests Off
<Directory "/">
    AllowOverride None
    Require all denied
</Directory>
<LocationMatch "^/health/ready$">
    Require local
</LocationMatch>
ProxyPassMatch "^/health/ready$" "fcgi://\${CcsTestUpstream}/app/public/index.php"
ProxyFCGISetEnvIf "true" SCRIPT_FILENAME "/app/public/index.php"
ProxyFCGISetEnvIf "true" SCRIPT_NAME "/index.php"
ProxyFCGISetEnvIf "true" HTTPS "on"
EOF

if [[ ${1:-} == --session-resumption || ${1:-} == --strict-session-policy ]]; then
    printf 'SSLSessionTickets On\nSSLSessionCache "shmcb:%s/session-cache(512000)"\n' "$work" >session.conf
    printf 'Include "%s/session.conf"\n' "$work" >>probe.conf
else
    # Normal staging listeners follow the dedicated CCS profile.
    printf 'SSLSessionTickets Off\nSSLSessionCache none\n' >>probe.conf
fi
if [[ ${1:-} == --soak ]]; then
    printf 'Include "%s/docker/apache-ccs-strict.conf"\n' "$soakRepo" >>probe.conf
    cat >>probe.conf <<'EOF'
<LocationMatch "^/api/v1/operations/[a-f0-9-]{36}$">
    <RequireAll>
        Require local
        Require method GET
    </RequireAll>
    CGIPassAuth On
</LocationMatch>
ProxyPassMatch "^/api/v1/operations/[a-f0-9-]{36}$" "fcgi://${CcsTestUpstream}/app/public/index.php"
EOF
fi
if [[ ${1:-} == --authenticated-read || ${1:-} == --soak || ${1:-} == --promotion ]]; then
    cat >> probe.conf <<'EOF'
<LocationMatch "^/api/v1/(put|auth/token|get)$">
    <RequireAll>
        Require local
        Require method POST
    </RequireAll>
    CGIPassAuth On
</LocationMatch>
ProxyPassMatch "^/api/v1/(put|auth/token|get)$" "fcgi://${CcsTestUpstream}/app/public/index.php"
EOF
fi

if ! "${apache[@]}" -t || ! "${apache[@]}" -k start; then
    if [[ -f error.log ]]; then tail -n 12 error.log >&2; fi
    exit 1
fi
probe() {
    timeout 10 openssl s_client -connect "127.0.0.1:$port" -servername "$host" \
        -verify_return_error -CAfile ca.crt -brief -tls1_3 "$@" </dev/null >handshake.log 2>&1
}
reject() {
    local label=$1 reason=$2
    shift 2
    if probe "$@"; then echo "FAIL: accepted $label"; exit 1; fi
    grep -Eiq "$reason" handshake.log || { cat handshake.log >&2; exit 1; }
    echo "PASS: rejected $label"
}
probe -verify_hostname "$host" -groups X25519MLKEM768 -sigalgs mldsa65 || { cat handshake.log >&2; exit 1; }
cat handshake.log
grep -Eiq 'Negotiated TLS1.3 group: X25519MLKEM768' handshake.log
grep -Eiq 'signature (type|algorithm):.*(ml-dsa-65|mldsa65)' handshake.log
grep -Fq 'Verification: OK' handshake.log
reject 'classical-only group' 'handshake failure|no suitable key share' \
    -verify_hostname "$host" -groups X25519 -sigalgs mldsa65
reject 'classical-only signature' 'handshake failure|no suitable signature' \
    -verify_hostname "$host" -groups X25519MLKEM768 -sigalgs ecdsa_secp256r1_sha256
reject 'wrong hostname' 'hostname mismatch' \
    -verify_hostname wrong.invalid -groups X25519MLKEM768 -sigalgs mldsa65

ready() {
    local status
    status=$(curl --disable --noproxy '*' --silent --show-error --max-time 10 \
        --cacert ca.crt --resolve "$host:$port:127.0.0.1" "$@" \
        --dump-header headers --output body --write-out '%{http_code}' "https://$host:$port/health/ready") || return 1
    echo "CCS readiness HTTP $status"
    [[ $status == 200 && $(cat body) == '{"status":"ready"}' ]] || return 1
    grep -Eiq '^Cache-Control:[[:space:]]*no-store[[:space:]]*$' headers
}
if [[ ${1:-} == --promotion ]]; then
    # PHP-FPM may still be starting. All retries count toward site recovery time.
    for attempt in {1..30}; do
        if ready; then break; fi
        sleep 1
    done
fi
ready
echo 'PASS: strict Apache TLS and CCS readiness on loopback'
if [[ ${1:-} == --promotion ]]; then
    : >"$4/promoted"
    php "$promotionClient" "$3" "$port" >"$4/.readback.tmp"
    mv "$4/.readback.tmp" "$4/readback.json"
    exit 0
fi

if [[ $caUsage == keyCertSign,cRLSign ]]; then
    # A private CA database and signed list of revoked leaf serials for this run.
    : >index.txt
    printf '01\n' >crlnumber
    cat >ca.conf <<EOF
[ca]
default_ca = issuer
[issuer]
database = index.txt
certificate = ca.crt
private_key = ca.key
default_md = default
default_crl_days = $crlDays
crlnumber = crlnumber
EOF
    ca=(openssl ca -batch -config ca.conf)
    "${ca[@]}" -gencrl -out current.crl
    ready --crlfile current.crl
    if [[ $1 == --soak ]]; then
        openssl x509 -in active/leaf.crt -pubkey -noout >leaf-public.pem
        rm -- ca.key
        sudo bash "$soakRepo/tests/load/strict-soak.sh" "$2" "$soakPolicy" "$work" "$soakOutput" "$soakReceipt"
        exit
    fi
    issueLeaf replacement 3
    for generation in first replacement; do
        openssl x509 -in "$generation/leaf.crt" -pubkey -noout >"$generation/public.pem"
    done
    if cmp -s first/public.pem replacement/public.pem; then echo 'FAIL: reused leaf key' >&2; exit 1; fi
    activate() {
        local generation=$1 attempt expected offered
        ln -s "$generation" active.next
        mv -Tf -- active.next active
        "${apache[@]}" -t
        "${apache[@]}" -k graceful
        expected=$(openssl x509 -in "$generation/leaf.crt" -noout -fingerprint -sha256)
        for attempt in {1..20}; do
            if timeout 3 openssl s_client -connect "127.0.0.1:$port" -servername "$host" \
                -verify_return_error -verify_hostname "$host" -CAfile ca.crt \
                -tls1_3 -groups X25519MLKEM768 -sigalgs mldsa65 -showcerts \
                </dev/null >offered.pem 2>rotation.log; then
                offered=$(openssl x509 -in offered.pem -noout -fingerprint -sha256)
                if [[ $offered == "$expected" ]]; then return 0; fi
            fi
            sleep 0.25
        done
        echo "FAIL: listener did not present $generation after reload" >&2
        return 1
    }
    # Keep session secrets and verbose client output inside the private tmpfs.
    retiredTicketResumed=false
    sessionCheck() {
        local label=$1 expected=$2 generation=$3 crl=$4 issued=$5
        shift 5
        local client=(openssl s_client -connect "127.0.0.1:$port" -servername "$host"
            -verify_hostname "$host" -verify_return_error -CAfile ca.crt -crl_check -CRL "$crl"
            -tls1_3 -groups X25519MLKEM768 -sigalgs mldsa65 -showcerts)
        local input=/dev/null actual fingerprint wanted
        if [[ $issued != - ]]; then
            input=ready.request
            client+=(-ign_eof -sess_out "$issued")
        fi
        if ! timeout 12 "${client[@]}" "$@" <"$input" >session.log 2>&1; then
            echo "FAIL: $label handshake did not complete" >&2; return 1
        fi
        if grep -Eq '^Reused, TLSv1\.3,' session.log; then actual=Reused
        elif grep -Eq '^New, TLSv1\.3,' session.log; then actual=New
        else echo "FAIL: $label handshake type unavailable" >&2; return 1; fi
        grep -Fq 'Verify return code: 0 (ok)' session.log || { echo "FAIL: $label verification" >&2; return 1; }
        if [[ $expected == Retired ]]; then
            if [[ $actual == Reused ]]; then
                retiredTicketResumed=true
                echo "FINDING: $label reused a retired ticket"
                return 0
            fi
            expected=New
        fi
        if [[ $actual != "$expected" ]]; then echo "FAIL: $label expected $expected, observed $actual" >&2; return 1; fi
        if [[ $actual == New ]]; then
            fingerprint=$(openssl x509 -in session.log -noout -fingerprint -sha256)
            wanted=$(openssl x509 -in "$generation/leaf.crt" -noout -fingerprint -sha256)
            [[ $fingerprint == "$wanted" ]] || { echo "FAIL: $label unexpected certificate" >&2; return 1; }
        fi
        if [[ $issued != - ]]; then
            grep -Eq 'HTTP/1\.[01] 200' session.log || { echo "FAIL: $label readiness response missing" >&2; return 1; }
            if [[ ! -s $issued && $issued != strict-*.session ]]; then echo "FAIL: $label ticket missing" >&2; return 1; fi
        fi
        echo "PASS: $label ($actual TLS 1.3)"
    }
    if [[ $1 == --session-resumption || $1 == --strict-session-policy ]]; then
        printf 'GET /health/ready HTTP/1.0\r\nHost: %s\r\nConnection: close\r\n\r\n' "$host" >ready.request
        sessionCheck 'original ticket issuance' New first current.crl original-control
        sessionCheck 'original ticket positive control' Reused first current.crl - -sess_in original-control
        sessionCheck 'separate ticket for rotation' New first current.crl original-rotation
    fi
    if [[ $1 == --strict-session-policy ]]; then
        sessionCheck 'unused pre-cutover ticket for revocation' New first current.crl pre-cutover
        if [[ -n ${2:-} ]]; then printf '%s' "$2" | base64 -d >session.conf; else cp "$policyFile" session.conf; fi
        # A different leaf fingerprint would hide failures to retire same-leaf tickets.
        # Restart only our private instance to remove all pre-cutover workers and caches.
        parent=$(cat apache.pid)
        "${apache[@]}" -k stop
        for attempt in {1..40}; do
            [[ ! -e apache.pid ]] && break
            sleep 0.25
        done
        [[ ! -e apache.pid ]] || { echo 'FAIL: old listener did not stop'; exit 1; }
        "${apache[@]}" -t
        "${apache[@]}" -k start
        [[ $(cat apache.pid) != "$parent" ]] || { echo 'FAIL: new listener expected'; exit 1; }
        sessionCheck 'pre-cutover ticket requires fresh authentication' New first current.crl - -sess_in original-rotation
        strictCheck() {
            local generation=$1 crl=$2 file="strict-$1.session"
            sessionCheck "$generation full handshake under strict policy" New "$generation" "$crl" "$file"
            if [[ -s $file ]]; then
                sessionCheck "$generation ticket cannot resume" New "$generation" "$crl" - -sess_in "$file"
            else
                echo "PASS: $generation full handshake delivered no ticket"
            fi
        }
        strictCheck first current.crl
        sessionCheck 'independent strict-era issuance before revocation' New first current.crl strict-unused.session
        "${ca[@]}" -revoke first/leaf.crt -crl_reason superseded
        "${ca[@]}" -gencrl -out updated.crl
        openssl crl -in updated.crl -CAfile ca.crt -verify -noout
        # No reload between issuance under strict policy and this CRL-only change.
        reject 'revoked leaf on a fresh handshake' 'certificate revoked' -verify_hostname "$host" -CRL updated.crl -crl_check
        reject 'revoked leaf with legacy ticket' 'certificate revoked' -verify_hostname "$host" -CRL updated.crl -crl_check -sess_in pre-cutover
        if [[ -s strict-unused.session ]]; then
            reject 'revoked leaf with unused strict-era ticket' 'certificate revoked' -verify_hostname "$host" -CRL updated.crl -crl_check -sess_in strict-unused.session
        fi
        activate replacement
        strictCheck replacement updated.crl
        ready --crlfile updated.crl --pinnedpubkey replacement/public.pem
        echo 'PASS: strict session retirement, CRL-only revocation and replacement readiness'
        exit 0
    fi
    activate replacement
    ready --crlfile current.crl --pinnedpubkey replacement/public.pem
    echo 'PASS: rotated to a newly issued certificate and key; CCS ready'
    if [[ $1 == --session-resumption ]]; then
        sessionCheck 'original ticket after rotation' Retired replacement current.crl - -sess_in original-rotation
        # Isolate revocation from a reload: issue unused tickets on this generation.
        activate first
        sessionCheck 'pre-revocation control issuance' New first current.crl revoke-control
        sessionCheck 'pre-revocation control' Reused first current.crl - -sess_in revoke-control
        sessionCheck 'ticket for CRL-only change' New first current.crl revoke-only
        sessionCheck 'ticket for CRL plus rotation' New first current.crl revoke-rotate
    fi
    "${ca[@]}" -revoke first/leaf.crt -crl_reason superseded
    "${ca[@]}" -gencrl -out updated.crl
    openssl crl -in updated.crl -CAfile ca.crt -verify -noout
    if [[ $1 == --certificate-lifecycle ]]; then
        ready --crlfile updated.crl --pinnedpubkey replacement/public.pem
        activate first
    fi
    reject 'revoked original leaf' 'verify error:num=23:certificate revoked|verify error:certificate revoked' \
        -verify_hostname "$host" -groups X25519MLKEM768 -sigalgs mldsa65 -CRL updated.crl -crl_check
    revokedResumed=false
    if [[ $1 == --session-resumption ]]; then
        # Handshake only. No reload, HTTP request, or early data during this check.
        if timeout 12 openssl s_client -connect "127.0.0.1:$port" -servername "$host" \
            -verify_hostname "$host" -verify_return_error -CAfile ca.crt -crl_check -CRL updated.crl \
            -tls1_3 -groups X25519MLKEM768 -sigalgs mldsa65 -sess_in revoke-only \
            </dev/null >session.log 2>&1; then
            grep -Eq '^Reused, TLSv1\.3,' session.log || { echo 'FAIL: unexpected handshake after revocation'; exit 1; }
            revokedResumed=true
            echo 'FINDING: ticket resumed after CRL update alone; testing retirement on reload'
        else
            grep -Eiq 'verify error:num=23:certificate revoked' session.log || { echo 'FAIL: inconclusive revoked-ticket probe'; exit 1; }
            echo 'PASS: revoked-ticket offer rejected on CRL update alone'
        fi
    fi
    activate replacement
    ready --crlfile updated.crl --pinnedpubkey replacement/public.pem
    if [[ $1 == --session-resumption ]]; then
        sessionCheck 'retired ticket after revocation and rotation' Retired replacement updated.crl - -sess_in revoke-rotate
        sessionCheck 'replacement ticket issuance' New replacement updated.crl replacement-ticket
        sessionCheck 'replacement ticket positive control' Reused replacement updated.crl - -sess_in replacement-ticket
        if [[ $retiredTicketResumed == true ]]; then
            echo 'FAIL: a ticket remained resumable across certificate rotation'
            exit 1
        elif [[ $revokedResumed == true ]]; then
            echo 'FAIL: CRL update alone did not invalidate a resumable session; rotation and replacement controls passed'
            exit 1
        fi
        echo 'PASS: staging TLS session resumption checks'
        exit 0
    fi
    echo 'PASS: certificate issuance, rotation, revocation and CCS readiness on staging'
    exit 0
fi
if [[ -n ${1:-} ]]; then
    echo 'Workstation test certificate SHA-256 (copy the 64 hex characters):'
    openssl x509 -in active/leaf.crt -outform DER | sha256sum | cut -d' ' -f1
    echo 'Leave PuTTY open. Press Enter after the workstation test, or wait for the 10-minute timeout.'
    read -r -t 600 </dev/tty || true
fi
