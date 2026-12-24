# Operating CCS

The [failure and recovery table](qualification/failure-modes.md) links observed symptoms to operator actions, tests and outstanding staging drills.

On a fresh installation, the primary and verification database containers report ready when PostgreSQL accepts TCP connections. Initialization first runs a temporary local socket server. The TCP health checks keep dependent services waiting through that phase. [Startup regression](../tests/System/postgres-readiness.ps1)

## Existing TLS proxy

For strict Apache ingress, load [apache-ccs-strict.conf](../docker/apache-ccs-strict.conf) into the main configuration of a dedicated CCS TLS terminator. It requires TLS 1.3, X25519MLKEM768 and ML-DSA-65, disables stateless tickets, and disables the server session cache. OpenSSL can issue a stateful TLS 1.3 ticket when stateless tickets are off. The acceptance criterion is a full, verified handshake on every new connection, including an offer containing such a ticket. Clients must verify the hostname, trust chain and current revocation information. [OpenSSL ticket semantics](https://docs.openssl.org/3.5/man3/SSL_CTX_set_options/)

At cutover, remove every old terminator from traffic and drain or close established connections before stopping it. Start the strict configuration with fresh processes and no inherited cache or shared ticket keys. Keep any replica with the old settings fenced. The session cache directive is server-wide. Use a separately configured Apache instance for CCS when other sites share the host. Retest each terminating replica, then the frontend address and representative clients. Include handshake CPU and connection latency in load qualification. Revoking a certificate cannot close an already established transport connection. [Strict retirement staging procedure](staging.md#strict-session-retirement)

For a new staging environment, follow the [Windows installation and proxy checklist](staging.md). Use the source archive and image archive from the same qualification run. The installer accepts `-VerifiedBuild docs/test-results/hardening-build.json` to check the three locally loaded manifest digests and start all services without resolving application or service image tags upstream. Pass that receipt on each rerun of the verified installation.

On Windows, the [installer](../install.ps1) provisions the production and recovery stack using a source build of this revision. Use Windows PowerShell 5.1 and run it from the trusted source checkout. If local policy blocks scripts, follow the host's approved script execution policy. Its default Compose project is `ccs`. An alternate `-Project NAME` stores mounts in `secrets/NAME`. For manual Compose commands for that project set CCS_DB_SECRET_PATH, CCS_RUNTIME_SECRET_PATH, CCS_BACKUP_SECRET_PATH, CCS_BROKER_SECRET_PATH, CCS_RESTORE_SECRET_PATH and CCS_RECIPIENT_DIR to those paths and CCS_FPM_PORT to the installation port. Install into a private directory with persistent, recoverable volumes. [HTML guide](CCS-guide.html) · [PDF](CCS-guide.pdf)

Put the database and broker passwords in separate protected files. The production Compose override mounts them read-only into the services that need them. Defaults are `secrets/postgres-password` and `secrets/broker-password`. Set `CCS_DB_SECRET_PATH` and `CCS_BROKER_SECRET_PATH` to use external paths. When adopting an existing database or broker volume, use its current password. Initializing a new volume and rotating an existing service credential are separate operations.

Start or resume the release installation by rerunning `install.ps1` with its original project and port. The upstream is PHP-FPM on loopback port 9000. Set SCRIPT_FILENAME to /app/public/index.php, HTTPS to on, and pass the original request URI, method, content type, content length and Authorization header. Set REMOTE_ADDR from the actual peer or an authenticated upstream chain. Limit requests to 2 MiB by default. Disable body, header and response logging and caching. A containerized TLS proxy can use a dedicated private upstream network.

Configure hybrid X25519MLKEM768 key exchange in the existing proxy and check the negotiated group using its TLS diagnostics and a compatible client. Document the deployment policy for clients without hybrid support. This repository controls the FastCGI backend. Validation of the external certificate and key-exchange policy requires access to the operator's proxy.

## Work and keys

During a planned upgrade, allow the initializer to finish migration 011 before opening traffic. It builds three expression indexes on stored wrapping-key identifiers in one transaction. PostgreSQL can block writes to each indexed table during creation. Budget space and migration time for the retained version, operation and credential-result histories. A failed transaction rolls back all three indexes and the initializer can retry. The maintenance worker uses them to find older envelopes. [Local query plan and fixture](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/pre-soak-review/README.md)

PHP authenticates the caller, checks the PostgreSQL registry and resolves an immutable version in memory. The outbox dispatcher sends an operation UUID to RabbitMQ. Consumers commit changes to PostgreSQL before acknowledgement. A notifier delivers signed events over HTTPS.

The external key directory holds a root and an encrypted key ring. Use private persistent storage supporting file locks and atomic rename. Missing keys beside an existing database stop startup. Rotation generates new signing and wrapping keys. Maintenance rewraps snapshots, pending operations and outstanding credential results in batches. Old wrapping keys are retained for backups. Run `docker compose exec api php bin/ccs.php keys:rotate` to rotate and `docker compose exec api php bin/ccs.php keys:rewrap` to finish eligible batches immediately.

Use /health/live for liveness and /health/ready for key-store and database readiness. Enable /metrics by mounting a token file and setting CCS_METRICS_TOKEN_FILE. Supply its contents as a Bearer credential and restrict proxy access. Monitor pending work age, outbox size and callback delivery failures. CCS_MAX_PENDING bounds admission. CCS_RATE_WRITE, CCS_RATE_AUTH and CCS_RATE_READ set per-minute request limits. CCS_MAX_BODY and CCS_MAX_DOCUMENT default to 2 MiB. CCS_MAX_DEPTH sets the incoming request's JSON depth, default 64, with an allowed range of 4 to 256. CCS_MAX_CLIENTS defaults to 10,000.

The protected metrics endpoint exposes the last healthy poll by worker role, the current key rotation timestamp, pending work age and callback counts. With the backup Compose profile it also exposes the last successful and failed backup and verification timestamps. A zero success timestamp means the corresponding job has no completion checkpoint. The alert receiver should account for the daily writer and weekly verifier schedules.

## Callback recipients

For the owner-facing delivery history, inspect `deliveries` on the operation status. `lastHttpStatus` is the most recent attempt's response code, or null when no HTTP response completed. `deliveredAt` and `terminalAt` are UTC timestamps. Window exhaustion records a terminal timestamp while preserving the last attempt's HTTP result. Migration 007 leaves unknown historical values null.

For example, a pending delivery with `lastHttpStatus: 503` received a service-unavailable response and is eligible for another attempt within the window. A delivered record has the same UTC instant in `deliveredAt` and `terminalAt`. An undelivered record has a terminal time and no delivery time. Operation status remains independently available throughout.

To trace an accepted write or credential administration request, use the server-generated `X-Correlation-Id` response header. Query `SELECT operation_id, action, outcome, occurred_at FROM ccs.audit_events WHERE correlation_id = $1` with that UUID. The worker copies the original write's ID from the persisted operation when recording its terminal outcome. A replay cannot replace that ID. Synchronous credential changes record their own request's ID. Older audit events retain their original contents.

While consumers are offline, let the outbox republish outstanding operations. Poll the original operation after a timeout. To cancel the usefulness of a write after a known instant, set its optional UTC `expiresAt` at submission. CCS checks its deadline under the configuration lock. If a callback window has elapsed, the notifier marks the delivery undelivered on its next eligible poll. At recipients, atomically deduplicate by delivery ID and update cached views conditionally on the fetched version. [Failure and replay semantics](decisions/002-queue-recovery.md)

POST appId and callbackUri to /api/v1/callback-keys to obtain a recipient signing key. Include clientId for a client subscription. Use rotate=true to obtain a new generation after initial retrieval. Retain old verification keys during the retry window. Verify the HMAC over the timestamp, newline, delivery UUID, newline and raw body. Reject stale signatures and atomically claim the delivery UUID before taking action. Acknowledge a previously processed delivery without repeating its effects. [PHP verification example](../examples/verify-callback.php)

CCS_CALLBACK_PRIVATE_ALLOWLIST maps exact hostname:port strings to allowed private addresses. The worker revalidates DNS and pins its connection. Private certificate authorities can be supplied with CCS_CALLBACK_CA_FILE. A redirect terminates the attempt. Network failures and transient server responses are retried within CCS_CALLBACK_WINDOW.

## Sensitive data

The API and workers can decrypt configurations. Protect the key volume, recovery recipient private key, database and broker credentials, and tokens. The development Compose environment uses disposable credentials. Production operators can use CCS_DB_PASSWORD_FILE and CCS_BROKER_PASSWORD_FILE in place of application environment secrets. Protect database and broker administration independently.
## Signing candidate custody

Provision the backup and release certificates independently, escrow the recovery key, and monitor the age of the externally accepted checkpoint. Migration 010 records charged wraps. Inspect `spent`, `ceiling` and `retired` in `ccs.wrap_usage` when diagnosing rejected encrypted writes. An exhausted or missing budget requires fenced recovery. Never reset its counter. [Custody runbook](key-custody.md)

## Supported database profile

Follow the [certificate installation and cutover runbook](postgres18-install.md) for PostgreSQL 18.7. Keep the source fenced until the signed restore, authenticated read and queue checks are complete. Admit target traffic only after the release decision.

## Recover an established owner account

In the owner-recovery preview, enroll after registration commits, while you still have the current owner credential. Submit JSON over HTTPS to `POST /api/v1/auth/recovery/enroll` with `appId`, `ownerId` and `credential`. Save the two returned `recoveryCodes` offline, separate from the credential. Enrolling again replaces both codes. Existing owners can enroll after migration 012 and runtime grant provisioning.

If the owner credential is lost, send `appId`, `ownerId` and one `recoveryCode` to `POST /api/v1/auth/recovery/redeem`. Save the returned `ownerCredential` and `replacementRecoveryCode` immediately. Exchange the new credential at `/api/v1/auth/token`. Recovery invalidates every earlier owner credential and its tokens. Client credentials and configuration versions are preserved. If the response is lost, use the other saved code. A previously unenrolled owner who has lost their only credential cannot use this flow.

The normal initializer applies migration 012 and grants the runtime role access to the verifier column. Each 256-bit random code is shown once. Only SHA-256 digests enter PostgreSQL. Redemption consumes the code, registers its replacement, rotates the owner credential and records an audit event in one transaction. Both routes use the authentication rate limit and no-store responses. Monitor `ownerRecovery` enrollments and redemptions in the audit stream. The backup restore command clears saved-code verifiers to prevent replay from an older snapshot. Reconcile owner credentials before promotion and enroll again afterward.
