# CCS project instructions

CCS is a DevSecOps reference implementation and security showcase built around a high-assurance JSON configuration and secrets service. Review PHP-FPM in the context of the existing FastCGI/TLS deployment. Evaluate each additional operational step by the property it verifies. Trace selected NIST SSDF and OWASP ASVS elements to implementation and tests. Check reproducible builds against exact digests, mTLS identities against database roles, and disaster recovery against observed off-host RPO and RTO. Record the limits of each result and challenge complexity that serves no documented control. [Project purpose](ABOUT.md) · [Framework map](docs/qualification/framework-map.md) · [Qualification evidence](docs/qualification/rc8/refresh.md)

Apply the owner’s [comprehensive engineering and production hardening mandate](docs/engineering-mandate.md) to rc.8 and subsequent qualification. Both Tier 1 recovery objectives are strictly below 15 minutes. Retain the independent two-host evidence, run the final soak last and commit and push directly to `master`. Open a pull request only when the owner explicitly requests one.

CCS implements owner-defined reusable layers and client assignments within one application. Preserve the existing flat template contract. The API fields, graph bounds, resolution order and migration are documented in [the inheritance decision](docs/decisions/013-configuration-layers.md).

Read PROJECT_CCS_AGENT_SPEC.md in full. It is the original v2 contract. Apply the following owner amendments wherever the original differs.

Use `version` throughout the public API. For an edit, submit the last committed version read by the caller. Initial registration omits it. The worker checks it under the configuration lock before assigning the next version. Keep existing request fingerprints and queued database records readable across upgrades.

- Name the service CCS. Use the PHP namespace CCS.
- Use Unix LF line endings for all project text on every platform, including generated reports, shell and PowerShell scripts, and release archives. Preserve the original bytes of frozen historical evidence when verifying its digest.
- The owner approved RFC 9964 ML-DSA-65 for application JWTs and a fenced, explicit key-ring cutover. Existing long-lived credentials exchange for new tokens. The strict verifier rejects EdDSA. The enterprise v1 release criteria and their status are tracked in docs/qualification/v1.md.
- Use lower camelCase for project-defined PowerShell functions, including guide examples. Invoke PowerShell cmdlets by their standard names.
- Operation callbackUri is optional on every put. An absent URI creates no operation callback delivery. Always persist the outcome for authenticated status retrieval. Per-client change subscriptions are independently optional.
- Support full replacement and partial configuration writes. Merge partial writes recursively into the current stored template before normalizing it and reconciling clients. Preserve omitted keys. Store explicit nulls, including at newly introduced paths. Replace arrays as whole values. Verify version and commit the resulting snapshot atomically.
- Follow NIST post-quantum guidance for encryption. Use FIPS 203 and SP 800-227 for public-key establishment where applicable. Document the cryptographic design and review its implementation before use.
- Use only third-party tools named in the specification. Before using any additional tool or dependency, explain the need and obtain the owner's permission.
- Use the owner's existing TLS proxy with its FastCGI / PHP-FPM upstream. The owner approved PHPStan and Composer checks, a local isolated MinIO test with synthetic backups, and local Trivy scans of the project and exported images. Keep scan inputs local.

Implement in reviewed increments. Track requirement coverage, run the specified tests, retain reproducible results, and keep human review checkpoints for security-sensitive code.

At each completed design or feature change, update affected Markdown, OpenAPI and the HTML user guide and specification. Regenerate the PDF with `php scripts/build-guide.php` and verify it with `--check`. Keep installation, caller examples, administration and the asset inventory current in both editions.

Use small caps for section and subsection headings in both guide editions. When production qualification passes, update both editions with the qualified version, image digest, verified installation steps and release evidence.
- The owner approved separate externally pinned ML-DSA-65/SHA-512 CMS signing roles, independent checkpoints, and a committed reservation before each wrap, capped at 1,048,576 per key. Provision fresh wrapping keys before restored replay.
- The supported production database profile is PostgreSQL 18.7 with certificate-only network logins and exact service-to-role mapping. Exercise installation, signed 17-to-18 migration, interruption and rollback on disposable projects. Release qualification requires the PostgreSQL 18.7 certificate-only checks. Production deployment requires separate authorization.
