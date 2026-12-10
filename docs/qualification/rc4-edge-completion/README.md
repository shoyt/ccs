# CCS 1.0.0-rc.4 coverage and certificate-only recovery

The December 9 local qualification run covered 50 more decision edges than the previous measurement on the same Linux/amd64 images. Both the packaged application and its Xdebug derivative passed 192 PHPUnit tests and 3,206 assertions, with zero failures, errors or skips. [Regression results and receipt counts](regression.json) · [Pinned images](../cert-recovery-edges/profile.json)

| All production PHP | Covered | Required | Result |
| --- | ---: | ---: | --- |
| Executable lines | 2,481 / 2,525 (98.26%) | 95% | Passed |
| Xdebug basic blocks | 3,164 / 3,328 (95.07%) | 90% | Passed |
| Decision edges | 2,609 / 2,897 (90.06%) | 90% | Passed |

The fresh measurement combines 164 regression and signing process receipts, 103 system receipts, 118 PostgreSQL certificate-profile receipts and eight RabbitMQ receipts. All 393 completed. Adding the preceding 1,024 receipts produced a byte-identical per-file report. Both invocations of the reporter returned zero after checking the production sources and control-flow graphs against the inventory. The denominator includes all 288 remaining decision edges. [Per-file report](coverage.json) · [Previous measurement](../cert-recovery-edges/README.md)

## What the fixtures verified

- Both images connected using the mapped PostgreSQL 18.7 certificate identities, rejected password-only logins and terminated an established worker session during certificate rotation. After a failed scheduled dump, the scheduler retried and produced a signed backup. A healthy archive downloaded from the isolated HTTPS MinIO fixture restored successfully.
- The verifier refused seven separately signed damaged archives. Three contained incompatible version ID, version number or document columns. Four contained a damaged operation or version envelope, unfinished replay or a missing operation payload. Each refusal preserved the independent checkpoint and cleaned up the disposable restore database and keys. The intact archive then passed again.
- With real certificate-authenticated database connections, process-local fixtures supplied malformed query results and failed callback TLS setup. The tests checked the API response, durable retry state and committed version count. Broker checks paired successful publish and delivery over TLS with rejection of malformed peer metadata and failed verification.
- Process-local doubles exercised invalid native provider results, I/O failures and selected PHP namespace dispatch paths. These results include fault injection. They measure the application's response to those inputs. The earlier estimate of a ceiling below 90% assumed that certain native results could never occur. Neither the production files nor the coverage thresholds changed. [Fixture input hashes](fixture-inputs.sha256)

## Reproduction and remaining gates

Use the qualification checkout containing the listed fixtures and the pinned rc.4 images. Run the ordinary and instrumented suites, the certificate-login and RabbitMQ drills, and the system collection with the same inventory. The fresh report requires no historical receipts. [Qualification commands](../reproduce-hardening.md)

The disposable signed Windows installer loaded the exact rc.4 application, PostgreSQL and RabbitMQ manifests and passed authenticated FastCGI access. This exercise used a synthetic release signer. A separate 17.12-to-18.7 migration restored two versions, replayed two operations, verified the target write and exercised interrupted promotion, repeat installation and fenced fallback. The measured interval from source stop through the restored write was 111.713 seconds. [Migration receipt](migration.json) · [Installer and migration commands](../postgres18-install/README.md)

The 200-read sample on the packaged image recorded p95 of 92.15 ms and p99 of 135.01 ms. The rc.4 certificate-only drill passed locally. The updated release policy requires this drill on the release candidate and records both SCRAM outcomes as diagnostics. Independent recovery and external review remain open. The 24-hour staging workload remains the final step. [Release register](../v1.md)
