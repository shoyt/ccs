# CCS 1.0.0-rc.7

This candidate uses the application and build inputs from main revision `1b8a04c30e4798d1ff2b5a94ba1740fa092edea9`. Use the tagged checkout for installation and pin each Linux/amd64 image by digest. [Installation commands](../../../README.md#evaluate-100-rc7)

| Docker Hub tag in `stevenhoyt/ccs` | Manifest digest |
| --- | --- |
| `1.0.0-rc.7` | `sha256:c2f8a1f3cb44bd56f212f2afd4ed3768e943fa063bfcab13a9419456989e9788` |
| `postgres-18.7-rc.7` | `sha256:6f30542618c47a79a3ec44f0fd92c7ebcd39960d19bdb9da8ee87bde96714413` |
| `rabbitmq-4.4.1-rc.7` | `sha256:622a631ebcac6368ccde2ad29de69c95fd53ec4a8ac0973b2a7a63fd955b19f9` |

A clean build from the archived main checkout reproduced all three rc.6 manifests and their locked Alpine package inventories. [Local rebuild receipt](rebuild.json) · [Reference receipt](../rc6/build.json)

The rc.6 PostgreSQL certificate-only checks and two-client soak exercised these same manifests. [Earlier qualification and soak evidence](../rc6/README.md)

Stable release still requires five reports covering mutation scope, protected provenance, fleet transport, off-host recovery and independent assessment. Owner account recovery and its database migration remain in the separately published preview. [Outstanding release criteria](../rc6/README.md#remaining-qualification) · [Owner recovery PR](https://github.com/shoyt/ccs/pull/1)

## Hosted verification

All six hosted qualification checks passed against the published rc.7 images. The suite passed 195 tests with 3,221 assertions. Coverage reached 98.30% of lines, 95.10% of basic blocks and 90.06% of decision edges (2,609 of 2,897). The rc.7 soak is pending. [Qualification run](https://github.com/shoyt/ccs/actions/runs/51467727923)

In both attempts using the original tagged harness, the inventory reported lines 32–32 for block 14 of Service::handle. The PHPUnit receipt reported lines 32–33. Both reported 112 blocks, and the graph fingerprints matched across attempts. The CLI receipts show opcode caching disabled and the service file loaded after coverage started. [First attempt](https://github.com/shoyt/ccs/actions/runs/51463077154/job/159033077692) · [Second attempt](https://github.com/shoyt/ccs/actions/runs/51463077154/job/159037072497)

Verification revision a98d08e compares receipts for the same source hash. When two graph shapes with verified fingerprints differ only in the last source line of a block whose sole successor is function exit, the collector merges their hits. It still checks the starting line, block order and every outgoing edge. The test harness changed independently of the three tagged runtime images. [Collector change](https://github.com/shoyt/ccs/commit/a98d08e1543e7c08650a134ee96494279996e540) · [Coverage job](https://github.com/shoyt/ccs/actions/runs/51467727923/job/159048799256)
