# PostgreSQL 18.7 production-profile qualification

**Release decision: hold.** The supported installation profile uses certificate-only service logins. These results come from local, disposable Windows/Docker Desktop Linux/amd64 projects. Ubuntu, independently custodied keys and a live production proxy are outside this run.

| Gate | Observed result |
| --- | --- |
| Installer | Fresh install and repeat install passed. A synthetic signed release passed verification before image loading. The installed application, backup, verifier, PostgreSQL and RabbitMQ manifests matched the signed manifest. FastCGI registration returned 202, the worker committed it and an authorized owner retrieved version 1. |
| Custody and transport | Separate PKI volumes served the main database, restore cluster and broker. The actual server configuration rejected unauthorized service roles. The client rejected thirteen incomplete or incompatible configurations and connected again using the original settings. |
| Major upgrade | The installer required a distinct stopped source project. A signed 17.12 archive was verified in a fresh 18.7 database against its independent checkpoint. Restored history, queued work and new writes were verified. Source and target use separate database and key volumes. |
| Interrupted promotion | The rehearsal reconstructed the persistent state after database rename and before installer completion. Ordinary startup and resume with active target services were refused. The original migration resumed after fencing and preserved the verified database. |
| Rollback | The drill stopped the disposable targets before returning to the retained 17.12 source. The original owner read version 2, submitted a partial write and retrieved version 3. Production rollback after target writes requires reconciliation. |
| Protected files and S3 | An occupied checkpoint destination preserved the original contents, cleaned its temporary file and accepted a retry. Missing parent directories failed closed. MinIO tests rejected incomplete and malformed completion records, preserved an existing archive during duplicate download and cleaned the staging directory. |
| Release evidence | Coverage is below the required thresholds. The callback process killed by the fault test cannot emit its final Xdebug receipt. Counts are lower bounds. Retain the throughput, recovery and custody gates for the exact release candidate. |

The qualification directory includes the PHPUnit report, per-file Xdebug counts and the sanitized migration report. Local image and source identities are in [evidence.json](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/postgres18-install/evidence.json). The [operator runbook](../../postgres18-install.md) describes prerequisites and fallback. The [release register](../v1.md) tracks other gates. The subsequent rc.4 rehearsal repeated the signed installation and migration and passed the local coverage gates. [rc.4 evidence](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/rc4-edge-completion/README.md)

## Image security and outstanding transport gates

**PG18-PKG-01 · Critical · Verified on the patched image.** Trivy 0.77.0 reported one critical and 39 high findings on the upstream PostgreSQL 18.7 platform image. The service build applies Alpine updates and removes the unused gosu helper. The patched image runs as the postgres user. Its scan against the same vulnerability database reported zero findings. [Upstream scan](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/postgres18-install/postgres18-profile-scan.json) · [Patched scan](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/postgres18-install/postgres18-patched-scan.json)

Two clean builds produced identical Linux/amd64 platform manifests for all three images. The final scans used the vulnerability database updated December 7, 2026 at 13:03 UTC and recorded zero findings for each tested digest. [Build receipt](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/postgres18-install/repeat-build.json) · [CycloneDX inventory index](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/postgres18-install/inventory/index.json) · [Application scan](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/postgres18-install/final-cert-app-scan.json) · [Database scan](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/postgres18-install/final-cert-postgres-scan.json) · [Broker scan](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/postgres18-install/final-cert-rabbitmq-scan.json)

The approved release gate requires PostgreSQL 18.7 certificate-only network logins. PostgreSQL 17 fails strict startup. The certificate-only tests passed locally.

## Regression and coverage

PHPUnit passed all 130 tests and 2,693 assertions on the patched PostgreSQL 18.7 image. Maximum-level PHPStan reported zero errors. The prior certificate-login increment recorded 125 tests and 2,661 assertions. The coverage measurement combines an instrumented 127-test suite, the three additional regression tests and the system exercises. [Regression result](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/postgres18-install/regression.json)

| Production PHP scope | Prior measurement | Current measurement | Required |
| --- | ---: | ---: | ---: |
| Lines | 93.29% | 2,370 / 2,521 (94.01%) | 95% |
| Xdebug basic blocks | 89.42% | 2,991 / 3,323 (90.01%) | 90% |
| Decision edges | 78.07% | 2,285 / 2,893 (78.98%) | 90% |

The legacy administrator rotation drill resumed with the replacement password after fencing services. PostgreSQL rejected the retired password and accepted the replacement. One callback worker deliberately killed during network communication could not emit a shutdown receipt. The coverage counts give lower bounds. [Per-file report](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/postgres18-install/coverage.html) · [Machine-readable counts](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/postgres18-install/coverage.json)

## Reproduce on a disposable Windows Docker host

Use the test application image built from this checkout, the pinned PostgreSQL 18.7 platform image, the 17.12 compatibility source and the local CCS RabbitMQ image. The installer tests take single-platform manifests. These commands assume the ordinary local application and service images have already been built using `docker compose build api postgres rabbitmq`.

```powershell
docker build --provenance=false --network none --build-arg CCS_BASE=ccs-local:dev -t ccs-profile-install:local -f tests/System/pg-cert/Dockerfile .
'FROM ccs-rabbitmq:4.4.1' | docker build --provenance=false --network none -t ccs-broker-install:local -
$pg = 'sha256:d12a61e1d55df4f6467174c923cae0f3d0adda234da5788c4432c3b339be693f'
powershell -NoProfile -File scripts/build-postgres18.ps1
powershell -NoProfile -File tests/System/pg-cert-login.ps1 -Image ccs-profile-install:local
powershell -NoProfile -File tests/System/signed-install.ps1 -Application ccs-profile-install:local -Postgres $pg -Rabbitmq ccs-broker-install:local
powershell -NoProfile -File tests/System/certificate-compose.ps1 -Image ccs-profile-install:local -WindowsInstaller
$report = Join-Path $env:TEMP ('ccs-migration-' + [guid]::NewGuid() + '.json')
powershell -NoProfile -File tests/System/pg18-migration.ps1 -Image ccs-profile-install:local -WindowsInstaller -ReportFile $report
```

The reprovisioning scripts use generated test projects and synthetic credentials. The signed-install fixture uses an independently generated disposable signer and a synthetic source bundle. A production release needs separate custody and a signed package for the exact distributed revision.
