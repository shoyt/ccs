# PostgreSQL 18.7 certificate-only release gate

The hosted certificate and coverage jobs pull the tested Linux/amd64 PostgreSQL image by digest. A separate required job rebuilds PostgreSQL and checks the result against the same manifest. Reproduce the image pull with the following command.

```sh
docker pull --platform linux/amd64 stevenhoyt/ccs:postgres-18.7-rc.4@sha256:d12a61e1d55df4f6467174c923cae0f3d0adda234da5788c4432c3b339be693f
```

On December 10, GitHub tested the published PostgreSQL manifest at source revision `27cade9`. The certificate-only job passed role mapping, rotation, signed recovery, the 193-test SQL suite, migration from PostgreSQL 17, fenced fallback and Compose installation. The recovery fixtures also verified cleanup after a local download write failure and refusal to report success when the restore key directory could not be created. Hosted coverage reached 2,610 of 2,897 decision edges (90.09%), 2,482 of 2,525 lines and 3,165 of 3,328 basic blocks. Maximum-level PHPStan and routine CI passed. [Hosted qualification](https://github.com/shoyt/ccs/actions/runs/48551459173) · [Routine CI](https://github.com/shoyt/ccs/actions/runs/48551459149)

The clean PostgreSQL rebuild still fails the manifest check. Its package resolution selected libffi 3.8.3-r0. The published image contains 3.8.2-r0. Both SCRAM probes remain diagnostic. The final staging soak is pending.

Stable signing requires the boolean `postgres187CertificateOnly` in the transport evidence for the release candidate. The verifier checks the signed evidence subject, report and supporting file hashes. Tests rejected a missing, false or string-valued certificate result even when both SCRAM probes passed. A true certificate result with failed diagnostics passed the transport policy tests. [Evidence preparation](../reproduce-hardening.md)

Both local candidate images passed the certificate drill, including TLS 1.3, exact server version and service role, password-only refusal, certificate rotation, rejection of seven damaged signed archives and recovery from the intact archive. PostgreSQL 17 rejected the required TLS group at startup. On 18.7 the TLS connection succeeded and libpq failed to select a digest for SCRAM channel binding. [Image identities and test results](results.json)

Each image passed 193 tests and 3,214 assertions. The coverage run completed 393 process receipts and covered 2,481 of 2,525 lines, 3,164 of 3,328 basic blocks and 2,609 of 2,897 decision edges (90.06%). [Per-file coverage](coverage.json)

The disposable signed installation verified the service manifests and authenticated FastCGI access. The 17.12-to-18.7 migration decrypted two versions, replayed two operations and verified a new write. The rehearsal exercised interrupted promotion, repeat installation and fenced fallback. Source stop through the verified target write took 138.913 seconds. [Migration receipt](migration.json)

For reproduction, start with the [pinned rc.4 application and coverage images](../cert-recovery-edges/profile.json). Overlay this revision's `src/Recovery/ReleaseQualification.php` at the same path under `/app` with ownership `ccs:ccs` in each image. Use the resulting application and instrumented images for the [qualification commands](../reproduce-hardening.md) and [signed installer and migration rehearsals](../postgres18-install/README.md). The local checks used synthetic signing custody. The next 24-hour staging workload remains the final qualification step.
