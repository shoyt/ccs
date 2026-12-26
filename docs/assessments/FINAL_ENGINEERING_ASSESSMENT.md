# rc.8 engineering assessment

**December 26 refresh assessment: 8.5/10.** The score applies to the earlier refresh. The [current application evidence](../qualification/rc8/README.md) tracks the subsequent wire-contract change. The historical external overall score was 9.5/10 at `0bb8081`. The implementation column carries those external design scores forward for the unchanged application source. The autonomous qualification column rates the evidence available on December 26. A 9 denotes broad verification with a named gap, 8.5 denotes representative verification with material scenarios open, and 7 denotes an open release-blocking qualification. The supported score is the lower of the implementation and qualification scores. Each category contributes equally to the mean. All stable gates must pass independently of the score.

| Category | Previous | Implementation | Autonomous qualification | Supported | Remaining engineering evidence | Owner or external dependency |
| --- | ---: | ---: | ---: | ---: | --- | --- |
| Architecture | 9.8 | 9.8 | 9.0 | 9.0 | Complete service lifecycle cross-check | Deployment topology |
| Database | 9.8 | 9.8 | 8.5 | 8.5 | Larger histories and maintenance contention | Site volume targets |
| Concurrency | 9.7 | 9.7 | 8.5 | 8.5 | Repeat conflicting operations during backup | — |
| Authorization | 9.5 | 9.5 | 8.5 | 8.5 | Complete principal and state permutations | — |
| Owner recovery | 9.7 | 9.7 | 9.0 | 9.0 | Exercise lost responses during receiver outage under load | Administrative receiver custody |
| Secrets | 9.5 | 9.5 | 8.5 | 8.5 | Cross-service canary tracing through all sinks | Site key custody |
| Cryptographic assurance | 9.1 | 9.1 | 9.0 | 9.0 | Catalog vector and lifecycle evidence by provider | Independent assessment |
| API | 9.6 | 9.6 | 8.5 | 8.5 | Execute remaining documented examples through HTTPS | — |
| Resilience | 9.7 | 9.7 | 8.5 | 8.5 | Combined notifier and maintenance outage under load | — |
| Disaster recovery | 9.6 | 9.6 | 8.5 | 8.5 | Export formal per-control receipts and verify deployment-scale recovery | Site custody and independent signer |
| Testing | 9.7 | 9.7 | 9.0 | 9.0 | Review remaining coverage paths and critical mutations | Independent mutation scope |
| Maintainability | 9.2 | 9.2 | 8.5 | 8.5 | Finish component-level transactional review | — |
| Documentation | 9.8 | 9.8 | 9.0 | 9.0 | Verify all deployment examples from a clean site | Site-specific operating details |
| Supply chain | 8.9 | 8.9 | 7.0 | 7.0 | Qualify the refreshed images on a protected builder | Protected builder and release signer |
| Production readiness | 9.0 | 9.0 | 7.0 | 7.0 | Final capacity evidence and 24-hour soak | Staging access and production approval |

The [refreshed build record](../qualification/rc8/refresh.md) identifies the exact separately tested remediation manifests. The [gate index](../qualification/rc8/evidence-index.json) refers to the published December 24 candidate.

**Decision as of 26 December 2026.** The December 24 runtime images fail the current dependency scan. Each refreshed runtime image reproduced in three clean builds and passed its local scan. The refreshed app/database passed 219 tests with 3,589 assertions. The refreshed warm standby met both timing targets (RPO ≤30.147332 s, RTO ≤62.106185 s). Three signed backups and a 35-entry recovery handoff were independently rechecked on the workstation. [Warm promotion](../qualification/rc8/warm-promotion-20261226.json) Six gate reports and a digest-verified private recovery handoff are prepared. Formal recovery qualification and the final soak remain open. [Evidence and separate image subjects](../qualification/rc8/engineering-review.md)

The original baseline is `1f346e8`. The current packaged application was built at `efca3f1` and verified against the checkout at `0083b29`. The local and hosted suites passed 218 tests with 3,578 assertions. The browser workflow and all six hosted qualification jobs passed. [Candidate evidence and exact image](../qualification/rc8/README.md)

The owner supplied the historical external assessment for revision `0bb8081` on December 26. Overall 9.5/10. In the table’s category order the scores were 9.8, 9.8, 9.7, 9.5, 9.7, 9.5, 9.1, 9.6, 9.7, 9.6, 9.7, 9.2, 9.8, 8.9 and 9.0. Each row below records a partial assessment against the owner's ten-point target. All fifteen categories currently have the classification **PARTIALLY COMPLETE - SPECIFIC BLOCKER** for their full mandate. [Control and test matrix](../qualification/rc8/controls.md)

| Category | Candidate evidence and tested implementation | Evidence still required to award full credit |
| --- | --- | --- |
| Architecture | Service, workers and recovery verifier have separate responsibilities. The [invariant register](../qualification/rc8/controls.md) identifies enforcement and operator consequences. | Review all startup, shutdown and interrupted upgrade sequences against the exact candidate. |
| Database integrity | Migration 015, scoped database roles, immutable history, restore and credential changes exercised by the certificate-login rehearsal. | Representative-volume plan analysis and exact-candidate upgrade/interruption evidence. |
| Concurrency | Owner recovery and notification enqueue share a transaction. Restore exercised one outstanding operation, a deferred operation and repeat delivery. | Repeated schedules spanning concurrent account recovery, maintenance, expiry and dependency outages. |
| Authorization | OwnerRecoveryTest and the signed restore exercise replacement credentials and retirement of the preceding identity. Client inheritance and owner boundaries have functional tests. | Complete endpoint-by-state coverage. The promoted staging endpoint passed its authenticated write and readback. |
| Owner recovery | Enrollment, replacement, redemption and delivery to a separately configured administrative receiver have regression coverage. Stale recovery material was exercised during restore. | Site receiver disposition and operational lost-response/recovery verification under full workload. |
| Secrets management | Isolated receipts and callback payload tests cover recovery secrets. Operations and custody guides describe caller responsibilities. | Verify containment over all candidate deployment artifacts and actual site custody. |
| Cryptographic engineering | Published algorithm inventory, established providers, ML-DSA and ML-KEM interoperability checks and signed restore fixtures. | Exact-candidate full vector package and independent review for stable release. |
| API | Corrected misplaced route definitions in OpenAPI and added structural regression coverage. | Execute all documented examples and semantic contract checks against a clean public-facing deployment. |
| Resilience | Restore suite exercises failure, retry, competing verification and signed archive rejection. | Exact-image compound interruption passed in 14.503 s. Broader failure combinations, backlog and resource measurements remain open. |
| Disaster recovery | Signed backup restored, source fenced, watermark recovered and new write verified through the promoted endpoint within both objectives. | Independent receiver receipts, post-promotion credential and backup evidence, representative scale and signed qualification transcript. |
| Testing | 218 tests and 3,578 assertions. Production coverage including subprocesses was 98.18% of lines, 94.97% of basic blocks and 90.02% of decision edges. Hosted integration ran the critical mutations and the browser workflow. | The higher engineering objectives of 99% lines, 97% blocks and 95% decision edges remain open, along with the full critical-invariant and mutation scope review. |
| Maintainability | PHPStan maximum level with zero diagnostics. Repository checker covered 172 PHP files with zero findings. | Transaction-intensive component review against the remaining concurrency and outage cases. |
| Documentation | Updated operator guidance, control mapping, custody and recovery procedure. Archived previous candidates retain their revision labels. | Execute remaining examples and clean installation on representative infrastructure. |
| Supply chain | Two normalized Linux/amd64 builds at the exact hardening revision produced the same manifest. | Independent protected build attestation, final release manifest and approval from the authorized signer. |
| Enterprise readiness | Local certificate-authenticated read distribution recorded under shared-host load. | Final site throughput, latency, CPU, memory, storage, receiver latency and a 24-hour soak. |

[Performance observations](../qualification/rc8/performance.md) · [Recovery observations](../qualification/rc8/recovery.md) · [External actions](OWNER_ACTIONS.md) · [Remaining risks](REMAINING_RISKS.md)
