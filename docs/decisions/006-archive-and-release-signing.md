# Backup and release signing

**Approved and implemented in the local signing candidate.** Each role uses its own ML-DSA-65 certificate. An independent monotonic checkpoint authorizes a specific manifest for restore or installation. The [custody procedure](../key-custody.md) covers operator setup and incident handling.

## Who holds each key

| Role | Private key holder | Where the verification key comes from | What compromise means |
| --- | --- | --- | --- |
| Backup producer | A dedicated backup writer for one deployment. Mount a protected key file read-only on that writer. Keep it outside all CCS archives, the application key ring, API and recovery verifier. | Provision that deployment's public signer certificate independently on the recovery host. Record its fingerprint in an offline recovery record. | An attacker with the writer key can forge new archives for that deployment. Separate storage retention, checkpoints and offline copies remain essential. |
| Release publisher | An operator-controlled offline signing environment. CI exports the candidate artifacts and provenance for review. The offline signer verifies these before signing. | Provision trusted release public keys and the verifier through an independently authenticated channel before installation. The signer certificate inside a download cannot enroll itself. | A stolen release key can authorize malicious packages. Halt distribution, revoke the key out of band and re-attest clean releases using independent evidence. |

Keep token, backup-recipient, backup-signing and release-signing keys distinct. A delegated backup writer must have no access to the release private key or the recipient's decryption key. Mounting a software key in a container assumes a trusted host administrator. Hardware or external signing can be evaluated later if the custody review requires it.

## Signed content and verification

Use detached DER CMS SignedData, pure ML-DSA-65 with signed attributes and SHA-512 as the CMS digest. Sign the exact bounded UTF-8 manifest bytes. Verifiers accept one expected signer for one purpose and deployment or release channel, a detached payload and the approved algorithm identifiers. Reject unexpected algorithms, extra signers, duplicate JSON fields, unknown format versions, unsafe paths and unlisted files. Use established CMS decoding and verification. The verifier checks the pinned provider profile and exact payload inventory before promoting a private copy. [RFC 9882](https://www.rfc-editor.org/rfc/rfc9882.html) · [OpenSSL CMS](https://docs.openssl.org/3.5/man1/openssl-cms/)

**Backup manifest.** Bind the deployment identity, format, unique backup ID, durable sequence or epoch/sequence pair, creation time, schema version, recipient-key fingerprint and the names, sizes and SHA-512 hashes of the encrypted database, encrypted keys and KEM capsule. Include algorithm and format identifiers under the signature. Keep secret metadata inside the existing encrypted payload. Finish encrypted files in a private temporary directory, hash the completed files, sign and publish the archive atomically. For object storage, upload payloads before a signed completion record. Retry the same archived bytes and sequence after interrupted upload.

**Release manifest.** Bind product, channel, version, release sequence, source commit, OS/architecture and every OCI platform/index digest being distributed. Also bind downloadable file sizes and SHA-512 hashes for source, installer, image transfer archive, SBOMs, CBOM, provenance, migration tools, recovery tools and qualification evidence. The trusted bootstrap verifier authenticates the manifest and its digests before unpacking, loading images or running supplied code. Independently verify builder identity and provenance claims. A release signature attests to the publisher's approval of specific bytes.

**Restore order.** First select the expected deployment and role from local policy. Limit manifest/signature size, verify the signature against the external trust store, validate the schema and compare payload sizes and hashes. Only then decapsulate, decrypt, parse archive contents or invoke PostgreSQL restore. Restore into an isolated target and reconcile revocation and operations before connecting to callers. Keep the previous writer fenced throughout promotion.

## Freshness, key changes and legacy recovery

- Keep the last accepted release sequence and an independent backup checkpoint containing role, scope, sequence, artifact identifier and manifest hash. The backup checkpoint must survive loss or rollback of both the CCS host and primary archive store. Signatures alone permit replay of old authentic bytes. If the checkpoint is unavailable, normal promotion stops pending an explicit historical recovery decision. Rehearse recovery from complete host loss before enabling this policy.
- Distribute and verify the new public key before activating its private counterpart. Record role, permitted scope, activation, retirement and compromise status outside the archives. Retain historical public keys for recovery. A signer's timestamp alone cannot prove signing before compromise. Without independent evidence of prior existence, quarantine affected archives/releases for review.
- Existing unsigned backups remain eligible only for explicitly authorized, isolated historical recovery using separately protected recipient keys and trusted historical inventory. Record the selected backup, reason, operator, revocation reconciliation and restore outcome. Generate a **new** signed backup from the recovered, validated state. Retrospective signing cannot establish who produced the original archive.
- Provision separate public trust fingerprints before initial setup; test replacing one key in isolation, revoking it, failing closed on a missing trust store, and recovery when the operator loses access to the normal signing system. Select custodians and retention periods before rollout.

## Feasibility and review checkpoint

On the token-review image, OpenSSL 3.5.10 signed a synthetic manifest using ML-DSA-65 and verified it using an externally supplied backup certificate. A separate release certificate and a change of one byte each caused verification failure. The fixture used no external network and generated keys on disposable tmpfs. Reproduce using the same container command as the [provider checks](../qualification/v1.md) with `sh /checks/cms-design-probe.sh`. Local regression coverage includes role and scope isolation, digest changes, malformed CMS, stale checkpoints and a signed MinIO restore. Production custody, independent provider interoperability, external checkpoint protection and a compromise drill remain open.

The simpler alternative of one key for both jobs would give an online backup writer release-signing authority. Relying on the ML-KEM recipient key would let anyone with the public key construct a new encrypted bundle. Reusing registry signatures alone would leave offline recovery and the post-quantum release requirement unmet. Two signing roles address these distinct trust boundaries using the existing provider.

## Stable qualification and historical recovery

Stable release signing now requires a reviewed qualification file linked to supporting evidence for the source revision and all three images. A prerelease can still exercise the package format with synthetic inventories. The release installer verifies the stable qualification subject and thresholds after authenticating the signature. [Qualification procedure](../qualification/reproduce-hardening.md)

An authorized signed historical restore supplies a second independently held checkpoint and an explicit recovery flag. Ordinary verification continues to enforce the latest accepted generation. The historical operation leaves the latest checkpoint unchanged and adds an audit event to the verified restored database. [Recovery procedure](../backup-restore.md)
