# CCS

CCS is a self-hosted configuration and secrets service. An application owner manages a versioned JSON template. Each client authenticates to retrieve its own resolved settings. Owners can replace the full template, merge partial changes, read history, and revert a version.

PostgreSQL records encrypted snapshots, audit events and accepted writes. RabbitMQ distributes recoverable work references. Expected versions and idempotency keys protect updates during retries. Optional signed HTTPS callbacks notify callers and subscribers. CCS also provides ML-DSA-65 access tokens, credential rotation and revocation, encrypted backups, signed manifests and independently held recovery checkpoints.

## Evaluate 1.0.0-rc.4

This Linux/amd64 image supplies the PHP API and workers. The matching source provides Compose files, migrations, the installer and examples. The PostgreSQL 18.7 production profile uses a separate database client certificate for each service.

```sh
git clone --depth 1 --branch 1.0.0-rc.4 https://github.com/shoyt/ccs.git
docker pull stevenhoyt/ccs:1.0.0-rc.4@sha256:541e02404375d5818f3ec41966f593c534bc478d4ed8b47655d25be9ee0f4322
docker pull --platform linux/amd64 stevenhoyt/ccs:postgres-18.7-rc.4@sha256:d12a61e1d55df4f6467174c923cae0f3d0adda234da5788c4432c3b339be693f
```

Production qualification remains open. Release requires PostgreSQL 18.7 certificate-only authentication. Local rc.4 testing passed the certificate checks and the decision-edge threshold. Both SCRAM probes remain diagnostics. Independent recovery, external review and the final staging soak remain open. [Qualification report](https://github.com/shoyt/ccs/blob/1.0.0-rc.4/docs/qualification/cert-recovery-edges/README.md)

The guide covers installation, client calls, administration, the system map and asset inventory. [Tagged source and quick start](https://github.com/shoyt/ccs/tree/1.0.0-rc.4) · [PDF guide](https://github.com/shoyt/ccs/blob/1.0.0-rc.4/docs/CCS-guide.pdf)
