# Independent review of CCS 1.0.0-rc.6

CCS is a self-hosted configuration and secrets service. OSTIF declined the funded review and the owner closed that request. No reviewer or independent interoperability operator has been assigned. This brief records the scope a future assessor would need to cover.

## What to review

Review the source tagged `1.0.0-rc.6` at `ddb291d08445e610922507183fa6ef6f4adb4825`. Use the three Linux/amd64 service digests in the candidate record. The offline build recipe and subsequent test changes have separate revisions. Identify the revision and digest used for each conclusion. [Candidate record](README.md) · [Latest reviewed test tooling](https://github.com/shoyt/ccs/tree/5501e2eebce53cdaeaf59d6fd1746a4c94f677a1)

| Role | Work and evidence |
| --- | --- |
| Engineering reviewer | Examine tenant isolation, credential access, durable writes, certificate-to-role mapping and recovery. Check applicable ASVS Level 3 controls and assess what the tests cover. [Threat model](../../threat-model.md) · [ASVS register](../asvs-review.csv) · [Security invariants](../security-invariants.json) |
| Cryptographic reviewer | Examine token signing and verification, key wrapping, rotation, backup and release signatures, and recovery checkpoints. Record assumptions about who holds keys and which deployment checks still need an operator. [Cryptographic inventory](../cryptographic-inventory.json) · [Key custody](../../key-custody.md) |
| Interoperability provider or operator | Identify the independent implementation, its version and the underlying cryptographic provider. Use disposable keys and synthetic data. Record the inputs and outcomes in both directions, including rejection of modified inputs, so another reviewer can repeat the check. [Interoperability requirements](../v1.md) |

## Assessment record

Record the assessor's identity, scope, relevant experience and any prior involvement with CCS. The owner set a budget of $0 out of pocket.

For the assessment report, identify each reviewer and the artifacts examined. Link evidence to each conclusion, explain exclusions, and record findings, fixes and retest results. The release requires independent scores for all 16 dimensions, each at least 9.5/10. Keep unassessed items open. The December 12–13 staging workload passed its predeclared objectives. [Workload receipt](staging-soak-20261212.json) · [Assessment mappings](../rc5/review.md) · [Remaining qualification](README.md#remaining-qualification)
