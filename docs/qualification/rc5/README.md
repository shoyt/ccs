# CCS 1.0.0-rc.5 qualification

The three Linux/amd64 service images belong to one candidate. The PostgreSQL image uses libffi 3.8.3-r0. The release installer, isolated recovery database and mandatory certificate-only job check its platform digest. The qualification workflow pulls the application and broker by digest and compares the packaged application files against the checkout before running the tests. The two strict SCRAM probes remain diagnostics.

| Role | Docker Hub tag | Platform manifest |
| --- | --- | --- |
| PHP API and workers | `stevenhoyt/ccs:1.0.0-rc.5` | `sha256:dfe78033dc40bfa9eed13087783eacea3dca69d5de4782d0e63df15aaa3f8981` |
| PostgreSQL | `stevenhoyt/ccs:postgres-18.7-rc.5` | `sha256:6f30542618c47a79a3ec44f0fd92c7ebcd39960d19bdb9da8ee87bde96714413` |
| RabbitMQ | `stevenhoyt/ccs:rabbitmq-4.4.1-rc.5` | `sha256:622a631ebcac6368ccde2ad29de69c95fd53ec4a8ac0973b2a7a63fd955b19f9` |

## Verification

Two independent clean builds on the qualification workstation are required for each runtime manifest. The package inventory records package names, versions and APK checksums. The compiler uses the same Alpine upgrade step as the application so that build tools receive the available security fixes. Scan exports locally using the approved Trivy image. Each scan records the platform manifest, exported image configuration digest and findings. [Build procedure](../../../scripts/verify-build.ps1) · [PostgreSQL build procedure](../../../scripts/build-postgres18.ps1)

The packaged application passed all 193 regression tests and 3,214 assertions against PostgreSQL 18.7. Maximum-level PHPStan reported zero errors. The certificate-only drill passed service mapping, password-only refusal, rotation and signed recovery from isolated object storage. RabbitMQ passed authenticated STOMP publish and delivery, revocation and replacement. The signed Windows installer verified all three service digests and authenticated FastCGI access with disposable signing custody. [PHPUnit report](phpunit.json)

The 17.12-to-18.7 migration decrypted two versions, replayed two operations and verified one new write. The interrupted-promotion, repeat-install and fenced fallback checks passed. The interval from stopping the source to verifying the restored write was 121.319 seconds on this host. [Migration receipt](migration.json)

Local export scans found zero OS vulnerability matches and zero secret matches in the three runtime images. The vulnerability database was updated December 9 at 19:19 UTC. A separate compiler-stage scan identified older BusyBox, libxml2 and SQLite packages. Upgrading the compiler stage produced the same packaged application manifest. [Application scan](scan-app.json) · [Database scan](scan-postgres.json) · [Broker scan](scan-rabbitmq.json) · [Initial compiler scan](compiler-before.json)

Both clean builds of each runtime produced its published manifest. All three CycloneDX inventories passed verification against the build receipt. The patched compiler export had zero vulnerability and secret matches. [Build receipt](build.json) · [Inventory index](inventory/index.json) · [Compiler scan](scan-compiler.json)

## Work remaining for production

- Establish production custody for the token, archive and release signers, wrapping keys, recipient, historical approvals and independent checkpoints. Verify independent provider interoperability, compromise recovery, legacy migration and the disposition of earlier synthetic credentials and external copies.
- Qualify trust, revocation, connection retirement, rotation and failover across all intended clients, proxies, database and broker replicas, backup/object-store endpoints, callback receivers and the management path. Rehearse fleet-wide fencing and alert response.
- Rehearse complete source loss, key recovery and restoration on independent infrastructure. Verify access, replay, source fencing and end-to-end recovery time and recovery point against the approved objectives.
- Complete the trust-boundary and invariant review, critical mutation scope and standards mappings. Obtain independent engineering and cryptographic reviews, protected-builder provenance, real release-signing custody and the 16 independent scores required by the release register.
- After the other qualification work closes, run the strict staging preflight and then the 24-hour workload on the three recorded images. Review the workload, database reconciliation and service-continuity verdicts. Bind the evidence to the exact candidate, obtain the release decision and signatures, and obtain separate authorization before production deployment.

[Finding details and owners](../findings.json) · [Hardening acceptance criteria](../hardening-matrix.md) · [Stable release criteria](../v1.md)

## Final staging workload

Use the tagged checkout and a separate certificate-only staging project with disposable data. From the ordinary operator account on the Ubuntu staging host, run the commands below after the other gates close. Replace the project argument with the actual staging project. Enter the agreed objectives before preflight. The full run checks the preflight marker, project, checkout and policy checksums. The collector checks the application, database and broker digests against this candidate's build receipt.

```sh
bash scripts/ubuntu-soak.sh preflight "$HOME/ccs-rc5-soak" ccs-system-qualification-rc5
bash scripts/ubuntu-soak.sh full "$HOME/ccs-rc5-soak" ccs-system-qualification-rc5
```

The December 7–8 run finished in 86,403.64 seconds. All 31,763 accepted writes committed. Read p95 reached 266 ms against a 250 ms limit. That run remains recorded against its original candidate. [Earlier workload evidence](../pre-soak-review/README.md)
