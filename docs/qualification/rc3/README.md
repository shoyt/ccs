# CCS 1.0.0-rc.3 evaluation

**Production qualification remains on hold.** The Linux/amd64 image is `stevenhoyt/ccs:1.0.0-rc.3@sha256:3ed1a64da990cdb5cdde347279ad04db982aee9db59cea4f2ca7bbb979227d8a`. The 57 packaged files under the PHP entry points, runtime code, Composer manifest and database directory matched the checkout byte for byte. The source tag identifies the release snapshot.

| Local verification | Previous run | rc.3 | Required |
| --- | ---: | ---: | ---: |
| Regression tests / assertions | 152 / 2,863 | 155 / 2,875 | Zero errors, failures or skips |
| Executable lines | 2,404/2,521 | 2,405/2,521 (95.40%) | 95% |
| Basic blocks | 3,033/3,323 | 3,035/3,323 (91.33%) | 90% |
| Decision edges | 2,354/2,893 | 2,358/2,893 (81.51%) | 90% |

The ordinary application image and the Xdebug derivative passed the same suite. New tests exercised backup retention during remote storage failure, preservation of precise JSON numbers in responses, and depth limits for JSON objects containing control-character keys. The backup test verified that local recovery copies survive the failed remote removal and that retention can be retried. [Regression receipt](regression.json)

The coverage run included certificate-only database logins, broker rotation, API and worker processes, signed backup and isolated recovery. The mandatory coverage check exited 1. Another 246 decision edges are needed at the present denominator. One intentionally interrupted subprocess left an incomplete receipt and the counts are lower bounds. [Coverage by file](coverage.html) · [Machine-readable coverage](coverage.json) · [Evidence manifest](evidence.json)

## SCRAM gates at the rc.3 checkpoint

PostgreSQL 17.12 rejected the required hybrid group at startup. PostgreSQL 18.7 completed mutual TLS, then the client could not select a certificate digest for SCRAM channel binding. Both native logins failed on the tested runtime under the policy in force at that checkpoint. The separate PostgreSQL 18.7 certificate-only login and signed-restore control passed in this run. [SCRAM probes and reproduction steps](../scram-followup/README.md)

## Remaining qualification

The strict 24-hour soak on the exact candidate, off-host recovery with independently held keys, protected release provenance and signing, and independent security review remain open. The Ubuntu rc.2 staging procedure retains its original digest and workload evidence. [Hardening register](../hardening-matrix.md) · [Qualification procedure](../reproduce-hardening.md)
