# About CCS

CCS is a DevSecOps reference implementation and security showcase. Its testbed is a self-hosted JSON configuration and secrets service. An owner maintains a master configuration and client overlays. Each client can retrieve its authorized, resolved view. Configuration history and credentials give the project something concrete to protect and recover.

PHP serves the API through PHP-FPM behind the operator’s existing FastCGI/TLS proxy. That deployment choice gives reviewers a real application boundary to inspect. The engineering goes beyond what it takes to serve JSON. Service certificates, pinned images and independent recovery custody each impose an operational cost. Each also makes a specific claim testable.

| Question for a reviewer | Evidence to inspect |
| --- | --- |
| Can one client read another client’s configuration? | Follow OWASP ASVS access-control requirements and NIST SSDF design and testing tasks through the [functionality map](docs/qualification/framework-map.md) to the implementation and negative tests. The map identifies selected controls and their scope. |
| Can a service use another service’s database identity? | PostgreSQL maps client certificates to designated roles. The [certificate-only login rehearsal](tests/System/pg-cert-login.ps1) exercises accepted and rejected identities, grants, rotation and revocation. |
| Can the tested binaries be identified and rebuilt? | The [rc.8 refresh record](docs/qualification/rc8/refresh.md) lists immutable image digests, frozen inputs, build comparisons and scan results. |
| Can a second host recover accepted work and serve a new authenticated write? | The [two-host recovery record](docs/qualification/rc8/recovery.md) identifies the recovery point, source fence, reconciliation, promoted write and measured recovery times. |

Evaluate assurance against the revision, image digests and environment named in each record. The [engineering assessment](docs/assessments/FINAL_ENGINEERING_ASSESSMENT.md) distinguishes measured results, open release gates and independently controlled approvals.
