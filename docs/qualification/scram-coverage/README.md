# Strict SCRAM and coverage qualification

At the time of this measurement, both SCRAM checks were mandatory. Under the current policy these checks are compatibility diagnostics. Each probe requires an authenticated SQL query with SCRAM channel binding, certificate and hostname verification, revocation checks, TLS 1.3, X25519MLKEM768 and ML-DSA-65. Each local run used an isolated Linux/amd64 Docker project and disposable keys. [Current certificate-only release gate](../postgres18-release-gate/README.md)

| Server and experiment | Last successful step | Blocking observation |
| --- | --- | --- |
| PostgreSQL 17.12, mandatory profile | Initialized a new cluster | PostgreSQL rejected the hybrid group in `ssl_ecdh_curve` during startup. |
| PostgreSQL 17.12, default-curve diagnostic | Server started with `prime256v1` and the strict OpenSSL policy file | The strict client handshake failed. The server logged `no suitable key share`. |
| PostgreSQL 17.12, explicit three-curve diagnostic | Initialized a disposable cluster | The server treated `X25519:prime256v1:secp384r1` as one curve name and rejected it at startup. |
| PostgreSQL 18.7, mandatory upstream image | Rotated service certificates, checked revocation and completed mutual TLS | The CCS PDO connection failed with SQLSTATE 08006 during channel binding. |
| PostgreSQL 18.7, patched production database image under SCRAM | Passed the same TLS checks | The same login failed with `could not find digest for NID UNDEF`. |

The 17 server initializes its curve using OpenSSL's legacy EC key interface. Giving PostgreSQL a conventional curve allowed startup, but the strict hybrid handshake still failed. Requalification requires a supported 17 build that negotiates the approved hybrid group and then completes the bound login. [PostgreSQL 17 TLS implementation](https://github.com/postgres/postgres/blob/REL_17_STABLE/src/backend/libpq/be-secure-openssl.c)

PostgreSQL uses the server certificate to compute its SCRAM channel binding. With the tested pure ML-DSA certificate, libpq could not select a digest. The PostgreSQL maintainers have discussed this exact failure. A successful PostgreSQL 18 SCRAM diagnostic requires a supported client and server pair that agree on the binding and return the authenticated SQL row. [PostgreSQL SASL documentation](https://www.postgresql.org/docs/18/sasl-authentication.html) · [Upstream issue](https://www.postgresql.org/message-id/CAFjYY%2BJCCQeh03nzVG6Rs9MUgU_kOvhMbNaaS6kn_c4CcAZkTg%40mail.gmail.com)

RFC 9266 defines a TLS exporter binding. Using it here would require support on both PostgreSQL peers. The approved certificate-only production profile has a separate installation and recovery gate. [RFC 9266](https://www.rfc-editor.org/rfc/rfc9266.html) · [Certificate-profile verification](../postgres18-install/README.md)

### PHP library and served certificate

In the follow-up probe, PDO reported libpq 18.7 and the PHP process loaded `/usr/lib/libpq.so.5.18`. The patched server logged PostgreSQL 18.7. After rotation, the first certificate in its TLS Certificate message matched the configured server leaf. OpenSSL verified the leaf's hostname, server purpose, issuer and revocation status. Its signature algorithm was ML-DSA-65. The subsequent PDO login failed with SQLSTATE 08006 and `could not find digest for NID UNDEF`. [Probe receipt](curve-and-leaf.json)

PostgreSQL's `tls-server-end-point` binding derives the digest from the leaf certificate's **signature** algorithm. RFC 5929's SHA-256 substitution applies to MD5 and SHA-1. It specifies no corresponding fallback for pure ML-DSA-65. The probe's SHA-256 comparison checks certificate identity only. [RFC 5929 §4.1](https://datatracker.ietf.org/doc/html/rfc5929#section-4.1) · [PostgreSQL upstream report](https://www.postgresql.org/message-id/CAFjYY%2BJCCQeh03nzVG6Rs9MUgU_kOvhMbNaaS6kn_c4CcAZkTg%40mail.gmail.com)

## Reproduce the transport checks

Load the locally qualified CCS, PostgreSQL 17.12, upstream 18.7 and patched 18.7 images identified in the receipts. Run the following from the checkout. Each command reports its own result and cleans up its disposable stack. The two commands without a comparison switch are the mandatory CI probes.

```powershell
$candidate = 'sha256:3ed1a64da990cdb5cdde347279ad04db982aee9db59cea4f2ca7bbb979227d8a'
$probe = 'tests/System/service-transport.ps1'
powershell -NoProfile -ExecutionPolicy RemoteSigned -File $probe -Image $candidate -Service postgres -PostgresMajor 17
powershell -NoProfile -ExecutionPolicy RemoteSigned -File $probe -Image $candidate -Service postgres -PostgresMajor 17 -CompareDefaultCurve
powershell -NoProfile -ExecutionPolicy RemoteSigned -File $probe -Image $candidate -Service postgres -PostgresMajor 17 -CompareCurveList
powershell -NoProfile -ExecutionPolicy RemoteSigned -File $probe -Image $candidate -Service postgres -PostgresMajor 18
powershell -NoProfile -ExecutionPolicy RemoteSigned -File $probe -Image $candidate -Service postgres -PostgresMajor 18 -PatchedPostgres18
```

## Regression and coverage

Both the ordinary suite and the instrumented suite passed 148 tests and 2,810 assertions, with zero errors, failures or skips. The certificate-only PostgreSQL control passed role mapping, revocation, rotation and signed restore. The RabbitMQ control passed authenticated message delivery and certificate replacement. [Regression receipt](regression.json) · [Transport probe outcomes and image digests](transport.json)

| Metric | Previous installer candidate | Expanded suite | Required |
| --- | ---: | ---: | ---: |
| Executable lines | 2,370/2,521 (94.01%) | 2,404/2,521 (95.36%) | 95% |
| Basic blocks | 2,991/3,323 (90.01%) | 3,032/3,323 (91.24%) | 90% |
| Decision edges | 2,285/2,893 (78.98%) | 2,342/2,893 (80.95%) | 90% |

The denominator covers all 44 packaged PHP files. Their SHA-256 hashes matched the working tree. One interrupted subprocess left an incomplete receipt. The counts are lower bounds and the coverage gate returned exit code 1. Another 262 distinct edges are required at this denominator. The largest remaining gaps are in operation processing (70 edges), the backup CLI (48), signed bundles (38) and the HTTP entry point (32). [Coverage by file](coverage.html) · [Machine-readable coverage](coverage.json)

New tests check that malformed recovery inventories leave archives intact, filesystem failures preserve keys, rejected credential operations preserve the registry and audit trail, and withdrawal of private callback approval prevents delivery. The DNS fixture uses an alias inside the disposable Docker network and verifies the selected address and port.

For an instrumented run, follow the [local reproduction guide](../reproduce-hardening.md). Use the image digests in the transport receipt, run the full PHPUnit suite through the coverage collector, then collect the certificate-login, broker and system exercises into the same measurement directory. The system exercise includes the private DNS fixture and isolated MinIO restore. Compare the generated file hashes and per-file counts with the [evidence manifest](evidence.json).
