# Recovery and worker decision coverage

This local increment exercises the published Linux/amd64 rc.3 application and its Xdebug derivative. The preceding local run measured 2,378 of 2,893 decision edges. [Prior measurement](../post-rc3-coverage/README.md)

| Measure | Before | Current | Gate |
| --- | ---: | ---: | --- |
| Regression tests / assertions | 161 / 2,932 | 164 / 3,029 | Passed on both images with zero failures, errors or skips |
| Executable lines | 2,413 / 2,521 | 2,423 / 2,521 (96.11%) | Passed 95% |
| Basic blocks | 3,049 / 3,323 | 3,060 / 3,323 (92.09%) | Passed 90% |
| Decision edges | 2,378 / 2,893 | 2,403 / 2,893 (83.06%) | Failed 90%. Another 201 must be observed |

The fresh run observed 25 additional edges across seven files and retained every previously observed edge. Nine gains were in the backup CLI, five in the key store, three each in the HTTP entry point and durable file writer, two each in operation processing and runtime configuration, and one in broker transport. Coverage includes the combined system exercises; the per-file delta does not attribute every observation to a particular test.

All 44 production-file hashes and control-flow graphs matched the preceding measurement. The combined coverage command exited 1. The interrupted callback-attempt subprocess left one incomplete receipt, so the counts are lower bounds. Maximum-level PHPStan reported zero diagnostics on the packaged application. [Regression](regression.json) · [PHPStan](phpstan.json) · [Per-file coverage](coverage.html) · [Machine-readable coverage](coverage.json) · [Input hashes and edge comparison](evidence.json)

## Regression guarantees

| Scenario | Observed behavior |
| --- | --- |
| A partial write depends on a version that commits while its worker is waiting | PostgreSQL confirmed that the worker was blocked on the operation lock. After its prerequisite committed, the operation remained pending in the outbox. Redelivery merged the patch into the new base. Another redelivery preserved version 3 and all three expected properties. |
| A registry change contains an identifier PostgreSQL text cannot represent | The HTTP operation ended with `INVALID_CLIENTS`. The prior version and configuration remained readable. Correcting the same write at the original expected version produced one new version and one client credential result. |
| A protected volume fills during publication | A real write on a dedicated one-mebibyte tmpfs failed. CCS preserved the previous checkpoint and cleaned up the temporary file. The interrupted encrypted archive failed verification. Publishing the next checkpoint succeeded after space was freed. |
| Database import and key recovery fail at different stages | The verifier rejected a mismatched target, an occupied target, unusable recovery keys and an unreadable database dump before creating CCS tables. An authorized historical restore with unusable key material failed after importing and migrating its isolated database. Each case preserved the archive and produced no key directory or success result. |
| An older signing key ring has incomplete or inconsistent keys | The fenced upgrade refused five combinations covering a missing active key, unusable signing bytes, a missing verifier and a mismatched key pair. Both custody files retained their original bytes. |
| FastCGI starts without database access | Liveness returned 200. Readiness and a protected configuration read returned 503. A request without the HTTPS flag received 403 before database access. Failed configuration reads returned a no-store response and a null configuration. |
| Metrics custody or database revocation inputs are unavailable | Clearing the metrics credential file prevented use of the prior credential. Restoring the file allowed authenticated metrics reads. The database certificate profile rejected an empty revocation-directory setting and a regular file supplied as the directory. |

## Mandatory database login gates

Fresh disposable local probes reproduced both blockers. PostgreSQL 17.12 exited during startup with `ECDH: unrecognized curve name: X25519MLKEM768`. PostgreSQL 18.7 completed mutual TLS. The native SCRAM login then returned SQLSTATE 08006 and `could not find digest for NID UNDEF`. Both probes were mandatory at that checkpoint. They now run as compatibility diagnostics. [Reproduction commands and compatibility findings](../scram-followup/README.md)

## Reproduction

Run the ordinary and instrumented regression suites in separate disposable projects. Run the certificate-login, broker-rotation and HTTP/worker/recovery exercises before generating the combined Xdebug report. The system harness runs disk exhaustion on a private tmpfs and the FastCGI outage in a container with networking disabled. Both use synthetic inputs. [Local commands](../reproduce-hardening.md)
