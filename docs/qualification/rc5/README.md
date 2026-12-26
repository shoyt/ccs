# CCS 1.0.0-rc.5 qualification

The three Linux/amd64 service images belong to one candidate. The PostgreSQL image uses libffi 3.8.3-r0. The release installer, isolated recovery database and mandatory certificate-only job check its platform digest. The qualification workflow pulls the application and broker by digest and compares the packaged application files against the checkout before running the tests.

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

## Hosted qualification

GitHub verified tag `1.0.0-rc.5` at `1df747b877c5be7f5af35c929eb08416917dbfa5`. The Ubuntu PostgreSQL rebuild produced the published platform manifest. An earlier build used Docker media types and omitted the OCI layer annotations, producing a different manifest for the same configuration and compressed layers. Specifying OCI media types made both builders produce the published digest. [Independent rebuild](https://github.com/shoyt/ccs/actions/runs/48560580443/job/149201523721)

| Mandatory check | Result on the tagged revision |
| --- | --- |
| Certificate-only PostgreSQL 18.7 | Passed role mapping, rotation, signed recovery, SQL compatibility, interrupted migration, fenced fallback and installation. 193 tests and 3,214 assertions passed. |
| Production PHP coverage | 2,482 of 2,525 executable lines, 3,165 of 3,328 basic blocks and 2,609 of 2,897 decision edges (90.06%). |
| Maximum-level PHPStan | Passed. |
| Integration CI | Passed. |

An earlier run rejected a control-flow graph mismatch for `src/Api/Service.php`. The tagged run completed with the graph check enabled. The cause of the earlier mismatch remains unconfirmed. [Tagged qualification](https://github.com/shoyt/ccs/actions/runs/48560580443) · [Integration CI](https://github.com/shoyt/ccs/actions/runs/48560581291) · [Earlier coverage failure](https://github.com/shoyt/ccs/actions/runs/48560003910/job/149199465084)

The offline scan of the tagged source tree found zero secret matches. Trivy identified no dependency target in the exported source. The image scans and inventories above cover the packaged OS dependencies. [Tagged source scan](scan-source.json)

## Post-tag verification and trust boundaries

**Independent application rebuild is open.** GitHub rebuilt PostgreSQL and RabbitMQ to their published manifests. On Linux the rc.5 application source files need the `0755` modes that Docker received from the Windows checkout. With those modes, 20 of 21 uncompressed layer digests matched. The remaining layer differed in two cached Alpine repository indexes, `var/cache/apk/APKINDEX.630cb808.tar.gz` and `var/cache/apk/APKINDEX.9c5ff2cc.tar.gz`. The installed package inventory matched the lock. The hosted manifest was `sha256:7487e03915f6987b4b120b3f1a16010b5373c645dbfdbc461bc2aee6c90d5080`. The exact-match check failed. Preserve the published candidate while its original build inputs or a successor are qualified. [Layer comparison](https://github.com/shoyt/ccs/actions/runs/48676297022/job/149615121756) · [RabbitMQ rebuild](https://github.com/shoyt/ccs/actions/runs/48676297022/job/149615121854)

The successor application preview at `04accd7` produced the same Linux/amd64 manifest on the workstation and in two clean Ubuntu builds. The recipe removes cached repository indexes, specifies copied file modes and fixes the creation day of locked service accounts in both account files. All 193 tests and 3,217 assertions passed against PostgreSQL 18.7. Maximum-level PHPStan reported zero errors. The offline image scan found zero vulnerability or secret matches and inventoried 45 Alpine packages. These results apply to the preview digest. Selecting a successor and qualifying its complete release kit remain open. [Preview receipt](preview/result.json) · [CycloneDX inventory](preview/application.cdx.json) · [Hosted clean builds](https://github.com/shoyt/ccs/actions/runs/48678631546/job/149623236868)

The post-tag test changes in `6ed5baa` ran against the published application and PostgreSQL 18.7 images. All 193 regression tests and 3,217 assertions passed. The harness detected all 16 selected critical mutations and all seven configuration mutations. The two new critical cases check that callback delivery preserves the approved port and that rotating the callback signing generation changes the derived key. Each critical case produced an assertion failure with a passing control and zero runner errors. The independent reviewer still needs to assess whether the catalogue covers the applicable critical code. [Regression receipt](boundary-regression.json) · [Controls and mutation outcomes](mutations.json)

| Trust boundary | Evidence available to the reviewer | Evidence required from the deployment |
| --- | --- | --- |
| Callback recipient | The resolver checks every DNS answer. Delivery resolves again before sending, pins the address, verifies the TLS peer and hostname, disables proxies and refuses redirects. Private exceptions bind the host, port and address. [Resolver](../../../src/Notifications/Destination.php) · [Delivery](../../../src/Notifications/Delivery.php) · [Tests](../../../tests/Security/CallbackTest.php) | Identify the allowed receivers, paths and egress routes. Public addresses can pass the resolver without an explicit recipient allowlist. Verify trust, revocation and rotation with the actual receivers. |
| Backup object store | The operator supplies the HTTPS endpoint. The client signs S3 requests, uploads the completion marker last and stages downloads before publishing them locally. Restore checks the signed bundle against the trusted signer and independent checkpoint. [Object store](../../../src/Recovery/ObjectStore.php) · [Restore drill](../../../tests/Recovery/verify-backup.ps1) | Verify the endpoint, CA, bucket permissions and independently held checkpoint from the recovery site. Measure recovery after fencing the originating site. |
| Database roles | The primary and recovery databases use separate identity maps. The certificate drill tries each role, checks denied connections and verifies the privileges of successful sessions. [Policy](../../../deploy/compose.certificate.yaml) · [Role checks](../../../tests/System/pg-cert/check.php) | Verify issuer custody, service identities, revocation and session retirement on every intended replica. |

The [invariant register](../security-invariants.json) and [ASVS review index](../asvs-review.csv) link these controls to the implementation and tests. The mappings cover selected requirements in the [OWASP ASVS 5.0.0 control inventory](https://github.com/OWASP/ASVS/blob/master/5.0/docs_en/OWASP_Application_Security_Verification_Standard_5.0.0_en.flat.json).

## Work remaining for production

- Establish production custody for the token, archive and release signers, wrapping keys, recipient, historical approvals and independent checkpoints. Verify independent provider interoperability, compromise recovery, legacy migration and the disposition of earlier synthetic credentials and external copies.
- Qualify trust, revocation, connection retirement, rotation and failover across all intended clients, proxies, database and broker replicas, backup/object-store endpoints, callback receivers and the management path. Rehearse fleet-wide fencing and alert response.
- Rehearse complete source loss, key recovery and restoration on independent infrastructure. Verify access, replay, source fencing and end-to-end recovery time and recovery point against the approved objectives.
- Complete the trust-boundary and invariant review, critical mutation scope and standards mappings. Obtain independent engineering and cryptographic reviews, protected-builder provenance, real release-signing custody and scores of at least 9.5 in all 16 dimensions. GitHub reported that `main` was unprotected when the tag was verified. The repository owner must select and enforce the stable-release review and builder controls.
- After the other qualification work closes, run the strict staging preflight and then the 24-hour workload on the three recorded images. Review the workload, database reconciliation and service-continuity verdicts. Bind the evidence to the exact candidate, obtain the release decision and signatures, and obtain separate authorization before production deployment.

[Independent assessment and standards mappings](review.md) · [Finding details and owners](../findings.json) · [Hardening acceptance criteria](../hardening-matrix.md) · [Stable release criteria](../v1.md)

## Final staging workload

Use the tagged checkout and a separate certificate-only staging project with disposable data. From the ordinary operator account on the Ubuntu staging host, run the commands below after the other gates close. Replace the project argument with the actual staging project. Enter the agreed objectives before preflight. The full run checks the preflight marker, project, checkout and policy checksums. The collector checks the application, database and broker digests against this candidate's build receipt.

```sh
bash scripts/ubuntu-soak.sh preflight "$HOME/ccs-rc5-soak" ccs-system-qualification-rc5
bash scripts/ubuntu-soak.sh full "$HOME/ccs-rc5-soak" ccs-system-qualification-rc5
```

The December 7–8 run finished in 86,403.64 seconds. All 31,763 accepted writes committed. Read p95 reached 266 ms against a 250 ms limit. That run remains recorded against its original candidate. [Earlier workload evidence](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/pre-soak-review/README.md)
