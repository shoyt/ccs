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

Offline Trivy checks of the exported preview-2 application and the archived source returned zero vulnerability and secret matches with the local scanner database. The CycloneDX inventory contains 46 components, including 45 Alpine packages. The scan and inventory identify the same application configuration digest. The PostgreSQL and RabbitMQ manifests retain their pinned inventories. [Application scan](scan-app.json) · [Source scan](scan-source.json) · [Application SBOM](app.cdx.json) · [Service inventories](../rc6/inventory/)

## Review and staging

The hosted workflow checks independent rebuilds, maximum-level PHPStan, coverage, signed PostgreSQL migration and rollback, and certificate-only installation. The operator can verify the preview before the final soak using the staging procedure. [Candidate workflow](https://github.com/shoyt/ccs/actions/runs/49668146669) · [Staging verification](https://github.com/shoyt/ccs/blob/review/owner-account-recovery/docs/staging.md)

A human reviewer must assess credential replacement, revocation, audit and restore behavior before merging. Stable release also requires independent engineering and cryptographic assessment, interoperability evidence, a source and builder protection policy with named custodians, a fleet transport exercise and an independently operated recovery target. The previous 24-hour soak applies to rc.6. The recovery application needs its own final soak after the preceding work. [Release responsibilities](../rc6/README.md#remaining-qualification)
