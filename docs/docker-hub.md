# CCS rc.8

CCS is a self-hosted JSON configuration and secrets service and a DevSecOps reference implementation. Owners define reusable configuration layers and add clients. Clients see one resolved configuration and can edit their own overlay. This candidate uses the last-read `version` when applying edits.

The current Linux/amd64 application image contains the PHP-FPM API and background services. The evaluation quickstart provides a local HTTP listener. Production uses the operator's TLS proxy, certificate-authenticated PostgreSQL 18.7 and RabbitMQ. [Quickstart and architecture diagram](https://github.com/shoyt/ccs/blob/master/README.md)

```sh
docker pull stevenhoyt/ccs:rc.8-current@sha256:705b6f007adf700913d0773bba16abef2864d749e1486326648dec836ddc5acb
```

Production qualification is in progress. Reviewers can trace selected NIST SSDF and OWASP ASVS controls to tests and inspect the build, role-isolation and disaster recovery evidence for each candidate. [Current qualification](https://github.com/shoyt/ccs/blob/master/docs/qualification/rc8/README.md) · [Control map](https://github.com/shoyt/ccs/blob/master/docs/qualification/framework-map.md) · [Release history](https://github.com/shoyt/ccs/blob/master/CHANGELOG.md)
