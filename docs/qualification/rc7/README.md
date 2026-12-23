# CCS 1.0.0-rc.7

This candidate uses the application and build inputs from main revision `1b8a04c30e4798d1ff2b5a94ba1740fa092edea9`. Use the tagged checkout for installation and pin each Linux/amd64 image by digest. [Installation commands](../../../README.md#evaluate-100-rc7)

| Docker Hub tag in `stevenhoyt/ccs` | Manifest digest |
| --- | --- |
| `1.0.0-rc.7` | `sha256:c2f8a1f3cb44bd56f212f2afd4ed3768e943fa063bfcab13a9419456989e9788` |
| `postgres-18.7-rc.7` | `sha256:6f30542618c47a79a3ec44f0fd92c7ebcd39960d19bdb9da8ee87bde96714413` |
| `rabbitmq-4.4.1-rc.7` | `sha256:622a631ebcac6368ccde2ad29de69c95fd53ec4a8ac0973b2a7a63fd955b19f9` |

A clean build from the archived main checkout reproduced all three rc.6 manifests and their locked Alpine package inventories. [Local rebuild receipt](rebuild.json) · [Reference receipt](../rc6/build.json)

The rc.6 PostgreSQL certificate-only checks and two-client soak exercised these same manifests. The latest reviewed main-line coverage run measured 2,609 of 2,897 decision edges (90.06%). The rc.7 soak is pending. [Earlier qualification and soak evidence](../rc6/README.md)

Stable release still requires five reports covering mutation scope, protected provenance, fleet transport, off-host recovery and independent assessment. Owner account recovery and its database migration remain in the separately published preview. [Outstanding release criteria](../rc6/README.md#remaining-qualification) · [Owner recovery PR](https://github.com/shoyt/ccs/pull/1)

## Hosted verification

Five of six rc.7 hosted qualification checks passed. The coverage collector rejected the same graph mismatch in both attempts. The latest rc.7 run passed 194 tests and 3,219 assertions and produced no coverage percentage. [Tagged release results](https://github.com/shoyt/ccs/releases/tag/1.0.0-rc.7)

The inventory reported lines 32–32 for block 14 of Service::handle. The PHPUnit receipt reported lines 32–33. Both reported 112 blocks, and the graph fingerprints matched across attempts. The CLI receipts show opcode caching disabled and the service file loaded after coverage started. Resolving this discrepancy is the next coverage task. [First attempt](https://github.com/shoyt/ccs/actions/runs/51463077154/job/159033077692) · [Second attempt](https://github.com/shoyt/ccs/actions/runs/51463077154/job/159037072497)
