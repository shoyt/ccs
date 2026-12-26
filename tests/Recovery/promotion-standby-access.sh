#!/usr/bin/env bash
# Shared by the ordinary staging login in the target runner and import subprocess.
standby=$repo/target
operational=$(php -r '$r=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR);
    if ($r["status"]!=="standby" || $r["ingressPublished"]!==false || $r["healthy"]!==["postgres","rabbitmq"] ||
        !preg_match("/^ccs-test-tier1-[a-z0-9-]+$/D",$r["project"])) exit(1); echo $r["project"];' "$standby/standby.json")
stack=(sudo -- /usr/bin/docker --host unix:///var/run/docker.sock compose --env-file "$standby/standby.env"
    -p "$operational" -f "$repo/compose.yaml" -f "$repo/deploy/compose.production.yaml" -f "$repo/deploy/compose.backup.yaml"
    -f "$repo/deploy/compose.backup.production.yaml" -f "$repo/deploy/compose.certificate.yaml" -f "$standby/standby.yaml"
    -f "$repo/tests/Recovery/promotion-loopback.yaml" --profile backup)
one=(run --rm --no-deps --pull never -T)
check_empty() {
    [[ $("${stack[@]}" ps --services --status running | sort) == $'postgres\nrabbitmq' ]] || return 1
    local result
    result=$("${stack[@]}" "${one[@]}" init psql -XqAt -h postgres -U ccs -d ccs \
        -c "SELECT current_database()='ccs' AND system_user LIKE 'cert:%' AND to_regnamespace('ccs') IS NULL")
    [[ $result == t ]]
}
