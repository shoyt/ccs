# PostgreSQL 17 to 18 migration design

**Decision status.** PostgreSQL 18.7 with certificate-only network logins is the approved production profile. The installer verifies a signed restore in a new project before database promotion. The production deployment decision is deferred. [Current runbook](../postgres18-install.md) · [Local evidence](../qualification/postgres18-install/README.md)

## Why evaluate a new major version

PostgreSQL 17.12 refused the hybrid group during startup. PostgreSQL 18.7 accepted `ssl_groups = 'X25519MLKEM768'` and served a TLS 1.3 handshake with ML-DSA-65 authentication. The application’s libpq client subsequently failed to compute the certificate digest used for SCRAM channel binding. The current release gate requires certificate-authenticated queries with exact role mapping and all TLS controls enabled. The SCRAM comparison records a diagnostic outcome. [Local transport and migration evidence](../qualification/postgres18.md) · [PostgreSQL 18 connection settings](https://www.postgresql.org/docs/18/runtime-config-connection.html)

## Selected migration path

Use the existing signed logical backup, externally pinned signer and independently maintained recovery checkpoint. This path carries encrypted history, credentials, operation state, audit records and the key material required for recovery. Fresh databases and key volumes allow a rehearsal without opening the old cluster with a new server. A logical restore also exercises the CCS wrapping-key retirement procedure. An in-place binary upgrade would require both major versions, compatible extensions, a separate key-fencing procedure and a separate recovery rehearsal. [PostgreSQL major-version upgrades](https://www.postgresql.org/docs/18/upgrading.html)

## Cutover checkpoints for operator review

1. **Qualify the exact images.** Require a successful strict SQL login and query with runtime, backup and administrative roles, negative certificate and downgrade tests, and a complete strict restore. Verify extensions, locale, collation, disk capacity, backup throughput and duration at representative scale. Record signed release evidence and obtain the owner's cutover approval.
2. **Establish the write boundary.** Stop admission, drain or account for in-flight work, and stop every API replica, worker, dispatcher, notifier, maintenance and scheduled backup job. Record the last committed versions and pending operation IDs. Keep the one authorized backup writer available to create the final signed archive. Advance the independently held checkpoint, record its sequence and digest, then fence the source database and keys from all writers.
3. **Restore onto new storage.** Prepare an empty PostgreSQL 18 cluster, separate key storage and independently recovered trust material. The official image tested here uses `/var/lib/postgresql/18/docker` under a volume mounted at `/var/lib/postgresql`. Preserve the original PostgreSQL 17 data directory and key volume together under the source fence.
4. **Prepare the target for service.** Verify the pinned signature and current checkpoint before restoration. Retire restored wrapping budgets and establish fresh keys before replay. Recreate the database owner and runtime/backup logins using protected credentials, apply grants, and verify role restrictions. Reconcile audit history, versions, one-time results, revocation, idempotency and durable outbox state. Keep dispatch and callbacks isolated during rehearsal. The existing verification command can process pending work. A production promotion procedure must control that replay and preserve the intended schedules, callback destinations and one-time credential results.
5. **Switch once.** Confirm the source fence, target ownership and routing with the operator. Enable the target, route traffic, monitor rejected logins, versions, queue age and callback retries. Record the first accepted production write and enroll the new backup writer against the independent checkpoint. Receivers continue to deduplicate deliveries.

## Return to service after a failed cutover

Before any authoritative target-side change, stop and fence the target including its key volumes, confirm the source checkpoint and original write boundary, then reopen the original PostgreSQL 17 deployment. The local test exercises this decision using synthetic target-only writes that can be discarded.

After the target has processed authoritative work, replayed a live operation, issued or consumed a credential, delivered callbacks or accepted writes, reopening the old snapshot could lose data or repeat external effects. Fence both sides, preserve the target's signed recovery state and evidence, and recover forward or reconcile every intervening transition under a separately approved plan. Enforce fresh keys on a restored writer. Production-scale downtime, external custody, multi-host fencing and a staffed rollback drill remain deployment checkpoints.
