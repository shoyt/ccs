# PostgreSQL and RabbitMQ transport qualification

**Release decision: hold.** The local candidate completed an authenticated STOMP exchange. The pinned PostgreSQL 17.12 server rejected the required TLS group during startup. The combined service profile is for disposable qualification only.

The [strict SQL compatibility matrix](postgres-matrix.md) records subsequent PDO login tests with PostgreSQL 18.7 and 19.0.

## Reproduce on an isolated Docker engine

Use a reviewed checkout. Build the application and the two pinned service images. Run each check separately so a database startup failure cannot obscure the broker result.

```powershell
docker compose build api postgres rabbitmq
.\tests\System\service-transport.ps1 -Image ccs-local:dev -Service rabbitmq
.\tests\System\service-transport.ps1 -Image ccs-local:dev -Service postgres
```

Each invocation creates a uniquely named internal network and test volumes. The issuer generates short-lived synthetic certificates in a container. Its private key stays on temporary memory storage. No service port is published. Cleanup removes the test containers, network and volumes.

## Strict profile

`compose.transport.yaml` configures the primary database, restore database, broker and their callers. The existing installer still uses the earlier single-host service connections. Use the reproduction commands above for the local qualification profile.

The profile expects an external volume named by `CCS_SERVICE_PKI_VOLUME`. Each process sees a read-only subdirectory named for its Compose service, with its own leaf certificate and private key, the issuing CA, and its current signed CRL. The broker and libpq clients also need the CRL at `crls/<issuer-hash>.r0`. Keep the issuing key outside the service volume. Preserve the existing database roles and broker password controls.

The TLS profile permits TLS 1.3, X25519MLKEM768 key exchange and ML-DSA-65 handshake signatures. The operator must use a dedicated ML-DSA-65 trust anchor, issue leaves directly with the correct extended key usage, and renew the CRL before its next-update time. Server subject alternative names must match the private service DNS names. The strict OpenSSL defaults apply process-wide in the containers using this overlay. Callback and backup-storage compatibility require separate qualification.

The worker authenticates the broker hostname and certificate during the handshake. Before sending the STOMP login it checks the certificate from that same socket against the mounted CRL. RabbitMQ requires the caller's certificate, verifies its revocation status, disables session tickets and closes the plaintext STOMP and AMQP listeners. The test covers the STOMP data path on a single broker. Cluster distribution, certificate rotation across replicas and retirement of already-open connections remain operational qualification items. [RabbitMQ STOMP TLS](https://www.rabbitmq.com/docs/stomp) · [Erlang CRL directory](https://www.erlang.org/doc/apps/ssl/ssl_crl_hash_dir.html)

## Historical PostgreSQL SCRAM compatibility finding

The PostgreSQL service stopped with `FATAL: ECDH: unrecognized curve name: X25519MLKEM768`. Version 17 looks up the configured curve through an elliptic-curve API. PostgreSQL 18 provides the native `ssl_groups` setting. A provider capability listing alone cannot establish database interoperability. [PostgreSQL 17 TLS implementation](https://github.com/postgres/postgres/blob/REL_17_STABLE/src/backend/libpq/be-secure-openssl.c) · [PostgreSQL 18 connection settings](https://www.postgresql.org/docs/18/runtime-config-connection.html)

The subsequent PostgreSQL 18.7 rehearsal passed signed recovery, SQL compatibility, certificate rotation and revocation. The strict CCS login failed during SCRAM channel binding. [PostgreSQL 18 results](postgres18.md) · [Migration design](../decisions/008-postgresql18-migration.md)

## Evidence scope

The candidate was built locally from the notifier image with the current application source. The database and broker checks used separate Docker projects on Linux/amd64. This increment has no staging, deployment or registry result. The historical Ubuntu soak measures a different candidate.

| Component | Locally tested image manifest | Result |
| --- | --- | --- |
| CCS client | `sha256:5b3eff52224ec87481cadb2de50bc9351ea087d1d12fc74062f7959d6e22f9a9` | Authenticated STOMP publish, receipt, subscription and consumption |
| RabbitMQ 4.4.1 | `sha256:f823491104d9556444a8bece0b25ce380a89e0273279e2bad50f6ca9eed00069` | Strict handshake, downgrade rejection, closed plaintext ports and mandatory client authentication |
| PostgreSQL 17.12 | `sha256:e1e9140e5239b11262455d2ead736d5210d63331c79525a033197e3720c17e12` | Required group rejected during startup |

With a valid certificate, a client exchanged work. Offering classical-only key exchange, a classical-only handshake signature, TLS 1.2 or an incorrect hostname failed. The broker required a client certificate. The session probe found no reusable ticket. Separate runs revoked the client leaf and the broker leaf. Missing client credentials or revocation material also stopped the client.

The rotation drill provisioned fresh keys for both peers, distributed the signed CRL, and recreated the disposable single broker. The replacement worker published and consumed work. The broker rejected the retired worker on a new connection. Operators running multiple instances still need to verify rollout, draining and interruption effects across their own fleet.

## Regression and coverage

The ordinary application image and its disposable Xdebug derivative each passed 119 tests with 2,604 assertions. Maximum-level PHPStan 2.1.32 reported zero errors on the ordinary image. Regression cases cover invalid broker policies, backup retention after a clock rollback, and recovery when a worker is called inside a transaction it does not own. The callback test receiver now signals its listening port through a pipe. [Regression receipt](service-transport/regression.json) · [Transport receipt](service-transport/transport.json)

| All production PHP | Previous notifier image | Service transport candidate | Required |
| --- | ---: | ---: | ---: |
| Executable lines | 92.70% | 2,298 / 2,476 (92.81%) | 95% |
| Basic blocks | 88.77% | 2,880 / 3,239 (88.92%) | 90% |
| Decision edges | 76.90% | 2,166 / 2,815 (76.94%) | 90% |

The coverage gate failed all three thresholds. The callback crash exercise deliberately terminates one PHP process before its shutdown receipt, so the measurements are lower bounds. One earlier collection was invalid because warmed HTTP requests produced empty branch graphs for previously cached classes. The test image disables opcode caching for measured requests and enables it only for the unexecuted source inventory. The final collector accepted matching graphs across the suite, broker drill, HTTP requests, workers and recovery exercise. [Per-file report](service-transport/coverage.html) · [Uncovered lines and decisions](service-transport/coverage.json) · [Qualification workflow](../../.github/workflows/qualification.yml)
