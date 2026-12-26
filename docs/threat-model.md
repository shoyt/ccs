# CCS security review

The v1 threat model includes an adversary able to record encrypted traffic now and decrypt classical key exchanges later, forge classical signatures with a future cryptographically relevant quantum computer, substitute distribution artifacts, or reintroduce an older encrypted backup. The operator's SSH or VPN, TLS trust anchors, release-verification root and offline custody fall within the review boundary. Compromise of the running host also permits access to decrypted configurations. The [cryptographic inventory](qualification/cryptographic-inventory.json) and [v1 qualification record](qualification/v1.md) identify which assumptions remain open.

The local hardening revision checks duplicate JSON members at ingress, restricts JWT header fields, validates time and scope consistency, and prepares subscription DNS outside the write transaction. Operation revision fencing prevents a delayed validator from finalizing a superseded registration attempt. Callbacks resolve and validate destinations again before each delivery. See the [validation decision](decisions/005-validation-and-builds.md).

Application owners and clients are separate principals scoped to a single appId. A signed JWT identifies the credential that minted it. Live checks enforce credential, client and configuration revocation. The encrypted template includes every client's overrides, so trusted PHP processes must authorize the caller before returning the selected view. Raw bodies, authorization headers and credentials belong outside logs and traces.

## Production trust boundaries

![CCS ingress, application services, and certificate-authenticated database and broker connections](ccs-trust-boundaries.svg)

The operator's proxy terminates HTTPS and forwards FastCGI to a private PHP-FPM listener. The API and background services each present a service certificate to PostgreSQL. Its role map assigns the runtime services a restricted login, the backup writer read-only access, and the initializer provisioning access. The dispatcher publishes operation IDs over broker mTLS. The worker consumes them and commits the outcome in PostgreSQL. The notifier delivers signed HTTPS callbacks to configured recipients. [Role map](../docker/transport/main.ident) · [Service transport tests](qualification/service-transport.md)

## Registration recovery and service credentials

An opted-in registration has a temporary second bearer secret. The caller generates 32 random bytes, stores them
privately and submits their SHA-256 commitment. Someone who obtains the proof during its 24-hour lifetime can
replace the owner credential until the owner first authenticates. TLS, body-log exclusion and the authentication
rate limit apply to both recovery routes. The limit is shared across replicas per source address. There is no
per-registration lockout that an unauthenticated caller could use to strand another owner. An idempotency key
and public identifiers alone cannot authorize recovery. Replacement and owner authentication acquire the
configuration lock before changing recovery state. Fencing by generation and request ID protects against stale
or duplicate replacements. Restore verification clears every restored commitment. [Protocol](decisions/004-bootstrap-recovery.md)

The production application and workers share a restricted database login. The initializer holds the administrator
secret and the backup writer has a read-only login. The runtime still handles decrypted application data and keys.
Protect the host and the operator's backup private key. [Role grants](../database/runtime-grants.sql)

## Cryptography

Every snapshot, pending input and one-time result has a fresh random 256-bit data key. AES-256-GCM seals the JSON and authenticates a purpose and record identity. A separate AES-256-GCM operation wraps the data key under the active master key. Rotation can rewrap data keys while preserving snapshot ciphertext. A deployment using the same writable key directory across replicas must provide reliable locking and atomic replacement. Database access alone does not supply decryption keys.

Backup writers use the native PHP 8.6 ML-KEM-768 implementation to establish a fresh shared secret with a recovery recipient. HKDF-SHA-256 binds the derived archive key to the backup ID. Authenticated streams protect the database and external key-store components, including ordering, component identity and end of stream. Keep the private recovery key off the backup writer. This design uses a standardized KEM. It makes no claim of FIPS module validation. [NIST FIPS 203](https://csrc.nist.gov/pubs/fips/203/final) · [NIST SP 800-227](https://csrc.nist.gov/pubs/sp/800/227/final) · [PHP 8.6 cryptographic functions](https://www.php.net/manual/en/migration86.new-functions.php)

The owner's approved v1 amendment requires ML-DSA-65 JWTs. The earlier evaluation image uses Ed25519. Callback HMAC-SHA-256 keys are scoped by app, recipient, URI and generation. The post-quantum profile also requires separate evidence for transport establishment, peer authentication, archive origin and release authenticity. Configuration secrets and keys remain available in trusted process memory while they are used.

The backup stream uses libsodium's XChaCha20-Poly1305 secretstream with a fresh header per component and an authenticated final record. The recipient's ML-KEM public key must be provisioned through a trusted channel. Possession of that public key permits creating a new encrypted archive. Restrict write access to the backup volume and object-store prefix, preserve their audit logs, and establish the provenance of an archive before recovering it.

## Review checkpoints

Review live authorization and lock ordering together when changing credential management or version commits. Review the key store, format compatibility, nonce generation, recipient key handling and archived key retention before production. Verify the external proxy's certificate, TLS groups, source address handling and cache/log policy at deployment. Restrict the database, broker, backup and key volumes to their respective service identities. Verify monitoring of failed backups, old pending work and undelivered callbacks.
## Archive and release substitution

The signing candidate pins separate release and backup certificates. A verifier checks the signed file inventory and the current independent checkpoint before decrypting, loading images or executing an installer. Compromise or rollback of the external checkpoint remains an operator trust boundary. All writers must share the authoritative wrap ledger. Fence stale primaries before restoring and rekey before replay. [Custody controls](key-custody.md)

## Qualification and recovery trust

The offline release custodian reviews the protected builder's source, image digests and evidence. A stable release binds report and supporting artifact hashes to its signed manifest. Someone who can both fabricate evidence and control the signing custodian can still misrepresent a build. Separate the protected builder, independent reviewer and release-signing authority.

Signed historical backup recovery requires independently supplied current and historical checkpoints. The verifier enforces deployment scope and sequence ordering and records the exceptional restore. Custodians must fence old writable deployments and protect checkpoint history independently of backup storage. [Reproduction and external review](qualification/reproduce-hardening.md)

## Service TLS qualification

The isolated certificate-only database login makes theft of a database client private key sufficient to impersonate its mapped role while its certificate is valid. The review calls for dedicated issuance, individual keys, least-privilege mappings and termination of affected live sessions during emergency revocation. The isolated certificate profile passed role separation and recovery. [Qualification](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/pg-cert-login/README.md) · [Authentication decision](decisions/009-postgresql-service-authentication.md)

The local strict STOMP profile authenticates both peers and checks revocation before application work. A compromised service private key or a stale trust volume requires operator intervention. Drain established connections during emergency revocation. PostgreSQL 17.12 cannot start with the required group. The mandatory SQL authentication gate exercises the 18.7 certificate-only profile. [Service transport](qualification/service-transport.md) · [PostgreSQL 18 evidence](qualification/postgres18.md)
## Established owner recovery

A saved recovery code grants authority to replace the owner's credential. CCS has no verified mailbox or external identity for the owner. Enrollment requires the current long-lived credential, including when replacing lost or exposed codes. Each code carries 256 bits of random entropy. Only its SHA-256 digest enters database queries. Redemption locks the configuration through a conditional update and revokes earlier owner credentials in the same transaction. An older backup can contain a consumed verifier, so the restore command clears all saved-code verifiers. Operators must also reconcile credential revocations before promotion. Recovery emits an audit event. CCS has no independent notification address for this flow. [Owner procedure](operations.md#recover-an-established-owner-account) · [Saved recovery codes in NIST SP 800-63B-4](https://pages.nist.gov/800-63-4/sp800-63b/events/#savedrecovery)

## PostgreSQL service authentication and migration

The main and recovery clusters have distinct issuers, role maps, and revocation information. Compromise of a service key permits use of its mapped SQL role. Restrict issuer access and mount each service key only in its intended container. Emergency revocation also requires terminating affected established sessions.

The cutover trusts the operator to fence every source writer, keep recovery checkpoints independent of backup storage, and protect the installer directory. On its Docker context the installer checks that the source is stopped. It binds promotion to the verified database OID and checkpoint hash, refuses an unverified partial target, and leaves the source volume intact. [Profile, rollback and limitations](postgres18-install.md)
