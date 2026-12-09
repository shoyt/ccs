#!/bin/sh
# Synthetic custody fixture. Only the fixture preparer sees both sides.
set -eu
umask 077
mkdir /state/keys /state/writer /state/recovery /state/archives /state/exchange /state/checkpoint /state/download
chown 10001 /state/*
php bin/backup.php recipient:init /state/recovery/recipient
cp /state/recovery/recipient/public /state/writer/public
openssl req -x509 -newkey ML-DSA-65 -noenc -days 1 -subj /CN=FixtureBackupSigner \
    -addext keyUsage=critical,digitalSignature -keyout /state/writer/key -out /state/writer/cert
cp /state/writer/cert /state/recovery/cert
chown -R 10001 /state/writer /state/recovery
