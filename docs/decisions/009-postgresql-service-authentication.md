# PostgreSQL certificate-only service authentication

**Approved production profile.** The Windows installer now selects PostgreSQL 18.7 and certificate-only network logins. The owner approved installation and upgrade rehearsals on disposable projects. The December 9 owner amendment makes the 18.7 certificate-only checks mandatory for release. Both strict SCRAM probes run as nonblocking diagnostics. Live cutover requires separate authorization. [Installer, migration and rollback evidence](../qualification/postgres18-install/README.md)

## Decision and trade-off

Use PostgreSQL's native `cert` authentication for CCS database connections. Keep TLS 1.3, X25519MLKEM768, ML-DSA-65 certificates and handshake signatures, hostname verification, independent trust anchors, revocation checks on both peers, and fresh authentication on new connections. The TLS handshake proves possession of the service private key. PostgreSQL checks the authenticated certificate name against the requested SQL role. No separate database password is exchanged on these connections. [PostgreSQL certificate authentication](https://www.postgresql.org/docs/18/auth-cert.html)

The existing SCRAM profile requires a trusted client certificate and a SCRAM password. All four tested libpq/server pairs completed the TLS checks and failed during SCRAM channel binding. The approved isolated profile replaces that login method. It removes an independent password check: theft of a service key together with its public certificate would be sufficient to log in as its mapped role until expiry or effective revocation. Issuer control, key isolation, short certificate lifetimes and prompt revocation therefore become essential. [Observed login failures](../qualification/postgres-matrix.md)

This changes database service identity only. Application owners and clients continue to authenticate through the CCS API.

## Production role mapping

Use individual database client keys and literal, issuer-controlled certificate common names. An exact PostgreSQL user map permits only the following assignments. The database trusts a dedicated client issuance authority, so a broker, ingress or unrelated service certificate with a similar name cannot acquire database privileges. The restore server has its own trust and mapping boundary. [PostgreSQL user name maps](https://www.postgresql.org/docs/18/auth-username-maps.html)

| Certificate identity | Cluster and permitted database role |
| --- | --- |
| API, worker, dispatcher, notifier, maintenance, each with its own certificate | Main CCS database, `ccs_runtime` |
| Backup writer | Main CCS database, `ccs_backup` |
| Installer or migrator | Main CCS database, `ccs`, provisioned only for authorized maintenance |
| Restore verifier | Isolated restore cluster, `verify`, limited to its maintenance and restore databases |

Preserve the existing SQL grants and ownership checks. In the strict HBA policy, allow only the specified database, role and service network combinations via `hostssl` and the exact certificate map. Reject other network requests. Review the separate local Unix-socket bootstrap path and keep it inaccessible to application containers. PostgreSQL selects the first matching HBA rule. A broader earlier rule would invalidate these restrictions. [PostgreSQL HBA matching](https://www.postgresql.org/docs/18/auth-pg-hba-conf.html)

## Client and provisioning changes

The current strict profile sets `PGCHANNELBINDING=require`, which requires a SCRAM exchange. Scope its replacement to an explicit certificate-only database profile. Require verified TLS and use libpq's `sslcertmode=require` and `require_auth=none` to require presentation of a client certificate and refuse SQL password challenges. These settings alone cannot prove server enforcement. Qualification must inspect effective HBA and identity-map rules and exercise denied logins. [libpq connection parameters](https://www.postgresql.org/docs/18/libpq-connect.html)

Apply the selected identity to PDO, `pg_dump`, `pg_restore` and other database clients. Remove the network service password dependency only inside that profile, including password-file handling in the backup path. Keep the password-based installation path available for its existing deployment mode. Strict-mode provisioning must verify service roles using catalog ownership, membership and grants and a connection under each service's own credentials. The migrator must never receive the service private keys to perform those checks. The initializer currently verifies provisioned roles by reconnecting with their passwords, so changing only HBA would leave installation incomplete.

## Alternatives

Waiting for a supported SCRAM channel binding compatible with the strict certificate profile preserves the two-credential design. Choose that path if the independent password is mandatory. A TLS exporter is a standardized binding, but the completed compatibility matrix provides no working PostgreSQL implementation for CCS. A private libpq patch would introduce a security-sensitive fork and ongoing maintenance. Merely relaxing channel binding or substituting a classical certificate would fail the current release criteria. [RFC 9266](https://www.rfc-editor.org/rfc/rfc9266)

## Acceptance and rollback

1. On a fresh, isolated PostgreSQL 18.7 cluster, complete actual PDO queries as each intended role. Record `current_user`, database, peer certificate identity and negotiated TLS. Verify runtime and backup SQL grants, actual backup creation, isolated restoration, installation and repeat provisioning.
2. Verify each certificate is refused for every other privilege class. Check rejection of a password-only connection, an unmapped identity from the trusted issuer, a certificate from the wrong issuer, missing credentials, invalid hostname, expired or revoked certificates, missing revocation information, and weaker TLS. Check the effective server rules and fail qualification on a broader login path.
3. Rotate client and server identities. Show that an old key and saved session cannot establish a new connection after revocation. Emergency handling must also terminate affected open database sessions. Record who rotates keys, distributes CRLs and verifies every replica has reloaded them.
4. Rehearse the approved signed restore and fenced migration. If validation fails before cutover, discard the isolated target and keep the authoritative source fenced or return it to service under the migration runbook. After target writes, reconcile those writes before authorizing a rollback. [Migration and rollback](008-postgresql18-migration.md)

The supported installer checks the source project fence, verifies the signed archive and checkpoint in an empty target, and records the database OID before promotion. Deployment-specific custody, fleet fencing and recovery still require operator verification. [Cutover procedure](../postgres18-install.md)
