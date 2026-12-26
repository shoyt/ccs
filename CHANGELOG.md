# CCS release history

The [README](README.md) identifies the current rc.8 evaluation path. Historical measurements below apply to the images referenced by each linked record.

## rc.8

Integrated recursive client overlays, owner recovery and the configuration and health console. Edits now send the last-read `version`. The earlier December 26 refresh measured a two-host recovery point of at most 30.147332 seconds and a recovery time of at most 62.106185 seconds. The current image has its own qualification record. [rc.8 evidence](docs/qualification/rc8/README.md) · [Earlier promotion](docs/qualification/rc8/warm-promotion-20261226.json)

## Owner recovery preview 2

Added enrollment and redemption of single-use owner recovery codes. All six hosted checks passed. The PostgreSQL suite passed 197 tests with 3,258 assertions. Production decision-edge coverage was 90.01%. [Preview build and qualification](docs/qualification/owner-recovery/README.md)

## rc.7

Supported the application template and one client overlay. The six hosted checks passed, including 195 tests with 3,221 assertions. Production decision-edge coverage was 90.06%. The application, database and broker manifests matched rc.6. [rc.7 qualification](docs/qualification/rc7/README.md)

## rc.6

Pinned reproducible build inputs and qualified the PostgreSQL 18.7 certificate-only profile. Two clients completed the 24-hour staging soak. [Build and release gates](docs/qualification/rc6/README.md) · [Workload](docs/qualification/rc6/staging-soak-20261212.json) · [Resource measurements](docs/qualification/rc6/soak-resources-20261212.json)

## Earlier signing evaluation

The signing evaluation at `59dac5de0a2c2c09e6ecba844c762afd90d89e35` used application manifest `sha256:28ad71bbbcfe2bd44408a9c80eaab10841397b63cccf7c5eee295759d3952d0c`. [Source snapshot](https://github.com/shoyt/ccs/tree/59dac5de0a2c2c09e6ecba844c762afd90d89e35)
