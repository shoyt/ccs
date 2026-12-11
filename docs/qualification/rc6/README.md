# CCS 1.0.0-rc.6 qualification

The rc.6 application uses the recipe selected after three builds produced the same Linux/amd64 manifest. The recipe sets file modes, removes cached Alpine repository indexes and normalizes creation dates for locked service accounts. PostgreSQL 18.7 and RabbitMQ 4.4.1 use the same manifests tested for rc.5.

| Docker Hub tag in `stevenhoyt/ccs` | Linux/amd64 manifest |
| --- | --- |
| `1.0.0-rc.6` | `sha256:c2f8a1f3cb44bd56f212f2afd4ed3768e943fa063bfcab13a9419456989e9788` |
| `postgres-18.7-rc.6` | `sha256:6f30542618c47a79a3ec44f0fd92c7ebcd39960d19bdb9da8ee87bde96714413` |
| `rabbitmq-4.4.1-rc.6` | `sha256:622a631ebcac6368ccde2ad29de69c95fd53ec4a8ac0973b2a7a63fd955b19f9` |

## Reproduce and verify

Use the tagged checkout. Run `./scripts/verify-build.ps1 -ReferenceReceipt docs/qualification/rc6/build.json` to compare each clean image with the recorded manifest. The [package lists](packages/) give every locked name, version and Alpine checksum, including the compiler inputs. The build reads the configured Alpine repositories and rejects package drift. Long-term replay requires access to the recorded package versions. The application manifest matched on the workstation and in two clean hosted builds. The database and broker build records carry forward by exact digest. [Build receipt](build.json) · [Application build](https://github.com/shoyt/ccs/actions/runs/48678631546/job/149623236868) · [Earlier service-image evidence](../rc5/README.md#post-tag-verification-and-trust-boundaries)

The packaged application passed 193 tests and 3,217 assertions against PostgreSQL 18.7. Maximum-level PHPStan reported zero diagnostics. The offline scans reported zero vulnerability or secret matches for these three runtime digests. Run `php scripts/verify-image-inventory.php docs/qualification/rc6/inventory docs/qualification/rc6/build.json docs/qualification/rc6` to verify the SBOM and scan identities. [Packaged application results](../rc5/preview/result.json) · [Inventory index](inventory/index.json)

## Remaining qualification

The release custodian must verify protected-source and builder provenance, signer custody and independent checkpoints. Independent engineering and cryptographic reviewers must complete the standards and mutation assessment, provider interoperability review and all sixteen scores. The deployment team must verify fleet trust, revocation, rotation, failover and alerting, then demonstrate fenced off-host recovery against approved recovery objectives. [Release criteria](../v1.md) · [Review and trust boundaries](../rc5/review.md)

Use a separate certificate-only staging project after those gates close. Run the strict preflight first. Then run the 24-hour workload on the same checkout, images and staging project. Obtain the release decision and signatures and separate deployment authorization.

```sh
bash scripts/ubuntu-soak.sh preflight "$HOME/ccs-rc6-soak" ccs-system-qualification-rc6
bash scripts/ubuntu-soak.sh full "$HOME/ccs-rc6-soak" ccs-system-qualification-rc6
```
