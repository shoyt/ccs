# Local qualification before the final soak

The December 7–8 Ubuntu workload reached 86,403.64 seconds. The caller reported 635,234 reads at 7.35/s, 31,763 accepted and committed writes, read p95 of 266 ms and completion p99 of 1,386 ms. The read objective was 250 ms. The last database sample reported 31,859 operations and versions, an empty outbox and zero pending callbacks. The old collector exited on workload failure before producing its final continuity and reconciliation verdict. A repeat on the reviewed staging candidate remains outstanding.

## Local runtime

The subsequent frozen candidate review expanded certificate-only PostgreSQL, signed restore and failure-path coverage. [Latest regression and decision-edge measurements](../rc4-edge-completion/README.md)

The regression, recovery and mutation fixtures used Linux/amd64 manifest `sha256:7c964ab5b60063dbeeff0a3d6ee54d840ddc68eb59c647cf16ea94ab9ad092ae`. It layers the working `src/`, `bin/` and `database/` on rc.3. The matching Xdebug derivative has manifest `sha256:806100d6bace8e059d10723e70e690e9825dfb8cab66e7572dad8a492a711e74`. The test suite mounts its coverage collector for child-process measurement. The system entry points use the derivative's installed collector. Each process report must match the source hashes and control-flow graph in the inventory.

| Check | Result |
| --- | --- |
| PHP 8.6.0, PHPUnit 12.5.1 | 169 tests, 3,064 assertions, zero errors, failures or skips. [Regression receipt](regression.json) |
| Coverage | 2,430/2,525 executable lines (96.24%), 3,072/3,328 basic blocks (92.31%) and 2,415/2,897 decision edges (83.36%). All process receipts completed. The decision-edge gate needs another 193 hits. The source map lists all 482 missing edges and requires a matching source digest and control-flow graph. [Coverage receipt](coverage.json) · [Source locations](uncovered-edges.csv) |
| Mutation tests | All seven configuration mutations and 14 critical mutations detected. Each critical mutant produced an assertion failure after its control passed. The catalog includes a transaction that commits on error and a verifier that rejects the supported certificate database profile. [Critical mutation controls and outcomes](mutations.json) |
| Compound outage | The API returned HTTP 503 while dependencies were unavailable. Recovery with two workers produced one version, one audit event, no duplicate credential and an authorized read in 11.616 s. [Outage receipt](compound-outage.json) |
| Installation and migration | The disposable Windows signed-install drill passed. Migration from PostgreSQL 17.12 to 18.7 verified restored writes, certificate-only restore, repeat installer promotion and source fallback after target fencing. [Migration receipt](pg18-migration.json) |
| Static analysis and supply chain | PHPStan 2.1.32 maximum level reported zero errors across bootstrap, src, bin and public. Offline Trivy found zero OS vulnerability matches and zero secret matches in the application export. The project scan excluded Git metadata, IDE state and local fixture/tool directories. [OS findings](image-os.json) · [Image secret scan](image-secrets.json) · [Source secret scan](source-secrets.json) · [Application SBOM](application.cdx.json) |
| SCRAM compatibility at this checkpoint | On December 8, PostgreSQL 17.12 rejected the configured hybrid group. With PostgreSQL 18.7 the strict handshake and replacement server certificate checks passed, then libpq returned SQLSTATE 08006 during digest selection. Both probes failed and now run as diagnostics. [Reproduction and scope](../scram-followup/README.md) |

The coverage review matched 121 of the 482 uncovered edges to PHP's `JMP_FRAMELESS` instruction followed by a namespaced function lookup. One example is the dispatch of `preg_match` in the UUID validator. These entries identify compiler-generated call paths for review. All 121 still count toward the published denominator. The remaining 361 edges need individual review against the application and its failure paths. [Matched instructions, files and source lines](php-dispatch-edges.csv)

## Clean build verification

The first clean application build stopped at the existing package lock. Comparing all 45 APK entries showed one change, `sqlite-libs` from 3.53.4-r0 to 3.54.1-r0. The 93 compiler package entries matched their lock. The rebuilt application passed the regression suite and its offline Trivy OS scan reported zero findings. The application lock was refreshed after inspecting the delta and scan. Two subsequent clean builds of each service produced identical Linux/amd64 manifests on the same workstation. All 58 packaged application, SQL and Composer files also matched the working source and both local review images. [Initial build stop](repeat-build.json) · [Repeat-build receipt](verified-build.json) · [Runtime file digests](runtime-files.json) · [Rebuilt application tests](rebuild-regression.json) · [Rebuilt application scan](rebuild-image-os.json)

| Service | Verified platform manifest |
| --- | --- |
| CCS | `sha256:541e02404375d5818f3ec41966f593c534bc478d4ed8b47655d25be9ee0f4322` |
| PostgreSQL | `sha256:d12a61e1d55df4f6467174c923cae0f3d0adda234da5788c4432c3b339be693f` |
| RabbitMQ | `sha256:0f708970516edc798e3c6b5f94b5697daddf76602208231bfcf826524a64a66a` |

The signed installation drill verified these three manifests together and exercised authenticated FastCGI access. Each exported image has a CycloneDX inventory. The local Trivy scans reported zero OS vulnerability matches and zero secret findings across the three exports. The vulnerability database used for these checks was updated on December 7 at 13:03 UTC and downloaded on December 8 at 13:33 UTC. [Signed installation](signed-install.json) · [SBOM index](inventory/index.json) · [CCS scan](rebuild-image-os.json) · [PostgreSQL scan](rebuild-postgres-os.json) · [RabbitMQ scan](rebuild-rabbitmq-os.json) · [Image secret scans](rebuild-image-secrets.json)

The certificate-only PostgreSQL fixture ran the telemetry query as `ccs_runtime` through the API identity on the clean CCS image. This removes the previous collector dependency on a local administrator login. A separate inspector fixture verified the image digest and CPU and memory limits for all seven service containers.

## Read latency investigation

Migration 011 indexes the wrapping-key identifiers on configuration versions, pending operation payloads and outstanding credential results. The idle maintenance query now searches the ranges on either side of the active key. On a 31,859-row PostgreSQL fixture, the old scan touched 1,116 local buffers and took 78.276 ms. The indexed query touched four buffers and took 0.117 ms. The fixture also verifies rows on both sides of the active key and a null document. Reproduce on a disposable PostgreSQL database with `psql -X -v ON_ERROR_STOP=1 -f tests/load/rewrap-plan.sql`. [Plan and result](rewrap-plan.txt) · [SQL fixture](../../../tests/load/rewrap-plan.sql)

The notifier now reads the current key ring after finding work. The callback regression removes the ring, checks that a failed attempt did not charge the delivery, restores it and verifies the eventual signature. Maintenance reuses its database connection and key load within a tick. A separate trial changing PDO query preparation produced read p95 values of 32.02, 28.57, 47.43 and 29.06 ms in A/B/B/A order. The application keeps its original PDO behavior. The diagnostic alternates authenticated base and resolved reads in a disposable `ccs_test` database with `CCS_FAULT_FIXTURE=disposable`. It checks the returned configuration and excludes ten warm-up requests. The query plan and CLI diagnostic measure different portions of the staging request. [Diagnostic source](../../../tests/load/database-read.php)

## Final staging evidence

Seven local fixtures verify the collector's combined verdict. A latency failure still produces the service-continuity and database-count checks. A successful process exit with a failed workload summary also fails collection. The workload now lists the specific failed checks. A local replay of the reported counts and latencies identified `readP95Ms` as the sole missed numeric objective. The duplicate end-of-run database sample is expected when the collector takes its final snapshot. Review the exact candidate, compatibility and coverage results, protected provenance, custody and independently fenced off-host recovery before the final staging preflight and 24-hour workload. [Qualification register](../hardening-matrix.md)
