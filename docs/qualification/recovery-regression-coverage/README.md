# Recovery regression tests

The ordinary candidate and its Xdebug derivative each passed 152 tests and 2,863 assertions with zero failures, errors or skips. The additions exercise path and custody boundaries through the production APIs:

- Signing refuses invalid scope, invalid sequence and an existing detached signature. Rejected copies preserve the existing destination and its contents.
- Backup inspection refuses indirect payload files. Release qualification refuses indirect evidence directories, reports and supporting artifacts, even when the bytes still match.
- Checkpoint enrollment refuses an indirect target. An unreadable checkpoint prevents advancement. After permissions are restored, the previous authorized identity still verifies.
- Invalid write deadlines and registration-recovery fields leave operation, outbox, configuration and version counts unchanged. The owner still retrieves the original snapshot.

## Measured coverage

| All 44 production PHP files | Previous run | Fresh run | Required |
| --- | ---: | ---: | ---: |
| Lines | 2,404/2,521 (95.36%) | 2,404/2,521 (95.36%) | 95% |
| Basic blocks | 3,032/3,323 (91.24%) | 3,033/3,323 (91.27%) | 90% |
| Decision edges | 2,342/2,893 (80.95%) | 2,354/2,893 (81.37%) | 90% |

The fresh run covered ten more edges in signed bundles, two in release qualification and one in operation processing. One broker connection edge observed previously was absent this time. Both runs passed the broker delivery and revocation controls. One interrupted subprocess left an incomplete receipt. The release gate exited 1 and another 250 observed edges are required at this denominator. [Per-file report](coverage.html) · [Machine-readable counts](coverage.json) · [Regression receipt](regression.json) · [Inputs and outcomes](evidence.json)

To reproduce the measurement, run the [coverage procedure](../reproduce-hardening.md) on the application image and its Xdebug derivative listed in the evidence manifest. Include `tests/System/pg18-tests.compose.yaml` in the SQL test stack. After collection and before running `tests/coverage/system.ps1`, run `tests/System/pg-cert-login.ps1` and the RabbitMQ-only `tests/System/service-transport.ps1` with the Xdebug image and the same `measurement/runs` directory. Supply the approved MinIO test binary to the system run. The certificate-login, broker-rotation and signed-restore controls all passed locally.
