# CCS 1.0.0-rc.2 evaluation

**Production qualification remains open.** This increment adds verification, recovery exercises and staging tooling. The packaged application, database migrations and service images match the prior evaluation candidate. The application platform manifest is `sha256:43b8f61e26cc7da0e4909eba2c2590d6df4f87786be30ec205db985517571af7`. [Three image manifests](hardening/repeat-build.json) · [Runtime file hashes](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/hardening/runtime-files.sha256)

| Local measurement | rc.1 | rc.2 | Release gate |
| --- | ---: | ---: | --- |
| PHPUnit tests / assertions | 78 / 1,947 | 86 / 2,345 | Zero failures, errors or skips. Passed on the packaged image. |
| Executable lines | 2,146 / 2,435 | 2,197 / 2,435 (90.23%) | 95% for the critical scope. Open. |
| Xdebug basic blocks | 2,619 / 3,194 | 2,670 / 3,194 (83.59%) | 90% for the critical scope. Open. |
| Decision edges | 1,867 / 2,775 | 1,967 / 2,775 (70.88%) | 90% for the critical scope. Open. |
| Incomplete process receipts | 4 | 1 | The notifier child is killed during the worker-loss test. The coverage gate returns failure. |
| Maximum-level PHPStan diagnostics | 0 | 0 | Passed on the packaged PHP sources and entry points. |
| Selected mutations detected | 7 configuration and 9 critical | 7 configuration and 9 critical | Passed for the catalog. The full critical mutation inventory still needs review. |

All production PHP participates in the critical scope. The instrumented image adds Xdebug only for measurement. The report includes every production file, lists missed lines and branches, and counts the incomplete process as an interrupted receipt. [Regression](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/rc2/regression.json) · [Coverage HTML](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/rc2/coverage.html) · [Per-file measurements](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/rc2/coverage.json) · [PHPStan](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/rc2/phpstan.json) · [Critical mutations](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/rc2/mutations.json)

The new tests check that a damaged key store cannot silently rewrite itself, that only an explicitly authorized checkpoint permits historical recovery, and that invalid signed metadata and inconsistent release reports fail verification. The scheduler tests exercise an existing owner lock, invalid persisted state, and a failed verifier job.

On the three exact platform images, the local recovery drill decrypted two versions, replayed two operations, preserved a deferred operation, verified live authorization and historical access, and committed a new version. The isolated PostgreSQL target had one active wrapping generation and retired historical budgets. MinIO retrieval, interrupted publication, repeatable remote removal and scheduled verification also ran against synthetic data. Provisioning and verification took 6.795 seconds on this host. The application reached its first authenticated read 919 ms after the verifier started. These intervals cover the local drill only. [Exact-image recovery](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/rc2/recovery.json)

## Open gates

- **Coverage and failure paths.** The measured line count passes the 90% overall minimum. Both branch measures and the stricter critical line target remain open. The gate also requires complete subprocess accounting.
- **Transport.** The workload drives strict TLS at the staging ingress. PostgreSQL, RabbitMQ, optional backup storage and callback transport retain their separate policy and interoperability findings. Qualify each enabled boundary on the intended topology.
- **Soak and disaster recovery.** Run a predeclared 24-hour staging workload, review telemetry, and complete a fenced off-host recovery with independent custody, externally verified reads and writes, and measured RPO and RTO. [Ubuntu commands](ubuntu-rc2.md)
- **Release authority.** Protected builder provenance, independently controlled signing and recovery custody, and independent security and cryptographic review remain open. The public image is an evaluation artifact. [Gate register](hardening-matrix.md) · [Custody](../key-custody.md)

The source tag identifies the published checkout. The SHA-256 list identifies the specific local harness, tests and evidence used in this increment. [Input and report hashes](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/rc2/inputs.sha256)
