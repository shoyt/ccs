# CCS production hardening register

**CCS-016 · Database startup · Medium · Verified in a disposable first-start fixture.** The PostgreSQL image starts a temporary socket-only server during initialization. The primary, restore and test Compose probes previously used the default socket. Each now probes TCP on loopback, matching the transport CCS needs. With initialization held open, the former primary probe reported ready and the three corrected probes waited. All three succeeded after initialization completed. A clean installer attempt also failed at initialization and succeeded on retry. Its first diagnostic was unavailable, so the precise cause of that attempt remains unconfirmed. [Regression](../tests/System/postgres-readiness.ps1)

**CCS-015 · Backup upload · Medium · Verified in the local candidate.** A backup missing its last local component reached the S3 request path on the published evaluation image. The uploader opened its components one at a time. The new uploader opens and checks all three files before sending anything, verifies that each full file can be hashed and rewound, closes every stream on failure and publishes the completion manifest last. The regression fails on the published image and passes for missing and empty components on the local candidate. The full suite passed 65 tests and 1,829 assertions. Isolated MinIO upload, interruption, retry, download and restore passed. The Ubuntu Docker Hub pull still identifies the preceding image. [Regression](../tests/Recovery/ObjectStoreTest.php) · [Candidate receipt](qualification/backup-preflight.json)

The owner's enterprise v1 mandate supersedes the earlier readiness threshold. Its [baseline and migration review](qualification/v1.md) and [machine-readable findings](qualification/findings.json) track the stricter release criteria, including independent assessment. The historical scores and tests below describe earlier evaluations.

The owner authorized replacing the GitHub evaluation version first. The single parentless `main` commit `6bd9c91b989c722acc522cf1c26a32aac90b7d3a` contains the 208-file evaluated tree. A fresh clone verified the commit, branch list, guide, report containment and all five candidate evidence hashes. Existing clones and externally retained copies of earlier synthetic reports are outside that observation.

Subsequent local work addresses CCS-004 (JWT profile), CCS-005 (subscription DNS during writes), CCS-007 (duplicate JSON and media types), and CCS-009 (build inputs and platform image comparison). The [hardening verification record](validation-verification.md) gives the evidence, compatibility changes and remaining limits for this increment. The baseline tables below preserve the state at the time of the original review.

## Decision record for the owner

Baseline date 2026-12-06. Source revision `6d2292ed5398243a5dc3ed0bcfba5c56716cbc8f`. The published Linux/amd64 beta identifies the application by digest `sha256:d52de4ef4ec6f21e6ca795475de6e3fcd4b8814dc24a52c7017256be68e28354`. All 41 files under the image's src, bin, public and database directories matched their source counterparts after newline normalization. The pre-existing local staging questionnaire sits outside that revision. The owner has no staging site.

**Qualification is on hold.** Test reports disclose synthetic owner credentials. The default service database role has cluster-wide privileges. The same build passes the regression suite. These are separate findings with separate evidence.

This is the pre-implementation checkpoint requested in mandate §23. The owner can approve increments independently. Record the approval, implementing commit, failing regression before the fix, passing regression after it, full suite result and any remaining limits against each ID below. Keep resolved rows for later review. Only the owner can accept residual risk. Final scores follow qualification.

## Baseline evidence

The checkout contained 181 tracked files. Discovery covered the contract and amendments, both ADRs, OpenAPI's 14 operations, deployment and recovery instructions, guide, application and CLI entry points, seven forward migrations and teardown, Compose variants, CI, test fixtures and historical reports. Inspection and static analysis establish review scope. Exhaustive authorization, failure and performance coverage still require the tests below.

Fresh runs used a Git archive of the named commit, disposable PostgreSQL, synthetic credentials, loopback networking for the system API, and already installed tools. Source PHPUnit used the source tree mounted into the PHP test runtime. The HTTP fixture exercised the packaged release through the development HTTP transport. Baseline outputs and image identities are in the [verification receipt](hardening-baseline.json).

| Fresh check | Result |
| --- | --- |
| PHPUnit 12.5.1 on PHP 8.6.0, unit through system directories | 46 tests, 1,550 assertions, zero errors, failures or skips |
| Local HTTP fixture | Registration and commit, authenticated read, null at old and new paths, whole-array replacement, exact numbers, no-store, auth and input limits passed |
| k6 smoke with one virtual user | 349 checks passed, 58 accepted and 58 committed updates. HTTP p50/p95/p99 were 27.6/46.4/233.0 ms. Acceptance-to-commit was 138/227.6/312.8 ms. Other review jobs shared the workstation. This short sample sets no service-level target. |
| Source and static analysis | 69 PHP files passed source checks. PHPStan 2.1.32 at level 5 passed with a 512 MiB limit. At maximum level it reported 389 file diagnostics, including 165 argument-type and 63 missing iterable-value-type findings. Each needs triage. |
| Package manifest | Composer validated the manifest with a missing-license warning. Audit exited 1 because there are no installed Composer packages. The manifest requires PHP and extensions. An OS image scan covers a different dependency set. |
| Secret handling | Git ignore/index checks passed. Trivy's offline source scan returned zero findings. Four synthetic values produced zero database/log matches across two database phases and seven service logs. A separate structured inspection of tracked k6 JSON found the disclosures in CCS-001. |
| Container vulnerability scans | Following an advisory database refresh on December 6, Trivy 0.77.0 reported zero findings for local exports of all three recorded images. The scan ran offline against the exact digests in the receipt. |
| Guide and historic evidence | The baseline HTML/PDF consistency check verified 10 pages. The committed mixed-soak file matched the SHA-256 in the release report. The prior one-hour run recorded 1,203 accepted writes, 1,174 commits and 29 conflicts. Historical restore verification decrypted 459 versions and replayed one pending operation. Neither test was repeated as a fresh long-duration qualification. |

The first system fixture omitted RabbitMQ from its selected services. Compose returned from its wait and the HTTP fixture timed out waiting for registration to commit. The repeat included RabbitMQ and passed. This illustrates the gap between API readiness and end-to-end worker progress. The first level-5 analysis exhausted its default 128 MiB allowance. Concurrent image scans contended for Trivy's cache lock. Repeat image scans ran serially. No acceptance threshold was relaxed.

## Findings and verification criteria

Severity ranks impact in the supplied deployment. “Gap” marks missing evidence or a decision, rather than a demonstrated failure. All findings remain open.

| ID / severity | Component and evidence | Remediation and closure test |
| --- | --- | --- |
| CCS-001 High, partially remediated | At the baseline revision, 26 k6 reports included an owner credential and 23 also included a JWT. The exporter serialized the complete setup object. | Both exporters and the working-tree evidence are remediated and verified. Earlier copies and retained storage remain open for operator disposition. See [credential containment](#credential-containment). |
| CCS-002 High, reproduced | [Compose](../compose.yaml) uses the cluster bootstrap user for API and workers. The disposable catalog returned true for `rolsuper` on `ccs`. The same role serves migrations and normal queries. This increases the impact of a compromised runtime credential and weakens audit protection. | Propose separate bootstrap/migration and runtime privileges. Prove normal writes, backup, clean install, upgrade and restore work. Verify runtime identities cannot alter schema, change role grants, or disable audit protections. Owner approval required for the credential and upgrade changes. |
| CCS-003 High availability impact, contract decision | [Registration](../src/Operations/Operations.php) reserves the owner and returns the sole credential after commit. Idempotent replay returns identifiers. [Lifecycle tests](../tests/Integration/LifecycleTest.php) assert the credential is absent on replay. Lookup and retry require that credential. Loss of the first response can strand a completed configuration. | Submit a recovery ADR and threat model. Prefer opt-in caller-held recovery proof established before submission. The service would store a verifier and atomically replace the credential upon authorized recovery, invalidate old access and audit the event. Design retry after loss of the recovery response too. Test commit-boundary termination, replay, concurrency, wrong proof and absence of redisclosure. |
| CCS-004 Medium, confirmed profile gaps | [Token verifier](../src/Auth/Tokens.php) fixes EdDSA and checks signature, issuer, audience and current validity. Native JSON decoding collapses duplicate members. The verifier does not process critical extensions or enforce a maximum issued lifetime. The existing [test](../tests/Security/TokensTest.php) covers only part of this surface. | Specify the closed issuer profile, required field shapes, duplicate handling, critical headers, key overlap, skew and TTL changes. Exercise it with synthetic local signing keys and test both ordinary and result-scoped tokens. Retain native primitives unless comparative evidence supports an approved dependency. |
| CCS-005 High availability impact, confirmed | [Notifier](../src/Notifications/Delivery.php) holds the delivery lock and DB transaction during DNS resolution and HTTPS. Curl's timeout starts after explicit DNS. [Version commit](../src/Operations/Operations.php) also resolves client callback names while holding the configuration lock. | Separate delivery claim, send and fenced completion. Treat ingestion DNS separately, with snapshot/version revalidation and unchanged destination policy. Observe DB transaction state during a slow receiver. Prove claim expiry, stale completion rejection, stable delivery IDs, retries, and recovery after successful remote acceptance or DB finalization failure. |
| CCS-006 Medium, confirmed classification and measurement gap | [Admission](../src/Api/Admission.php) selects the auth bucket only for token exchange. Lookup/retry also verify long-lived credentials and receive the read limit. Each source and route class updates one row per minute window. [Maintenance](../src/Workers/Maintenance.php) prunes old rows. | Cover all credential-verifying routes, with compatibility review of changed limits. Measure same-source, shared NAT and distributed load across replicas with row wait time, table size and boundary bursts. Preserve fail-closed DB behavior and the trusted FastCGI peer address. |
| CCS-007 Medium, contract gap | [HTTP entry](../public/index.php) parses JSON on POST without enforcing the advertised media type. [Status](../src/Api/Service.php) returns raw PostgreSQL timestamps on two fields while delivery fields explicitly format UTC. Native object decoding also needs a documented duplicate-member policy. | Crosswalk the 14 operations against actual on-wire results, including wrong tenant/client, 4xx/5xx envelopes, one-time results, duplicates, numerics, and media types. Submit compatibility decisions before tightening accepted requests. |
| CCS-008 Medium, recovery evidence gap | [Restore verifier](../bin/backup.php) decrypts snapshots and replays pending work. Its receipt alone cannot establish restored authorization, denial after revocation, one-time consumption, complete audit or callback continuity. | Restore a deliberately seeded fixture and assert each state through the appropriate API/DB boundary. Measure age of recovered data and time from simulated loss to authenticated service. Account for lost post-backup commits and callback reconciliation. |
| CCS-009 Medium, confirmed build variability | Both [application](../docker/Dockerfile) and [service](../docker/service.Dockerfile) builds upgrade against mutable Alpine repositories. Rebuilding the PostgreSQL and RabbitMQ tags produced local IDs different from the prior scan records. | First record resolved package manifests, base and output digests for each controlled refresh. Compare independent rebuilds, scan the exact artifacts, and promote by digest. Evaluate immutable inputs against patch freshness. Changes to distribution of service images require approval. |
| CCS-010 Medium, confirmed quality and release gaps | [CI](../.github/workflows/ci.yml) covers integration, guides, broker and smoke tests. It lacks a gate for report contents, strict static analysis, and an overall attestable release decision. The source fixture has no coverage driver in its runtime. | Gate exported evidence, static checks, scans and exact source/image identity. Track unsupported checks explicitly, exercise critical branches behaviorally and seek approval before adding a coverage driver. |
| CCS-011 Medium, operational evidence gap | [Health and metrics](../public/index.php) expose DB readiness, work age and role heartbeats. The broker-omitted baseline reached readiness while accepted work could not complete. FastCGI and restore records do not establish a live certificate, on-call alert delivery, recovery custody or site RPO/RTO. | Define separate degraded-state and end-to-end checks so recoverable broker loss can still allow durable admission. Verify alerts, thresholds, TLS and off-host restore on staging when it exists. |
| CCS-012 Medium, crypto review gap | [Envelope](../src/Crypto/Envelope.php) uses fresh DEKs, random 96-bit IVs and contextual AAD. [Key store](../src/Crypto/KeyStore.php) retains wrapping keys. [Recipient](../src/Recovery/Recipient.php) uses ML-KEM-768 and HKDF. These observations identify primitives and bindings. | Inventory invocations per wrapping key, rotation/retirement and retained backups. Test context substitution, malformed records, restore across rotations and trusted recipient provisioning. Document provenance and obtain independent human review of the full construction. |
| CCS-013 Medium, verification gap | Schema and source include immutable snapshots, an append-only audit trigger, a composite current-version FK and outbox rows. Performance evidence includes a large-document read tail and limited load at two replicas. Query plans and row-lock waits are missing for several critical paths. | Capture representative plans, storage/cardinality, lock waits and connection utilization before selecting indexes or refactoring. Test interrupted upgrades and restore to supported schemas. |
| CCS-014 Low, documentation and evaluation | Guide described reports as publishable, despite CCS-001. Verification records are predominantly local. The requirements matrix groups related invariants rather than tracking each mandate gate. | Guide warning added at baseline. Complete a clean synthetic evaluator walkthrough, durable coverage mapping and human-readable decision history. Close after the report leak is remediated and evaluation is independently repeatable. |

## Production qualification

Release qualification after the containment push includes a callback change on top of `fb8c76f`. Migration 008 and the notifier release the row lock before DNS and HTTPS, check ownership before recording the outcome, and preserve stable external delivery IDs. The new receiver regression failed against the beta baseline and passed after the change. The complete source PHPUnit run passed 46 tests and 1,565 assertions. This covers notifier expiry and supersession. Client callback DNS during configuration normalization, process interruption during finalization, the exact final image, fresh soak, staging and human review remain open.

The owner requested review before changing the database roles and approved designing optional bootstrap recovery. Both proposals await review. [Database upgrade](decisions/003-database-role-upgrade.md) · [Registration recovery protocol](decisions/004-bootstrap-recovery.md)

The local callback candidate image index is `sha256:b35c8158278f4dea666ed5f939a5495f4a325c174d90db76211d7b491aab37c6`, with image configuration `sha256:804c065e989be109093112d20052076618032072339326f616f7978777c77ebf`. The packaged application and migrations passed the same 46 tests and 1,565 assertions using the release-test Compose override. PHPStan level 5 and source checks passed. The candidate source secret scan and separate offline Trivy vulnerability and secret scans of the exported image returned zero findings. The report gate accepted all 50 tracked JSON reports. This evidence predates implementation of either proposed design and will need renewal for the final digest.

The publication target is one owner-visible Git branch with a single parentless snapshot and one versioned application tag on Docker Hub. Stage the clean candidate from an explicit tracked-file inventory, review examples and binary assets, run local source, report, image and layer checks, and verify an installation from that exact digest. Preserve the PostgreSQL and RabbitMQ service dependencies. Before cutover, verify repository write/default-branch controls, registry tag enumeration and removal rights, and coordinate existing clones. A successful cutover requires independently reading back the remote refs, root commit, tag list and manifest digest. Git history rewriting does not erase clones, cached objects or external backups.

## Approved hardening increment, December 6, 2026

The owner approved the PostgreSQL role split (CCS-002) and optional registration recovery (CCS-003), and corrected the PHP namespace to `CCS`. The findings table above records the original baseline. This increment is in the working tree based on `fb8c76f`.

| Finding | Implementation and current evidence | Remaining qualification |
| --- | --- | --- |
| CCS-002, high | Production Compose isolates the administrator, runtime and backup secrets. A pinned-beta installation with a committed version passed the explicit upgrade. It preserved the version, rejected the former administrator password on a fresh TCP connection and completed an authenticated FastCGI write/read. A second exercise restored the on-disk password/checkpoint state found after database rotation and before file promotion. The installer resumed and the authenticated probe passed. The production-profile test verified effective catalog privileges, service mounts and a read-only backup followed by isolated restore. | Host ACLs, off-host recovery custody and a staging cutover with the operator's infrastructure. The development and PHPUnit profiles still use a disposable administrator. |
| CCS-003, high availability impact | Enrolled registrations can recover by replacing the owner credential. PHPUnit exercised invalid scopes, expiry, loss and replay of both responses, duplicate and competing replacements, transaction rollback, first-use closure and old-credential rejection. The HTTP test exercised both recovery routes through the front controller. | Human review of the bearer-proof protocol and hardening outside these two findings remains open. Callers that skip enrollment and lose their one-time registration credential still face the original limitation. |

The packaged candidate with local Docker image ID `sha256:1f68e6d4284b1e48a99789d45ed93b5fb3bda70e7ab4faea294f0445ddf99119` passed 51 PHPUnit tests and 1,681 assertions using the release-test Compose override. PHPStan level 5 passed on that image. The HTTP and production-profile checks passed on the preceding build before a CLI-only change to default a missing argument vector to an empty array. The pinned-beta upgrade exercised the revised initializer. The source check reported zero findings. The Git index check covered 38 private paths, and the report gate accepted 50 JSON reports.

The Windows installer test passed two installs and two authenticated reads. It checked all eight application service images, preserved seven protected files and the original version on rerun, and refused a missing secret. An earlier probe referenced the transient image ID from before a rebuild. The corrected probe resolves the running API container's image reference on each invocation. Offline Trivy reported zero vulnerability findings on the local candidate image export and zero secret findings in the source snapshot. Both editions of the 11-page guide passed the PDF consistency check. All 20 PowerShell files parsed and their project-defined functions used lower camelCase.

Reproduce with the PHPUnit command in [requirements.md](requirements.md), [the production profile test](../tests/System/production.ps1) and [the upgrade test](../tests/System/database-upgrade.ps1). Pass the trusted checkout containing the published beta installer to the latter using `-BetaCheckout`. The upgrade test creates a separate Compose project, uses synthetic secrets and checks the retired password without printing it. Use [the installer test](../tests/System/installer.ps1) for fresh installation, rerun and missing-secret refusal. Generated credentials and raw test transcripts stay out of the repository.

## Release candidate verification

The December 6 Bearer-scheme candidate has local image digest
`sha256:c86656b7fdffb5a36fa3b0b7bbd1b107a555fd03736f559ddc406eabf0689bee`.
The one-hour soak passed 53,801 checks, with all 1,198 accepted updates reconciled in PostgreSQL and no service restart. The 48 packaged runtime files matched the source snapshot. The packaged regression suite passed 51 tests and 1,703 assertions. CCS-005 now has verified interrupted callback finalization, CCS-006 has shared-source admission measurements, and CCS-008 has restored authorization, historical version, audit, callback and replay evidence. Read the [candidate qualification](release-qualification.md) for evidence and remaining engineering, security and staging gates. External production sign-off remains open.

## Credential containment

On 2026-12-06 the owner approved reporter fixes, report sanitation, regression checks and an inventory of surviving test environments, followed by publication of the fixes. GitHub main was independently read back at `fb8c76f0cf21e8d596c611a93b65bd4429d86aaa` after the fast-forward push. The published parent revision retains the original reports. The push used the repository's release-automation identity. The 15 existing test volumes remain pending owner disposition.

The workload and race scripts now use a [shared exporter](../tests/load/report.js). It copies numeric aggregates from known metrics, the checks threshold outcome, counts for named checks, and elapsed time. The [offline regression](../tests/load/report-test.js) calls both reporters with private markers in setup state, metric names, labels and nested fields. It checks the file and console output and confirms that failed checks and a failed threshold survive export. The [report gate](../tests/Security/report-containment.php) scans tracked JSON reports plus any explicit report paths supplied on the command line. CI runs it before the build and after the smoke run.

The new gate initially rejected 26 of the 50 tracked reports. After removing setup state, all 50 passed. A comparison against the original Git blobs at `6d2292ed5398243a5dc3ed0bcfba5c56716cbc8f` verified every remaining decoded field, value and array order in all 50. The release receipt now references the sanitized mixed-soak file. This records a change of artifact bytes to the original one-hour measurement.

| Mixed-soak artifact | SHA-256 |
| --- | --- |
| Original in the baseline revision | `13b0a3b94cb7fa1187b8ccaf05cb6f3822b107c5c1ab667e3308d9938bcda51e` |
| Sanitized working-tree file | `29a37637d18ba31da76c5a5adde514a8ae1dde26bd234c83afe952ac75c552a9` |

The PHP regression suite passed 46 tests and 1,550 assertions. The live HTTP contract, worker termination before and after commit, expired broker reference replay, and broker outage fixtures passed. The final reporter runs against the pinned beta passed 372 smoke checks and 112 race checks. The gate accepted all 50 historical reports and both new outputs. Separate negative fixtures with a credential-shaped value, a JWT-shaped value and a nested authorization field each failed the gate as expected. The historical one-hour soak measurements were compared in full. The new live tests were short smoke and concurrency runs. The regenerated guide passed its ten-page HTML/PDF consistency check.

Before starting the new test fixtures, both local Docker contexts pointed to the same engine. Inventory found zero containers, including stopped containers. Fifteen named test volumes remained across the following Compose projects.

| Project | Retained volumes |
| --- | --- |
| ccs-system-4832 | PostgreSQL, RabbitMQ, keys, backups and two scheduler state volumes |
| ccs-system-final | PostgreSQL, RabbitMQ and keys |
| ccs-system-review | PostgreSQL, RabbitMQ and keys |
| ccs-test-final | Test keys |
| ccs-test-fpm-4832 | PostgreSQL and keys |

The resource samples for the release soak name `ccs-system-release-mxavb3di`. The engine had no containers or project-labeled volumes for that name. Volume metadata alone cannot establish which other fixtures accepted a particular credential. Restoring old database and key volumes together could restore access. The inspection used resource metadata only. Owner decisions remain for disposal or isolated credential invalidation, published Git history, clones, CI artifacts and off-host backup copies.

Run `php tests/Security/report-containment.php` in the Git checkout. Supply additional generated report paths as arguments when their filenames are untracked. Run the exporter fixture with `docker run --rm --network none -v "${PWD}/tests/load:/scripts:ro" grafana/k6:1.2.3 run --quiet /scripts/report-test.js` from PowerShell. Keep evidence exports from older versions private.

## Contract decisions

The original v2 contract requires a callback on every put. The owner amendment makes it optional and preserves authenticated status. Full replacement, recursive partial merge including explicit nulls, whole-array replacement and the `CCS` namespace remain acceptance criteria. PostgreSQL remains authoritative. A configuration transition commits once per operation. External notifications may be accepted more than once and require receiver-side transactional deduplication.

For CCS-003, the current unauthenticated registration establishes no independent identity outside the returned credential. An administrator can assist only if there is independently established ownership evidence. A key identifying an idempotent request provides no such proof. Existing registrations lacking both credential and prior proof have no safe automatic reassignment path under this contract. Caller-generated proof changes the registration contract and needs specific approval. A completely new anonymous registration can be appropriate when its creator can discard the old configuration, but it does not restore the original record.

The v2 schema sketches database job records for rotations and backups. The current implementation uses a protected key ring, batched scans and mounted scheduler checkpoints. The state survives some failures differently. Trace each required behavior and record an ADR or gap before declaring the representations equivalent. The mandate's 95% coverage target is conditional on tool support. Component isolation, signing and software bills of materials must use approved tooling or receive permission first.

## Proposed increments, in approval order

| Priority | Work and trade-off | Exit evidence |
| --- | --- | --- |
| 1. Security and data integrity | Contain CCS-001 first. Then design database role separation, token profile, per-operation authorization matrix and cryptographic review (002, 004, 012). Keep owner recovery as a separate approval. | Credential-free artifacts, privilege tests on clean and upgraded installs, cross-app/client denial matrix, reviewed key lifecycle and recorded open risks. |
| 2. Functional correctness | Decide first-response recovery (003) and reconcile HTTP behavior (007). Preserve established request semantics and old clients. | Owner-approved recovery/compatibility ADRs, deployed HTTP fixtures and exact JSON round trips. |
| 3. Concurrency and failure recovery | Fence delivery finalization (005), preserve PostgreSQL commit-before-ACK and extend restore checks (008). An in-memory claim cannot recover across process loss. Holding the row lock over HTTP makes callback latency a database cost. | Two notifiers, lost lease, kill on each boundary, stable external IDs, no stale DB writes, and functional isolated restore. |
| 4. Verification | Extend the existing requirement map, gate each regression and record immutable inputs (010). | Full suite plus per-finding tests, source/image receipts, no unexplained skips, branch evidence and remaining coverage gaps. |
| 5. Performance and scalability | Measure admission and query contention (006, 013). Compare against the same hardware and dataset, including separate HTTP/FastCGI results. | Query plans, lock waits, replicated load, independent writes, deadline and saturation results, mixed soak and resource samples. |
| 6. Maintainability | Triage maximum-level PHPStan output by cause. Type the DB/auth boundaries first and split orchestration only where an invariant gets easier to enforce. | Reviewed type contracts and tests, increasing practical analysis level without blanket suppressions. |
| 7. Deployment and operations | Close artifact, privilege, health, restore and staging gaps (002, 008–011). Keep the owner's FastCGI proxy. | Digest-specific install/upgrade, patch policy, rollback evidence, staged TLS and alerts, measured RPO/RTO and custody review. |
| 8. Documentation and portfolio | Update the matrix, code-linked diagrams, evaluator path and both guide editions after each approved change (014). | Clean walkthrough with synthetic data, regenerated and checked PDF, final dimension-by-dimension assessment and explicit external dependencies. |

For the notification increment, use two short transactions around external I/O. Claim with a database-clock expiry and a fresh fencing token. Retain the delivery ID, event and key generation. Finalize only for the matching current claim under the agreed expiry policy. Reclaim abandoned work or classify it terminal when its retry window closes. A crash after remote success may cause a repeat send. A DB fencing token protects local state, while the recipient deduplicates the stable delivery ID. Existing callback signatures and public status fields remain compatibility requirements.

## Failure modes and remaining qualification

| Failure | Existing detection and recovery | Evidence still needed |
| --- | --- | --- |
| API or worker dies around database commit or broker ACK | Durable PostgreSQL operation, outbox replay and operation/version locks. Existing ACK-boundary and restart fixtures exercise duplicate references. | Lost first response with a recoverable owner identity and concurrent credential changes. |
| Broker, dispatcher or network unavailable | Durable backlog and oldest-pending metrics. Republish after DB-clock lease expiry and reconnect. | End-to-end alert with sustained workload and independent replica health. |
| Callback DNS/TLS/recipient stalls or finalization fails | Persistent pending row, signed stable delivery ID and retry window. | Fenced claim recovery, bounded network work, receiver deduplication and terminal audit at all crash boundaries. |
| Database, disk, keys or host unavailable | Requests can fail with 503. Committed state depends on durable PostgreSQL and matching keys. Restore verifier runs in isolation. | Disk-full and cold-host tests, clean rollback, off-host recovery, missing-key alarm and measured recovery objectives. |
| S3 or maintenance interrupted | Local archive, resumable upload ID, scheduler checkpoints and batched key rewrap. | Real alert routing, custody, retention at rotation boundaries and full restored authorization matrix. |

Use the [v2 requirement matrix](requirements.md) for existing requirement-to-test links. Mandate §§4–5 map to CCS-002/005/010/013, §6 to 001–006/012, §7 to 003/007, §§8–10 to 002/005/008/013, §11 to 006, §12 to 008/011/012, §§13–14 to 006/010/013, §§15–17 to 001/002/009–011, and §§18–19 to 014. §§20–22 remain pending release qualification. In the final assessment, score all twelve dimensions separately against their named criteria, evidence, unresolved risks, unverified assumptions and required external validation.

Security review references include [OWASP object-level authorization](https://owasp.org/API-Security/editions/2023/en/0xa1-broken-object-level-authorization/), [IETF JWT best practices](https://www.rfc-editor.org/rfc/rfc8725), [JWS critical headers](https://www.rfc-editor.org/rfc/rfc7515#section-4.1.11), [NIST FIPS 203](https://csrc.nist.gov/pubs/fips/203/final) and [NIST SP 800-227](https://csrc.nist.gov/pubs/sp/800/227/final).

## Repeat the baseline

Use a disposable Git archive of the source revision in the receipt. Run the Git index test in the actual checkout. The archive excludes the working installation's mounts and credentials. Use the local image digests and PHAR hashes in the receipt. Raw k6 output must stay in the disposable directory under restricted access. Only the explicitly selected numeric metrics belong in a verification receipt.

The following are PowerShell commands for the source suite and analyzer, from the archived tree with already provisioned tools. Check the exit code of each invocation. The final analysis deliberately exposes the outstanding strict diagnostics.

```powershell
$project = 'ccs-test-' + [guid]::NewGuid().ToString('N')
$env:CCS_TEST_PASSWORD = [guid]::NewGuid().ToString('N')
$unit = Join-Path $env:TEMP 'ccs-phpunit-12.5.1.phar'
$stan = Join-Path $env:TEMP 'ccs-phpstan-2.1.32.phar'
$runtime = 'sha256:015e4cc7882dd16f1f06ad2c2ccace75f41965cd2a408ada2fda0aadf8827e45'
try {
    docker compose --project-directory . -p $project -f deploy/compose.test.yaml run --rm --pull never -v "${unit}:/tmp/phpunit-12.5.1.phar:ro" tests
} finally {
    docker compose --project-directory . -p $project -f deploy/compose.test.yaml --profile tests down --volumes
}
docker run --rm --network none -v "${PWD}:/app:ro" $runtime php scripts/check-source.php
php scripts/build-guide.php --check
docker run --rm --network none -v "${PWD}:/app:ro" -v "${stan}:/tmp/stan.phar:ro" $runtime php /tmp/stan.phar analyse --memory-limit=512M --no-progress --level=5 --autoload-file=bootstrap.php src bin public
docker run --rm --network none -v "${PWD}:/app:ro" -v "${stan}:/tmp/stan.phar:ro" $runtime php /tmp/stan.phar analyse --memory-limit=512M --no-progress --level=max --autoload-file=bootstrap.php src bin public
```

For the system measurement, use a fresh `ccs-system-` project name, random disposable `CCS_DB_PASSWORD` and `CCS_BROKER_PASSWORD`, and `CCS_LOCAL_PORT=0`. The recorded invocation used the following commands from the same disposable source directory.

```powershell
$project = 'ccs-system-' + [guid]::NewGuid().ToString('N')
$env:CCS_LOCAL_PORT = '0'
$env:CCS_DB_PASSWORD = [guid]::NewGuid().ToString('N')
$env:CCS_BROKER_PASSWORD = [guid]::NewGuid().ToString('N')
$env:CCS_REPORT = 'review-smoke'
try {
    docker compose -p $project -f compose.yaml -f deploy/compose.release.yaml up --no-build --pull never -d --wait --wait-timeout 120 rabbitmq api worker dispatcher notifier maintenance
    docker run --rm --network "${project}_default" -v "${PWD}:/app:ro" $runtime php tests/System/http-contract.php
    docker compose -p $project exec -T postgres psql -U ccs -d ccs -Atc 'SELECT current_user,rolsuper FROM pg_roles WHERE rolname=current_user'
    docker compose -p $project -f compose.yaml -f deploy/compose.load.yaml run --rm --pull never k6
    powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File tests/Security/plaintext.ps1 -Project $project
} finally {
    docker compose -p $project down --volumes
}
```

For the scan baseline, run `scripts/scan-secrets.ps1` in the archive. Run `scripts/scan-image.ps1` serially for each of the three image identities in the receipt with distinct local report names. Record the advisory database timestamp. Use the [existing reproduction instructions](requirements.md) for the historical recovery, scale, soak and installation runs.
## Signing and recovery increment

V1-003 and V1-004 track the approved implementation, local results and outstanding external checks. The upgrade drill identified a stale administrator credential on secondary quota connections during resumed password promotion. The initializer now uses the already accepted mounted credential on those connections. [Results](qualification/custody-verification.json) and [operator procedure](key-custody.md)

