# CCS

CCS is a self-hosted configuration and secrets service. An application owner manages a versioned JSON template. Each client authenticates to retrieve its own resolved settings. Owners can replace the full template, merge partial changes, read history, and revert a version.

PostgreSQL records encrypted snapshots, audit events and accepted writes. RabbitMQ distributes recoverable work references. Expected versions and idempotency keys protect updates during retries. Optional signed HTTPS callbacks notify callers and subscribers. CCS also provides ML-DSA-65 access tokens, credential rotation and revocation, encrypted backups, signed manifests and independently held recovery checkpoints.

## Evaluate 1.0.0-rc.5

This Linux/amd64 image supplies the PHP API and workers. The matching source provides Compose files, migrations, the installer and examples. The PostgreSQL 18.7 production profile uses a separate database client certificate for each service.

```sh
git clone --depth 1 --branch 1.0.0-rc.5 https://github.com/shoyt/ccs.git
docker pull --platform linux/amd64 stevenhoyt/ccs:1.0.0-rc.5@sha256:dfe78033dc40bfa9eed13087783eacea3dca69d5de4782d0e63df15aaa3f8981
docker pull --platform linux/amd64 stevenhoyt/ccs:postgres-18.7-rc.5@sha256:6f30542618c47a79a3ec44f0fd92c7ebcd39960d19bdb9da8ee87bde96714413
docker pull --platform linux/amd64 stevenhoyt/ccs:rabbitmq-4.4.1-rc.5@sha256:622a631ebcac6368ccde2ad29de69c95fd53ec4a8ac0973b2a7a63fd955b19f9
```

Production qualification remains open. Release requires PostgreSQL 18.7 certificate-only authentication. The rc.5 qualification record identifies the exact images and their test results. GitHub reproduced the database manifest and measured 90.06% decision-edge coverage on the tagged source. Both SCRAM probes failed as diagnostics. Independent recovery, external review and the final staging soak remain open. [Qualification report](https://github.com/shoyt/ccs/blob/main/docs/qualification/rc5/README.md)

The guide covers installation, client calls, administration, the system map and asset inventory. [Tagged source and quick start](https://github.com/shoyt/ccs/tree/1.0.0-rc.5) · [PDF guide](https://github.com/shoyt/ccs/blob/1.0.0-rc.5/docs/CCS-guide.pdf)
