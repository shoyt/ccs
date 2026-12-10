# Frozen candidate verification before the final soak

The follow-up report records the latest regression results, certificate-only recovery checks and instruction-level review on these same production bytes. [Current decision-edge measurement](../cert-recovery-edges/README.md)

The PostgreSQL 18.7 certificate-only profile passed on the clean CCS image and its Xdebug derivative. At this earlier checkpoint, the release was on hold for decision-edge coverage, strict SCRAM compatibility and deployment evidence. The previous Ubuntu workload finished its 24 hours and missed the read p95 limit by 16 ms. [Build identities](../pre-soak-review/verified-build.json) · [Earlier workload and local checks](../pre-soak-review/README.md) · [Release register](../hardening-matrix.md)

## Certificate-only database and recovery

| Check | Observed result |
| --- | --- |
| Service identities | Both clusters matched the ordered effective HBA rules and certificate maps. The API, worker, dispatcher, notifier, maintenance, installer, backup and verifier connected only as their mapped roles. Password-only access failed. |
| Backup privileges | PostgreSQL granted the backup identity read access to all CCS tables and sequences. The fixture checked table and column write privileges and restricted sequence usage to the backup manifest sequence. |
| Rotation | A worker held an authenticated session while the primary stopped. The session disconnected. The replacement primary retained the database, admitted the new worker certificate and refused the revoked certificate. |
| Writer and object store | An interrupted database dump left no published archive. After a simulated object-store outage the scheduler retried the same signed backup. An incomplete download left no published or staged copy. The successful download matched all five source files. |
| Restore | Both the isolated verifier and the weekly verification job used the downloaded archive. They decrypted two versions, replayed one ready operation and preserved one deferred operation. After its retry became due, redelivery twice committed one version. The verifier also checked historical reads, credential revocation and an authorized new write. |
| Weekly verification retry | A competing verifier left the checkpoint intact. With archive storage unavailable, the job recorded failure and removed its temporary PostgreSQL database. After storage returned, the same checkpoint verified successfully and an immediate repeat skipped the completed job. |
| Transaction failures | Tests used real certificate-authenticated PostgreSQL transactions to verify enrollment, rollback after malformed query results, single-issue credential recovery, callback reconciliation and idempotent replay after repairing a queued historical payload. |

The two clusters and loopback MinIO ran on one Docker host with synthetic material. The two recorded 200-read samples went directly through the PHP service and database with ten warm-up reads omitted. The earlier sample ran separately. The later sample shared the host with other qualification processes. Staging measures requests through the TLS proxy and PHP-FPM. [Checks, digests and timings](profile.json) · [Fixture and reproduction commands](../pg-cert-login/README.md)

## Regression and coverage

| Measurement | Result | Required |
| --- | ---: | ---: |
| Ordinary and instrumented PHPUnit runs | 180 tests, 3,138 assertions each | Zero errors, failures and skips |
| Executable lines | 2,455 / 2,525 (97.23%) | 95% |
| Basic blocks | 3,121 / 3,328 (93.78%) | 90% |
| Decision edges | 2,517 / 2,897 (86.88%) | 2,608 / 2,897 (90%) |

The fresh combined run of PHPUnit, signed artifacts, PostgreSQL certificate login, broker transport and system recovery covered 2,516 edges. Combining its receipts with the preceding matching-source system runs reproduced one additional edge. The cumulative report adds 102 observed edges to the previous 2,415. Both reports have zero interrupted process receipts. Repeating the CLI suite with OPcache enabled and opcode optimization disabled passed all 180 tests. Its matching-graph receipts produced a byte-identical cumulative report. Another 91 distinct hits are needed. [Fresh run](fresh-coverage.json) · [Previous measurement](../pre-soak-review/coverage.json)

The regression receipt identifies the PHP and PHPUnit versions. The coverage report records the source and control-flow graph digest for each production file. Every decision-edge exit reported by the driver counts toward the 90% threshold. [Regression receipt](regression.json) · [Coverage totals and per-file results](coverage.json) · [Every uncovered edge with its source range](uncovered-edges.csv)

The driver calibration exercises an empty and a populated loop, normal and exceptional returns through a catch and finally block, and a built-in function. The assertions verified both return values and both cleanups. Xdebug nevertheless recorded zero hits for one exit of the loop setup, for some exception and cleanup exits, and for one function dispatch exit. The calibration is separate from all production coverage receipts. It illustrates specific driver behavior and does not establish reachability for every remaining edge. [Probe results](driver-probe.json) · [Test program](../../../tests/coverage/driver-probe.php) · [Source of the sample functions](../../../tests/coverage/driver-sample.php)

One production example is the authentication rate limit. The regression first admitted a request and then observed a 429 on the same address. Xdebug recorded execution of the rejection block, yet reported zero hits for its incoming edge, `Admission->check@17>0:18`. A separate calibration that checks a nullable function result recorded both exits. The production edge remains in the coverage gap. [Rate-limit regression](../../../tests/Integration/AdmissionTest.php) · [Per-file driver results](coverage.json)

The instruction map accounts for all 380 uncovered exits, including closures. Of those, 132 map to namespace dispatch (`JMP_FRAMELESS`), 60 to loop setup (`FE_RESET_R`), 21 to `FAST_CALL` and 19 to `CATCH`. The other 148 include I/O failure paths and defensive checks on typed results from PostgreSQL, OpenSSL and sodium. The source and instruction lists keep all 380 exits in the gate. [Remaining instructions](uncovered-instructions.csv)

Run the ordinary and instrumented suites and the certificate, broker and system fixtures using the qualification procedure. The input manifest records SHA-256 digests of the local qualification fixtures and helpers. To reproduce the separate calibration, run the following inside the same Xdebug image with the checkout's tests mounted at `/app/tests`. [Qualification procedure](../reproduce-hardening.md) · [Fixture input hashes](fixture-inputs.sha256)

```sh
php -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.optimization_level=0 tests/coverage/driver-probe.php
```
