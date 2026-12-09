# CCS

CCS serves versioned JSON configuration and secrets over HTTPS. An application owner maintains a shared template. Each authorized client can read its resolved configuration, including its own overrides. Owners can apply full replacements or partial updates, inspect history and revert changes.

The Linux/amd64 image contains the PHP-FPM API, workers and administrative commands. PostgreSQL stores encrypted snapshots and operation outcomes. RabbitMQ dispatches work. Expected versions and idempotency keys protect writes across retries. Optional signed callbacks notify callers and clients. Credentials support rotation and revocation. CCS uses ML-DSA-65 access tokens and supports encrypted backups with signed manifests and independent recovery checkpoints.

## Pull 1.0.0-rc.4

```sh
docker pull stevenhoyt/ccs:1.0.0-rc.4@sha256:541e02404375d5818f3ec41966f593c534bc478d4ed8b47655d25be9ee0f4322
```

Sign in with an account that has pull access. To evaluate the full service, use the matching Compose definitions and synthetic data. [Source and quick start](https://github.com/shoyt/ccs/tree/1.0.0-rc.4) · [User guide](https://github.com/shoyt/ccs/blob/1.0.0-rc.4/docs/CCS-guide.pdf)

## Qualification

This release candidate passed 188 regression tests with 3,195 assertions. The production gates for coverage, the 24-hour strict-TLS workload, off-host recovery and independent review remain open. [Assessment and measured results](https://github.com/shoyt/ccs/blob/1.0.0-rc.4/docs/qualification/cert-recovery-edges/README.md)

[Qualification and recovery procedure](https://github.com/shoyt/ccs/blob/1.0.0-rc.4/docs/qualification/reproduce-hardening.md)
