# Strict PostgreSQL login compatibility

The local comparison exercised both strict SCRAM logins. The release workflow reports each as a nonblocking diagnostic. PostgreSQL 18.7 also completed direct TLS negotiation before failing at the same SCRAM binding step. [Supported-version review and direct TLS comparison](scram-followup/README.md) · [Curve and certificate comparisons](scram-coverage/README.md)

**Release gate failed.** On December 7, 2026, CCS attempted an authenticated query with each of the following Linux/amd64 server and client combinations. PostgreSQL lists both major versions as supported. [Upstream support policy](https://www.postgresql.org/support/versioning/)

| PHP PDO client library | Server | TLS and certificate checks | Authenticated SQL |
| --- | --- | --- | --- |
| libpq 18.7 | PostgreSQL 18.7 | Passed | Failed, SQLSTATE 08006 |
| libpq 18.7 | PostgreSQL 19.0 | Passed | Failed, SQLSTATE 08006 |
| libpq 19.0 | PostgreSQL 18.7 | Passed | Failed, SQLSTATE 08006 |
| libpq 19.0 | PostgreSQL 19.0 | Passed | Failed, SQLSTATE 08006 |

Each test used a new cluster, private network, disposable CA and fresh client and server certificates. OpenSSL verified TLS 1.3, X25519MLKEM768 and ML-DSA-65. The client rejected a wrong hostname and a revoked server. The server rejected a revoked client. After certificate rotation the replacement handshake succeeded and the retired worker was rejected.

The strict Compose profile requires SCRAM channel binding. With the replacement pair active, CCS called its ordinary PDO connection factory and attempted to read its own row in `pg_stat_ssl`. Every login stopped with `could not find digest for NID UNDEF` before the query returned a row. Moving either endpoint to 19.0 did not resolve the certificate digest failure. The fixture used the initialization account and a worker certificate. Application role checks remain downstream of login. [Previous migration and SQL compatibility evidence](postgres18.md)

### Regression and coverage

The [isolated database authentication decision](../decisions/009-postgresql-service-authentication.md) describes a certificate-only option, its effect on credential theft and the required tests. Its separate [certificate-only qualification](pg-cert-login/README.md) passed on PostgreSQL 18.7. The SCRAM measurements on this page are historical.

The ordinary candidate passed 122 tests and 2,631 assertions on the PostgreSQL 18 compatibility stack. The Xdebug derivative passed the same suite on the PostgreSQL 17 test stack. Maximum-level PHPStan reported zero errors on the ordinary application image. These suites use disposable databases and are separate from the strict login check. [Regression receipt](postgres-matrix/regression.json)

Key-store tests now verify refusal to reinitialize an existing store or upgrade an unknown format. An invalid rotation interval, token lifetime or encoded active key leaves the stored root and ring intact. Setting the isolated-restore flag on an ordinary test database preserves its active wrapping budgets and its ring.

| Metric | Previous | Current | Required |
| --- | ---: | ---: | ---: |
| Executable lines | 2,298 / 2,476 | 2,303 / 2,476 (93.01%) | 95% |
| Basic blocks | 2,880 / 3,239 | 2,885 / 3,239 (89.07%) | 90% |
| Decision edges | 2,166 / 2,815 | 2,179 / 2,815 (77.41%) | 90% |

The full measurement includes authenticated broker traffic, HTTP, workers, signed backups and recovery. One intentionally interrupted process did not write its shutdown receipt. These counts are lower bounds. All three thresholds remain open. [Per-file HTML](postgres-matrix/coverage.html) · [Machine-readable report](postgres-matrix/coverage.json)

### Reproduce locally

Use a disposable local Linux/amd64 Docker engine. Build the client from the CCS checkout. Pull the indicated single-platform server manifests. The test client uses the official PostgreSQL 19.0 libpq and its runtime dependencies with the CCS PHP driver and OpenSSL installation. Its Docker build checks the version reported by PDO.

```powershell
docker compose build api
docker pull --platform linux/amd64 postgres@sha256:68e33adb18d9962952f00d5e3b8644305e10e375f98dd652bf6ee6a1836314ba
docker pull --platform linux/amd64 postgres@sha256:8e81a484097154610d0b72f2fd1b70e1f8c31fd6b743b6d0da8b2a8c1ab2ea1d
docker build --network none -t ccs-matrix:libpq19 -f tests/System/libpq19.Dockerfile tests/System
foreach ($client in 'ccs-local:dev','ccs-matrix:libpq19') {
    docker run --rm --network none $client php --ri pdo_pgsql
    foreach ($server in 18,19) {
        powershell -NoProfile -ExecutionPolicy RemoteSigned -File tests/System/service-transport.ps1 -Image $client -Service postgres -PostgresMajor $server
        Write-Output "$client against PostgreSQL $server exited $LASTEXITCODE"
    }
}
```

The test exits nonzero when the SQL query fails. Retest when upstream supports channel binding with this certificate profile. A different database authentication policy requires owner review. The optional `compare_postgres19` qualification workflow input runs the 19.0 pair. [Test and image identities](postgres-matrix/evidence.json)
