# Local verification against the rc.3 application

The expanded tests exercised 20 previously unobserved decisions. All 44 production PHP source hashes and Xdebug graph fingerprints match the published rc.3 baseline. A per-edge comparison found no previously observed edge missing from this run. [Published baseline](../rc3/README.md) · [Fixture and report hashes](evidence.json)

| Local measurement | Published rc.3 | Expanded tests | Gate |
| --- | ---: | ---: | --- |
| PHPUnit tests / assertions | 155 / 2,875 | 161 / 2,932 | Passed on the ordinary application and its Xdebug derivative, zero failures, errors or skips |
| Executable lines | 2,405 / 2,521 | 2,413 / 2,521 (95.72%) | Passed 95% |
| Basic blocks | 3,035 / 3,323 | 3,049 / 3,323 (91.75%) | Passed 90% |
| Decision edges | 2,358 / 2,893 | 2,378 / 2,893 (82.20%) | Failed 90%. At least 2,604 are required |

The combined coverage command exited 1. One interrupted process left an incomplete receipt. These counts are lower bounds. The run used fresh inventories and process receipts. [Regression result](regression.json) · [Coverage by file](coverage.html) · [Machine-readable report](coverage.json)

## Behavior verified

| Component | Additional edges | Observable result |
| --- | ---: | --- |
| HTTP entry point | 9 | Invalid configuration-read bodies and query parameters received structured errors. A damaged backup checkpoint made metrics return 503 while the API stayed ready. Repairing the checkpoint restored the recorded success and failure timestamps. |
| Operation processing | 6 | Replaying a registration recorded with the historical digest returned the original operation ID and withheld the credential. Removing an explicit null caused an idempotency conflict. An invalid stored revert left the active configuration readable. Repair before exhaustion allowed exactly one new version. Exhausted jobs produced one dead letter each. |
| Backup scheduler | 3 | The PostgreSQL certificate-authenticated backup writer produced a signed archive. Restarting from its pending checkpoint finished the same archive, preserved its signature and suppressed a duplicate run. A recent successful checkpoint suppressed both scheduled roles. |
| Object storage | 2 | A missing download directory prevented publication. A format-1 download recovered the three encrypted components byte for byte. The normal signed restore path rejected the unsigned directory. The current format remained recoverable through local MinIO. |

The historical-restore CLI test separately checked that selecting an older signed archive required independent approval, produced an audit event containing the selected and current sequences, and preserved the current checkpoint when the target database was unavailable. This adds a regression guarantee even though it contributed no newly observed decision edge to that file.

## Reproduction and evidence scope

Use the rc.3 application and service images, the working-tree tests identified in the evidence manifest, and a fresh disposable Compose project for each regression run. Run the ordinary PHPUnit suite and the Xdebug collection. Use the PostgreSQL 18 test override and include the certificate-login, RabbitMQ and local MinIO exercises before evaluating coverage. The commands and pinned tool inputs are in the [reproduction guide](../reproduce-hardening.md). The image digest and test hashes identify what this run measured.

## Release status

Both strict SCRAM login probes were mandatory and blocked at that checkpoint. They now run as compatibility diagnostics. PostgreSQL 17.12 rejected the hybrid TLS group at startup. PostgreSQL 18.7 negotiated mutual TLS, then libpq failed to select a digest for channel binding with the ML-DSA certificate. This run exercised the separate certificate-only database profile. The earlier SCRAM results still apply to the recorded builds. [SCRAM probes](../scram-followup/README.md)

Production qualification remains open. This local run supplies no new evidence for the Ubuntu soak, independent off-host recovery or external review. [Qualification register](../v1.md)
