# CCS 1.0.0-rc.6 qualification

The rc.6 application uses the recipe selected after three builds produced the same Linux/amd64 manifest. The recipe sets file modes, removes cached Alpine repository indexes and normalizes creation dates for locked service accounts. PostgreSQL 18.7 and RabbitMQ 4.4.1 use the same manifests tested for rc.5.

| Docker Hub tag in `stevenhoyt/ccs` | Linux/amd64 manifest |
| --- | --- |
| `1.0.0-rc.6` | `sha256:c2f8a1f3cb44bd56f212f2afd4ed3768e943fa063bfcab13a9419456989e9788` |
| `postgres-18.7-rc.6` | `sha256:6f30542618c47a79a3ec44f0fd92c7ebcd39960d19bdb9da8ee87bde96714413` |
| `rabbitmq-4.4.1-rc.6` | `sha256:622a631ebcac6368ccde2ad29de69c95fd53ec4a8ac0973b2a7a63fd955b19f9` |

## December 12 staging run

The rc.6 staging soak passed the 24-hour collection gate. The workload recorded 651,324 reads at 7.54 reads/s, 32,567 accepted writes and 32,567 committed writes in 86403.26 seconds. Read p95 was 212 ms (limit 250 ms) and write completion p99 was 1152 ms (limit 1,500 ms). The collector reported service continuity as true and database reconciliation as true. The preflight passed on the same staging project. The frozen minimum read rate was 5 reads/s. Independent review, recovery and release approval remain open. [Staging evidence](staging-soak-20261212.json)

## Reproduce and verify

Use the rc.6 tag for installation. For a clean rebuild, check out build revision `61b1a100d10bd566133efe07d2d32671d5c155ed` and use the [build receipt](build.json). Its packaged PHP source and database scripts match the tag. Run `./scripts/verify-build.ps1 -ReferenceReceipt docs/qualification/rc6/build.json`. The builder compares every service manifest and checks the installed application, compiler, PostgreSQL and RabbitMQ package sets. [Locked package lists](packages/)

Both recipes mount the build-only image `stevenhoyt/ccs:alpine-build-inputs-rc.6@sha256:a071e6ca65c336885edc472fd90afe6592aee8788f171306d61caa9db70a698b`. It contains 117 signature-verified Alpine v3.24 x86_64 APKs, two signed repository indexes and a repository list. The two virtual dependency packages come from the pinned service bases. Package installation and PHP extension compilation run with networking disabled. Archive this input image alongside the Dockerfile base images for disconnected rebuilding. Verification against the published build-input image checked all 120 file hashes and all 117 APK signatures using the Alpine trust keys in the application image. [Input checksums](packages/inputs.sha256) · [Input image recipe](../../../docker/qualification-inputs.Dockerfile)

The first run from the tagged source reproduced the application. PostgreSQL and RabbitMQ differed only in the day written to the locked `klogd` account in `/etc/shadow`. The build-time Alpine hook sets the original day, 20797, and the service layers again match their published digests. Local builds using the archived package inputs reproduced all three manifests. [Tagged workflow](https://github.com/shoyt/ccs/actions/runs/48708833333) · [Service date correction](https://github.com/shoyt/ccs/commit/0d54720caaf113e076495d5ee83e90d4e0d6b3f2)

The packaged application passed 193 tests and 3,217 assertions against PostgreSQL 18.7. Maximum-level PHPStan reported zero diagnostics. The offline scans reported zero vulnerability or secret matches for these three runtime digests. Run `php scripts/verify-image-inventory.php docs/qualification/rc6/inventory docs/qualification/rc6/build.json docs/qualification/rc6` to verify the SBOM and scan identities. [Packaged application results](../rc5/preview/result.json) · [Inventory index](inventory/index.json)

On Windows the disposable signed installer verified the three running service digests and an authenticated FastCGI read. The offline scan of the tagged source found zero secret matches and identified no dependency target. [Tagged source scan](scan-source.json)

## Hosted results

All six jobs passed at build revision `61b1a10`. The Linux runner rebuilt all three published manifests, passed maximum-level PHPStan and verified the PostgreSQL 18.7 certificate-only profile, signed migration from 17.12, fenced fallback and FastCGI installation. The compatibility suite passed 193 tests and 3,217 assertions. Coverage reached 2,482 of 2,525 lines, 3,165 of 3,328 basic blocks and **2,610 of 2,897 decision edges (90.09%)**. [Qualification workflow](https://github.com/shoyt/ccs/actions/runs/48711065184) · [Machine-readable results](hosted.json) · [Integration CI](https://github.com/shoyt/ccs/actions/runs/48711063279)

The first tagged run passed PHPUnit, then rejected a control-flow graph mismatch for `src/Api/Service.php`. GitHub retained the failure log and zero artifacts. Two subsequent runs completed with the same check enabled. [Initial coverage job](https://github.com/shoyt/ccs/actions/runs/48708833333/job/149726729171) · [First passing run](https://github.com/shoyt/ccs/actions/runs/48709611727) · [Offline-recipe coverage job](https://github.com/shoyt/ccs/actions/runs/48711065184/job/149734209890)

## Coverage investigation

In a retained local transport measurement that failed on the same file, 61 runtime receipts matched the inventory and 32 recorded an empty graph. One empty receipt still recorded six executed lines in the service. All had the rc.6 file SHA-256 `c53486a10b5109d208caf052b4a476e463c0454dd77a09f9d78ccbfa9d40bb8a`. Empty receipts cannot establish which branches ran.

An isolated PHP 8.6.0 / Xdebug 3.6.0alpha1 probe varied when the class was loaded relative to starting coverage. Both processes called the same constructor. Run `php tests/coverage/service-load-order.php before` and `php tests/coverage/service-load-order.php after` in separate processes in the coverage image with the current tests mounted at `/app/tests` and `CCS_COVERAGE_DIR` unset.

| Class loaded | Basic blocks | Decision edges | Graph SHA-256 |
| --- | ---: | ---: | --- |
| Before coverage started | 111 | 96 | `882beb528f4f0187138eaa1ccce51d450471af77f8c29824d37490443b2ced74` |
| After coverage started | 112 | 96 | `070ec2db87f5873742b0d097abdfbbf479bfc7089ed89c0a6fcfcd8b0bd9db68` |

Repeated requests to a local CLI server and a single-worker PHP-FPM pool produced the full graph on all 256 requests across the two opcode-cache settings. Load order can change the graph even when the edge count agrees. The historical hosted trigger is still unknown. A mismatch now stops the merge and reports the receipt, PHP interface and entry script, cache status, whether PHP listed the file before collection, both fingerprints and block counts, and the first different block's line bounds and exits. [Collector](../../../tests/coverage/collect.php) · [Load-order probe](../../../tests/coverage/service-load-order.php)

## Review and staging preparation

All six qualification jobs also passed on review tooling revision `5501e2e`, including coverage, the three image rebuilds, maximum-level PHPStan and the PostgreSQL certificate-only check. This run covered 2,482 of 2,525 lines (98.30%), 3,165 of 3,328 basic blocks (95.10%) and 2,609 of 2,897 decision edges (90.06%). Integration CI passed at the same revision. [Coverage job](https://github.com/shoyt/ccs/actions/runs/48784271616/job/149980435728) [Qualification jobs](https://github.com/shoyt/ccs/actions/runs/48784271616) · [Integration CI](https://github.com/shoyt/ccs/actions/runs/48784272830)

OSTIF declined the funded review and the owner closed that request. Independent assessment remains outstanding. The [reviewer brief](independent-review.md) identifies the source, evidence, roles and required report.

The source references for 19 security invariants and all 345 ASVS register entries passed `php scripts/verify-invariants.php`. All three SBOMs and scan identities passed the inventory verifier above. These checks establish traceability. Assessors still decide applicability, sufficiency and scores.

On December 11, the published rc.6 application passed 194 tests and 3,219 assertions on the disposable PostgreSQL 18.7 SQL compatibility stack, including the regression for rejecting an empty graph. All 16 critical mutations were detected with passing unmodified controls. The catalog results identify each source hash, mutation, test and outcome. [Regression counts](regression.json) · [Mutation results](mutations.json)

The Windows signed installer rehearsal used the three rc.6 manifests and disposable signing and PKI material. The new read-only check verified all seven running service manifests. PostgreSQL reported version 18.7, TLS 1.3, certificate authentication and the expected client subject for each of the API, worker, dispatcher, notifier and maintenance sessions as `ccs_runtime`. An authenticated FastCGI read succeeded and the disposable project was removed. To repeat, pass `-VerifyRc6Staging` to `tests/System/signed-install.ps1` with the three published image references. [Operator procedure](../../staging.md#prepare-an-rc6-staging-handoff)

## Remaining qualification

Eight engineering reports are ready for the rc.6 tag and the three manifest digests listed above. Each report identifies its source and images and carries SHA-512 hashes of its supporting files. The qualification check on the partial packet stopped at the missing mutation report and produced no qualification manifest. The stable release remains on hold. [Report hash index](engineering-reports.json) · [Verifier and report format](../reproduce-hardening.md#stable-release-evidence)

| Prepared report | Evidence checked |
| --- | --- |
| Source | Clean tagged checkout, 157 PHP files checked, 22-page tagged guide verified. Packaged source paths match the hosted review revision. |
| Regression | 194 tests, 3,219 assertions, zero failures, errors or skips. [Regression receipt](regression.json) |
| Static analysis | Maximum-level PHPStan on the packaged bootstrap, source, binaries and public entry points. [Hosted run](https://github.com/shoyt/ccs/actions/runs/48784271616) |
| Coverage | All production PHP, including child processes. The latest reviewed run reached 98.30% of lines, 95.10% of basic blocks and 90.06% of decision edges. |
| Security tests | Passing database-role authorization, token and key integrity cases in the retained test report, plus the hosted compound-outage recovery drill. |
| Scans | Trivy ran offline against the tagged source and all three exported images using the December 14 vulnerability database. It reported zero vulnerability and secret matches. Each scanned image configuration matched its candidate record. [Scan evidence](post-soak-scans.json) |
| Soak | Strict 24-hour workload, service continuity, database reconciliation and sampled resource use across all seven services. [Workload receipt](staging-soak-20261212.json) · [Resource receipt](soak-resources-20261212.json) |
| Reproducibility | The three published Linux/amd64 manifests still match the build record. GitHub reported successful independent rebuild and package checks. [Build receipt](build.json) |

The collector recorded all seven services in 1,362 snapshots at intervals of up to 66 seconds. Combined container memory peaked at 300.25 MiB. PostgreSQL peaked at 191.6 MiB against its 768 MiB limit. Its six-hour median rose from 116.3 to 175.4 MiB, then held near 177 MiB for the second half. On the single-CPU host, the sum of the reported container CPU percentages reached 86.65% at p95 and peaked at 118.88%. These are per-container samples with separate measurement intervals. CPU had no per-service quota.

Across 1,364 database samples, connections ranged from 4 to 10, the outbox peaked at two and finished empty, and pending callbacks stayed at zero. The database grew by 515,342,336 bytes as operations and versions each increased by 32,569. The resource receipt includes process-count ranges and cumulative block I/O per service. This assessment covers the two-client workload for 24 hours. Host free disk space and peaks between samples were unmeasured. [Resource measurements and input hashes](soak-resources-20261212.json)

Five reports still need evidence.

For **mutation**, independent reviewers must assess the scope of the 16 detected mutations and disposition any exclusions. For **provenance**, the owner must approve the source and builder protection policy and designate signing and checkpoint custodians. GitHub reported the main branch unprotected on December 14. Its public attestation lookups returned HTTP 404 for all three image subjects. For **transport**, the operator must inventory the enabled routes, trust roots and replicas and authorize revocation, failover and a test alert to a named recipient. For **recovery**, the operator must supply the independent target, approved recovery objectives, backup and custody references and a fencing window. For **independent review**, engineering and cryptographic reviewers and an independent interoperability provider or operator must deliver the assessment and scores. Release signatures and any production deployment decision follow that work.

| Who | Input needed | Acceptance evidence |
| --- | --- | --- |
| Owner and assessors | Name independent engineering and cryptographic reviewers and the second provider or independently operated implementation. | Assess the applicable ASVS L3 controls, trust boundaries, critical mutation scope and provider interoperability. Record findings, exclusions and all 16 dimension scores, each at least 9.5/10. [Assessment mappings](../rc5/review.md) |
| Repository owner and release custodian | Select the protected source and builder policy, name custodians and provide public trust and checkpoint references. Decide the disposition of legacy credentials and external copies. | Verify authenticated build provenance for all three manifests, independent checkpoint recovery and separation of signing roles. GitHub reported `main.protected=false` on December 11. [Release criteria](../v1.md) |
| Fleet and PKI operators | Supply the authorized staging project and route, in-scope terminators, client and service identities, replicas, callback and object-store endpoints, and public trust references. Approve synthetic writes and a test-alert window and recipient. | Verify certificate rotation, revocation and session retirement across the fleet, failover and receipt of the test alert. The [read-only staging check](../../staging.md#prepare-an-rc6-staging-handoff) covers running images and application-to-database sessions. |
| Recovery operator and owner | Supply an independent restore host, backup identifier, protected key and checkpoint references, maximum data loss and downtime. | Fence the source, restore off-host with fresh wrapping keys, verify authorization and safe replay, then compare measured recovery point and time with the approved limits. [Recovery procedure](../../backup-restore.md) |
| Workload and release owners | The operator fixed the staging thresholds before preflight. | Use the archived workload and resource assessment in the final release review. Obtain the release decision, signatures and separate authorization for deployment. |

To repeat the workload, use a fresh results directory on a separate certificate-only staging project. Run the strict preflight and full workload on the same checkout, images and project.

```sh
bash scripts/ubuntu-soak.sh preflight "$HOME/ccs-rc6-soak" ccs-system-qualification-rc6
bash scripts/ubuntu-soak.sh full "$HOME/ccs-rc6-soak" ccs-system-qualification-rc6
```
