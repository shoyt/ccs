# December 26 engineering review

This review records the earlier image set. Use the [post-soak gate index](post-soak-gates.json) for the tested `rc.8-current` manifests.

**The December 24 rc.8 images failed the December 26 dependency scan.** The published refresh passed its scans and the [warm two-host drill](recovery.md). Six of the thirteen stable-gate reports have been assembled with SHA-512 hashes of their evidence. The machine-readable index identifies each prepared report, its immutable subject and the disposition of every other gate. The two recovery points have verified backup signatures. The offline release signer still needs a complete recovery transcript and the remaining mandatory reports. [Evidence index](evidence-index.json)

| Exact-image check | Result |
| --- | --- |
| Regression | 218 tests, 3,578 assertions, zero errors, failures or skips. PHP 8.6.0 and PHPUnit 12.5.1 |
| Critical mutations | All 18 catalog entries detected. Independent scope review remains open |
| Post-quantum interoperability | Published RFC 9964 JWS verified; changed input and signature rejected. CCS and OpenSSL 3.5.10 exchanged ML-KEM-768 material in both directions |
| Combined database and broker interruption | POST returned 503 during unavailability. Two workers recovered the accepted operation. One configuration version, one audit event and an authenticated readback. Recovery took 14.503 s |
| Certificate-authenticated database profile | PostgreSQL 18.7 service mappings, signed restore, stale-point rejection, deferred redelivery, role rotation and revocation exercised in isolated containers |
| Database sizing fixture | Three applications with 4, 16 and 64 committed versions and the same respective numbers of clients. A further pending write remained observable during each plan measurement. Database size ranged from 9,303,743 to 9,836,223 bytes. Warm history lookup took 0.014–0.036 ms. These samples are below enterprise deployment scale |
| Published runtime scans | 7 HIGH findings in the application, 8 in PostgreSQL, 6 in RabbitMQ. Zero CRITICAL or secret matches. Counts are per package and image; several share a BusyBox advisory |
| Remediation experiment | Three separate local images used Alpine-signed APKs. BusyBox family 1.37.0-r35, sqlite-libs 3.54.1-r1 and krb5-libs 1.22.5-r0 where installed. Offline Trivy on each exported image returned zero package findings and secret matches. The patched app/database passed 218 tests and 3,578 assertions |

The compound harness first failed to start PostgreSQL 18 using the PostgreSQL 17 data-volume path. Its explicit PostgreSQL 18 overlay mounts the volume at `/var/lib/postgresql`. The same test passed after the correction. This development-network fault exercise supplements the separate certificate-only tests. The query-plan fixture initially treated PostgreSQL JSON fractional row counts as a different numerical value from their integer equivalent. It now checks numerical cardinality and verifies historical end points and pending work.

## Reproduction and custody

The final [frozen-input refresh](refresh.md) reproduced all three runtime manifests from source. The complete per-path coverage inventory from the hosted run accounts for 52 lines, 193 basic blocks and 335 decision edges. Operations.php accounts for 37 of those edges, DocumentJson.php for 27, SignedBundle.php for 21 and ConfigurationLayers.php for 16. The route matrix exposed two undocumented 401 responses, on client overlay editing and version search. Both now appear in OpenAPI. [Hosted coverage log](https://github.com/shoyt/ccs/actions/runs/51961527983/job/160655677921)

The post-rotation backup test initially followed deliberately invalid restore fixtures. Moving it before those faults and enrolling a separate checkpoint verified a fresh signed archive on an isolated database. The receiver fixture requires the same certificate signature type as the strict service profile. Its reconciliation process uses database read access and has no need for a signing or wrapping key.

- Run `tests/Recovery/compound-outage.ps1 -Postgres18` with the application, PostgreSQL and RabbitMQ references from the index and a new private report path. The older data-volume profile remains available for the earlier database.
- Run `tests/System/pg-cert-login.ps1 -Image IMAGE -MeasureReads` on Docker Desktop. Run `tests/load/history-plans.php` with `CCS_FAULT_FIXTURE=disposable` inside an empty published-image test project using `deploy/compose.test.yaml`, `deploy/compose.release-test.yaml` and `tests/System/pg18-tests.compose.yaml`. Set a disposable database password and the exact release image in the invoking environment. The sizing fixture refuses a populated database.
- On the application image, mount the test directory read-only, use an isolated writable temporary directory and run `sh tests/Recovery/provider-interop.sh`. Run `php tests/Security/rfc9964-vector.php /path/to/rfc9964.txt` with the pinned RFC text. These checks cover provider interoperability and published examples.
- The private handoff contains the signed encrypted archive pair, signer certificate, target and observer receipts, checkpoint, SBOMs, detailed scanner findings, suite and mutation records. Compare its `SHA512SUMS` hash with the committed index, then verify each entry with `sha512sum -c SHA512SUMS`. Its `HANDOFF.md` describes offline archive verification with the pinned application. The release manifest builder rejects this partial handoff. Never sign an incomplete gate report.

The public GitHub API returned `protected: false` for `master` at `0bb8081`. Hosted job success, source equivalence and SBOMs are available to the administrator establishing protected provenance. The scan failure, scope review and missing recovery observations keep the final soak pending. [Continuation checklist](../../assessments/AUTONOMOUS_COMPLETION_CHECKLIST.md)
