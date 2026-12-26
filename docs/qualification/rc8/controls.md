# rc.8 control and test traceability

Use the rows below with [the original verification matrix](../../requirements.md), [architectural decisions](../../decisions), [security invariants](../security-invariants.json), [failure modes](../failure-modes.md), [cryptographic inventory](../cryptographic-inventory.json), [framework map](../framework-map.md) and [reviewer handoff](recovery.md). Each source is relative to the repository root. Earlier evidence retains its original revision.

## Architecture and consistency

| Invariant | Enforcement | Automated exercise | Operational implication |
| --- | --- | --- | --- |
| Only a version-checked snapshot becomes current | Operations.php, Template.php, PostgreSQL transaction and history uniqueness | WritersTest, ConfigurationWriteTest, LifecycleTest | Conflicting writes require a fresh read and expectedVersion. |
| Clients resolve one tenant-scoped view; owners define the graph | Service.php, snapshot lookup, client overlay derivation, migration 014 | ConfigurationLayersTest, ClientEditTest, http-contract.php | Empty overlay inherits the full ancestor chain. GUI permissions are secondary to server checks. |
| Accepted work survives message redelivery | Operations.php, operation and transactional outbox rows | WritersTest, ack-boundary.ps1, broker-outage.ps1 | Poll operation status and reuse the idempotency key when retrying submissions. |
| A saved code replaces owner credentials once | OwnerRecovery.php holds the application lock; redemption, retirement, audit and notices share a transaction | OwnerRecoveryTest, CallbackDeliveryTest, pg-cert-login.ps1 | Keep the second code offline for a lost response. Re-enroll after restore. |
| Callback delivery is retryable; external effects need receiver deduplication | Delivery.php, claim lease, stable delivery ID and delivery window | CallbackDeliveryTest, restored-access.php | Record the delivery ID durably before returning success. Review expired deliveries. |
| Restore refuses an unreconciled credential state | RecoveryWitness.php and backup.php before key installation or replay | RecoveryWitnessTest exercises multi-page history, stale digests and incomplete witnesses. pg-cert-login.ps1 restores two signed recovery points. | Keep failed targets fenced. A valid signature alone cannot establish currency. |
| A release is bound to source, images, reports and custody | SignedBundle.php, ReleaseQualification.php, TierOneRecovery.php | ReleaseQualificationTest, TierOneRecoveryTest, signed-bundles.sh | Keep offline signing separate from report production. Reject equality at the 900-second boundary. |

## Authorization matrix

`tests/System/route-access.php` assigns every OpenAPI operation to a credential mode and fails on unclassified or duplicated operations. It classified 20 routes and verified 18 JSON rejections across all nine bearer-only routes. The principal and state checks below exercise additional authorization decisions.

| Action | Allowed scope | Rejection / exceptional state | Verification |
| --- | --- | --- | --- |
| Register using put; lookup/retry pending registration | Unauthenticated creation; bound long-lived credential for operation lookup and eligible failed create retry | Keys, application identity, expiry and terminal state constrain retry | AdmissionTest, RetryTest, RegistrationRecoveryTest |
| Registration recovery status or replacement | Holder of matching scoped registration proof | Closed/retired proof or obsolete generation refused | RegistrationRecoveryTest, restored-access.php |
| Exchange /auth/token | Active owner or client credential for the specified identity | Wrong tenant, expired, revoked and retired credential refused; pending access limited to documented bootstrap actions | LifecycleTest, CredentialRotationTest |
| Enroll / redeem established owner recovery | Current owner credential for enrollment; matching owner, application and saved code for redemption | Invalid/replayed code denied; re-enrollment retires old set; restore retires saved codes | OwnerRecoveryTest, pg-cert-login.ps1 |
| Get current, historical, base, template, inheritance, resolved, path selection | Owner reads own application and retained versions; client reads only own current resolved view | Other clients, base and historical version selector denied to client | Service.php, LifecycleTest, http-contract.php |
| Search history; put, revoke, restore, revert, graph/client registry management | Owner scope for existing application; compare expected version at commit | Client cannot add siblings or assign a parent. Configuration state limits mutation | RevocationTest, WritersTest, http-contract.php |
| Submit client-overlay | Current active client, own overlay only | Ancestor and sibling configuration changes excluded; retirement before commit invalidates authority | ClientEditTest, http-contract.php |
| GET operations/{id} | Owner scopes to own app; client scopes to submitting credential | Unknown or out-of-scope operation hidden; client projection excludes delivery and credential-result details | Service.php, http-contract.php |
| Provision, rotate, revoke credentials; consume result | Owner manages own clients; client can rotate self; result-token scope limited to its result | Unrelated identity or already-consumed result refused | CredentialRotationTest, restored-access.php |
| Callback keys | Authorized application receiver scope and generation | Administrative notice signing key remains a separately mounted secret | CallbackDeliveryTest, CallbackKeys.php |
| Console, health, metrics | UI available before sign-in. API enforces data scope. Operational metrics require separate metrics credential | Health access does not grant template, identity or cross-tenant access | pg-cert/controller.php, http-contract.php |

## Sensitive data and custody

| Material and origin | Consumers and storage | Retirement, recovery and output boundary |
| --- | --- | --- |
| Applicant-supplied JSON, overrides and historical snapshots | Caller, API and worker; encrypted version and operation payloads in PostgreSQL | Revoke access through CCS. Retention and restore cover encrypted history. Avoid logging request bodies and resolved values. |
| Issued owner/client credential, saved recovery code and JWT | Caller stores issued values; CCS authenticates verifiers and signs scoped tokens. Recovery code digests live on the configuration row | Rotate/revoke, single-use redemption and restore invalidation. Keep codes and credentials out of URLs, exceptions, receipts and build output. |
| Root, wrapping and signing key rings | Restricted service key mounts, dedicated backup recipient and independently pinned signer/checkpoint | Reserve before wrap, rotate by role, provision fresh active wrap keys before replay. See key-custody.md and cryptographic inventory. |
| Certificate private keys, administrative receiver secret and metrics token | Identity-specific files. Notifier alone needs the notice key, metrics caller gets its separate bearer | Replace using the deployment trust procedure. Recovery notice key stays outside snapshots and tenant-accessible key retrieval. |
| Recovery archive, witness, receipt ledger and recipient private key | Encrypted archive repository, separate custodian and independent observer | Keep independent copies and access records. Publish only sanitized counts, durations, subject digests and outcomes. |

A compromised PHP application can disclose any resolved value or credential it can read. Keep application identities separate, fetch only needed paths over verified TLS, hold results in process memory for the documented lifetime, and suppress bodies, headers and configuration values in traces, dumps and error pages. Keep revocation and incident response available to the owner. Server-side encryption and inheritance cannot retract copies already held by an application.
