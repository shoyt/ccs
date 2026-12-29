# CCS

CCS is a DevSecOps reference implementation built around a self-hosted JSON configuration and secrets service. An owner manages one versioned master and its overlays. A client sees one resolved document and can edit only its own overlay. An empty overlay inherits everything. Only the owner can add clients.

**Current candidate: rc.8.** Use the `master` checkout and `stevenhoyt/ccs:rc.8-current@sha256:705b6f007adf700913d0773bba16abef2864d749e1486326648dec836ddc5acb` on Linux/amd64. The release Compose file pins that same manifest. This candidate uses `version` on reads and edits. The two-client Calare soak passed all 24-hour workload and reconciliation checks. Production qualification is in progress. [Candidate evidence](docs/qualification/rc8/README.md) · [Release history](CHANGELOG.md)

## Quickstart

For a disposable evaluation, use Docker with Linux/amd64 containers and the Compose plugin. Run these commands in a fresh checkout. Copy `.env.example` to `.env` and set disposable database and broker passwords before starting the stack.

```sh
git clone --branch master --depth 1 https://github.com/shoyt/ccs.git
cd ccs
cp .env.example .env
# Set CCS_DB_PASSWORD and CCS_BROKER_PASSWORD in .env.
docker compose -p ccs-eval -f compose.yaml -f deploy/compose.release.yaml up --build -d
curl --fail --retry 12 --retry-connrefused --retry-delay 2 http://127.0.0.1:8080/health/ready
```

Register an application with `POST /api/v1/put`, save the returned owner credential, and poll the operation until it completes. Read the configuration with `POST /api/v1/get`. After reading `"version": 7`, send `"version": 7` on the next edit. CCS commits version 8 only if version 7 is still current. [API specification](openapi/ccs.json) · [PHP caller](examples/client.php)

For the certificate-authenticated deployment, follow the PostgreSQL 18.7 installation guide and expose the PHP-FPM upstream through your HTTPS proxy. Open `/console` there to manage configurations or inspect service health. [Installation](docs/postgres18-install.md) · [Console](docs/configuration-console.md) · [Operator guide](docs/operations.md)

## Architecture and trust boundaries

![CCS trust boundaries. Callers reach the TLS proxy over HTTPS. The proxy forwards FastCGI to PHP-FPM. Each service uses its own certificate for PostgreSQL. The dispatcher publishes operation IDs to RabbitMQ, and the worker consumes them over mTLS.](docs/ccs-trust-boundaries.svg)

PostgreSQL stores encrypted configuration history, authorization state and accepted operations. RabbitMQ carries operation IDs. PHP-FPM fits the existing FastCGI deployment. The additional deployment work makes specific security properties testable, including service identity, reproducible builds and recovery on a second host. Reviewers can follow selected NIST SSDF practices and OWASP ASVS requirements from design through implementation to test evidence. [Project purpose](ABOUT.md) · [Threat model](docs/threat-model.md) · [Control-to-test map](docs/qualification/framework-map.md) · [Disaster recovery](docs/qualification/rc8/recovery.md)
