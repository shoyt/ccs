# PostgreSQL 18.7 installation and cutover

For rc.6, use the `1.0.0-rc.6` checkout and the three Linux/amd64 runtime manifests listed in the [candidate record](qualification/rc6/README.md). The [staging handoff](staging.md#prepare-an-rc6-staging-handoff) identifies the separate checks for running image digests and database service identities. The following PowerShell examples use placeholder paths and volume names.

## Prepare identities and storage

Follow [backup and release custody](key-custody.md) to configure the backup writer, trusted verifier, scope and independent checkpoint. Provision three distinct PKI volumes before starting the installer. The installer checks their existence. The operator controls their issuers, mounts and lifetimes.

| Environment setting | Service directories in the volume |
| --- | --- |
| `CCS_DB_PKI_VOLUME` | `postgres`, `init`, `api`, `worker`, `dispatcher`, `notifier`, `maintenance`, `backup` |
| `CCS_RESTORE_PKI_VOLUME` | `restore-db`, `verifier` |
| `CCS_BROKER_PKI_VOLUME` | `rabbitmq`, `worker`, `dispatcher` |

Each directory contains its own `leaf.key`, `leaf.crt`, `ca.crt`, `ca.crl` and OpenSSL hash-indexed `crls/` directory. Use ML-DSA-65 keys, the service common names shown above, matching DNS SANs for servers and the appropriate TLS client or server extended key usage. Use dedicated issuance authorities for the three volumes. Keep CA signing keys in separate custody. Each container receives only its own identity directory, read-only.

The application identity runs as UID 10001, PostgreSQL as 70 and RabbitMQ as 100. Make private keys readable only by their service identity. Keep CRLs current and terminate existing sessions across replicas when revocation must take immediate effect. The role mappings and bootstrap socket rules are in [the database authentication decision](decisions/009-postgresql-service-authentication.md).

```powershell
$env:CCS_DB_PKI_VOLUME = 'ccs-main-pki'
$env:CCS_RESTORE_PKI_VOLUME = 'ccs-restore-pki'
$env:CCS_BROKER_PKI_VOLUME = 'ccs-broker-pki'
```

For a reviewed source build, run `./install.ps1 -BuildFromSource -Project ccs18 -FpmPort 19000`. For signed packages, supply the independently provisioned verifier, release certificate and checkpoint to `scripts/verify-release.ps1 -Install`. A fresh installation and a repeat invocation use the same Docker context, project name, secrets directory and PKI volumes. Keep the FastCGI port on loopback behind the authorized TLS proxy.

The supported PostgreSQL service image has platform digest `sha256:6f30542618c47a79a3ec44f0fd92c7ebcd39960d19bdb9da8ee87bde96714413`. In source-build mode the installer builds from the pinned 18.7 base, applies Alpine updates, removes the unused privilege-switching helper and checks the OCI manifest digest. In signed-package mode the verifier loads the packaged images and the installer checks the database digest. A package refresh that changes the digest requires a new inventory, security scan and qualification.

## Migrate the authoritative database

1. Fence external writers and stop the source API, workers and maintenance services. Drain existing requests. Keep the database available to the backup writer until it has completed its final signed backup.
2. Verify that archive and advance its independent checkpoint under the established recovery procedure. Retain the original recipient private key, source volumes and secret directory. Stop all source containers. Disable external orchestration that could restart them during cutover.
3. Use a new target project in the same Docker context and a spare loopback port. Supply the original backup scope and its independently authorized checkpoint. The installer checks for the source PostgreSQL volume and refuses a running source. Fencing writers in other contexts or hosts remains the operator's responsibility.

```powershell
$upgrade = @{
    Project = 'ccs18'
    FpmPort = 19000
    FencedSourceProject = 'ccs17'
    MigrationArchive = 'D:\ccs-recovery\archives\<backup-id>'
    MigrationRecipient = 'D:\ccs-recovery\original-recipient-private'
}
./install.ps1 -BuildFromSource @upgrade
```

With a signed package, pass the same settings to `scripts/verify-release.ps1 -Install` along with the release verification inputs. Keep the verified checkout and its protected secrets directory. For a retry, rerun the installer in that checkout using the manifest already verified by the bootstrap procedure.

```powershell
$manifest = Get-Content ..\verified\manifest.json -Raw | ConvertFrom-Json
$images = @{app=$manifest.metadata.images.application;postgres=$manifest.metadata.images.postgres;rabbitmq=$manifest.metadata.images.rabbitmq}
./install.ps1 -ReleaseImages $images @upgrade
```

The target starts with PostgreSQL alone. The installer verifies the CMS signature and independent checkpoint, restores into `ccs_restore_upgrade`, installs a fresh wrapping generation and validates encrypted history and eligible replay. It records the verified database OID and checkpoint digest locally. PostgreSQL then renames that database to `ccs`. Normal role provisioning and service startup follow.

An incomplete migration blocks ordinary startup through the installer. Fence the target services and repeat the original migration command. A verified OID permits a retry after rename. An unverified partial database requires another fresh target project. Preserve failed target evidence for inspection.

## Roll back

Before routing client traffic, verify authenticated reads, history, authorization, queue processing and current backups through the target. During a disposable rehearsal, discard only the explicitly disposable writes. Fence and stop the target before restarting the retained source with its original binaries, credentials, volumes and proxy mapping.

Once the target has accepted business writes, stop admissions and reconcile every acknowledged write, credential change, revocation and pending operation before authorizing a return to the source. The installer does not replicate target changes back to PostgreSQL 17. Independent-host recovery and operator-controlled certificate custody remain separate release gates. [Local verification](qualification/postgres18-install/README.md)
