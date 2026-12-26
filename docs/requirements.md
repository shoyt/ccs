# CCS implementation and verification record

## Write precondition

The owner selected `version` for reads and writes. After a read at version 7, an owner or client editing its configuration sends `"version": 7`. CCS assigns version 8 at commit. Omit the field on initial registration. When upgrading from the December 26 refresh, update callers and the console together. Older callers using the superseded write field receive an error. Stored history, pending operations and idempotency records retain their existing encoding.


On the configuration-layers branch, the owner's extension to requirements 2.6–2.11 versions an application's layer graph and assignments together with its template. Tests cover parent edits, sibling isolation, cycle rejection, historical reads and revert. [Decision and API example](decisions/013-configuration-layers.md) · [Integration tests](../tests/Integration/LifecycleTest.php)

The supported installer uses patched PostgreSQL 18.7, TLS 1.3 and certificate-only network logins with exact role maps. Release requires a passing certificate-only transport check on the candidate. [Installer and migration evidence](qualification/postgres18-install/README.md)

The [rc.6 qualification record](qualification/rc6/README.md#remaining-qualification) tracks the current reports and outstanding release gates. The [earlier hardening register](qualification/hardening-matrix.md) and receipts below describe the candidates tested at the time.

The report containment check reads staged Git objects as well as working and untracked publishable reports. A sanitized working copy cannot mask an earlier staged credential. The regression fixture exercises that case in a disposable Git repository.

The next local revision applies a closed JWT header profile, rejects duplicate JSON members on HTTP ingress and validates client callback destinations before acquiring write locks. The build gate checks package identities and compares clean platform manifests for all three distributed services. See the [design and compatibility decision](decisions/005-validation-and-builds.md), [hardening evidence](validation-verification.md) and [staging procedure](staging.md). The December 6 qualification results below apply to the earlier GitHub evaluation snapshot.

The API and protected metrics endpoint accept any casing of the `Bearer ` prefix and validate the supplied token exactly. HTTP contract tests exercise lowercase, uppercase and mixed-case schemes, malformed prefixes and altered tokens.

The December 6 local image `sha256:c86656b7fdffb5a36fa3b0b7bbd1b107a555fd03736f559ddc406eabf0689bee` passed the [HTTP contract](../tests/System/http-contract.php), six metrics authorization checks, the packaged PHPUnit suite (51 tests, 1,703 assertions) and the one-hour soak (53,801 checks). The [candidate qualification](release-qualification.md) records failure recovery, performance, reproducible commands and staging gates.

The source candidate uses the `CCS` PHP namespace and lower camelCase for project-defined PowerShell functions.
Optional registration recovery binds a caller-generated proof commitment and idempotency key in the initial transaction.
PostgreSQL serializes credential replacement and first owner authentication. Each request ID can disclose a replacement once.
See the [protocol](decisions/004-bootstrap-recovery.md), [integration tests](../tests/Integration/RegistrationRecoveryTest.php)
and [concurrency tests](../tests/Concurrency/WritersTest.php). The production role matrix lives in
[runtime-grants.sql](../database/runtime-grants.sql). The [upgrade decision](decisions/003-database-role-upgrade.md)
describes administrative credential custody and the cutover. Earlier release results below identify the beta.

This record follows section 2 of the [v2 contract](../PROJECT_CCS_AGENT_SPEC.md) and the [owner amendments](../AGENTS.md). It describes local verification with synthetic data on December 5, 2026. Production deployment, the owner's TLS configuration and independent human security review are separate acceptance steps.

| Requirement | Implementation | Executable evidence |
| --- | --- | --- |
| 1–3. Owner and asynchronous registration | `Operations::accept` reserves the two public identities, hashes the one-time bootstrap credential and durably records work before HTTP 202. Status and authenticated retry use the original operation. | [Lifecycle](../tests/Integration/LifecycleTest.php), [HTTP smoke](../tests/System/http-contract.php), [API and database restart](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/restart.json) |
| 4. Idempotency | PostgreSQL serializes a supplied key, checks the digest of a sorted request and returns the original operation. Duplicate registration never reissues the credential. | [2, 10 and 100 duplicate submissions and 100 competing updates](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/races.json) |
| 5–6. Integrity and versions | Migrations enforce keys, relations, current-version consistency, uniqueness and immutable payloads. A configuration lock covers version, registry reconciliation, snapshot, audit and delivery creation. Revert appends a version. | [Schema](../tests/Integration/SchemaTest.php), [migration round trip](../tests/Integration/MigrationsTest.php), [concurrent writers](../tests/Concurrency/WritersTest.php) |
| 7–8. Template and overlays | Full writes replace. Partial writes merge before normalization. Missing keys survive, null creates or replaces a value, and arrays replace whole. Normalization removes the exact owner ID from the registry. Resolution applies exclusions after merging. Exact JSON numbers survive encryption and response encoding. | [Merge properties](../tests/Unit/ConfigurationWriteTest.php), [resolver](../tests/Unit/ResolverTest.php), [number fidelity](../tests/Unit/DocumentJsonTest.php), [HTTP round trip](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/http-contract.json) |
| 9–10. Registry and revocation | Full replacement reconciles the complete registry. Partial updates preserve omitted clients. Individual removal followed by reintroduction issues fresh credentials. Configuration revoke and reinstate preserve client and owner credentials. | [Lifecycle](../tests/Integration/LifecycleTest.php), [in-flight requests during revocation](../tests/Concurrency/RevocationTest.php) |
| 11–13. Reads and pointers | Owner views include template, base, client resolution and retained history. Live client reads select only the current authorized view. Multi-path reads collect all errors before returning. JSON null and a missing path have distinct outcomes. | [Resolver](../tests/Unit/ResolverTest.php), [200 seeded pointer cases](../tests/Unit/PointerPropertyTest.php), [mixed read/write workload](../tests/load/workload.js) |
| 14–15. Credentials and tokens | RFC 9964 ML-DSA-65 JWTs include a key ID, expiry and credential identity. The approved signing migration replaces existing Ed25519 sessions through credential exchange. Hashed credentials support rotation and overlap. A client rotating with zero overlap can claim the new secret once using a JWT limited to that specific result. | [Tokens](../tests/Security/TokensTest.php), [credential rotation](../tests/Integration/CredentialRotationTest.php), [concurrent revocation](../tests/Concurrency/RevocationTest.php) |
| 16–17. Optional callbacks | Each operation persists its outcome. Supplying a callback adds a signed delivery for its terminal outcome. Each client subscription is independent. Delivery enforces HTTPS, checks resolved addresses, pins the destination, rejects redirects and persists retry/exhaustion state. | [Destination policy and signing](../tests/Security/CallbackTest.php), [TLS receiver with success, conflict, failure, redirect, timeout, 410 and 503](../tests/System/CallbackDeliveryTest.php) |
| 18. Durable asynchronous work | PostgreSQL holds encrypted work and its outbox entry. RabbitMQ transports a UUID. The dispatcher requires a publish receipt. The worker acknowledges after commit. A per-key lock deduplicates requests and a separate admission lock bounds concurrent submissions. | [Broker outage](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/broker-outage.json), [before-commit and after-commit/before-ACK kills](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/ack-boundary.json), [backpressure](../tests/Integration/AdmissionTest.php), [retry and dead-letter](../tests/Integration/RetryTest.php) |
| 19. Encryption and rotation | Each version, pending payload and one-time result gets a fresh AES-256-GCM data key. Protected mounted keys wrap data keys. Coordinated rotation and batched verification preserve historic decryptability. Recovery recipients use ML-KEM-768. | [Design and review checkpoints](threat-model.md), [tamper tests](../tests/Security/EncryptionTest.php), [interrupted rewrap](../tests/Recovery/RotationTest.php), [archive and recipient](../tests/Recovery/ArchiveTest.php) |
| 20. Backups | The daily writer encrypts a PostgreSQL dump and a matching key-store backup, applies retention and optionally uploads to S3 over HTTPS. The weekly verifier restores into isolated PostgreSQL, verifies decryption and replays eligible outbox work. An S3 outage preserves the scheduled backup ID for retry. | [Local restore and replay](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/restore.json), [MinIO outage and restore](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/s3-restore.json), [scheduled writer and verifier](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/scheduler.json), [retention](../tests/Recovery/RetentionTest.php) |
| 21. Transport and sensitive data | The production backend uses PHP-FPM behind the existing proxy. The API rejects unauthorized reads and sends no-store headers. Queue messages carry work references. Both k6 reporters export aggregate measurements. The corrected historical reports preserve the original measurements. | [Report verification](#sharing-load-test-results), [report gate](../tests/Security/report-containment.php), [FastCGI probe](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/fastcgi.json), [HTTP contract](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/http-contract.json), [Git index check](../tests/Security/gitignore.ps1) |

## Candidate callback verification

Migration 008 in the local release candidate moves callback DNS and HTTPS outside database transactions. Expired and superseded workers cannot finalize the delivery. The TLS integration fixture demonstrates row availability during HTTPS and matching payloads and IDs on replay. [Callback decision](decisions/002-queue-recovery.md) · [Regression](../tests/System/CallbackDeliveryTest.php)

## Sharing load test results

Run `php tests/Security/report-containment.php` from the Git checkout. Pass any additional generated JSON report paths as arguments. Both k6 reporters publish selected numeric measurements and check outcomes. CI exercises both exporters and checks the tracked reports and generated smoke report.

Earlier revisions serialized the k6 setup object. Removing it from 26 reports preserved every measurement across the 50 historical JSON reports. The release verification receipt references the corrected one-hour soak file. Treat credentials in older copies as exposed.

## Local acceptance results

The PHP 8.6.0 and PostgreSQL suite passed 46 tests and 1,550 assertions, with zero failures, errors or skips. PHPStan level 5 reported zero findings. PHP lint and the repository's formatting and restricted-primitive checks passed on 69 PHP files. Git classified 31 sensitive paths and five publishable paths as expected, and its index contained no file matching the private rules. The earlier plaintext check found none of its four synthetic values in the database or seven service logs. [PHPUnit](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/phpunit-summary.json) · [PHPStan](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/phpstan.json) · [Plaintext check](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/plaintext.json)

The queue recovery increment tested an unavailable broker, a failed SEND after a durable claim, expiration of an unconsumed reference, duplicate delivery, consumer death on either side of commit, and an API/database restart. The replay fixture recovered the original work and produced one version, one audit event, one credential result and zero outstanding outbox rows. A concurrency test held the configuration lock until a previously valid deadline passed. The worker preserved the old version. An overdue callback retry made zero additional HTTP requests. [Queue decision](decisions/002-queue-recovery.md) · [Lease replay](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/lease-replay.json) · [Lock and deadline](../tests/Concurrency/WritersTest.php)

On December 6, 2026, the Windows installer passed a fresh install and rerun with the published Linux/amd64 release. The regression checked the image ID of all eight application services, including the one-shot initializer and both backup jobs. Two FastCGI probes obtained authenticated reads. The rerun preserved five secret files and the original version and refused to generate a replacement for a missing credential. The HTML caller examples ran against a disposable API, including client resolution, null merges, revert and rotation. The native Windows PDF renderer opened all nine pages. CI checks the generated PDF against its HTML source. [Installer fixture](../tests/System/installer.ps1) · [Installer evidence](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/installer.json) · [HTML](CCS-guide.html) · [PDF](CCS-guide.pdf)

The HTTP smoke run completed all 58 accepted writes. In the 100-writer race, one commit advanced the version and 99 operations reported conflicts. In the 30-request burst, all three admitted operations committed, three requests received HTTP 503 for capacity, and 24 received HTTP 429. The broker replay test killed consumers on both sides of the database commit and observed one version and one audit event. [Smoke](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/final-smoke.json) · [Race](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/races.json) · [Burst](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/burst.json) · [ACK boundary](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/ack-boundary.json)

The local restore decrypted 459 versions. The MinIO restore decrypted 12. Both replayed an eligible operation and checked a deferred encrypted request. The MinIO run also verified recovery of an interrupted transfer under the original archive ID. Local verification took 1.26 seconds and the downloaded S3 copy took 0.83 seconds, excluding provisioning and transfer. [Local archive](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/restore.json) · [S3 archive](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/s3-restore.json)

The benchmark host was a Windows workstation with an Intel Core i5-8400. Docker Desktop 29.10.1 exposed six vCPUs, 3.74 GiB of memory, overlayfs storage and local Compose bridge networking. The system used PostgreSQL 17.12 and RabbitMQ 4.4.1. Tests shared the host with the soak and other verification jobs. These are development HTTP measurements. Production FastCGI was verified functionally.

All 16 short profiles passed their correctness thresholds. The read matrix covered full, single-pointer and multiple-pointer reads with 1 KiB, 10 KiB, 100 KiB and 1 MiB synthetic payloads at 1, 10 and 100 virtual users. The service applied the submitted partial mutations to a version marker, so readers could detect a mismatch between response metadata and content. The mixed profiles used 4 and 12 client overlays. Each profile targeted 10 seconds of traffic and completed in-flight work afterward. The table reports k6's observed HTTP latency across the profile, including status polling where applicable.

| Profile | Iterations | HTTP p50 / p95 / p99 (ms) | Accepted / committed / conflicted |
| --- | ---: | ---: | ---: |
| [1 KiB reads, 1 VU](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/read-1-1024.json) | 186 | 34 / 62 / 295 | — |
| [1 MiB reads, 100 VUs](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/read-100-1048576.json) | 304 | 4,645 / 5,205 / 5,251 | — |
| [95% reads, 5% writes](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/mixed-5.json) | 336 | 132 / 143 / 228 | 22 / 17 / 5 |
| [80% reads, 20% writes](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/mixed-20.json) | 237 | 137 / 171 / 268 | 64 / 32 / 32 |
| [Independent writers](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/independent-writes.json) | 83 | 83 / 95 / 687 | 83 / 83 / 0 |
| [One hot configuration](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/hot-app.json) | 90 | 298 / 393 / 2,961 | 90 / 9 / 81 |

The largest profile used 100 virtual users. HTTP p95 at 1 MiB was 5.20 seconds. The evidence on this host extends to 100 VUs. The in-memory envelope benchmark measures serialization, encryption, decryption and decoding separately from storage and transport. [Crypto timings](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/crypto-timing.json) · [Database samples](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/soak-database.json)

With one API and one worker, the read comparison completed 398 iterations at 36.3/s. With two of each, it completed 701 at 64.6/s. Independent writes committed 80 and 132 updates respectively. Acceptance-to-commit p95 was 322 ms and 345 ms. [One-replica reads](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/scale-1.json) · [Two-replica reads](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/scale-2.json) · [One-replica writes](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/scale-write-1.json) · [Two-replica writes](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/scale-write-2.json)

In the loopback HTTPS callback fixture, eight subscribed clients and one operation callback received all nine deliveries. The median time from the delivery row's creation timestamp to its successful update was 1.87 seconds, with p95 of 1.89 seconds. These timings include the write transaction that creates the subscriptions and delivery rows. [Callback results](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/callback-latency.json)

The release-image mixed soak ran for 3600.97 seconds with two virtual users, 10 KiB configurations and a 5% target write share. All 54,389 checks passed across 24,720 iterations with zero HTTP failures. Of 1,203 accepted updates, 1,174 committed and 29 reached an expected version conflict. HTTP p95 was 61.8 ms and acceptance-to-commit p95 was 273.0 ms. The database reconciled with the client counts, with zero remaining outbox entries and zero missing audit correlation IDs. The prior read-only soak remains a historical baseline. [Pinned release evidence](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/release-verification.json) · [Mixed soak](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/mixed-soak.json) · [Earlier read-only soak](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/soak.json)

The release run retained 378 CPU, memory and process samples across six containers and 63 database observations. Sampled database connections ranged from 4 to 6; the maximum sampled outbox count was 1. The API and worker container identities were checked against the release digest, and their start times predate the run. [Resource samples](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/soak-resources.json) · [Database samples](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/soak-database.json)

## Reproducing the local checks

After the queue changes, a 60-second mixed workload with four callers passed 3,881 checks across 1,519 iterations. All 316 accepted writes reached a terminal outcome, with 173 commits and 143 expected version conflicts. A subsequent database query found zero pending outbox rows. Run `tests/load/workload.js` through `deploy/compose.load.yaml` with CCS_SCENARIO=mixed, CCS_SECONDS=60, CCS_VUS=4, CCS_WRITE_PERCENT=20 and CCS_REPORT=queue-mixed to repeat it. The one-hour mixed soak above covers the subsequent callback and audit release. [Queue workload report](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/queue-mixed.json)

Run from the repository root in PowerShell with Docker Compose. Use a fresh project name for each independent system and synthetic passwords. The fault scripts intentionally stop services in the selected disposable project. The test database is separate from the system database.

```powershell
$env:CCS_DB_PASSWORD = [guid]::NewGuid().ToString('N')
$env:CCS_BROKER_PASSWORD = [guid]::NewGuid().ToString('N')
$env:CCS_TEST_PASSWORD = [guid]::NewGuid().ToString('N')
$env:CCS_LOCAL_PORT = '18435'
$project = 'ccs-system-verify'
docker compose build api postgres rabbitmq
docker compose --project-directory . -p ccs-test-verify -f deploy/compose.test.yaml run --rm tests
docker run --rm --network none -v "${PWD}:/app:ro" ccs-local:dev php scripts/check-source.php
./tests/Security/gitignore.ps1
docker compose -p $project up --no-build -d
docker run --rm --network "${project}_default" -v "${PWD}/tests:/app/tests:ro" ccs-local:dev php tests/System/http-contract.php
docker compose -p $project -f compose.yaml -f deploy/compose.load.yaml run --rm k6 run --quiet /scripts/races.js
./tests/load/matrix.ps1 -Project $project
./tests/load/scale.ps1 -Project $project
./tests/load/soak.ps1 -Project $project
./tests/Recovery/ack-boundary.ps1 -Project $project
./tests/Recovery/broker-outage.ps1 -Project $project
./tests/Recovery/restart.ps1 -Project $project
./tests/Security/plaintext.ps1 -Project $project
./tests/Recovery/verify-backup.ps1 -Project $project -ExerciseReplay
./tests/load/burst.ps1
./tests/System/production.ps1
docker compose -p $project down
docker compose --project-directory . -p ccs-test-verify -f deploy/compose.test.yaml down
```

The runner verifies the pinned PHPUnit 12.5.1 PHAR. To use an existing copy offline, bind-mount it read-only at `/tmp/phpunit-12.5.1.phar` on the tests service. For the S3 fixture, pass `-MinioBinary` and the path to the Linux MinIO release binary to the backup test. The script verifies its digest and runs it with loopback HTTPS in a container with external networking disabled. [Restore fixture](../tests/Recovery/verify-backup.ps1)

For release verification, set CCS_RELEASE_IMAGE to the local immutable image reference and add `-f deploy/compose.release-test.yaml` after `-f deploy/compose.test.yaml` in the PHPUnit command. This mounts the test harness and OpenAPI contract while using the application's PHP code and migrations from the image. Confirm the API and worker container image IDs match the release image before and after the soak.

For static analysis, run PHPStan 2.1.32 at level 5 on `src bin public` using `--autoload-file=bootstrap.php`. Composer validated the manifest, warned that it declares no license, and reported that there were no installed dependency packages to audit. PHP extensions and OS packages are covered separately by the image scans. The OpenAPI contract test resolves local references and checks routes, parameters and operation IDs. External interoperability certification is outside the evidence of that test. [PHPStan report](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/phpstan.json) · [OpenAPI checks](../tests/Unit/ContractTest.php)

The local Trivy 0.77.0 image scans use the cached advisory database. Run `./scripts/scan-image.ps1 -Image ccs-local:dev -Report image-scan` and repeat for `ccs-postgres:17.12` and `ccs-rabbitmq:4.4.1` with their corresponding report names. The project secret scan runs with `./scripts/scan-secrets.ps1`. Raw matches remain local. [Application](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/image-scan.json) · [PostgreSQL](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/postgres-scan.json) · [RabbitMQ](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/rabbitmq-scan.json)

## Deployment acceptance

The December 8 certificate-only PostgreSQL rehearsal covers effective login rules, database grants, active-session retirement and recovery from a signed MinIO download. The final 24-hour staging workload follows the remaining release gates. [Current local verification](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/cert-edge-review/README.md) · [Outstanding gates](qualification/v1.md)

The local candidate is `stevenhoyt/ccs:1.0.0-beta.1` at `sha256:d52de4ef4ec6f21e6ca795475de6e3fcd4b8814dc24a52c7017256be68e28354` (Linux/amd64). The PHP suite ran against the packaged application and migrations. The source-installer test independently rebuilt the checkout. From a dedicated persistent soak project, run `scripts/verify-release-soak.ps1` with the project name, release image and k6 start timestamp to check runtime image identity and reconcile the completed report with PostgreSQL. [Release evidence](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/release-verification.json)

Migration 007 adds callback HTTP outcome fields and audit correlation IDs without rewriting historical audit records. The notifier and owner status endpoint report the last HTTP result, delivery time and terminal time. The FastCGI regression checks the actual response header against the worker's audit record. [Upgrade regression](../tests/Integration/MigrationsTest.php) · [Callback regression](../tests/System/CallbackDeliveryTest.php) · [Request tracing](../tests/System/production.ps1)

The owner confirmed that the existing proxy uses FastCGI / PHP-FPM. The local production test exercises that protocol, mounted secrets, authenticated reads and protected metrics. Deployment acceptance covers the live certificate and hybrid key agreement, authorization forwarding, log redaction, cache policy, alert routing, and custody of recovery keys. Complete the human cryptography and authorization review before loading real secrets. [Operations](operations.md) · [Backup and recovery](backup-restore.md) · [Security review](threat-model.md)
The local signing candidate records the separate CMS role, scope and checkpoint checks, quota crash tests, installer and isolated recovery exercises in the [signing verification receipt](qualification/custody-verification.json). The public HTTP contracts are unchanged.
