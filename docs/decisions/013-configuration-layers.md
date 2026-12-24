# Owner-defined configuration layers

The owner can share a set of defaults among selected clients in one application. A layer has one optional parent. An assignment names a registered client and its deepest layer. Parents and assignments resolve only inside the same application's version. The owner controls writes and can inspect the graph using `mode: "inheritance"`.

For example, send this body with an initial registration. A subsequent update also needs the owner's token, `appId` and `expectedVersion`.

```json
{
  "configuration": {
    "database": {"timeout": 5},
    "clientIds": {"reports": {"database": {"pool": 2}}, "billing": {}}
  },
  "inheritance": {
    "layers": {
      "production": {"values": {"database": {"timeout": 15}}},
      "west": {"parent": "production", "values": {"database": {"host": "west.internal"}}},
      "blue": {"parent": "west", "values": {"release": "blue"}}
    },
    "assignments": {"reports": "blue"}
  }
}
```

Reports receives `{"database":{"timeout":15,"host":"west.internal","pool":2},"release":"blue"}`. Billing receives `{"database":{"timeout":5}}`. Updating the production timeout changes every descendant's effective timeout unless overridden lower in that branch. A client cannot select a different layer, read the graph or resolve another client. The owner can inspect the effective result using a resolved read for that client. Apply JSON Pointer selections after resolution.

Merge objects recursively in order from the base through the ancestors to the client. A scalar, array or explicit null replaces the prior value. Only client overlays can set exclusions or callback subscriptions. Client exclusions apply after all overlays. Every descendant can inherit every value on its path. Keep private values on the appropriate branch or client.

An existing flat template keeps its meaning, including ordinary properties named `layers`, `parent` or `inheritance`. The graph is a separate field on a configuration write. A full write replaces both template and graph. On a partial write, omit the graph to retain it, send a complete replacement graph to change any assignments or parent values, or send null to remove it. To edit only the graph on an object template send an empty partial configuration. Failures, including stale versions, leave both untouched. Revert restores both together. For a read/modify/write operation, read the graph and template at the same version.

The worker checks all layer names (1–64 ASCII letters, digits, underscores or hyphens), including unused layers, before commit. A graph supports up to 256 layers and up to 32 layers per path. Unknown parents, cycles, unknown clients, unknown assignments and reserved directives in layer values fail the operation. The existing document byte limit covers the template and graph together.

## Installation and recovery

These changes are on the configuration-layers review branch. The published rc.7 images implement the original flat resolver. Build the application from the feature checkout and run its normal initializer before enabling inheritance. Migration 013 marks existing rows with their original snapshot kind. New layered versions store both objects in one encrypted record and bind the snapshot kind to the encryption context. Rewrap and signed restore use that same context. The migration allocates no client credentials or encryption keys. Upgrade the API, initializer, workers, maintenance and recovery tools together before accepting a layered write. Older binaries cannot decrypt layered versions.

For review, start with the resolver and API lifecycle tests. Check that siblings remain isolated, a parent edit propagates, a rejected cycle preserves the previous version and a historical read reproduces its original result. These checks relate to ASVS V8.2.2 and V8.3.1 and demonstrate NICE DD-WRL-003 and DD-WRL-007. [Layer validation](../../src/Configuration/ConfigurationLayers.php) · [Lifecycle tests](../../tests/Integration/LifecycleTest.php) · [Framework map](../qualification/framework-map.md)

The local PostgreSQL 18.7 suite passed 198 tests and 3,259 assertions. The certificate-only transport fixture restored both the original flat version and the later layered version from a signed archive, then verified the assigned client's inherited values. Maximum-level PHPStan reported zero diagnostics. [Review and hosted CI](https://github.com/shoyt/ccs/pull/2) · [SQL suite launcher](../../tests/run.php) · [Restore fixture](../../tests/Recovery/restored-access.php)
