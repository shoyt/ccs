# Owner recovery qualification

The preview provides offline single-use recovery codes for an established CCS owner. Use the source and migration 012 from PR #1. This is a review image for Linux/amd64. [Pull request and security review](https://github.com/shoyt/ccs/pull/1) · [Owner procedure](https://github.com/shoyt/ccs/blob/review/owner-account-recovery/docs/operations.md#recover-an-established-owner-account)

| Service | Tag in `stevenhoyt/ccs` | Manifest |
| --- | --- | --- |
| Application | `owner-recovery-preview-2` | `sha256:e612e63bbb534f4030db1a70d472f1d10058978e4e1025d576a4b66b1023e429` |
| PostgreSQL | `postgres-18.7-rc.6` | `sha256:6f30542618c47a79a3ec44f0fd92c7ebcd39960d19bdb9da8ee87bde96714413` |
| RabbitMQ | `rabbitmq-4.4.1-rc.6` | `sha256:622a631ebcac6368ccde2ad29de69c95fd53ec4a8ac0973b2a7a63fd955b19f9` |

## Build and regression

The application source is `1cafbf96d8c0c41ad04d87c22b88f586b124fe47`. Two clean workstation builds from an archive of `5516fa40451b01ba8589d13024e190f7ee80aef9` reproduced the preview-2 manifest with `SOURCE_DATE_EPOCH=0`. The locked runtime and compiler package sets contained 45 and 93 packages. The first hosted qualification run rejected the preview-1 digest. Its two clean builds both produced the preview-2 digest. Preview-1 remains published for reference. [Build receipt](build.json) · [Initial rebuild comparison](https://github.com/shoyt/ccs/actions/runs/49666899681/job/152980291665)

The packaged preview-2 runtime passed all 197 tests with 3,258 assertions against PostgreSQL 18.7. These include identity binding, credential and token invalidation, rollback and concurrent single-use redemption. [Regression receipt](regression.json)

Offline Trivy checks of the archived qualification source at commit `1496ed0` and all three exported images returned zero vulnerability and secret matches with the local scanner database. The CycloneDX inventory contains 46 components, including 45 Alpine packages. The scan and inventory identify the same application configuration digest. The PostgreSQL and RabbitMQ manifests retain their pinned inventories. [Application scan](scan-app.json) · [Source scan](scan-source.json) · [Application SBOM](app.cdx.json) · [PostgreSQL scan](scan-postgres.json) · [RabbitMQ scan](scan-rabbitmq.json) · [Service inventories](../rc6/inventory/)

## Review and staging

All six hosted checks passed on `1496ed0`. They covered independent reproducibility of all three manifests, maximum-level PHPStan, PostgreSQL 18.7 certificate-only installation, signed 17-to-18 migration and rollback, and coverage across production PHP including child processes. The HTTP and signed-restore fixtures exercised owner recovery on this candidate. [Hosted job receipts](hosted.json)

| Production PHP metric | Covered | Applicable | Coverage |
| --- | ---: | ---: | ---: |
| Lines | 2,520 | 2,566 | 98.21% |
| Basic blocks | 3,194 | 3,361 | 95.03% |
| Decision edges | 2,631 | 2,923 | 90.01% |

The decision-edge count meets the 90% minimum. [Coverage receipt](coverage.json)

The signed installer on Windows verified the seven service image digests in a disposable deployment. The API, worker, dispatcher, notifier and maintenance service authenticated to PostgreSQL 18.7 with their service certificates over TLS 1.3. An authenticated FastCGI read passed. [Installer receipt](installer.json)

Seven of thirteen engineering reports are prepared for this source and image set. They record source integrity, regression, static analysis, coverage, security tests, scans and reproducibility. The archived reports and supporting files passed SHA-512 readback. [Report hashes](engineering-reports.json) · [Source comparison](source.json) · [Candidate workflow](https://github.com/shoyt/ccs/actions/runs/49668146669) · [Staging verification](https://github.com/shoyt/ccs/blob/review/owner-account-recovery/docs/staging.md)

The PostgreSQL 18.7 fixture detected all 18 selected critical mutations. The two added cases verify the issued code count and the audit outcome recorded on redemption. Independent assessment of the catalog scope remains open. [Mutation receipt](mutations.json)

A human reviewer must assess credential replacement, revocation, audit and restore behavior before merging PR #1. Review the owner and application binding, concurrent redemption of a saved code, replacement of the credential and code in one transaction, retirement of the previous tokens, and invalidation of pre-backup codes after restore. Record the reviewed commit, findings, any fixes and their retest results on the PR. The owner is seeking volunteer or fully sponsored review at $0 out of pocket. Stable release also requires independent engineering and cryptographic assessment, interoperability evidence, a source and builder protection policy with named custodians, a fleet transport exercise and an independently operated recovery target. The previous 24-hour soak applies to rc.6. The recovery application needs its own final soak after the preceding work. [Release responsibilities](../rc6/README.md#remaining-qualification)
