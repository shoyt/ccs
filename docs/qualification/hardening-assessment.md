# Candidate assessment

The [rc.2 verification increment](rc2-results.md) updates test counts, coverage and recovery results for the same runtime images. The measurements below identify the previous evaluation baseline.

The earlier branch measurements in this assessment used raw Xdebug opcode offsets. The same function can compile with different offsets in separate PHP processes. The current coverage comparison uses a fresh baseline with source locations and graph structure checked across processes. [Notifier candidate comparison](notifier-coverage/README.md)

**Release decision — hold.** Two clean builds on the same Linux/amd64 builder produced identical manifests for the application, PostgreSQL and RabbitMQ. A disposable signed installation using these three platform images served an authenticated configuration read. The installer rejected a Docker index in place of a signed platform manifest. The local signing exercise used synthetic custody and provenance. [Build comparison](hardening/repeat-build.json) · [Evidence index](hardening/evidence.json)

| Measure | Earlier custody candidate | Current result | Release criterion |
| --- | ---: | ---: | --- |
| Regression tests and assertions | 70 / 1,899 | 78 / 1,947 | No failures, errors or mandatory skips |
| Maximum-level PHPStan diagnostics | 348 | 0 | 0 |
| Overall and security-critical executable lines | Earlier sample had a narrower scope | 2,146 / 2,435 (88.13%) | 90% overall, 95% critical |
| Overall and security-critical basic blocks | Unmeasured | 2,619 / 3,194 (82.00%) | 85% overall, 90% critical |
| Decision edges, reported separately | Unmeasured | 1,867 / 2,775 (67.28%) | The coverage workflow also enforces 90% critical decision edges |
| Curated mutation cases | 7 configuration | 7 configuration and 9 critical cases detected | 90% of applicable critical mutants and reviewed survivors |
| Strict-profile sustained workload | No 24-hour run | No 24-hour run | At least 24 hours on the actual profile |
| Independent disaster recovery | Same-host drills only | Same-host drill only | Fenced recovery on an independent host with measured RPO and RTO |

The coverage derivative measured the same production PHP bytes as the two application builds. All 43 production PHP files were counted as security-critical. Four subprocesses ended without complete coverage receipts. The recorded counts are lower bounds. The table reports the last full collection, including health and authenticated metrics tests. Branch totals from different process runs should be compared using the same workload. [Coverage report](hardening/coverage.html) · [Per-file uncovered lines and branches](hardening/coverage.json)

In the local signed restore, four configuration versions were decrypted, two operations replayed, and one deferred operation retained. The first authenticated read took about 2.2 seconds within the verifier. Total provisioning and verification in this drill took about 7.7 seconds. Neither timing measures loss and replacement of the originating host. The actual fenced off-host recovery and strict performance baselines remain open. [Restore measurements](hardening/signed-restore.json)

The cryptographic checks exercised the RFC 9964 ML-DSA-65 JWS example, bidirectional signature and key-encapsulation interoperability with the OpenSSL CLI, CMS signer-role pinning and checkpoint replay refusal. The signed historical recovery test rejected an ordinary rollback, required the separately approved historical checkpoint, verified the recovery audit record and checked that the current checkpoint was unchanged.

The project and exported images were scanned locally. Trivy reported zero known vulnerabilities and zero secret findings in the three reproducible images using its database dated December 6, 2026. The application has no third-party Composer packages. Composer validated the manifest with a license warning. Its empty-package audit has no advisory subjects. The three CycloneDX inventories correspond to the repeat-built images. [Scan scope](hardening/scans.json) · [Application](hardening/application.cdx.json) · [PostgreSQL](hardening/postgres.cdx.json) · [RabbitMQ](hardening/rabbitmq.cdx.json)

## Changes and remaining work

In a separate drill on the three repeat-built images, both PostgreSQL and RabbitMQ stopped after a registration had been accepted. The API restarted and returned HTTP 503 during the outage. Once PostgreSQL returned, replay recovered the original operation without redisclosing the owner credential. With RabbitMQ restored, two consumers produced one version and one operation audit event. An authenticated read verified the data 11.37 seconds after recovery began. [Compound outage receipt](hardening/compound-outage.json)

The runtime changes cover migration cleanup, durable backup publication, explicit historical recovery authorization, stale-principal rechecks, worker termination, boundary type checking and stable release evidence validation. Test and operational changes include the isolated Xdebug image, critical mutations, outage and recovery checks, signed installation checks, a strict workload driver and qualification gates. The HTML and PDF guides document historical restore and stable signing. [Changed files](hardening/increment-files.txt) · [Requirement matrix](hardening-matrix.md)

The rc.4 candidate passed the local decision-edge threshold. Release qualification requires the PostgreSQL 18.7 certificate-only transport checks. The 17.12 and 18.7 SCRAM probes record compatibility. The certificate-only rehearsal covered active-session retirement and a signed restore from object storage, including deferred replay. Protected build provenance, deployment custody, fenced off-host recovery and independent technical review remain open before the final staging preflight and 24-hour workload. [Frozen candidate evidence](rc4-edge-completion/README.md) · [Migration and compound outage](pre-soak-review/README.md) · [Operator procedure](reproduce-hardening.md) · [Custody procedure](../key-custody.md)
