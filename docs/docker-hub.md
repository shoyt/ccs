# CCS

CCS is a self-hosted configuration and secrets service. An application owner manages a versioned JSON template. Each client authenticates to retrieve its own resolved settings. Owners can replace the full template, merge partial changes, read history, and revert a version.

PostgreSQL records encrypted snapshots, audit events and accepted writes. RabbitMQ distributes recoverable work references. Expected versions and idempotency keys protect updates during retries. Optional signed HTTPS callbacks notify callers and subscribers. CCS also provides ML-DSA-65 access tokens, credential rotation and revocation, encrypted backups, signed manifests and independently held recovery checkpoints.

## Evaluate 1.0.0-rc.3

This Linux/amd64 image supplies the PHP API and workers. The matching source provides Compose files, migrations, the installer and examples. The PostgreSQL 18.7 production profile uses a separate database client certificate for each service.

```sh
git clone --depth 1 --branch 1.0.0-rc.3 https://github.com/shoyt/ccs.git
docker pull stevenhoyt/ccs:1.0.0-rc.3@sha256:3ed1a64da990cdb5cdde347279ad04db982aee9db59cea4f2ca7bbb979227d8a
```

Production qualification remains open. Both mandatory PostgreSQL SCRAM login probes are blocked. Other open gates include decision-edge coverage, the strict 24-hour workload, independent recovery and external review. [Qualification report](https://github.com/shoyt/ccs/blob/1.0.0-rc.3/docs/qualification/rc3/README.md)

The guide covers installation, client calls, administration, the system map and asset inventory. [Tagged source and quick start](https://github.com/shoyt/ccs/tree/1.0.0-rc.3) · [PDF guide](https://github.com/shoyt/ccs/blob/1.0.0-rc.3/docs/CCS-guide.pdf)
