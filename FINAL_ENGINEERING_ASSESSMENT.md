# rc.8 engineering assessment

**Decision as of 24 December 2026:** keep rc.8 in qualification. A Windows Docker Desktop source and a separate calare PostgreSQL 18.7 target completed the signed isolated restore. The target verified owner credential replacement, two historical versions, pending and deferred work and an authenticated write. Reconciliation through operational cutover and both site timings remain open. Both recovery objectives are strictly less than 900 seconds. No current-candidate soak result is available.

The original baseline is `1f346e8`. The current packaged application was built at `efca3f1` and verified against the checkout at `0083b29`. The local and hosted suites passed 218 tests with 3,578 assertions. The browser workflow and all six hosted qualification jobs passed. [Candidate evidence and exact image](docs/qualification/rc8/README.md)

Historical category scores were not recorded. Each row below records a partial assessment against the owner's ten-point target. All fifteen categories currently have the classification **PARTIALLY COMPLETE - SPECIFIC BLOCKER** for their full mandate. [Control and test matrix](docs/qualification/rc8/controls.md)

| Category | Candidate evidence and tested implementation | Evidence still required to award full credit |
| --- | --- | --- |
| Architecture | Service, workers and recovery verifier have separate responsibilities. The [invariant register](docs/qualification/rc8/controls.md) identifies enforcement and operator consequences. | Review all startup, shutdown and interrupted upgrade sequences against the exact candidate. |
| Database integrity | Migration 015, scoped database roles, immutable history, restore and credential changes exercised by the certificate-login rehearsal. | Representative-volume plan analysis and exact-candidate upgrade/interruption evidence. |
| Concurrency | Owner recovery and notification enqueue share a transaction. Restore exercised one outstanding operation, a deferred operation and repeat delivery. | Repeated schedules spanning concurrent account recovery, maintenance, expiry and dependency outages. |
| Authorization | OwnerRecoveryTest and the signed restore exercise replacement credentials and retirement of the preceding identity. Client inheritance and owner boundaries have functional tests. | Complete endpoint-by-state coverage and authenticated site-level promotion checks. |
| Owner recovery | Enrollment, replacement, redemption and delivery to a separately configured administrative receiver have regression coverage. Stale recovery material was exercised during restore. | Site receiver disposition and operational lost-response/recovery verification under full workload. |
| Secrets management | Isolated receipts and callback payload tests cover recovery secrets. Operations and custody guides describe caller responsibilities. | Verify containment over all candidate deployment artifacts and actual site custody. |
| Cryptographic engineering | Published algorithm inventory, established providers, ML-DSA and ML-KEM interoperability checks and signed restore fixtures. | Exact-candidate full vector package and independent review for stable release. |
| API | Corrected misplaced route definitions in OpenAPI and added structural regression coverage. | Execute all documented examples and semantic contract checks against a clean public-facing deployment. |
| Resilience | Restore suite exercises failure, retry, competing verification and signed archive rejection. | Exact-candidate compound dependency failure, backlog and resource measurements. |
| Disaster recovery | Stale signed restore rejected, later signed backup restored, pending work replayed and authenticated write verified in a disposable database. | Independently observed reconciliation, endpoint promotion and measured RPO and RTO on the two hosts. |
| Testing | 218 tests and 3,578 assertions. Production coverage including subprocesses was 98.18% of lines, 94.97% of basic blocks and 90.02% of decision edges. Hosted integration ran the critical mutations and the browser workflow. | The higher engineering objectives of 99% lines, 97% blocks and 95% decision edges remain open, along with the full critical-invariant and mutation scope review. |
| Maintainability | PHPStan maximum level with zero diagnostics. Repository checker covered 172 PHP files with zero findings. | Transaction-intensive component review against the remaining concurrency and outage cases. |
| Documentation | Updated operator guidance, control mapping, custody and recovery procedure. Archived previous candidates retain their revision labels. | Execute remaining examples and clean installation on representative infrastructure. |
| Supply chain | Two normalized Linux/amd64 builds at the exact hardening revision produced the same manifest. | Independent protected build attestation, final release manifest and approval from the authorized signer. |
| Enterprise readiness | Local certificate-authenticated read distribution recorded under shared-host load. | Final site throughput, latency, CPU, memory, storage, receiver latency, two-host recovery and a 24-hour soak. |

[Performance observations](docs/qualification/rc8/performance.md) · [Recovery observations](docs/qualification/rc8/recovery.md) · [External actions](OWNER_ACTIONS.md) · [Remaining risks](REMAINING_RISKS.md)
