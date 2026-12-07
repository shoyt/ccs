# CCS

CCS serves versioned JSON configuration and secrets over HTTPS. An application owner maintains a shared template. Each authorized client can read its resolved configuration, including its own overrides. Owners can apply full replacements or partial updates, inspect history and revert changes.

The Linux/amd64 image contains the PHP-FPM API, workers and administrative commands. PostgreSQL stores encrypted snapshots and operation outcomes. RabbitMQ dispatches work. Expected versions and idempotency keys protect writes across retries. Optional signed callbacks notify callers and clients. Credentials support rotation and revocation. CCS uses ML-DSA-65 access tokens and supports encrypted backups with signed manifests and independent recovery checkpoints.

## Pull 1.0.0-rc.2

```sh
docker pull stevenhoyt/ccs:1.0.0-rc.2@sha256:43b8f61e26cc7da0e4909eba2c2590d6df4f87786be30ec205db985517571af7
```

Sign in with an account that has pull access. To evaluate the full service, use the matching Compose definitions and synthetic data. [Source and quick start](https://github.com/shoyt/ccs/tree/1.0.0-rc.2) · [User guide](https://github.com/shoyt/ccs/blob/1.0.0-rc.2/docs/CCS-guide.pdf)

## Qualification

This release candidate passed 86 regression tests with 2,345 assertions. The production gates for coverage, the 24-hour strict-TLS workload, off-host recovery and independent review remain open. [Assessment and measured results](https://github.com/shoyt/ccs/blob/1.0.0-rc.2/docs/qualification/rc2-results.md)

[Ubuntu soak and recovery commands](https://github.com/shoyt/ccs/blob/1.0.0-rc.2/docs/qualification/ubuntu-rc2.md)
