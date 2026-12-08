# PostgreSQL certificate login qualification

The isolated PostgreSQL 18.7 server accepted CCS's ordinary PHP PDO connections with TLS 1.3, hybrid X25519MLKEM768 key exchange and ML-DSA-65 certificates. The server authenticated a client certificate and authorized its exact identity for the requested role. This is the certificate-only policy approved for local testing. The previously tested SCRAM policy still fails with these certificates. [Authentication decision](../../decisions/009-postgresql-service-authentication.md) · [SCRAM compatibility matrix](../postgres-matrix.md)

## What ran

| Check | Locally observed behavior |
| --- | --- |
| Installation and restart | The installer applied migrations, initialized keys and provisioned passwordless runtime and backup roles. A second invocation rechecked the existing roles using the installer certificate. |
| Real service connections | The API, worker, dispatcher, notifier and maintenance each selected their own TLS session row as `ccs_runtime`. The installer connected as `ccs`, the backup writer as `ccs_backup`, and the restore verifier as `verify` on the separate cluster. |
| Role separation | Each identity attempted all four role names. Only its mapped role succeeded. An unmapped verifier on the primary and a worker on the recovery server were refused. The server refused a connection offering its correct bootstrap password without a client certificate. |
| Transport and revocation | The probe checked hybrid negotiation, signature, hostname, TLS version and absence of a reusable session. Expired, revoked and foreign-issuer client credentials failed. The client refused a revoked server, missing certificate material and missing revocation information. |
| Rotation | The fixture stopped the primary container to close existing connections and started a replacement against the same volume with new server credentials and an updated CRL. A replacement worker key connected to the persisted database. The retired worker failed. |
| Backup and recovery | The backup role used PDO and `pg_dump` to create a signed encrypted backup. A separate fixture process enrolled the checkpoint. The verifier used `pg_restore`, checked encrypted history, revocation and audit state, replayed accepted work, and verified an authorized new write. The scheduled verifier also created, restored and removed its own database. |

The two clusters ran on separate internal Docker networks with independent ephemeral issuers. The fixture mounted only each client's own TLS directory. Separate mounts held signer, recipient, checkpoint and archive material. The fixture preparer controlled both sides of the rehearsal. Real custody, multi-node rotation, load and disaster recovery on independent infrastructure remain external qualification steps.

## Regression and release thresholds

The ordinary candidate and its Xdebug derivative each passed 125 regression tests with 2,661 assertions, zero failures and zero skips. Maximum-level PHPStan reported zero errors. The signed restore decrypted two versions, replayed one accepted operation and verified a new write. [Image and source identities and test results](evidence.json)

| All production PHP | Previous | Certificate candidate | Required |
| --- | ---: | ---: | ---: |
| Executable lines | 93.26% | 2,348 / 2,517 (93.29%) | 95% |
| Basic blocks | 89.29% | 2,966 / 3,317 (89.42%) | 90% |
| Decision edges | 77.90% | 2,254 / 2,887 (78.07%) | 90% |

The instrumented run included certificate logins, the broker transport drill, HTTP, workers and signed recovery. All three coverage thresholds remain open. One intentionally interrupted subprocess omitted its shutdown receipt. [Per-file report](coverage.html) · [Machine-readable coverage](coverage.json)

## Reproduce locally

From the reviewed CCS checkout on a local Linux/amd64 Docker engine, run the following PowerShell commands. The script creates new test networks and volumes and removes them on exit. It publishes no ports. Test certificates and bootstrap passwords are synthetic.

```powershell
docker compose build api
docker pull --platform linux/amd64 postgres@sha256:68e33adb18d9962952f00d5e3b8644305e10e375f98dd652bf6ee6a1836314ba
powershell -NoProfile -ExecutionPolicy RemoteSigned -File tests/System/pg-cert-login.ps1 -Image ccs-local:dev
```

The credential-free client policy is in `client.env.example`. The client environment and server HBA and identity maps are under `tests/System/pg-cert/`. The shared transport policy is under `docker/transport/`. The backup uses the normal CCS command-line entry points. The local review layered the changed application source over the recorded candidate image using the fixture Dockerfile. The qualification workflow runs the same drill with coverage instrumentation. [Fixture](../../../tests/System/pg-cert-login.ps1) · [Workflow](../../../.github/workflows/qualification.yml)
