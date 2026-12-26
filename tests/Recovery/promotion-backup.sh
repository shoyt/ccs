# Sourced by the isolated target after the promoted credential readback.
# The writer volume contains only a synthetic backup signer and the recipient public key.
post_state="$project-post-backup"
if d volume inspect "$post_state" >/dev/null 2>&1; then echo 'Use a fresh post-promotion writer volume.' >&2; exit 1; fi
d volume create --label "ccs.drill=$project" "$post_state" >/dev/null
volumes+=("$post_state")
post_mount=(-v "$post_state:/post")
d run --rm --pull never --network none --user 0 "${post_mount[@]}" "$app" sh -ec 'mkdir -m 700 /post/archive; chown 10001 /post /post/archive'
d run --rm -i --pull never --network none "${post_mount[@]}" "$app" sh -ec 'umask 077; cat >/post/public' <"$work/recipient/public"
d run --rm --pull never --network none "${post_mount[@]}" "$app" openssl req -x509 -newkey ML-DSA-65 -noenc -days 2 \
    -subj /CN=DisposablePromotedBackup -addext keyUsage=critical,digitalSignature -keyout /post/key -out /post/cert
key_volume=$(d inspect --format '{{range .Mounts}}{{if eq .Destination "/run/ccs"}}{{.Name}}{{end}}{{end}}' "$api")
[[ -n $key_volume && $(d volume inspect --format '{{index .Labels "com.docker.compose.project"}}' "$key_volume") == "$operational" ]]
post_network="${operational}_default"
[[ $(d network inspect --format '{{index .Labels "com.docker.compose.project"}}' "$post_network") == "$operational" ]]
d run --rm --pull never --network "$post_network" --env-file "$envfile" "${configmount[@]}" "${post_mount[@]}" \
    --mount "type=volume,source=$operational-db-pki,volume-subpath=backup,target=/run/ccs-tls,readonly" \
    -v "$key_volume:/run/ccs:ro" -e PGHOST=postgres -e PGDATABASE=ccs -e PGUSER=ccs_backup \
    -e CCS_BACKUP_DIR=/post/archive -e CCS_BACKUP_SCOPE=fixture-promoted -e CCS_BACKUP_PUBLIC_FILE=/post/public \
    -e CCS_BACKUP_SIGNER_FILE=/post/key -e CCS_BACKUP_CERT_FILE=/post/cert "$app" php bin/backup.php create --local-only >"$work/post-created.json"
post_id=$(backupid "$work/post-created.json")
d run --rm --pull never --network none -v "$post_state:/post:ro" "$app" tar -C /post -cf - cert "archive/$post_id" >"$work/post-signed.tar"
offline "$app" sh -ec 'umask 077; mkdir /state/post; tar -xf - -C /state/post' <"$work/post-signed.tar"
offline "$app" php bin/artifact.php enroll backup fixture-promoted "/state/post/archive/$post_id" /state/post/cert /state/post/checkpoint
d start "$db" >/dev/null
for ((i=0;i<60;i++)); do
    if d exec "$db" pg_isready -h 127.0.0.1 -U verify -d postgres >/dev/null; then break; fi
    sleep 1
done
client verifier verify postgres "$app" createdb ccs_restore_promoted
client verifier verify ccs_restore_promoted -e CCS_KEY_DIR=/state/post/keys -e CCS_RESTORE_ISOLATED=1 \
    -e CCS_BACKUP_DIR=/state/post/archive -e CCS_BACKUP_SCOPE=fixture-promoted -e CCS_BACKUP_PRIVATE_FILE=/state/private \
    -e CCS_BACKUP_CERT_FILE=/state/post/cert -e CCS_BACKUP_CHECKPOINT_FILE=/state/post/checkpoint \
    "$app" php bin/backup.php verify "$post_id" >"$work/.post-restore.tmp"
php -r '$r=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR);
    if ($r["status"]!=="verified" || $r["backupId"]!==$argv[2] || $r["versionsDecrypted"]<1) exit(1);' "$work/.post-restore.tmp" "$post_id"
mv "$work/.post-restore.tmp" "$work/post-restore.json"
