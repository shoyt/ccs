# December 26 runtime refresh

The December 24 rc.8 images failed its December 26 dependency scan. The following Linux/amd64 images published on Docker Hub use the application source at `efca3f1ca1c9a113bf6aa7c4c858777e0a613537` and refreshed, Alpine-signed packages. Release status is **candidate under evaluation**.

| Subject | Platform manifest SHA-256 | Matching clean builds | Trivy package findings / secret matches |
| --- | --- | ---: | ---: |
| Application | `60612986c14bf2a9354a6f1537a359b401521a68be034142c7460ede44f78956` | 3 | 0 / 0 |
| PostgreSQL 18.7 | `44661ac4d868156ec9b0c6a4cf1331a0906a462f4f87e7324feafa46b0db756f` | 3 | 0 / 0 |
| RabbitMQ | `3caacb85918639fc1c03c8a07eafa537d084e62f569dd8bb8474a34ae4e90fc5` | 3 | 0 / 0 |

Each build disabled reuse of cached layers. Two builds used the local build driver. The third used the checked-in replay script. All ran on Docker Desktop. The scans used Trivy 0.77.0, the December 26 07:15 UTC advisory database, exported image bytes and a disabled network. Each scan identified Alpine and the expected image configuration. The first parallel database scan ran out of memory. Scanning one layer at a time succeeded.

The refreshed application and database passed **219 tests and 3,589 assertions**. The additional integration test checks rate-budget selection for eleven routes. A separate PostgreSQL certificate-only rehearsal verified owner replacement, historical access, fresh wrapping-key reservations, redelivery and a signed post-rotation backup. The combined database and broker interruption recovered in **10.609 seconds**, with two workers, one version and one audit event. These measurements cover disposable environments on the same host. The published candidate's Windows-to-Calare timing result pertains to its original three digests.

## Rebuild and inspect

The input set contains 117 APKs, two signed repository indexes and the repository list. The [input lock](refresh-inputs.sha256) authenticates each file by SHA-256. The SHA-512 of the lock is `fcdd6bfb6fc4fa19e62d202e5577aa80eaee6cc06fb5845bfb5688b6bc01e538d330d1c193d622be6c21a08573424d20d4413dc6c8945c64d01dcebfcda51e37`. Retain the original signed indexes with the inputs. Upstream repository indexes change.

From the project checkout, run `bash scripts/rebuild-rc8-refresh.sh /path/to/next-inputs /path/to/new-output`. It verifies the lock before and after staging, checks out the exact source, runs the project Dockerfile recipes with the frozen packages and checks the three exported OCI descriptors. The reference host stores the input directory and scan reports under `.local/rc8-gates-20261226/`. Import the archives into an isolated Docker engine with `docker load -i /path/to/new-output/app.tar` and the corresponding PostgreSQL and RabbitMQ archives.

The [published gate index](evidence-index.json) records six prepared reports. Qualification of the refreshed images requires digest-bound evidence on the refreshed subjects, a complete release transcript and the final 24-hour soak. Repository protection, release signing and independent review have separate owners. [Owner actions](../../assessments/OWNER_ACTIONS.md)

## Published artifacts and private evidence

Docker Hub hosts the runtime tags `1.0.0-rc.8-efca3f1-refresh-20261226`, `postgres-18.7-rc.8-refresh-20261226` and `rabbitmq-rc.8-refresh-20261226` under `stevenhoyt/ccs`. Their platform manifests appear above in the same order. The SBOMs identify 46, 54 and 31 components respectively. [Docker Hub tags](https://hub.docker.com/r/stevenhoyt/ccs/tags)

The private supplemental archive `refresh-evidence.tar.gz` contains 12 verified entries. Its SHA-512 is `76d762eca8dcefdddb3b5f712910c10c00da276080ab9845b04bfbbf65bebcc7104b6785e03b025c4671bf6f73e10aab94df616ad1727b87db3f9bd2287e3f02`. Its inner SHA512SUMS digest is `9db3bd09ba6d484bc38d2411d12847b4e41be3a72f375620ae948edfadd91bc6ca150a82827471fb4bcc376c8c8027937fd18a16870f0354817d5f033b326137`. Every hash was checked after reopening the archive. Frozen Alpine package inputs and raw scan data remain on the build workstation.

The refreshed two-host promotion on December 26 met both timing objectives. The private handoff contains the three signed encrypted backups and 35 verified entries. [December 26 warm-promotion record](warm-promotion-20261226.json). [Full two-host result](recovery.md) · [Seven hosted qualification jobs](https://github.com/shoyt/ccs/actions/runs/51966096680) · [Integration CI](https://github.com/shoyt/ccs/actions/runs/51966078408)

A larger local PostgreSQL fixture held 64 applications, 5,120 versions, 5,184 operations, 64 pending outbox rows and 640 notifications. The database occupied 27,997,887 bytes. A warm index lookup for version 40 returned one row in 0.159 ms, with seven shared buffer hits. The fixture used the refreshed application and PostgreSQL images. Run `tests/load/storage-history.php` in a fresh PostgreSQL 18.7 SQL compatibility test database to reproduce the population.

The local mixed-load check used five concurrent users, twelve client entries, a 10 KiB payload and a 20% write probability. In 63.818 seconds including completion it made 1,326 HTTP requests (20.78 requests/s). HTTP latency p50/p95/p99 was 200.20/399.43/740.64 ms. There were zero HTTP failures and all 2,375 checks passed. Of 186 accepted updates, 99 committed and 87 ended in expected optimistic concurrency conflicts. Committed write latency p50/p95/p99 was 417.00/825.40/1,521.48 ms. This short Docker Desktop workload used the development HTTP listener. The 24-hour strict TLS workload remains outstanding.
