#!/usr/bin/env bash
# Windows Git Bash, with the staging SSH key already loaded into Pageant.
set -euo pipefail
umask 077
[[ $# == 5 && $1 =~ ^[a-zA-Z0-9_-]+$ && $2 =~ ^[a-z][a-z0-9_-]+$ &&
   $3 =~ ^/home/[a-z0-9_-]+/ccs-rc8-promotion\.[a-zA-Z0-9]+/attempt-[a-z0-9-]+$ &&
   $4 =~ ^ccs-test-tier1-[a-z0-9-]+$ && -s $5/recipient.pub && -s $5/fixture.tar.gz &&
   ${CCS_DRILL_SSH_HOST:-} =~ ^[a-z0-9][a-z0-9.-]*$ ]] || exit 2
session=$1 login=$2 remote=$3 project=$4
work=$(cd "$5" && pwd -P)
repo=$(cd "$(dirname "$0")/../.." && pwd -P)
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'
sshcall() { plink -batch -load "$session" -l "$login" "$1"; }
sendfile() { pscp -batch -load "$session" -l "$login" "$(cygpath -am "$1")" "$login@$CCS_DRILL_SSH_HOST:$remote/$2"; }
stamp() { php -r 'echo intdiv(hrtime(true),1000),PHP_EOL;' >"$work/$1.us"; }
child=
done_run=false
cleanup() {
    if [[ $done_run == false ]]; then
        : >"$work/abort"
        sshcall "touch '$remote/abort'" || true
        if [[ -n $child ]]; then wait "$child" || true; fi
    fi
}
[[ ! -e $work/exchange && ! -e $work/abort ]]
echo 'Waiting for the target operator.'
if ! status=$(sshcall "timeout 82800 sh -c 'until test -e $remote/armed; do test ! -e $remote/failed || exit 1; sleep 2; done; echo armed'") || [[ $status != armed ]]; then
    : >"$work/abort"
    echo 'Target did not arm. No recovery clock started.' >&2
    exit 1
fi
trap cleanup EXIT
bash "$repo/tests/Recovery/two-host-fixture.sh" source-timed "$project" "$work" >"$work/source.log" 2>&1 &
child=$!
waitsource() {
    until [[ -e $work/$1.ready ]]; do
        kill -0 "$child" 2>/dev/null || { wait "$child"; return 1; }
        sleep 0.25
    done
}
waitremote() {
    for ((n=0;n<450;n++)); do
        status=$(sshcall "if test -e '$remote/failed'; then echo failed; elif test -e '$remote/$1'; then echo ready; fi")
        [[ $status != failed ]] || { echo 'Calare reported a target failure.' >&2; return 1; }
        if [[ $status == ready ]]; then return 0; fi
        sleep 1
    done
    return 1
}
waitsource backup; stamp backupVerified; : >"$work/backup.go"
waitsource credential; stamp credentialChanged; stamp watermarkStarted; : >"$work/credential.go"
waitsource watermark; stamp watermarkCommitted; : >"$work/watermark.go"
waitsource shipment
(cd "$work"; sha256sum exchange/signer.crt >signer.sha256; sha256sum fixture.tar.gz exchange/* >shipment.sha256)
sshcall "mkdir -m 700 '$remote/exchange'"
for file in "$work"/exchange/*; do sendfile "$file" "exchange/${file##*/}"; done
sendfile "$work/fixture.tar.gz" fixture.tar.gz
sendfile "$work/signer.sha256" signer.sha256
sendfile "$work/shipment.sha256" shipment.tmp
sshcall "mv '$remote/shipment.tmp' '$remote/shipment.sha256'"
waitremote received
stamp outage; : >"$work/shipment.go"
waitsource fenced; stamp sourceFenced
sshcall "touch '$remote/fenced'"
wait "$child"; child=
waitremote restore-result.json; stamp restored
waitremote reconciled; stamp reconciled
waitremote promoted; stamp promoted
waitremote readback.json; stamp writeReadBack
sshcall "cat '$remote/restore-result.json'" >"$work/restore-result.json"
php -r '$v=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR);
    foreach (["sourceWrapKeySha256","targetWrapKeySha256"] as $f) {
        if (!preg_match("/^[0-9a-f]{64}$/D",$v[$f]??"")) exit(1);
    }
    if ($v["sourceWrapKeySha256"]===$v["targetWrapKeySha256"]) exit(1);' \
    "$(cygpath -am "$work/restore-result.json")"
sshcall "cat '$remote/receiver-reconciled.json'" >"$work/receiver-reconciled.json"
sshcall "cat '$remote/service-grants.txt'" >"$work/service-grants.txt"
php -r '$v=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR);
    if (($v["deliveredAcknowledgementReconciled"]??null)!==true) exit(1);' \
    "$(cygpath -am "$work/receiver-reconciled.json")"
sshcall "cat '$remote/readback.json'" >"$work/readback.json"
php -r '
    $dir=$argv[1]; $t=fn($name)=>(int)trim(file_get_contents("$dir/$name.us"));
    $read=json_decode(file_get_contents("$dir/readback.json"),true,flags:JSON_THROW_ON_ERROR);
    if ($read["version"]!==3 || $read["sourceWatermarkSha256"]!==trim(file_get_contents("$dir/exchange/watermark.sha256"))) exit(1);
    $rpo=$t("outage")-$t("watermarkStarted"); $rto=$t("writeReadBack")-$t("outage");
    if ($rpo<=0 || $rto<=0) exit(1);
    echo json_encode(["rpoUpperBoundUs"=>$rpo,"rtoUpperBoundUs"=>$rto,"bothUnder900Seconds"=>max($rpo,$rto)<900000000],
        JSON_THROW_ON_ERROR),PHP_EOL;
    exit(max($rpo,$rto)<900000000 ? 0 : 1);' "$(cygpath -am "$work")" | tee "$work/measured.json"
waitremote credential.json
sshcall "cat '$remote/credential.json'" >"$work/credential.json"
php -r '$v=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR);
    if (($v["credentialRotated"]??null)!==true || ($v["oneTimeResultConsumed"]??null)!==true ||
        ($v["authenticatedClientRead"]??null)!==true || !is_int($v["unchangedVersion"]??null)) exit(1);' \
    "$(cygpath -am "$work/credential.json")"
waitremote post-restore.json
sshcall "cat '$remote/post-restore.json'" >"$work/post-restore.json"
done_run=true
