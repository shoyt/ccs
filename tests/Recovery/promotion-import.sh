# Sourced only after signature, checkpoint, witness and authenticated verifier checks pass.
source "$repo/tests/Recovery/promotion-standby-access.sh"
[[ $project == "$operational-verify" && -e $work/fenced ]]
check_empty
client verifier verify ccs_restore_verify "$app" pg_dump --schema=ccs --format=custom --no-owner --no-acl |
    "${stack[@]}" "${one[@]}" init pg_restore -h postgres -d ccs -U ccs --single-transaction --no-owner --no-acl --exit-on-error
offline "$app" tar -C /state/keys/active -cf - . |
    "${stack[@]}" "${one[@]}" init sh -ec 'test ! -e /run/ccs/keys; mkdir -m 700 /run/ccs/keys; tar -C /run/ccs/keys -xf -'
"${stack[@]}" "${one[@]}" init
# Exercise every mapped certificate against the imported schema while ingress is still fenced.
for service in init api worker dispatcher notifier maintenance backup; do
    case "$service" in init) role=ccs;; backup) role=ccs_backup;; *) role=ccs_runtime;; esac
    d run --rm --pull never --network "${operational}_default" --env-file "$envfile" "${mounts[@]}" \
        --mount "type=volume,source=$operational-db-pki,volume-subpath=$service,target=/run/ccs-tls,readonly" \
        -e PGDATABASE=ccs -e PGHOST=postgres -e 'CCS_DSN=pgsql:host=postgres;dbname=ccs' \
        "$app" php /app/tests/System/pg-cert/check.php "$service" "$role"
done >"$work/.service-grants.tmp"
mv "$work/.service-grants.tmp" "$work/service-grants.txt"
secret=$(mktemp /dev/shm/ccs-promotion.XXXXXXXX)
services_started=false
finish_promotion() {
    local rc=$?
    rm -f -- "$secret"
    if ((rc)) && [[ $services_started == true ]]; then
        "${stack[@]}" stop api dispatcher worker notifier maintenance >&2 || echo 'Check disposable target fencing.' >&2
    fi
    cleanup
}
trap finish_promotion EXIT
client verifier verify ccs_restore_verify "$app" php tests/Recovery/promotion-watermark.php open \
    <"$work/exchange/watermark.sealed" >"$secret"
php -r '$v=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR);
    if (!hash_equals(trim(file_get_contents($argv[2])),hash("sha256",$v["marker"]))) exit(1);' "$secret" "$work/exchange/watermark.sha256"
: >"$work/reconciled"
# The reconciled database is now in the operational volume. Release verifier RAM before starting the services.
d stop "$db" >/dev/null
services_started=true
"${stack[@]}" up -d --no-deps --no-build --pull never api dispatcher worker maintenance notifier
api=$("${stack[@]}" ps -q api)
upstream=$(d port "$api" 9000/tcp)
[[ $upstream =~ ^127\.0\.0\.1:[0-9]+$ ]]
bash "$repo/tests/System/apache-strict-staging.sh" --promotion "$upstream" "$secret" "$work"
# Keep credential verification outside the clock interval ending at the authenticated write readback.
"${stack[@]}" "${one[@]}" -v "$project-kit:/kit:ro" -e CCS_FAULT_FIXTURE=disposable -e PGHOST=postgres api \
    php /kit/tests/Recovery/promoted-credential.php <"$work/exchange/current.sealed" >"$work/.credential.tmp"
mv "$work/.credential.tmp" "$work/credential.json"
source "$repo/tests/Recovery/promotion-backup.sh"
