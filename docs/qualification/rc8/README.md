# Integrated rc.8 engineering evidence

## Current evaluation image

As of December 29 UTC, nine of thirteen stable-release gate reports are prepared for the tested manifests. The fresh source and three exported-image scans found zero known package vulnerabilities and zero secret matches with the December 29 advisory database. Three CycloneDX inventories accompany the private reports. A disposable Windows certificate-only installation from the published build receipt passed an authenticated read, asynchronous write, repeat initialization and signed backup. The full stable verifier still requires mutation review, protected provenance, production fleet transport evidence and independent review. [Current gate report hashes](post-soak-gates.json) · [Owner actions](../../assessments/OWNER_ACTIONS.md)

The Linux/amd64 application published as `stevenhoyt/ccs:rc.8-current` has manifest `sha256:705b6f007adf700913d0773bba16abef2864d749e1486326648dec836ddc5acb`. This build uses `version` on reads and edits. Its packaged suite passed 219 tests with 3,596 assertions. Maximum-level PHPStan passed. The certificate-only database suite passed its role, signed restore and rotation checks. An offline Trivy 0.77.0 scan of the exported application found zero package vulnerabilities and zero secret matches using the December 26 advisory database. The disposable evaluation quickstart returned HTTP 200 from the readiness endpoint. The current digest passed the two-host warm recovery drill. The staging witness signed the digest-bound evidence. The full Calare soak finished successfully on December 29 UTC. [Verified 24-hour soak record](soak-horizon-retry.json) · [Measured recovery and signed handoff](current-promotion.json)

The runtime source is commit `b0be89d384828b3e99ab7ebbae2f4a82afdf0c4c`. A second build with layer caching disabled matched the published application manifest. Windows Docker Desktop restored the pre-upgrade backup on its isolated verifier and then upgraded the preview application in place, retaining its existing volumes, database and broker. [Push CI](https://github.com/shoyt/ccs/actions/runs/51972686544)

At `99ea1cc`, the hosted runner fetched the locked Alpine inputs and independently reproduced the published application, PostgreSQL and RabbitMQ manifests. Push CI and all eight hosted qualification jobs passed. Coverage measured 2,808/2,860 lines (98.18%), 3,650/3,843 basic blocks (94.98%) and 3,025/3,360 decision edges (90.03%). The third Calare attempt completed the timed promotion and post-promotion checks. [Hosted rebuild](https://github.com/shoyt/ccs/actions/runs/51995524251/job/160763386291) · [Push CI](https://github.com/shoyt/ccs/actions/runs/51995503356) · [Coverage](https://github.com/shoyt/ccs/actions/runs/51995524251/job/160763386684) · [Recovery record](recovery.md)

To reproduce the current manifests, use the checkout containing the replay command below and the same runtime source. Use the archived inputs matching [the SHA-256 lock](refresh-inputs.sha256). Run the following command from that checkout.

```sh
bash scripts/rebuild-rc8-refresh.sh /path/to/frozen-inputs /path/to/new-output --current
```

The manual GitHub workflow downloads the exact Alpine 3.24 packages and signed repository indexes named in the lock from the distribution CDN. To repeat this step locally, create an empty directory and run `bash scripts/fetch-rc8-inputs.sh /path/to/empty-directory`. An upstream change fails the checksum check. A retained input image can also supply the original bytes. Set `CCS_RC8_BUILD_INPUT_IMAGE` to its digest-qualified reference in `stevenhoyt/ccs`. Both paths verify the lock and compare all three Linux/amd64 manifests.

### Final staging soak

The rc.8 soak retry with the 25-hour TLS check was **passed** (terminal phase: collector-passed). The workload recorded 653,496 reads at 7.56 reads/s and 32,676 committed writes from 32,676 accepted. Read p95 was 204 ms and completion p99 was 1108 ms. [Verified soak record](soak-horizon-retry.json)

**December 28 Calare preflight passed.** Both callers completed 458 reads in total at 7.25 reads/s (minimum 5). Read p95 was 186 ms (maximum 250), and write-completion p99 was 802 ms (maximum 1,500). All 24 accepted writes committed. The collector verified service continuity and reconciled the database. The private preflight transcript has SHA-256 `8b9d211e94c59624dfe1e78d2ae50cef30aecd003cccdc88248f00786da18d0e`. At the full workload launch, all 15 transport paths passed verification through December 29 at 03:20:40 UTC. The final workload and collector receipts determine the 24-hour verdict.

Both the one-minute preflight and the 24-hour run verify the mounted transport material at startup and 25 hours ahead. This covers the Apache listener, all five service identities that use PostgreSQL, and both broker clients, including each side's CA and applicable CRL. A failed check stops launch. Disposable soak service leaves and CRLs last three days. The database sampler and per-client counters report progress separately. The collector retains caller diagnostics on interruption. Performance thresholds and the requirement for a reconciled final receipt are unchanged.

On December 28 UTC, the harness at `3ca8a8e` passed all 15 peer checks at both instants on a disposable Docker Desktop stack with the seven pinned service images and a synthetic HTTPS leaf. On Calare, `bash tests/load/soak-tls-horizon-test.sh staging` accepted a valid ML-DSA chain and rejected each negative control for its expected reason: leaf expiry, CRL expiry, wrong hostname, wrong purpose and revocation. The duration regression rejected a short run, and seven collector regression cases exercised pass, failure and incomplete evidence.

**Earlier attempt, December 26–27 UTC.** The collector began at 20:19:51 UTC on December 26. Both clients were alive at 20:02:58 UTC on December 27. At 20:03:08 the count dropped to zero, and the runner exited with code 255 one second later, about 17 minutes short of the required duration. The collector's database sample failed when its PostgreSQL TLS connection returned `certificate verify failed`. Its exit handler removed the workload container. Neither a terminal workload summary nor a final collector reconciliation appears in the transcript. That attempt could not establish the 24-hour latency or throughput. [Verified soak record](current-soak.json)

The last successful sample at 20:02:07 UTC contained 32,363 operations, 32,362 versions and one item in the outbox. Its eventual disposition is unknown. The disposable service fixture issued one-day leaf certificates and one-day certificate revocation lists before preflight. That validity window could not cover the full run. The error does not identify the specific certificate or revocation list that failed validation. Before a fresh run, provision staging credentials with sufficient lifetime and verify the service chains and revocation lists through the planned finish, allowing time for setup and collection.

**December 26, 20:05 UTC — preflight failed.** Both synthetic clients completed their one-minute workload on Calare. The full run did not start. All 18 accepted writes committed, the database reconciled, and the seven services stayed up. Two latency objectives failed.

| Preflight measure | Observed | Frozen objective |
| --- | ---: | ---: |
| Read throughput (358 reads) | 5.33 reads/s | ≥5 reads/s |
| Read p95 upper bound | 484 ms | ≤250 ms |
| Write completion p99 upper bound | 2,764 ms | ≤1,500 ms |

The 67.20-second observation used application digest `sha256:705b6f007adf700913d0773bba16abef2864d749e1486326648dec836ddc5acb` and harness `0b84788712541b49d1886558a504aa3c1b4a513d`. The collector reported `workloadExitCode=1` and `passedCollection=false`. Its private transcript (`preflight.log`) has SHA-256 `68114a21ebfddd81f3887d43edd5303c47edcb8e4abc369a55061a55baff31d7`, and its frozen policy (`60.json`) has SHA-256 `fa5ff966333d1ced993796ef3dbe6b46666e99bfd6d190b13d2feba930399064`.

Read p95 from TLS completion to first byte was 462 ms. During collection, the outbox reached two items and drained. The database finished with 20 operations and 20 versions, including the two registrations. The two PostgreSQL CPU samples for the candidate were 12.05% and 38.62%. After the test, the single-CPU host reported 164 MiB of available RAM and 511 MiB of swap in use.

The operator export identified two competing seven-service projects, `ccs-system-qualification-rc6` and `ccs-test-tier1-calare-p1`. Their PostgreSQL containers consumed 13.09% and 6.61% CPU respectively in the post-run sample. That sample establishes contention on the host. It does not apportion the measured request latency. The export's `running.txt` has SHA-256 `9e2638a32f3d8a5bc59b4a5e79daaa04a5468f47a235870ae4338f571407ba72` and `resources.txt` has SHA-256 `202080e62aad117d67b889a7485452daa04396eb46172c23a634b4d91deac396`.

**December 26, 20:19 UTC — isolated preflight passed.** Stopping the two older projects reduced the running container count from 21 to the original seven candidate services. Both policy files matched the first attempt byte for byte. On harness `92cb03291469082aa9563022eb15a47073a5f4b6`, both clients completed preflight in an overall 65.46 seconds. The workload recorded 458 reads at 7.00 reads/s, a read p95 upper bound of 178 ms, and a write completion p99 upper bound of 558 ms. All 24 accepted writes committed. The collector confirmed service continuity and database reconciliation. The isolated preflight transcript has SHA-256 `19dc8bbdd49b9f1896e23dc4a370d57c84b13344cc34522efbf3a3a2452f5bd9`.

The 24-hour collector began at 20:19:51 UTC with 46 operations and 46 versions. Both client processes appeared in the full-run heartbeat at 20:19:52 UTC. The frozen 24-hour policy has SHA-256 `d4fab7a7a98c4fa31a06920a59b43755de098ba848e7d75c3e74e4073cf08c7b`. The terminal outcome is recorded above.

Use a fresh `ccs-system-rc8-soak-*` project with the seven services running on Calare. The `rc8-current` profile checks every running service against the [two-builder manifest receipt](current-build.json). Supply the same performance objectives used for the earlier staging run. The one-minute preflight records the objectives, checkout revision and project before starting the workload. Run the 24-hour test only after the preflight passes.

```bash
bash scripts/ubuntu-soak.sh preflight "$results" "$project" rc8-current
bash scripts/ubuntu-soak.sh full "$results" "$project" rc8-current
```

## Previous rc.8 evidence

The [December 26 refresh](refresh.md) gives the three scan-clean published runtime digests, regression totals, outage timing and frozen-input replay procedure. The release gate index below applies to the earlier published digests.

**December 26 status.** The December 24 images failed the updated scan. All three December 26 published refresh images passed the scan and the two-host warm promotion. RPO was at most 30.147332 seconds and RTO was at most 62.106185 seconds. [Observed results](warm-promotion-20261226.json) Six stable-gate reports are prepared. [Engineering review and handoff](engineering-review.md) · [Digest-bound gate index](evidence-index.json)

The original clean baseline was `1f346e8edb35a3f8ba41c00d51dc77bec7cb96b3` on release/1.0.0-rc.8. The working checkout also contained a draft recovery-gate change and a browser test. Baseline measurements used a separate Git archive. Two independent Linux/amd64 normalized builds produced app manifest `sha256:a10baff65538f74f9d485ef81b16de1b9464e25c09849afb26a6627d0de17bf4`. The application had 45 Alpine packages, set hash `e5540c2288c3aeebe23a24aaf65ddb0dc23f11961b0bc88d9a4cc73a5ed59a6b`. The compiler had 93, set hash `fcf775a6e935519cfd3d151c5e47c71584e407943710b02d8802925451b2f14c`. PostgreSQL 18.7 and RabbitMQ 4.4.1 retain the pinned identities in the [rc.7 inventory](../rc7/README.md). The original suite on PHP 8.6.0 and PHPUnit 12.5.1 passed 205 tests and 3,347 assertions. [Baseline CI](https://github.com/shoyt/ccs/actions/runs/51601817511)

The hardening source revision is `4a6fe1b`. Its rebuilt development image `sha256:345344b3eb8bc95118a32794252c1f7b1106798b734158fe1356e509755b6fc7` passed 207 tests and 3,468 assertions on PostgreSQL 18.7, with no errors, failures or skips. Maximum-level PHPStan 2.1.32 reported zero diagnostics on bootstrap, src, bin and public. The source checker examined 172 PHP files with zero findings. These checks preceded any production designation.

### December 24 image

On 24 December 2026, all six hosted qualification jobs passed for `0083b29107b900aa8f7c6ab46c99a3c43ef16157` on `master`. The run compared packaged production files with the checkout, reproduced the application, broker and database images, passed PostgreSQL 18.7 certificate-only checks and maximum-level static analysis, and ran 218 tests with 3,578 assertions. Push CI also exercised registration, inheritance, client editing, history and health in Chromium. [Qualification](https://github.com/shoyt/ccs/actions/runs/51622562053) · [Integration and browser verification](https://github.com/shoyt/ccs/actions/runs/51622553234)

| Production PHP measure | Covered / applicable | Coverage |
| --- | ---: | ---: |
| Executable lines | 2,802 / 2,854 | 98.18% |
| Basic blocks | 3,645 / 3,838 | 94.97% |
| Decision edges | 3,021 / 3,356 | 90.02% |

The measurement includes child processes, HTTP, workers, signed backup and isolated restore. Regression tests now cover stale recovery witnesses, invalid layered history, queued client writes after revocation, malformed queued reverts, and unavailable administrative notification keys or destinations. Raw coverage stays in the job logs. The two-host promotion drill met both timing objectives on 25 December 2026. The soak was pending at this revision. [Coverage job](https://github.com/shoyt/ccs/actions/runs/51622562053/job/159561775759) · [Off-host procedure](recovery.md)

Use `stevenhoyt/ccs:1.0.0-rc.8-efca3f1@sha256:d1ea4ab267741f4667f198e8eaea6af508c306ffab6831b0cab557cf46313335`. Two clean Windows-hosted Linux builds of the Git archive at `efca3f1` matched the independent Linux app rebuild. The packaged code passed 207 tests and 3,468 assertions, and all packaged application files compared byte-for-byte with the exported source. The two earlier Linux jobs for the unchanged PostgreSQL and broker images also passed. See the [current build receipt](build.json).

GitHub's [original comparison](https://github.com/shoyt/ccs/actions/runs/51609732261) found Windows line endings in four GUI assets in the preceding image. The image below is retained for historical reproduction. Project text now uses LF on every platform. CI checks the index and checkout. A Windows report-generation fixture and two Git archive exports with opposite autocrlf settings verified the policy. The three byte-pinned historical receipts are identified in `scripts/check-line-endings.php`.

## Earlier image

The published image `stevenhoyt/ccs:1.0.0-rc.8-4a6fe1b` has the app manifest below. The packaged production code passed 207 tests and 3,468 assertions in 69.142 seconds. PHPUnit reported 31.88 MB peak memory for its own process.

Two Windows-hosted Linux/amd64 application builds from the Git archive of `4a6fe1b8d6259d765fa900ab35b69db6c706c967` produced `sha256:818c02ae2b1589ae53c3ffc9ccb1ecad97d1173fa07d06880899bd7c57186880`. The recorded runtime and compiler package-set hashes match the original baseline. [Earlier build receipt](https://github.com/shoyt/ccs/blob/02b2d4b/docs/qualification/rc8/build.json) · [Measured read latency](performance.md).

The corrected restore fixture at `2e44fd2` passed both [push verification](https://github.com/shoyt/ccs/actions/runs/51638334732) and [hosted release checks](https://github.com/shoyt/ccs/actions/runs/51638368368). The separate calare target also passed the isolated signed restore. The [recovery report](recovery.md) identifies the receipt and the verified timing results and remaining transcript requirements.

## Handoff

- [Control, implementation and test traceability, authorization and sensitive data](controls.md)
- [Rehearsal findings and off-host procedure](recovery.md)
- [Architectural decisions](../../decisions), [failure-mode register](../failure-modes.md), [cryptographic inventory](../cryptographic-inventory.json) and [key custody](../../key-custody.md)
- [Official-vector and interoperability commands](../../requirements.md), [standards mapping](../framework-map.md), [release evidence verifier](../../../scripts/qualify-release.php)
- [Engineering assessment](../../assessments/FINAL_ENGINEERING_ASSESSMENT.md), [operator actions](../../assessments/OWNER_ACTIONS.md) and [material risks](../../assessments/REMAINING_RISKS.md)

Reviewers should start from a clean archive of the indicated commit, independently rebuild and check package sets, run regression on the packaged image and review transaction boundaries for credential retirement and notification creation. Trace the promotion point, compare witness and receiver custody with the failed source and challenge whether the observer could have missed an accepted write. Run the published ML-DSA vector, envelope round trip and recipient interoperability tests using the pinned provider. Record provider version, key purpose and result alongside each test. The internal review does not substitute for independent cryptographic assessment.
