# PostgreSQL SCRAM qualification and recovery regression tests

Both strict SCRAM diagnostics failed on the local Linux/amd64 candidate. Release requires the PostgreSQL 18.7 certificate-only profile. The upstream version table listed 17.12 and 18.7 as the current supported minor releases on December 7, 2026. No released configuration was identified that satisfies both SCRAM probes with the required hybrid key exchange, ML-DSA-65 trust chain and SCRAM channel binding. [PostgreSQL release table](https://www.postgresql.org/support/versioning/) · [Earlier server and client matrix](../postgres-matrix.md)

| Server and connection | Last successful step | Failure |
| --- | --- | --- |
| 17.12, SCRAM diagnostic | Cluster initialization | The server rejected `X25519MLKEM768` at startup. |
| 18.7, SCRAM diagnostic | Mutual TLS and verification of the replacement server leaf | PDO/libpq 18.7 returned SQLSTATE 08006 during SCRAM digest selection. |
| 18.7, direct TLS comparison | Direct TLS negotiated PostgreSQL ALPN and presented the expected ML-DSA-65 leaf | With `PGSSLNEGOTIATION=direct`, PDO returned the same digest error. |

The PostgreSQL 17.12 TLS implementation passes its single configured group through OpenSSL's legacy EC key interface. PostgreSQL 18 provides the newer group setting. A supported 17 fix must first complete the strict hybrid handshake. It must then return an authenticated SQL row with channel binding required. [17.12 server source](https://github.com/postgres/postgres/blob/REL_17_12/src/backend/libpq/be-secure-openssl.c) · [Earlier single-curve and curve-list probes](../scram-coverage/README.md)

PostgreSQL 18.7's libpq selects a digest using the server certificate's signature algorithm. Its explicit SHA-256 substitution handles MD5 and SHA-1. For the pure ML-DSA-65 certificate, digest lookup returned `NID UNDEF`. Direct TLS changes the connection startup exchange and still reaches this code. [18.7 libpq source](https://github.com/postgres/postgres/blob/REL_18_7/src/interfaces/libpq/fe-secure-openssl.c) · [Connection options](https://www.postgresql.org/docs/18/libpq-connect.html#LIBPQ-CONNECT-SSLNEGOTIATION)

Retesting SCRAM compatibility requires a supported release or vendor-supported backport for each missing capability. For SCRAM, one standards-based candidate is `tls-exporter`, implemented by both libpq and the server. PostgreSQL 18 and 19 document `tls-server-end-point`. The published ML-DSA digest fallback is an upstream proposal. Either change requires a new passing native-login probe before CCS can count it. A TLS-terminating proxy moves the authentication boundary and cannot verify the native SCRAM exchange. [RFC 9266 §3](https://datatracker.ietf.org/doc/html/rfc9266#section-3) · [PostgreSQL 18 SASL](https://www.postgresql.org/docs/18/sasl-authentication.html) · [PostgreSQL 19 SASL](https://www.postgresql.org/docs/19/sasl-authentication.html) · [Upstream digest proposal](https://www.postgresql.org/message-id/CAFjYY%2BJCCQeh03nzVG6Rs9MUgU_kOvhMbNaaS6kn_c4CcAZkTg%40mail.gmail.com)

## Reproduce the login checks

Use the three immutable image references in the [previous probe receipt](../scram-coverage/transport.json) for the application, PostgreSQL 17 and upstream PostgreSQL 18. Load those images on the local test host first. Run each command separately to capture its exit status. The first two commands are the routine SCRAM diagnostics. The third compares direct TLS negotiation.

```powershell
$image = 'sha256:3ed1a64da990cdb5cdde347279ad04db982aee9db59cea4f2ca7bbb979227d8a'
$probe = 'tests/System/service-transport.ps1'
powershell -NoProfile -ExecutionPolicy RemoteSigned -File $probe -Image $image -Service postgres -PostgresMajor 17
powershell -NoProfile -ExecutionPolicy RemoteSigned -File $probe -Image $image -Service postgres -PostgresMajor 18
powershell -NoProfile -ExecutionPolicy RemoteSigned -File $probe -Image $image -Service postgres -PostgresMajor 18 -CompareDirectTls
```

## Regression tests

The ordinary candidate and its Xdebug derivative each passed 152 tests and 2,863 assertions with zero failures, errors or skips. The additions exercise path and custody boundaries through the production APIs:

- Signing refuses invalid scope, invalid sequence and an existing detached signature. Rejected copies preserve the existing destination and its contents.
- Backup inspection refuses indirect payload files. Release qualification refuses indirect evidence directories, reports and supporting artifacts, even when the bytes still match.
- Checkpoint enrollment refuses an indirect target. An unreadable checkpoint prevents advancement. After permissions are restored, the previous authorized identity still verifies.
- Invalid write deadlines and registration-recovery fields leave operation, outbox, configuration and version counts unchanged. The owner still retrieves the original snapshot.

## Measured coverage

| All 44 production PHP files | Previous run | Fresh run | Required |
| --- | ---: | ---: | ---: |
| Lines | 2,404/2,521 (95.36%) | 2,404/2,521 (95.36%) | 95% |
| Basic blocks | 3,032/3,323 (91.24%) | 3,033/3,323 (91.27%) | 90% |
| Decision edges | 2,342/2,893 (80.95%) | 2,354/2,893 (81.37%) | 90% |

The fresh run covered ten more edges in signed bundles, two in release qualification and one in operation processing. One broker connection edge observed previously was absent this time. Both runs passed the broker delivery and revocation controls. One interrupted subprocess left an incomplete receipt. The release gate exited 1 and another 250 observed edges are required at this denominator. [Per-file report](coverage.html) · [Machine-readable counts](coverage.json) · [Regression receipt](regression.json) · [Inputs and outcomes](evidence.json)

To reproduce the measurement, run the [coverage procedure](../reproduce-hardening.md) on the application image and its Xdebug derivative listed in the evidence manifest. Include `tests/System/pg18-tests.compose.yaml` in the SQL test stack. After collection and before running `tests/coverage/system.ps1`, run `tests/System/pg-cert-login.ps1` and the RabbitMQ-only `tests/System/service-transport.ps1` with the Xdebug image and the same `measurement/runs` directory. Supply the approved MinIO test binary to the system run. The certificate-login, broker-rotation and signed-restore controls all passed locally.
