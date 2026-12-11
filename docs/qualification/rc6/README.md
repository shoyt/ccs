# CCS 1.0.0-rc.6 qualification

The rc.6 application uses the recipe selected after three builds produced the same Linux/amd64 manifest. The recipe sets file modes, removes cached Alpine repository indexes and normalizes creation dates for locked service accounts. PostgreSQL 18.7 and RabbitMQ 4.4.1 use the same manifests tested for rc.5.

| Docker Hub tag in `stevenhoyt/ccs` | Linux/amd64 manifest |
| --- | --- |
| `1.0.0-rc.6` | `sha256:c2f8a1f3cb44bd56f212f2afd4ed3768e943fa063bfcab13a9419456989e9788` |
| `postgres-18.7-rc.6` | `sha256:6f30542618c47a79a3ec44f0fd92c7ebcd39960d19bdb9da8ee87bde96714413` |
| `rabbitmq-4.4.1-rc.6` | `sha256:622a631ebcac6368ccde2ad29de69c95fd53ec4a8ac0973b2a7a63fd955b19f9` |

## Reproduce and verify

Use the rc.6 tag for installation. For a clean rebuild, check out build revision `61b1a100d10bd566133efe07d2d32671d5c155ed` and use the [build receipt](build.json). Its packaged PHP source and database scripts match the tag. Run `./scripts/verify-build.ps1 -ReferenceReceipt docs/qualification/rc6/build.json`. The builder compares every service manifest and checks the installed application, compiler, PostgreSQL and RabbitMQ package sets. [Locked package lists](packages/)

Both recipes mount the build-only image `stevenhoyt/ccs:alpine-build-inputs-rc.6@sha256:a071e6ca65c336885edc472fd90afe6592aee8788f171306d61caa9db70a698b`. It contains 117 signature-verified Alpine v3.24 x86_64 APKs, two signed repository indexes and a repository list. The two virtual dependency packages come from the pinned service bases. Package installation and PHP extension compilation run with networking disabled. Archive this input image alongside the Dockerfile base images for disconnected rebuilding. Verification against the published build-input image checked all 120 file hashes and all 117 APK signatures using the Alpine trust keys in the application image. [Input checksums](packages/inputs.sha256) · [Input image recipe](../../../docker/qualification-inputs.Dockerfile)

The first run from the tagged source reproduced the application. PostgreSQL and RabbitMQ differed only in the day written to the locked `klogd` account in `/etc/shadow`. The build-time Alpine hook sets the original day, 20797, and the service layers again match their published digests. Local builds using the archived package inputs reproduced all three manifests. [Tagged workflow](https://github.com/shoyt/ccs/actions/runs/48708833333) · [Service date correction](https://github.com/shoyt/ccs/commit/0d54720caaf113e076495d5ee83e90d4e0d6b3f2)

The packaged application passed 193 tests and 3,217 assertions against PostgreSQL 18.7. Maximum-level PHPStan reported zero diagnostics. The offline scans reported zero vulnerability or secret matches for these three runtime digests. Run `php scripts/verify-image-inventory.php docs/qualification/rc6/inventory docs/qualification/rc6/build.json docs/qualification/rc6` to verify the SBOM and scan identities. [Packaged application results](../rc5/preview/result.json) · [Inventory index](inventory/index.json)

On Windows the disposable signed installer verified the three running service digests and an authenticated FastCGI read. The offline scan of the tagged source found zero secret matches and identified no dependency target. [Tagged source scan](scan-source.json)

## Hosted results

All six jobs passed at build revision `61b1a10`. The Linux runner rebuilt all three published manifests, passed maximum-level PHPStan and verified the PostgreSQL 18.7 certificate-only profile, signed migration from 17.12, fenced fallback and FastCGI installation. The compatibility suite passed 193 tests and 3,217 assertions. Coverage reached 2,482 of 2,525 lines, 3,165 of 3,328 basic blocks and **2,610 of 2,897 decision edges (90.09%)**. [Qualification workflow](https://github.com/shoyt/ccs/actions/runs/48711065184) · [Machine-readable results](hosted.json) · [Integration CI](https://github.com/shoyt/ccs/actions/runs/48711063279)

The first tagged run also rejected a control-flow graph mismatch for `src/Api/Service.php`. Its cause remains unconfirmed. Both subsequent runs completed with the same graph check enabled. [Initial coverage job](https://github.com/shoyt/ccs/actions/runs/48708833333/job/149726729171) · [First passing run](https://github.com/shoyt/ccs/actions/runs/48709611727) · [Offline-recipe coverage job](https://github.com/shoyt/ccs/actions/runs/48711065184/job/149734209890)

## Remaining qualification

The release custodian must verify protected-source and builder provenance, signer custody and independent checkpoints. Independent engineering and cryptographic reviewers must complete the standards and mutation assessment, provider interoperability review and all sixteen scores. The deployment team must verify fleet trust, revocation, rotation, failover and alerting, then demonstrate fenced off-host recovery against approved recovery objectives. [Release criteria](../v1.md) · [Review and trust boundaries](../rc5/review.md)

Use a separate certificate-only staging project after those gates close. Run the strict preflight first. Then run the 24-hour workload on the same checkout, images and staging project. Obtain the release decision and signatures and separate deployment authorization.

```sh
bash scripts/ubuntu-soak.sh preflight "$HOME/ccs-rc6-soak" ccs-system-qualification-rc6
bash scripts/ubuntu-soak.sh full "$HOME/ccs-rc6-soak" ccs-system-qualification-rc6
```
