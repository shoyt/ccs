# Regression and coverage

Both the ordinary suite and the instrumented suite passed 148 tests and 2,810 assertions, with zero errors, failures or skips. The certificate-only PostgreSQL control passed role mapping, revocation, rotation and signed restore. The RabbitMQ control passed authenticated message delivery and certificate replacement. [Regression receipt](regression.json) · [Transport probe outcomes and image digests](transport.json)

| Metric | Previous installer candidate | Expanded suite | Required |
| --- | ---: | ---: | ---: |
| Executable lines | 2,370/2,521 (94.01%) | 2,404/2,521 (95.36%) | 95% |
| Basic blocks | 2,991/3,323 (90.01%) | 3,032/3,323 (91.24%) | 90% |
| Decision edges | 2,285/2,893 (78.98%) | 2,342/2,893 (80.95%) | 90% |

The denominator covers all 44 packaged PHP files. Their SHA-256 hashes matched the working tree. One interrupted subprocess left an incomplete receipt. The counts are lower bounds and the coverage gate returned exit code 1. Another 262 distinct edges are required at this denominator. The largest remaining gaps are in operation processing (70 edges), the backup CLI (48), signed bundles (38) and the HTTP entry point (32). [Coverage by file](coverage.html) · [Machine-readable coverage](coverage.json)

New tests check that malformed recovery inventories leave archives intact, filesystem failures preserve keys, rejected credential operations preserve the registry and audit trail, and withdrawal of private callback approval prevents delivery. The DNS fixture uses an alias inside the disposable Docker network and verifies the selected address and port.

For an instrumented run, follow the [local reproduction guide](../reproduce-hardening.md). Use the image digests in the transport receipt, run the full PHPUnit suite through the coverage collector, then collect the certificate-login, broker and system exercises into the same measurement directory. The system exercise includes the private DNS fixture and isolated MinIO restore. Compare the generated file hashes and per-file counts with the [evidence manifest](evidence.json).
