# CCS

The December 26 rc.8 application, PostgreSQL 18.7 and RabbitMQ runtime images are published on Docker Hub. The [refresh record](https://github.com/shoyt/ccs/blob/master/docs/qualification/rc8/refresh.md) lists all three tags, immutable digests, scan results and qualification limits.

CCS is a self-hosted configuration and secrets service. An application owner manages a versioned JSON template. Each client authenticates to retrieve its own resolved settings. Owners can replace the full template, merge partial changes, read history, and revert a version.

CCS is deliberately over-engineered for serving JSON configuration. It is a working example of security-first DevSecOps. A reviewer can trace client isolation from a threat to a test, reproduce the image that passed it, or follow an operator through a signed backup restore. OWASP ASVS supplies application security requirements, the NIST Secure Software Development Framework guides development and release practices, and the NICE Workforce Framework describes the work and skills those tasks demonstrate. [OWASP ASVS](https://owasp.org/www-project-application-security-verification-standard/) · [NIST SSDF](https://csrc.nist.gov/projects/ssdf) · [NICE Workforce Framework](https://www.nist.gov/itl/applied-cybersecurity/nice/nice-framework-resource-center)

PostgreSQL records encrypted snapshots, audit events and accepted writes. RabbitMQ distributes recoverable work references. Expected versions and idempotency keys protect updates during retries. Optional signed HTTPS callbacks notify callers and subscribers. CCS also provides ML-DSA-65 access tokens, credential rotation and revocation, encrypted backups, signed manifests and independently held recovery checkpoints.

For a walk from each CCS feature to its requirement, development practice, work role and test, see the [OWASP, NIST and NICE functionality map](https://github.com/shoyt/ccs/blob/master/docs/qualification/framework-map.md). The published rc.7 application resolves a base template plus a client overlay. The rc.8 candidate on master includes owner recovery, recursive client inheritance and the configuration console. [Current qualification](https://github.com/shoyt/ccs/tree/master/docs/qualification/rc8)

## Evaluate 1.0.0-rc.8

The integrated Linux/amd64 candidate includes owner recovery, recursive inheritance and the configuration and health console. The separate-host promotion drill and final 24-hour soak are outstanding. [Recovery status and operator procedure](https://github.com/shoyt/ccs/blob/master/docs/qualification/rc8/recovery.md)

```sh
docker pull --platform linux/amd64 stevenhoyt/ccs:1.0.0-rc.8-efca3f1@sha256:d1ea4ab267741f4667f198e8eaea6af508c306ffab6831b0cab557cf46313335
```

## Earlier owner recovery preview

The Linux/amd64 application image `stevenhoyt/ccs:owner-recovery-preview-2` adds offline, single-use recovery codes. Enroll with the current owner credential before it is lost. Use the matching preview checkout for migration 012 and its database grants. The preview uses the rc.6 PostgreSQL and RabbitMQ digests below and requires its own release review. [Preview source](https://github.com/shoyt/ccs/tree/review/owner-account-recovery) · [Enrollment and redemption](https://github.com/shoyt/ccs/blob/review/owner-account-recovery/docs/operations.md#recover-an-established-owner-account)

All six hosted qualification checks passed for preview-2. Independent builds reproduced the three pinned manifests. Production PHP coverage reached 98.21% of lines, 95.03% of basic blocks and 90.01% of decision edges. [Build and test evidence](https://github.com/shoyt/ccs/tree/master/docs/qualification/owner-recovery) · [Windows preview installation](https://github.com/shoyt/ccs/blob/master/docs/qualification/owner-recovery/README.md#windows-preview-installation)

~~~sh
docker pull --platform linux/amd64 stevenhoyt/ccs:owner-recovery-preview-2@sha256:e612e63bbb534f4030db1a70d472f1d10058978e4e1025d576a4b66b1023e429
~~~

## Evaluate 1.0.0-rc.7

All six hosted qualification checks passed against the published rc.7 images. The suite passed 195 tests with 3,221 assertions. Coverage reached 98.30% of lines, 95.10% of basic blocks and 90.06% of decision edges (2,609 of 2,897). The rc.7 soak is pending. [Qualification run](https://github.com/shoyt/ccs/actions/runs/51467727923)

The rc.7 tags use the same three Linux/amd64 manifests as rc.6. [Candidate record](https://github.com/shoyt/ccs/blob/1.0.0-rc.7/docs/qualification/rc7/README.md)

The application image supplies the PHP API and workers. The matching source provides Compose files, migrations, the installer and examples. The PostgreSQL 18.7 production profile uses a separate database client certificate for each service.

```sh
git clone --depth 1 --branch 1.0.0-rc.7 https://github.com/shoyt/ccs.git
docker pull --platform linux/amd64 stevenhoyt/ccs:1.0.0-rc.7@sha256:c2f8a1f3cb44bd56f212f2afd4ed3768e943fa063bfcab13a9419456989e9788
docker pull --platform linux/amd64 stevenhoyt/ccs:postgres-18.7-rc.7@sha256:6f30542618c47a79a3ec44f0fd92c7ebcd39960d19bdb9da8ee87bde96714413
docker pull --platform linux/amd64 stevenhoyt/ccs:rabbitmq-4.4.1-rc.7@sha256:622a631ebcac6368ccde2ad29de69c95fd53ec4a8ac0973b2a7a63fd955b19f9
```

Production qualification remains open. Release requires PostgreSQL 18.7 certificate-only authentication. The rc.6 qualification record identifies the exact images and their test results. All six hosted checks passed. GitHub reproduced all three published manifests using pinned build inputs. The two-client rc.6 staging soak completed 651,324 reads and committed all 32,567 accepted writes in 24 hours. All seven services stayed within their sampled memory limits. On December 14 the tagged source and three runtime images had zero reported offline vulnerability or secret matches. Eight of thirteen stable-release reports are prepared, including the two-client soak resource assessment. Mutation scope, provenance, fleet transport, off-host recovery and independent assessment remain open. [Qualification report](https://github.com/shoyt/ccs/blob/master/docs/qualification/rc6/README.md)

OSTIF declined the funded review and the owner closed that request. The independent review brief records the outstanding assessment scope. The qualification run on review tooling revision `5501e2e` covered 2,609 of 2,897 decision edges. [Reviewer brief](https://github.com/shoyt/ccs/blob/master/docs/qualification/rc6/independent-review.md) · [Qualification jobs](https://github.com/shoyt/ccs/actions/runs/48784271616)

For an offline rebuild, also pull the digest-pinned Alpine build-input image listed in the [rebuild instructions](https://github.com/shoyt/ccs/blob/master/docs/qualification/rc6/README.md#reproduce-and-verify). The guide covers installation, client calls, administration, the system map and asset inventory. [Tagged source and quick start](https://github.com/shoyt/ccs/tree/1.0.0-rc.7) · [Current PDF guide](https://github.com/shoyt/ccs/blob/master/docs/CCS-guide.pdf)
