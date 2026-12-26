# Independent assessment of CCS rc.5

Use the [three candidate digests and run records](README.md) as the assessment subjects. Record the reviewed source revision, test revision, deployment scope, assessor and disposition of each open finding. The following mappings identify where to start reviewing the candidate.

## Application security

The [ASVS 5.0.0 register](../asvs-review.csv) indexes 345 requirements. The [security invariants](../security-invariants.json) link selected controls to implementation and positive and negative tests. For every applicable Level 1, 2 and 3 requirement, the independent assessor needs to record the result and supporting evidence or explain a scope exclusion.

| OWASP Top 10 (2025) | Candidate evidence | Question for the assessor |
| --- | --- | --- |
| A01 · Access control | [Tenant and revocation invariants](../security-invariants.json), [callback destinations](../../../src/Notifications/Destination.php) | Do tenant boundaries and outbound routes match the approved deployment? |
| A02 · Configuration | [Certificate deployment configuration](../../../deploy/compose.certificate.yaml), [installation drill](../../../tests/System/signed-install.ps1) | Do the deployed settings, mounts and role mappings match the reviewed ones? |
| A03 · Supply chain | [Build receipt](build.json), [image inventories](inventory/index.json) | Can an independent verifier authenticate the builder, source and all three published subjects? |
| A04 · Cryptography | [Cryptographic inventory](../cryptographic-inventory.json), [key custody](../../key-custody.md) | Have independent implementations and the production custodians verified interoperability and recovery? |
| A05 · Injection | [Prepared database queries and SQL-file execution](../../../src/Persistence/Database.php) | Does each caller bind untrusted values and restrict executable SQL files to trusted migration inputs? |
| A06 · Design | [Threat model](../../threat-model.md), [failure modes](../failure-modes.md) | Does every enabled integration and recovery path have a documented trust boundary and owner? |
| A07 · Authentication | [Token checks](../../../tests/Security/TokensTest.php), [certificate-role checks](../../../tests/System/pg-cert/check.php) | Do production identities, revocation and active sessions behave as the fixtures did? |
| A08 · Integrity | [Signed bundle tests](../../../tests/Security/signed-bundles.sh), [signed restore drill](../../../tests/Recovery/verify-backup.ps1) | Can an independent custodian authenticate the current checkpoint after loss of the source? |
| A09 · Logging and alerting | [Worker replay and audit checks](../../../tests/Recovery/ack-boundary.php), [operational procedure](../../operations.md) | Did an actual alert reach the responsible operator, and did the operator complete the response? |
| A10 · Error handling | [Transaction rollback checks](../../../tests/Integration/DatabaseBoundaryTest.php), [mutation outcomes](mutations.json) | Which failure conditions still require evidence from the deployment or independent recovery host? |

The categories follow the [OWASP Top 10 2025 edition](https://top10.owasp.org/2025/0x00_2025-Introduction/).

## Software development and assessment responsibilities

Engineering supplies source review and maximum-level PHPStan results for SSDF PW.7, and regression, coverage and mutation results for PW.8. Release engineering supplies the candidate hashes, signed installer drill and verification procedure for PS.2. The independent assessor should check the scope, repeatability and provenance of those records, including how the operator received the verification root. [NIST SP 800-218 v1.1](https://nvlpubs.nist.gov/nistpubs/SpecialPublications/NIST.SP.800-218.pdf)

For staffing, the NICE secure software development role (DD-WRL-003) prepares the code and test evidence. Secure systems development (DD-WRL-004) covers deployed identity, routing, failover and restoration. Software security assessment (DD-WRL-005) reviews findings, exclusions and residual risk. The owner assigns named people and records their independence and sign-off. [NIST NICE work roles](https://www.nist.gov/itl/applied-cybersecurity/nice/nice-framework-work-role-videos)

## Evidence before stable signing

The custodian should check the measured decision-edge numerator and denominator against 90%, the protected builder's authenticated provenance against the release policy, and each of the 16 independent dimension scores against 9.5/10. Retain the full scorecard and provenance verification with the corresponding gate reports. The rc.5 verifier checks source and image identity, evidence hashes, coverage line and branch ratios, and review and provenance flags. The decision-edge ratio, individual scores and provenance authentication require separate examination. [Verifier](../../../src/Recovery/ReleaseQualification.php) · [Qualification procedure](../reproduce-hardening.md)
