# CCS signing and recovery custody

Stable release signing requires reviewed evidence for the exact release source and image digests. The recovery custodian separately retains approved historical checkpoints for exceptional restore requests. [Evidence preparation](qualification/reproduce-hardening.md) · [Historical restore](backup-restore.md)

These steps apply to release candidate 1.0.0-rc.2, including the backup writer and isolated verifier. Use synthetic keys for practice. Real enrollment belongs to the operator who controls the deployment.

## 1. Assign the roles

| Holder | Keep under that holder's control | Give to other systems |
| --- | --- | --- |
| Backup writer, one per deployment | Backup signing private key. The service needs unattended read access. | Public backup certificate and its SHA-256 fingerprint |
| Recovery custodian, separate from the writer | ML-KEM recipient private key, independently enrolled backup certificate, protected latest checkpoint and an offline copy of each | Public ML-KEM recipient key to the writer. Read-only certificate and checkpoint to the verifier. |
| Release custodian on an offline host | Release signing private key, its unlock material, reviewed release inventory and sequence history | Public release certificate and its fingerprint through a separately authenticated channel |
| Installation operator | Trusted bootstrap script, verifier image digest, release public certificate and independently approved release checkpoint | Verified package and installation instructions |

Keep the checkpoint on storage that survives loss of both the CCS host and archive store. Give only the independent custodian permission to advance it. Keep a protected copy of the last accepted sequence and hash. Restoring an older checkpoint together with an older archive defeats rollback detection.

## 2. Generate the signing certificates

Use the installed OpenSSL with ML-DSA-65 support. Run the first block on the **backup custodian's encrypted filesystem**, in a new directory outside your checkout. The sample certificate lifetime is 365 days. Schedule renewal before expiry.

```bash
umask 077
mkdir ccs-backup-signing && cd ccs-backup-signing || exit 1
openssl req -x509 -newkey ML-DSA-65 -noenc -days 365 \
  -subj '/CN=CCS Backup Signer' -addext 'basicConstraints=critical,CA:FALSE' \
  -addext 'keyUsage=critical,digitalSignature' -keyout backup.key -out backup.crt
chmod 0400 backup.key
openssl x509 -in backup.crt -noout -fingerprint -sha256 -dates
```

Run the second block on the **offline release host**, using a different encrypted volume. OpenSSL prompts locally for the release key passphrase. Keep the key and its unlock material under separate access controls.

```bash
umask 077
mkdir ccs-release-signing && cd ccs-release-signing || exit 1
openssl genpkey -algorithm ML-DSA-65 -aes-256-cbc -out release.key
openssl req -x509 -new -key release.key -days 365 \
  -subj '/CN=CCS Release Signer' -addext 'basicConstraints=critical,CA:FALSE' \
  -addext 'keyUsage=critical,digitalSignature' -out release.crt
chmod 0400 release.key
openssl x509 -in release.crt -noout -fingerprint -sha256 -dates
```

Record each fingerprint, purpose, scope and validity period offline. Compare the certificate fingerprint on the receiving host using a second authenticated channel. The release key stays off the API, backup writer, registry and CI systems.

## 3. Provision the backup and recovery hosts

Set the following variables in the Windows installer's PowerShell process. Replace the example paths with protected filesystem mounts you control. Give the writer container read access to its key. Give the verifier read access to the independent certificate, checkpoint directory and ML-KEM private key.

```powershell
$env:CCS_BACKUP_SCOPE = 'ccs-staging'
$env:CCS_BACKUP_SIGNER_PATH = 'D:\CCS-Writer\backup.key'
$env:CCS_BACKUP_CERT_PATH = 'D:\CCS-Writer\backup.crt'
$env:CCS_BACKUP_TRUST_PATH = 'E:\CCS-Recovery\trust\backup.crt'
$env:CCS_BACKUP_CHECKPOINT_DIR = 'E:\CCS-Recovery\checkpoints'
```

The installer creates the ML-KEM recipient pair for a new deployment. Immediately escrow its private file and separately record the public key fingerprint. Retain an offline recipient for each historical backup generation. Protect the writer's signing key directory from the verifier and the recovery key directory from the writer.

## 4. Approve a backup for recovery

Use the trusted candidate CLI on the independent checkpoint host. Here `/archive/SELECTED_ID` is the selected complete backup directory, `/trust/backup.crt` is the enrolled public certificate and `/state` is a protected writable checkpoint directory. Bind the archive and certificate read-only. Give the verifier a read-only copy or mount of `/state/backup.json`.

```bash
php bin/artifact.php enroll backup ccs-staging /archive/SELECTED_ID /trust/backup.crt /state/backup.json
```

Use `enroll` only for the first independently confirmed backup. For every subsequent approved backup, run the following against the same persistent checkpoint. Confirm that the selected backup ID, scope and sequence agree with the independent operational record.

```bash
php bin/artifact.php advance backup ccs-staging /archive/SELECTED_ID /trust/backup.crt /state/backup.json
```

The scheduled verifier uses exactly that checkpoint. Monitor checkpoint age and successful restore age independently of writer success. Preserve the matching archive until a successor has been restored successfully and archived off host. A missing checkpoint stops verification. Re-enrollment requires an explicit custody recovery decision and reconciliation with the offline copy.

To verify manually, provision the isolated database and mounted recipient described in [backup and recovery](backup-restore.md), then run `php bin/backup.php verify SELECTED_ID`. The verifier authenticates private copies of all files before decrypting them. It retires old wrapping keys before replaying pending operations. Before promotion, fence all old writers, including peer hosts, and reconcile credentials and callbacks against state recorded since the snapshot.

## 5. Sign and verify a release

Review the source commit, exact Linux/amd64 application, PostgreSQL and RabbitMQ manifest digests, qualification evidence, provenance, and both inventories. Collect `source.bundle`, `installer.ps1`, `images.tar`, `sbom.json`, `cbom.json`, `provenance.json`, `migration.tar`, `recovery.tar` and `qualification.json` in a new candidate directory. From the reviewed source checkout on Ubuntu, export the exact installer bytes with `git cat-file blob HEAD:install.ps1 > /candidate/installer.ps1`. Windows text redirection or Git export filters can change line endings.

Place the metadata JSON outside the candidate directory. Its fields, in order, are `version`, `sourceCommit`, `platform` (linux/amd64) and `images`. The image fields in order are `application`, `postgres` and `rabbitmq`, each a complete `sha256:` digest. Assign a strictly increasing sequence per channel.

Run the signer offline in a trusted candidate runtime. Mount the release key and a private passphrase file read-only. The file holds the passphrase on its first line. Use a temporary protected secret mount for that file and remove it after signing. The environment variable contains only its path.

```bash
CCS_SIGNER_PASSPHRASE_FILE=/unlock/release \
  php bin/artifact.php sign-release release evaluation /candidate /trust/release.crt 1 /review/metadata.json /keys/release.key
```

The independent release custodian runs `enroll release evaluation` or `advance release evaluation` with the approved bundle, trusted release certificate and persistent release checkpoint, following step 4. Provision the verifier image by digest, bootstrap script, certificate and checkpoint independently on the installation workstation. Verify a candidate without deploying it:

```powershell
.\scripts\verify-release.ps1 -Bundle D:\Packages\ccs -Destination D:\Verified\ccs-review `
    -VerifierImage $trustedVerifierImage -Certificate D:\Trust\release.crt `
    -Checkpoint D:\Trust\release.json -Channel evaluation
```

Set `$trustedVerifierImage` to the independently recorded repository name and digest. The destination must be new. An ordinary invocation of install.ps1 requires an explicit image source. Use -BuildFromSource only to evaluate a trusted working checkout; -VerifiedBuild consumes a local build receipt in a trusted evaluation kit. The bootstrap checks each file, checks out the signed source revision and matches its installer blob. Add `-Install` only during an authorized deployment after provisioning the backup custody paths. The script supports `-Project` and `-FpmPort` for an isolated installation.

For a beta upgrade, preserve the original protected project directory under the verified checkout (secrets/<project>), fence the old deployment, and retain the original project name and port. Pass -UpgradeDatabaseRoles and -UpgradeTokenSigning for the original beta, or -UpgradeWrappingKeys for the previous ML-DSA token release with a v2 wrapping ring. Resume an interrupted cutover with the same verified installer, flags, and protected files.

## Loss, rotation and historical recovery

Stop signing or promotion when a private key is suspected compromised. Fence affected writers. Compare the last accepted checkpoint with independently retained evidence. Remove the compromised pin from the active trust configuration. Enroll a new key through the independent custody channel, retain the old public certificate for investigation and record the transition. A successor signature must advance the existing scope's checkpoint. The verifier checks certificate validity at verification time. Plan for re-verification and creation of a current signed backup before a pin expires.

For historical **unsigned** recovery, obtain explicit operator authorization and a separately retained inventory for the selected backup. On a fresh isolated target, mount that inventory through `CCS_HISTORICAL_INVENTORY_FILE` and run `php bin/backup.php verify SELECTED_ID --legacy-isolated`. The inventory contains `backupId` and `files` with ordered SHA-512 entries for `database`, `keys` and, when present, `recipient`. For the older two-file format, separately mount its matching escrowed stream key through CCS_BACKUP_KEY_FILE. Record operator, reason, independent source and outcome. Retain the original and produce a new signed backup from the validated recovery. Signed archives always use the normal signed verification path.
