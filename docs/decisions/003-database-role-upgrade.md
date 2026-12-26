# PostgreSQL privilege upgrade

**Status.** Owner approved the role split and explicit upgrade. This decision applies to the source candidate. Current beta installations give the application the `ccs` PostgreSQL superuser login.

## Decision

Keep the database, database owner and object ownership in place. Introduce two new database logins and two protected password mounts. No additional service or dependency is needed. An operator installing on a fresh host still runs one installer. An operator upgrading an existing volume explicitly selects the privilege upgrade and schedules a brief maintenance window.

| Login | Consumers | Authority |
| --- | --- | --- |
| Existing `ccs` administrator | Cluster initialization and the one-shot migration job | Provision roles, migrate and own objects. Rotate the legacy password during upgrade because older API and worker containers received it. |
| `ccs_runtime` | API, consumer, dispatcher, notifier and maintenance | Connect to the CCS database, use the CCS schema, read required relations, use relevant identity sequences, and perform explicitly enumerated row and column mutations. |
| `ccs_backup` | Backup writer | Connect and read the tables and sequences included in the application database dump. The writer keeps its existing read-only key mount for encrypted backups. |
| Existing `verify` | Isolated restore database and its verifier | Create and remove temporary verification databases on the separate restore server. Its credential is usable only there. |

Use ordinary password-authenticated roles without superuser, database creation, role administration, replication, bypass-RLS or privileged role memberships for both new logins. Deny schema creation, table ownership, trigger administration, truncate and DDL to runtime. Grant audit insert and the reads needed by the application. Keep audit update and delete unavailable. Snapshot writes allow creation and restricted rewrap updates under the existing immutable-snapshot trigger. Grant delete only on specific operational tables whose lifecycle requires it. Review grants, including inherited PUBLIC privileges, as part of every migration. New tables require an explicit grant decision. A table-by-table matrix checked against live PostgreSQL privileges is an implementation deliverable.

Sharing one application login across workers keeps installation simple. A compromised application still has access to the rows and keys it legitimately uses. Splitting each worker into another identity offers finer isolation at the cost of more secrets and upgrade paths. Removing the superuser flag from the current application login alone leaves it owning objects and also changes how migrations run. Neither alternative addresses the immediate problem as economically.

## Fresh install

1. Under the installer lock, create independent administrator, runtime and backup secrets in the protected installation directory. Verify the resolved Compose mounts before starting application processes. Repurpose no application owner/client credential.
2. Bring up PostgreSQL and the one-shot initializer. Under the database migration lock, apply schema changes and explicit grants. Test connectivity as each new login. Verify role flags, effective memberships, object ownership and catalog privileges before admitting requests.
3. Start the API and workers with only the runtime database credential. Start the backup writer with its read-only login. Keep the administrator mount off all long-lived application and backup processes. Runtime startup fails closed if configured as a superuser, object owner or migration identity.

## Upgrade and interruption recovery

1. Identify the Compose project, CCS database, database owner, version, key ring, persistent volumes, current secret files and last verified backup. Complete an isolated functional restore before cutover. Unknown ownership, unexpected existing roles with either proposed name, a missing legacy password or missing keys stops the upgrade.
2. Quiesce the API, workers, dispatcher, notifier, maintenance and backup writer. Fence other replicas and confirm the old application sessions have disconnected. Accepted operations and undelivered callbacks remain in PostgreSQL. Preserve database, keys, broker and backup volumes.
3. Create the runtime and backup password files and a protected pending administrator password on the same filesystem. Create and verify roles/grants while the existing administrator login still works. A persisted upgrade checkpoint distinguishes a partially completed upgrade from an unrelated pre-existing login. Reuse prepared secrets on retry.
4. Rotate the legacy administrator password in PostgreSQL, verify a fresh connection with the pending password, then promote that file atomically. Retain protected phase information until verification completes. After a crash between database commit and file promotion, the one-shot upgrader can try the two prepared admin files against this database and finish the promotion. Runtime processes never fall back to either admin credential. Remove legacy containers that retain the old mount from the active deployment. Passwords must stay out of command arguments, logs, diagnostics and generated Compose output.
5. Recreate services with the new mounts. Verify authenticated reads and writes, version/audit continuity, existing token revocation checks, broker replay, callback delivery, scheduled backup and isolated restore. Reapply the grants during restore promotion because current dumps use `--no-owner --no-acl`. A logical dump also omits cluster logins. Reprovision database service credentials independently of CCS application owner/client credentials.

**Rollback.** Before resuming traffic, a failed cutover leaves the installation quiesced. Resume from its checkpoint or restore the verified pre-upgrade archive into a separate fenced instance. Restoring that archive can reintroduce the old role configuration. Rotate its administrator secret before admitting clients. After admitting writes, prefer repairing the new installation. Reverting to an older backup needs an operator decision about writes accepted since the backup. An ordinary installer rerun must never silently grant superuser privileges back to the API.

## Evidence required for acceptance

- Clean install, upgrade from the pinned beta, rerun, wrong secret, missing mount, unexpected role collision, and process termination on either side of admin rotation and file promotion.
- Positive end-to-end tests for runtime reads/writes, key rewrap, callbacks, migrations, backup and restore. Negative effective-privilege tests using the real runtime and backup logins, including modifying audit history, disabling triggers, granting roles, altering schema and writing as the backup reader.
- Assert that the former password fails on a fresh connection, that affected services have dropped old sessions, and that long-lived containers lack an admin mount. Inspect redacted metadata and run local plaintext checks.
- Measure downtime on a disposable beta upgrade and prove queued work reaches the expected single durable outcome after restart. Record exact source and image digests. Production acceptance also requires the operator's backup custody and recovery targets.

Implementation touchpoints include [the installer](../../install.ps1), [initializer](../../bin/initialize.php), [production service mounts](../../deploy/compose.production.yaml), [backup mounts](../../deploy/compose.backup.production.yaml) and [restore utility](../../bin/backup.php). PostgreSQL documents object-owner privileges and the scope of logical dumps. [PostgreSQL privileges](https://www.postgresql.org/docs/17/ddl-priv.html) · [pg_dump](https://www.postgresql.org/docs/17/app-pgdump.html)
