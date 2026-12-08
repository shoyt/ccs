# PostgreSQL 18 qualification

This report records the earlier SCRAM and data-compatibility exercise. The [certificate-profile report](postgres18-install/README.md) covers the subsequently approved installation, upgrade and rollback procedure.

**Strict database transport failed. Data migration and SQL compatibility passed.** The locally tested server and the CCS libpq client both report version 18.7. Tests used disposable Linux/amd64 Docker projects. The source and target contained synthetic records.

| Gate | Observed result |
| --- | --- |
| TLS negotiation | PostgreSQL served TLS 1.3 with X25519MLKEM768 and ML-DSA-65. Classical-only groups or signatures, TLS 1.2 and the wrong hostname all failed. The probe found no reusable session. |
| Identity and revocation | Connections failed with a revoked client, revoked server, missing client material or missing issuer CRL. A replacement server passed the handshake checks and rejected the retired worker. |
| Strict CCS login | **Failed** in PDO/libpq with SQLSTATE 08006 and `could not find digest for NID UNDEF`. The expected authenticated SQL row was never returned. |
| SQL regression | 119 tests passed with 2,604 assertions using PostgreSQL 18 on the isolated compatibility network. [Regression receipt](postgres18/regression.json) |
| Migration | The signed recovery drill decrypted two historical versions, replayed two ready operations, preserved one deferred operation, retired the old wrapping budgets and completed an authorized write. It checked historical access, revocation, audit continuity and one-time credential state. Runtime and backup logins passed the production role checks on a populated database owned by the installer account. [Migration receipt](postgres18/migration.json) |
| Fenced fallback | After stopping the rehearsal target, a fresh session against PostgreSQL 17 read the original version and committed a new synthetic write. Target-only rehearsal writes were disposable. |

The selected rehearsal took 10.534 seconds from starting the source API/maintenance stop through successful target data verification and a synthetic write. The consumer and dispatcher had already stopped for fixture setup. The interval excludes later role provisioning and public ingress cutover. Production downtime and disaster recovery objectives still require representative infrastructure and data.

## Why a successful handshake was insufficient

SCRAM channel binding authenticates the database login against the TLS connection. This libpq implementation computes its `tls-server-end-point` value using the digest associated with the peer certificate signature. With the tested ML-DSA-65 certificate, the provider reported an undefined digest and the client stopped. The final gate set `PGCHANNELBINDING=require`. An earlier run with the default preference produced the same error. [libpq implementation](https://github.com/postgres/postgres/blob/REL_18_STABLE/src/interfaces/libpq/fe-secure-openssl.c) · [PostgreSQL channel binding](https://www.postgresql.org/docs/18/libpq-connect.html#LIBPQ-CONNECT-CHANNEL-BINDING)

Retest with a supported client/server implementation that can bind SCRAM to this TLS profile. RFC 9266 specifies a TLS exporter channel binding for TLS 1.3. Its availability in both PostgreSQL peers would have to be established by an actual login and query. Any change to CCS database authentication requires a separate design review. [RFC 5929 §4.1](https://www.rfc-editor.org/rfc/rfc5929#section-4.1) · [RFC 9266](https://www.rfc-editor.org/rfc/rfc9266)

A later [client and server comparison](postgres-matrix.md) repeated the login test across versions 18.7 and 19.0. All four pairs failed at channel binding.

## Reproduce

Use a local Linux/amd64 Docker engine and a reviewed CCS checkout. Run each PowerShell script in a separate process. The recovery script requires a new report path. Its source and target use private test networks. No existing deployment or PostgreSQL data volume is an input.

```powershell
docker compose build api postgres rabbitmq
docker pull --platform linux/amd64 postgres@sha256:68e33adb18d9962952f00d5e3b8644305e10e375f98dd652bf6ee6a1836314ba
powershell -NoProfile -ExecutionPolicy RemoteSigned -File tests/System/pg18-migration.ps1 -Image ccs-local:dev -ReportFile "$env:TEMP/ccs-pg18-$([guid]::NewGuid()).json"
powershell -NoProfile -ExecutionPolicy RemoteSigned -File tests/System/service-transport.ps1 -Image ccs-local:dev -Service postgres -Postgres18
```

The last command must return a failure until a strict CCS query succeeds. The qualification workflow runs the complete PHP suite separately with `tests/System/pg18-tests.compose.yaml`. [Workflow](../../.github/workflows/qualification.yml) · [Migration design and rollback checkpoints](../decisions/008-postgresql18-migration.md) · [Image and input identities](postgres18/evidence.json)
