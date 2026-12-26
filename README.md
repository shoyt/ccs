# CCS

The December 26 rc.8 application, PostgreSQL 18.7 and RabbitMQ runtime images are published on Docker Hub. The [refresh record](https://github.com/shoyt/ccs/blob/master/docs/qualification/rc8/refresh.md) lists all three tags, immutable digests, scan results and qualification limits.

**Release status, 26 December 2026.** The published rc.8 met both warm-standby recovery timing objectives and fails the current dependency scan. Corrected local images passed regression and scanning. Full recovery evidence and final qualification remain open. [Exact image results and release gates](docs/qualification/rc8/engineering-review.md)

CCS is a self-hosted configuration and secrets service for applications that share a JSON template but need different client settings. Owners can replace a template, merge a partial update, read a historical version or revert a change. Each client receives its authorized, resolved view.

CCS is deliberately over-engineered for serving JSON configuration. It is a working example of security-first DevSecOps. A reviewer can trace client isolation from a threat to a test, reproduce the image that passed it, or follow an operator through a signed backup restore. OWASP ASVS supplies application security requirements, the NIST Secure Software Development Framework guides development and release practices, and the NICE Workforce Framework describes the work and skills those tasks demonstrate. [OWASP ASVS](https://owasp.org/www-project-application-security-verification-standard/) · [NIST SSDF](https://csrc.nist.gov/projects/ssdf) · [NICE Workforce Framework](https://www.nist.gov/itl/applied-cybersecurity/nice/nice-framework-resource-center)

PostgreSQL stores encrypted snapshots, audit records and accepted writes. RabbitMQ carries work references. Version checks and idempotency keys protect concurrent updates and retries. Callers can poll an operation or subscribe to optional signed HTTPS callbacks. CCS supports credential rotation and revocation, ML-DSA-65 tokens, and encrypted backups with independently verifiable signatures and recovery checkpoints.

A feature-by-feature map connects tenant isolation, encrypted snapshots, database roles, release integrity and recovery to specific framework elements and executable tests. [Functionality and standards map](docs/qualification/framework-map.md)

## Configuration console and rc.8

**Qualification is in progress.** The rc.8 warm-standby drill restored onto calare and met both 15-minute objectives. The measured upper bounds were 26.06 seconds for RPO and 47.48 seconds for RTO. The signed recovery evidence package and final soak remain open. [Engineering assessment](FINAL_ENGINEERING_ASSESSMENT.md) · [Recovery rehearsal](docs/qualification/rc8/recovery.md) · [Owner actions](OWNER_ACTIONS.md)

This checkout combines owner credential recovery, recursive client inheritance and the browser console. Open `/console` on the HTTPS proxy to manage environments, search saved versions or view service health. Clients edit their own resolved configuration. Only the application owner can add clients or change their parent. [Console and permissions](docs/configuration-console.md)

Development updates go directly to `master`. To evaluate its current packaged application, pull the pinned rc.8 image. The evidence index identifies the matching production source, database and broker. [rc.8 qualification index](docs/qualification/rc8/README.md)

```sh
docker pull --platform linux/amd64 stevenhoyt/ccs:1.0.0-rc.8-efca3f1@sha256:d1ea4ab267741f4667f198e8eaea6af508c306ffab6831b0cab557cf46313335
```

## Reusable configuration layers

An owner can assign a client to a chain such as application → production → west → blue. Shared settings flow down the chain and the client's own overlay applies last. The integrated master branch includes the API, migration and examples. The published rc.7 images support the original application-to-client overlay. [Example, write semantics and upgrade procedure](docs/decisions/013-configuration-layers.md)

## Owner account recovery preview

Owners can enroll offline recovery codes in the preview application image. The PostgreSQL 18.7 test suite passed 197 tests with 3,258 assertions on the preview, including rollback and concurrent use of a single code. Human review and release qualification are pending. [Review and installation source](https://github.com/shoyt/ccs/tree/master/docs/qualification/owner-recovery) · [Enrollment and redemption](https://github.com/shoyt/ccs/blob/review/owner-account-recovery/docs/operations.md#recover-an-established-owner-account)

All six hosted qualification checks passed for preview-2. Independent builds reproduced the three pinned manifests. Production PHP coverage reached 98.21% of lines, 95.03% of basic blocks and 90.01% of decision edges. [Build and test evidence](https://github.com/shoyt/ccs/tree/master/docs/qualification/owner-recovery) · [Windows preview installation](https://github.com/shoyt/ccs/blob/master/docs/qualification/owner-recovery/README.md#windows-preview-installation)

~~~sh
docker pull --platform linux/amd64 stevenhoyt/ccs:owner-recovery-preview-2@sha256:e612e63bbb534f4030db1a70d472f1d10058978e4e1025d576a4b66b1023e429
~~~

## Evaluate 1.0.0-rc.7

The rc.7 images resolve an application base plus one client overlay. The rc.8 source on master adds owner-defined environment and region layers. [Inheritance and upgrade guide](docs/decisions/013-configuration-layers.md)

All six hosted qualification checks passed against the published rc.7 images. The suite passed 195 tests with 3,221 assertions. Coverage reached 98.30% of lines, 95.10% of basic blocks and 90.06% of decision edges (2,609 of 2,897). The rc.7 soak is pending. [Qualification run](https://github.com/shoyt/ccs/actions/runs/51467727923)

The rc.7 checkout on main uses the same three Linux/amd64 manifests as rc.6. [Candidate record](docs/qualification/rc7/README.md) The PostgreSQL 18.7 release gate requires certificate-only network authentication and exact service-to-role mapping. The rc.6 two-client 24-hour staging soak passed, including the resource review. Eight of thirteen stable-release reports are ready. [Workload results](docs/qualification/rc6/staging-soak-20261212.json) · [Resource measurements](docs/qualification/rc6/soak-resources-20261212.json) · [Five remaining release reports](docs/qualification/rc6/README.md#remaining-qualification)

The Windows installer uses PostgreSQL 18.7 with a separate client certificate per service. Disposable local projects verified the signed installer, authenticated FastCGI reads, queued writes, archive promotion and fenced rollback. [Installation and migration](docs/postgres18-install.md) · [Installer evidence](docs/qualification/postgres18-install/README.md)

OSTIF declined the funded review and the owner closed that request. Independent engineering and cryptographic sign-off remain open under the stable release criteria. [Independent review brief](docs/qualification/rc6/independent-review.md)

Retrieve the matching source and service images.

```sh
git clone --branch 1.0.0-rc.7 --depth 1 https://github.com/shoyt/ccs.git
cd ccs
docker pull --platform linux/amd64 stevenhoyt/ccs:1.0.0-rc.7@sha256:c2f8a1f3cb44bd56f212f2afd4ed3768e943fa063bfcab13a9419456989e9788
docker pull --platform linux/amd64 stevenhoyt/ccs:postgres-18.7-rc.7@sha256:6f30542618c47a79a3ec44f0fd92c7ebcd39960d19bdb9da8ee87bde96714413
docker pull --platform linux/amd64 stevenhoyt/ccs:rabbitmq-4.4.1-rc.7@sha256:622a631ebcac6368ccde2ad29de69c95fd53ec4a8ac0973b2a7a63fd955b19f9
```

Use a Docker Hub account with pull access. The application image contains the PHP API and workers. The checkout includes the PostgreSQL and RabbitMQ service definitions. For a disposable evaluation, follow **Run locally for development** below. [Docker Hub](https://hub.docker.com/r/stevenhoyt/ccs)

For a reviewed checkout containing the certificate profile, provision the service PKI, backup signer, verifier trust and independent checkpoint before running the Windows installer. Use a new project when migrating PostgreSQL 17 data. [Installation and cutover](docs/postgres18-install.md) · [HTML guide](docs/CCS-guide.html) · [PDF guide](docs/CCS-guide.pdf)

## Run locally for development

Copy `.env.example` to `.env` and set disposable credentials. Start the stack with `docker compose up --build -d`. The local HTTP listener binds to 127.0.0.1 on port 8080 by default. The initialization container creates the external key volume on first boot and applies PostgreSQL migrations. A missing key volume beside an existing database stops startup.

The production profile uses the existing TLS proxy, PHP-FPM, service certificates for network database logins, and separate broker credentials. Qualify each endpoint on its intended host. [Dedicated Apache profile](docker/apache-ccs-strict.conf) · [Session retirement check](docs/staging.md#strict-session-retirement) · [System map](docs/ccs-structure.svg) · [Operations](docs/operations.md) · [Recovery](docs/backup-restore.md)

## Write and read

1. POST a JSON object containing `configuration` to `/api/v1/put`. Supply an `idempotencyKey` UUID before the first submission if you need to retry a lost response. Save the one-time owner credential and identifiers returned by HTTP 202 in protected storage.
2. While registration is pending, POST the owner identity and credential to `/api/v1/operations/{operationId}/lookup`. Once the write completes, POST those same fields to `/api/v1/auth/token` for a Bearer token.
3. POST `{"appId":"<uuid>","mode":"base"}` with the token to `/api/v1/get`. Use `path` or `paths` for JSON Pointer selection. Clients use their own credentials and the resolved view.
4. For an update, include the current numeric `expectedVersion`. The default `writeMode` is `full`. Choose `partial` for recursive object merging. An incoming `null` sets or creates a path. Arrays replace as a unit. Omitting a client during partial merging preserves that client. Full replacement reconciles the registry to the supplied template.
5. Poll the authenticated operation endpoint. Its `credentialResults` lists references for one-time client credentials. An optional `callbackUri` subscribes to the operation outcome. Client version-change subscriptions use the independent `$callbackUri` overlay directive.

See [OpenAPI](openapi/ccs.json), the [PHP client](examples/client.php), [operations](docs/operations.md), [backup and restore](docs/backup-restore.md), and the [verification record](docs/requirements.md).

Use optional `expiresAt` (UTC, whole seconds) when a write should lapse during an outage. A late request that still matches the current version ends with `OPERATION_EXPIRED`. Durable replay, callback deduplication and stale reads after a restore are covered in the [queue recovery decision](docs/decisions/002-queue-recovery.md).

Keep the `X-Correlation-Id` response header to trace a write or credential change to its audit record. Each entry in an operation's `deliveries` reports its last HTTP status and known delivery and terminal times. [Operator reference](docs/operations.md)

## Local secrets and version control

Use an ignored `.env`, `secrets/` directory, or external mounted volume for real credentials, proxy key material, Postgres passwords, callback signing keys, and the backup recipient private key. Keep raw HTTP exchanges under `docs/test-results/raw/`. Git ignore rules match names and locations. Renaming a secret to an ordinary source filename defeats those rules. Check any custom mount path with `git check-ignore -- <path>` before populating it. The tracked example contains disposable values.

## Tests

Build the service image, set `CCS_TEST_PASSWORD` to a disposable password, and run `docker compose -p ccs-test -f compose.test.yaml run --rm tests`. Generated test output stays local. For a release, add a short record with the image digest, measured totals and a link to the CI run. [Earlier test results](https://github.com/shoyt/ccs/tree/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs)

The runner verifies the pinned PHPUnit artifact, applies migrations to the isolated database and writes JUnit results under `docs/test-results/`. The service uses PHP's bundled cryptographic extensions. The recovery command requires PHP 8.6 with ML-KEM-768 support.

For HTTP smoke, load or soak tests, start a separate Compose project using synthetic data. Run `docker compose -p PROJECT -f compose.yaml -f compose.load.yaml run --rm k6` against that project. Select the scenario with `CCS_SCENARIO`. The soak default is one hour. All test connections target the Compose service named api. The reports include check totals, request latency, accepted writes, committed writes and version conflicts where applicable. [Load matrix](tests/load/matrix.ps1) · [Mixed soak and resource sampling](tests/load/soak.ps1)
## Signing candidate

An earlier evaluation snapshot is GitHub commit `59dac5de0a2c2c09e6ecba844c762afd90d89e35` and Docker manifest `sha256:28ad71bbbcfe2bd44408a9c80eaab10841397b63cccf7c5eee295759d3952d0c`. The current candidate includes signed backups and installation packages, independent checkpoints and per-key wrapping limits. Provision the signing and recovery roles before running the candidate installer. [Key custody and commands](docs/key-custody.md)
