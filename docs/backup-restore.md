# Backup and recovery

CCS 1.0.0-rc.4 requires an independently provisioned backup signer, verifier certificate and current checkpoint for normal signed recovery. Verification stops if the checkpoint is absent, stale or names different bytes. [Key custody procedure](key-custody.md)

A restore can import and migrate PostgreSQL before it discovers unusable key material. Keep that target fenced. A nonzero verifier exit means it cannot be promoted. Preserve the archive and its independent inventory, correct the recovery inputs and retry with a fresh isolated database and key directory. [Isolated restore regression tests](../tests/Recovery/BackupCommandTest.php)

For release qualification, run `tests/Recovery/verify-backup.ps1 -ExerciseReplay` against a disposable CCS test project. The fixture seeds version history, a rotated client credential, an open registration recovery proof, a pending callback and ready and deferred work. It restores the encrypted archive into an isolated PostgreSQL instance and exercises owner and client reads using the restored keys. It also checks rejection of the retired credential and JWT, one-time result consumption, closure of pre-restore registration proofs and saved owner recovery codes, idempotency, audit history and callback continuity. Supplying the pinned MinIO binary repeats the checks after an S3-compatible upload and download. The source and restore processes exchange the test identities and credential expectations in an encrypted envelope. The saved report contains aggregate checks.

On a fenced database restored outside the verification command, apply migrations as its administrator and execute
`UPDATE ccs.registration_recovery SET commitment=NULL WHERE commitment IS NOT NULL` before exposing the API. Use the isolated verifier to provision fresh wrapping keys before any encryption.
For a manual restore of the owner-recovery preview, migration 012 also creates the saved-code verifier column. Clear those verifiers on the fenced target before promotion.

```sql
UPDATE ccs.configurations SET recovery_codes = '{}' WHERE cardinality(recovery_codes) > 0;
```

This prevents reuse of a code consumed after the backup was taken. Owners with a valid credential can enroll fresh codes after recovery. [Owner recovery procedure](operations.md#recover-an-established-owner-account)

The isolated CCS verifier clears the recovery material automatically. Review credentials and revocations issued after the backup
against an independent record. Run the production initializer on the promotion target to provision the two database
logins and table grants. The dump contains table data and omits cluster logins and access grants.

The [Windows installer](../install.ps1) provisions the writer, verifier and recovery mounts. The installer uses `secrets/<project>/recipient`. Keep the private key and an off-host archive under separate custody. For promotion after point-in-time recovery, fence the old primary and callback workers, reconcile caller state and reset receiver version baselines before resuming deliveries. Versions and delivery history beyond the snapshot may already have been observed externally.

Run `php bin/backup.php recipient:init /protected/new-recipient` in the built CCS image with a private volume. The generated public ML-KEM-768 key goes to the backup writer. The private key goes to the isolated verifier. Keep an offline recovery copy and retain the matching recipient key for the lifetime of its backups.

Set CCS_RECIPIENT_DIR and a distinct CCS_RESTORE_PASSWORD. Start daily backups and weekly verification with `docker compose -f compose.yaml -f deploy/compose.backup.yaml --profile backup up -d`. The writer captures a PostgreSQL dump, then the matching key store, encrypts both streams with backup identity binding and publishes the directory atomically. The verifier restores into a fresh database on an internal Docker network, decrypts historical versions and replays pending work. Callback workers are absent from the verification network. Failures produce structured alert events on stderr. Route those events to the deployment's alert receiver.

Default retention keeps daily, weekly and monthly representatives over 30 days, 12 weeks and 12 months. Set CCS_KEEP_DAYS, CCS_KEEP_WEEKS and CCS_KEEP_MONTHS in the writer's environment to override these intervals. PostgreSQL configuration history and backup retention are separate.

For production backups, provide the isolated restore password in `secrets/restore-password` or set `CCS_RESTORE_SECRET_PATH`. Set `CCS_RECIPIENT_DIR` to the protected directory containing the public and private recipient files. Apply the production and backup overrides from the same source revision as the running image. The ccs_backup login reads the snapshot and advances the backup sequence. The verifier uses its separate restore cluster.

```powershell
docker compose -f compose.yaml -f deploy/compose.production.yaml -f deploy/compose.backup.yaml -f deploy/compose.backup.production.yaml --profile backup up -d
```

An S3 outage leaves the current archive ID pending in the writer's checkpoint. Each retry uploads the same local archive. The verifier authenticates pending encrypted payloads and reports work deferred by a future retry deadline separately from the work replayed immediately. [Production-mode verification](../tests/System/production.ps1)

The local candidate checks that the database, keys and recipient components are readable, nonempty regular files before starting an S3 upload. If a component is missing, preserve the affected backup for investigation and use another verified archive for recovery. A successful retry publishes the completion marker after all components transfer. [Candidate verification](qualification/backup-preflight.json)

In the local candidate drill, creating the isolated restore network and PostgreSQL container and completing verification took 5.25 seconds. Within the verifier, 601 ms elapsed from starting recovery to the first authenticated configuration read. The archive, recipient key and images were already present on the same host. An off-host drill must also time archive retrieval, independent key recovery, fencing, routing and an external client's successful read. [Measured intervals](qualification/candidate-verification.json)

For S3, configure CCS_S3_ENDPOINT (HTTPS), CCS_S3_BUCKET, CCS_S3_REGION and protected access credentials. Restrict permissions to the bucket's ccs/ prefix. A manifest is published after every component uploads. Retry transfer of a completed local archive with `php bin/backup.php upload BACKUP_ID`. Download into a fresh CCS_BACKUP_DIR with `php bin/backup.php fetch BACKUP_ID`. Trust a private CA using CCS_S3_CA_FILE.

To verify manually, run `php bin/backup.php create` on the writer. Provision a separate empty PostgreSQL database with a ccs_restore_ prefix. Supply the isolated target through both the PG connection variables and CCS_DSN. Set CCS_RESTORE_ISOLATED=1 and use a fresh CCS_KEY_DIR. Run `php bin/backup.php verify BACKUP_ID`. [Executable isolated Docker test](../tests/Recovery/verify-backup.ps1)

During incident recovery, preserve the affected system, verify the chosen backup in isolation and assess its snapshot time. Coordinate promotion of the database and external keys with the owner. Review pending deliveries before reconnecting production callbacks. The outbox repopulates work after broker replacement. Production RPO and RTO require measurements on the intended storage and deployment.
## Token signing and historical recovery

The token-review verifier recognizes an older encrypted key ring only inside a fresh isolated restore target. It authenticates and upgrades the restored copy before replay. Historical wrapping keys remain available, and the recovered process issues only ML-DSA-65 tokens. The original archive is preserved. Fence the former live deployment and reconcile revocation before promoting restored state. [Migration and qualification](qualification/v1.md)

## Approved restoration of a signed historical generation

The PostgreSQL 18.7 certificate-only rehearsal exercises a signed archive fetched from isolated MinIO. It checks that the weekly verifier can restore that copy after an upload retry and that deferred work survives until its retry deadline. The fixture uses synthetic keys and independent primary and restore networks on one host. [Results and reproduction](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/cert-edge-review/README.md)

For routine restore, mount the independently enrolled current checkpoint as `CCS_BACKUP_CHECKPOINT_FILE`. To authorize an older signed archive, the recovery custodian provides its separately protected checkpoint as `CCS_HISTORICAL_CHECKPOINT_FILE`. Supply the previously trusted backup signing certificate for that generation, the recipient private key and the unchanged current checkpoint. Both checkpoints must belong to the same deployment and the current sequence must be greater.

Run `php bin/backup.php verify BACKUP_ID --historical-signed` in the fenced isolated restore target. The restore logs the selected and current sequence and manifest hash. After verifying recovered state it writes an append-only historical recovery event. A missing approval or mismatched identity stops the restore before database import. The latest checkpoint remains read-only.
## Tier 1 on the rc.8 candidate

Use the [current recovery procedure, observations and evidence requirements](qualification/rc8/recovery.md). The scheduler defaults to daily backups. Set `CCS_BACKUP_INTERVAL_SECONDS=300` on the backup service for five-minute intervals after successful completion. The scheduler checks once per minute. An intraday policy retains every local archive from the preceding 24 hours, then applies the existing daily, weekly and monthly policy. Size archive storage, object-store retention and transfer throughput accordingly. Measure actual durable recovery-point age externally; schedule frequency alone cannot establish a site RPO. A later state witness can veto a stale archive but cannot reconstruct missing writes.
