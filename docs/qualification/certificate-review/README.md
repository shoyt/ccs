# Signed artifact regression and coverage

The local Linux/amd64 candidate passed 124 tests with 2,657 assertions on the ordinary PostgreSQL 18 compatibility stack and on the PostgreSQL 17 Xdebug stack. Both runs had zero failures, errors or skips. These tests are independent of the proposed database authentication change. [Image manifests, test hashes and regression receipts](regression.json)

Tests exercised empty and incomplete backup bundles, attempts to replace a signed bundle, and signed manifests with unusable payload inventories. They checked cleanup of temporary copies and preservation of source data. The release CLI rejected invalid signing metadata and refused to replace an occupied installation directory. The existing checkpoint and installed files survived that refusal.

| All production PHP | Previous | Current | Required |
| --- | ---: | ---: | ---: |
| Executable lines | 93.01% | 2,310 / 2,477 (93.26%) | 95% |
| Basic blocks | 89.07% | 2,892 / 3,239 (89.29%) | 90% |
| Decision edges | 77.41% | 2,193 / 2,815 (77.90%) | 90% |

The new collection included one additional executable line in `SignedBundle.php` with an identical source digest. All three thresholds failed. The deliberately interrupted worker left one incomplete receipt, so reported hits are lower bounds. [Full report](coverage.html) · [Machine-readable results](coverage.json) · [Previous measurement](../postgres-matrix/coverage.json)

To repeat the measurement, use the release qualification workflow's coverage job: collect the PHP suite with `tests/coverage/run.sh --collect` (pass a new output directory before the flag), run the RabbitMQ service transport drill with its coverage directory set to the same runs folder, then execute `tests/coverage/system.ps1` with the measurement directory and the isolated MinIO fixture. The final command returns failure while a threshold is missed. [Workflow](../../../.github/workflows/qualification.yml)
