# CCS qualification worklist

Start from `master`. The owner supplied a historical external assessment of 9.5/10 for `0bb8081`. The December 26 review uses the published application built at `efca3f1`, hosted checks at `0083b29`, and the December 25 promotion harness at `2b4e9f2`. The three local remediation images are separate subjects. [Exact subjects, metrics and gate matrix](../qualification/rc8/evidence-index.json)

| Work | Verified | Still to demonstrate |
| --- | --- | --- |
| Architecture and lifecycle | Hosted clean installation, database migration, compound restart, service-specific TLS | Full interruption and rollback matrix across supported configurations |
| Database | Fresh PostgreSQL 18.7 histories and client registries at 4, 16 and 64 entries, endpoint readback and measured SQL plans | Larger populations, maintenance contention and retained-notification growth |
| Concurrency | Writer, revocation and subscription tests in the exact-image suite, duplicate delivery across two workers | Repeated seeded cross-operation schedules under backup and maintenance |
| Authorization and API | Server-side owner/client regression, HTTP and browser checks, recovered client access | Exhaustive method × principal × state verification and published HTTPS example execution |
| Owner recovery and secrets | Credential replacement, one-time result, administrative notification and certificate checks | Full receiver outage/load series and end-to-end synthetic secret containment across all sinks |
| Cryptography | RFC 9964 published vector, OpenSSL 3.5.10 ML-KEM-768 interoperability both directions, two signed recovery points | Independent assessment and site key-custody attestation |
| Fault tolerance | Three published digests passed combined broker/database interruption, refused writes and exactly-once business effect in the sample | Multi-service notification/maintenance interruptions with resource time series |
| Recovery | Calare warm promotion, source fence, four versions, pending/deferred work and HTTPS write readback. Locally verified signed archive chain | Independent receiver ledger, fresh wrap fingerprints and complete post-promotion evidence from a single instrumented drill; larger/cold recovery |
| Tests and maintainability | 218 tests, 3,578 assertions, 18/18 mutations, maximum-level static analysis | Scope review, full per-path coverage inventory, targeted tests and transaction-intensive component review |
| Documentation | Operator procedure, synchronized guide and evidence index | All commands and public examples on clean supported deployments |
| Supply chain | Three reproducible published manifests, SBOMs, exact-image scans, three local remediation images | Replay on a protected builder, repeat affected gates on the refreshed digests, and obtain signer approval |
| Performance and readiness | 200 authenticated 10 KiB reads and two-host staging times | End-to-end mixed-load percentiles, resource/queue series, supported capacity and final 24-hour soak |

## Evidence dependencies

**December 26 follow-up.** The [refreshed subjects](../qualification/rc8/refresh.md) each reproduced three times and passed offline scans. The refreshed PostgreSQL/application suite passed 219 tests and 3,589 assertions. Route classification and bearer rejection now run in CI. The hosted coverage log identifies every remaining gap. Local instrumentation captures observed source and target wrap reservations and checks the receiver's acknowledgement against restored state. An off-host repeat must use one complete set of these receipts and the selected immutable images.

Changes to a runtime file, base image, package set or library invalidate image-specific regressions, coverage equivalence, performance, scanning, recovery and soak credit until reverified. A workflow or fixture change requires rerunning the affected checks. A documentation change requires link, guide and PDF verification. Keep each original receipt with its revision and signer. Archive intermediate traces privately. Commit compact numerical summaries and reproducible commands.

The December 26 two-host run produced the refreshed timing, signed backups, receiver and credential receipts. The subsequent current-image drill supplied separately measured database hashes, role checks and per-operation redelivery counts. The protected signer can verify its staging-signed report against the [current evidence fingerprints](../qualification/rc8/current-promotion.json). [Warm promotion](../qualification/rc8/warm-promotion-20261226.json) Run the soak only after the final runtime images have been selected and earlier candidate checks have passed. The closed staging provisioning action remains closed. [Owner-only actions](OWNER_ACTIONS.md) · [Risks](REMAINING_RISKS.md)
