# PROJECT CCS — AUTHORITATIVE IMPLEMENTATION CONTRACT

**Revision:** 2.0 — 2026-11-17  
**Status:** Owner decisions consolidated; implementation-ready.  
**Audience:** Agentic coding assistant operating in PhpStorm, with a human software engineer reviewing architecture and generated code.  
**Priority:** Explicit requirements here > security/data-integrity invariants > documented implementation defaults. Do not ask the owner to repeat settled decisions. Record any unavoidable incompatibility in an ADR before implementing a deviation.

## 1. Mission and deliverables

Build **CCS**, a portable, self-hosted, headless, high-volume JSON application configuration and secrets service. CCS runs in Docker Compose, stores complete application-specific JSON templates, resolves overlays for authenticated clients, manages credentials and history, and provides asynchronous durable `put` processing through RabbitMQ. Clients may run in any language, runtime, or network and do not need Docker.

Deliver source code, SQL migrations, a runnable Compose stack, Dockerfiles, OpenAPI 3.1 contract, CLI/admin commands, example clients, operational/security runbooks, a complete automated test suite, load/soak/fault-injection harness, CI, and reproducible evidence of test execution. **Do not assert first-try correctness or production readiness without executing tests and recording evidence.**

Preferred stack: PHP 8.4+ (or current supported PHP 8.x if compatibility requires), Composer, PSR-12, strict types, PostgreSQL, RabbitMQ, Docker Compose, PHPUnit, PHPStan/Psalm, and k6. Choose small, maintained libraries; pin dependency versions and scan them. Use native PostgreSQL transactions and constraints rather than homegrown transaction logic. No Redis, Kubernetes, external IdP, or external vault required in v1.

## 2. Nonnegotiable decisions

1. Each configuration has **exactly one owner**; a deployment can host many configurations. `appId` is an CCS-generated UUID. `ownerId` is a distinct CCS-generated UUID. No `ccsId`.
2. Initial `put` omits `appId` and credentials. CCS generates `appId`, `ownerId`, strong owner credentials, and (if absent) `idempotencyKey` **before** persisting the complete pending operation. Once durably accepted, return HTTP 202 with `appId`, `ownerId`, `operationId`, `idempotencyKey`, and the **one-time owner credential**. The owner retains it for future authentication. It becomes usable after registration commits. Failed initial registration can be retried with the same identifiers, credential and original operation identity.
3. Subsequent `put` requires owner authentication, `appId`, and mandatory `expectedVersion`. A `put` may replace the template, revert to a retained version, revoke a configuration, or reinstate it, using an explicit operation type. All accepted operations are asynchronous; operation outcome callbacks cover **all terminal outcomes**.
4. Every `put` has an idempotency UUID: caller-supplied or CCS-generated and **always returned**. Indefinite deduplication retention. Same key + identical canonical request returns same operation; same key + changed request yields `IDEMPOTENCY_CONFLICT`. A client that needs safe retry after losing the response should supply its own key.
5. Each table has primary key named exactly `id` and `last_update TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP`; maintain `last_update` on UPDATE (trigger or explicit). Foreign keys are descriptively named. The `clients.client_id` column is the externally supplied opaque identifier (typically a UUID, **not** UUID-format-validated); `clients.id` is the internal PK. No `client_name` or redundant `is_owner` flag. Use `configurations.owner_id` as the sole owner relationship.
6. Every committed configuration gets a **monotonically increasing numeric `version`** and `lastUpdate` in UTC. Keep immutable encrypted historical snapshots indefinitely by default. A revert creates a **new** version and never alters old versions. `expectedVersion` enforces optimistic concurrency; competing writers cannot silently overwrite each other.
7. The owner's identity is **not** a `clientIds` overlay. If an owner identifier appears in top-level `clientIds`, remove that entry during ingestion/normalization, without modifying other application data. The owner represents the base template and can inspect complete template, base, any client's resolved configuration, and historical versions.
8. Top-level `clientIds` is reserved metadata, mapping external client IDs to overlay objects. Client overlays recursively merge **and add** previously absent properties. Object+object deep merge; arrays replace; scalar and `null` replace. No business validation of application configuration values. `$exclude` contains JSON Pointer paths applied **after** merge; root exclusion is allowed and resolves to JSON `null`. `$callbackUri` is optional per-client notification metadata. Strip `clientIds`, `$exclude`, and `$callbackUri` directives from resolved output. Preserve ordinary application properties (including nulls) otherwise.
9. Subsequent template `put` treats its `clientIds` keys as the authoritative active set. Upsert included clients; mark omitted clients `revoked=true` instead of deleting; preserve rows and audit. Reappearing individually revoked clients retain their row identity but get **new credentials**. Unchanged active clients retain credentials. Owner credentials are **always preserved** across configuration revocation/reinstatement.
10. Configuration-level `revoked=true` temporarily blocks ordinary client access by treating the **effective** `clientIds` registry as `{}`; never mutate stored snapshots or revoke client credentials merely because of configuration-level revocation. Owner can still authenticate, administer, inspect history, and reinstate. Reinstatement restores previously active clients' **existing** credentials unless they were individually revoked.
11. Owner-only historical retrieval; ordinary clients may retrieve only current resolved configuration for their authenticated identity. Owner GET modes: `template` (including `clientIds`), `base`, and `resolved` for chosen client. Do not leak any other client's overlay to an ordinary client.
12. All `get` responses (including single-/multi-path and errors) use envelope: `appId`, `version`, `lastUpdate`, `configuration`, `errors` (array). JSON property names camelCase. Error objects contain stable `code`, readable `message`, and `path` when applicable. Use correct HTTP status codes. A valid `null` configuration is not an error.
13. Multi-path GET is **all-or-nothing**. Resolve full document first, then select JSON Pointer(s). If any requested pointer is missing/invalid, return `configuration:null`, a failing HTTP status, and **all detected path errors**; never partial data. Existing `null` values count as present.
14. CCS issues and validates its **own JWTs**, default 15-minute expiration (admin configurable), **no refresh tokens**. Clients exchange long-lived CCS-issued credentials for new JWTs as needed. JWT signing uses asymmetric Ed25519/EdDSA with `kid`, automated configurable key rotation, overlap of old verification keys, and live revocation checks. Long-lived credentials are one-time displayed and stored as secure hashes. Owner can provision, revoke and rotate client credentials; authenticated clients can rotate their own; configurable rotation overlap.
15. **Credential delivery:** initial owner credential is returned once in initial accepted HTTP response. Subsequent new/rotated credentials are delivered via an authenticated, one-time operation-result retrieval mechanism, **never in callbacks**. Do not expose plaintext in logs, queues, DB records, traces or audit.
16. Every `put` includes a required **operation `callbackUri`**. For each accepted operation, deliver a signed callback for **every terminal outcome** (success, conflict, failure, background rejection). A request rejected synchronously before acceptance gets an HTTP error and no callback. Separately, every client may opt into version-change notifications with `clientIds[clientId].$callbackUri`; notify registered active clients for each committed version.
17. HTTP callbacks: HTTPS only; HMAC-SHA256 over raw body plus timestamp and unique delivery ID; replay protection; never include secrets or configuration data. SSRF defenses: deny loopback, link-local, cloud metadata, and private destinations by default; administrator-controlled explicit private-network allowlist; validate resolved IPs and pin the connection to the validated destination to prevent DNS rebinding; timeouts; **never follow redirects**. Any 3xx is unsuccessful delivery. Durable retries with exponential backoff and configurable retry window; persist undelivered status after exhaustion. Callback failure cannot roll back configuration commit.
18. PostgreSQL is authoritative for operations, idempotency, transactional outbox, versions, registry and notification delivery. RabbitMQ transports references to durable work; it is not the authoritative recovery log. Accepted operations must survive process/broker crashes and restore/replay idempotently.
19. Encrypt every full template snapshot with a unique DEK per version using AES-256-GCM; wrap DEKs with master encryption keys kept **outside PostgreSQL** in protected Docker secrets/mounted persistent protected storage. PostgreSQL holds ciphertext, wrapped DEK, nonce/tag, key ID, metadata. Automatically rotate master keys on configurable schedule; rewrap existing DEKs in background, verify before retiring old keys, resume interrupted rotation. JWT keys are separate from master encryption keys. Private signing keys encrypted at rest; coordinated automatic rotation among replicas.
20. Automated encrypted PostgreSQL/key backup and **isolated restore verification** are v1 requirements. Backup destinations: mounted local volume and S3-compatible object storage. Default retention: daily 30 days, weekly 12 weeks, monthly 12 months (configurable). Weekly automated restore/decryption test, failure alerts, manual commands. Keep encryption keys as long as any retained backup requires them. Reconstruct unfinished work from restored PostgreSQL outbox; do not rely on RabbitMQ backup.
21. No GUI requirement. All public APIs HTTPS; secrets never in query strings or URLs; no caching of secret-bearing responses. No plaintext configuration, credentials, JWTs, DEKs or master keys in broker messages or logs.

## 3. Canonical API contract (implement in OpenAPI 3.1)

Use the simple `get` and `put` names for configuration operations. Exact routes below are the v1 implementation default; keep a single canonical route and avoid ambiguous wildcard pointer paths.

- `POST /api/v1/put` — initial registration or subsequent owner operation. JSON body with `callbackUri`, optional `idempotencyKey`, and **either** `configuration` (create/replace), `revertToVersion`, `action:"revoke"`, or `action:"reinstate"`. Initial create has no `appId`, no `expectedVersion`, and no credentials. Subsequent operations have `appId`, `expectedVersion`, and Bearer JWT. `configuration` is arbitrary JSON document subject only to reserved protocol conventions. For initial registration, CCS must generate and durably persist bootstrap identifiers and credentials before returning 202. Reject ambiguous bodies with multiple actions. `callbackUri` required for every PUT including revoke/reinstate.
- `POST /api/v1/get` — authenticated request body: `appId`, optional `mode` (`resolved` default for clients, `template`/`base` owner-only), optional `clientId` (owner selecting resolved view), optional `version` (owner-only), optional `path` (one JSON Pointer) or `paths` (nonempty array of JSON Pointers). The body avoids placing secrets/selection data in URLs. A full retrieval omits path(s). Validate `appId` as UUID; `clientId` remains opaque. Authenticate with Bearer JWT and verify JWT app/subject authorization against current DB state. GET operation uses POST transport to support request body; expose logical operation name `get` in OpenAPI. Optionally offer GET-compatible path only if it preserves exact semantics.
- `POST /api/v1/auth/token` — exchange `appId`, owner/client identity, and long-lived credential for 15-minute JWT. Use TLS; rate limiting; generic authentication errors; secure password/secret verification. Token response contains `accessToken`, `tokenType:"Bearer"`, `expiresIn` (seconds), and `errors:[]`; no refresh token.
- `GET /api/v1/operations/{operationId}` — authenticated status with app/owner scoping; `accepted|queued|processing|completed|failed|conflict`, timestamps, outcome/errors, committed version when applicable, and callback delivery status. On initial pending registration, allow a narrowly scoped recovery/lookup method tied to initial request/credential so failures can be retried without abandoning assigned IDs. Never disclose arbitrary operation existence.
- `POST /api/v1/operations/{operationId}/retry` — retry eligible failed initial registration with original identifiers and credential and original idempotency identity; **not** a new logical operation or duplicate commit. Authenticate with initial owner credential using a restricted pending-registration scope before full activation.
- `POST /api/v1/credentials` and `/api/v1/credentials/rotate`, `/api/v1/credentials/revoke` — synchronous, owner-managed/client-self-managed credential lifecycle; use explicit app/subject authorization and one-time retrieval for newly generated client credentials. Credential rotation is synchronous per earlier decision; if a separate one-time result is needed, create a durable credential-delivery record, not a RabbitMQ PUT operation.
- `GET /api/v1/credential-results/{resultId}` — authenticated one-time secret retrieval; owner or entitled client only, atomically consume result, prevent replay, short TTL for unretrieved encrypted secret, no-store. Handle network-loss-on-retrieval explicitly: one-time retrieval may be consumed despite a lost response; require fresh rotation/provisioning rather than returning plaintext again. Never persist plaintext credentials.
- `GET /health/live`, `GET /health/ready`, `/metrics` (restricted) and admin CLI for keys/backups/recovery.

**Initial PUT accepted example** (illustrative identifiers and fake credential):

```json
{
  "appId":"8c92e87b-23e4-46bd-a799-f6d2e5a4c5b0",
  "ownerId":"d9c9dfb8-41d7-49e0-87d4-3c6816b209d1",
  "operationId":"9f88a5bd-3f6d-43ad-a0c1-09b7a5ce08d8",
  "idempotencyKey":"b2a48e3e-59c1-456f-8fd1-1f6fb1e7b711",
  "status":"accepted",
  "ownerCredential":"DISPLAY-ONCE-EXAMPLE-NOT-REAL",
  "errors":[]
}
```

**GET success envelope**:

```json
{
  "appId":"8c92e87b-23e4-46bd-a799-f6d2e5a4c5b0",
  "version":7,
  "lastUpdate":"2026-11-17T06:50:00Z",
  "configuration":{"database":{"host":"db.example.com"}},
  "errors":[]
}
```

**GET failure envelope**:

```json
{
  "appId":"invalid-id",
  "version":null,
  "lastUpdate":null,
  "configuration":null,
  "errors":[{"code":"INVALID_APP_ID","message":"appId must be a valid UUID."}]
}
```

For multi-path success, `configuration` is an object keyed by requested pointers. For multi-path failure, `configuration:null`, include **all** invalid/missing paths in `errors`, HTTP 4xx. For a single path, `configuration` is the selected JSON value, including `null`. For owner template mode, return actual stored template with `clientIds`; do not apply ordinary client stripping to that privileged mode. If a client is revoked or the configuration revoked, deny access, even if its JWT signature and expiry are valid. **Do not expose whether another tenant's app exists.**

**Errors and HTTP status:** 400 invalid input/JSON Pointer, 401 missing/invalid auth, 403 insufficient rights, 404 scoped not-found, 409 version/idempotency conflict, 413 payload too large, 429 rate-limited, 503 overloaded/dependency unavailable. For accepted asynchronous work, return 202 even if it later fails, then callback + operation status reflect terminal outcome. Define stable error-code enum and correlation IDs; do not leak stack traces or secret data.

## 4. JSON template, merge, exclusion, and metadata

**Template example (all fake values):**

```json
{
  "database":{"host":"primary.internal","port":5432,"password":null},
  "logging":{"level":"info"},
  "clientIds":{
    "qa-client":{
      "$callbackUri":"https://qa.example.org/ccs/changed",
      "$exclude":["/logging"],
      "database":{"host":"qa.internal","password":"FAKE-QA-SECRET"},
      "features":{"newFeature":true}
    },
    "prod-client":{"database":{"host":"prod.internal"}}
  }
}
```

For authenticated `qa-client`, resolved JSON is:

```json
{
  "database":{"host":"qa.internal","port":5432,"password":"FAKE-QA-SECRET"},
  "features":{"newFeature":true}
}
```

Resolver algorithm:

1. Load one committed version snapshot and decrypt it in trusted process.
2. For ordinary client mode, authorize active `client_id` in the configuration; configuration must not be revoked. For owner `resolved` mode, select a registered client identity; for owner `base` mode skip overlay; owner `template` mode returns raw template and is not a client-resolution operation.
3. Remove reserved top-level `clientIds` from a **copy** of base. Obtain selected overlay from the template, omit `$exclude` and `$callbackUri` from overlay, deep-merge object properties recursively. Arrays and all non-object types replace, including `null`. Add previously absent keys; never treat `null` as delete.
4. Apply `$exclude` RFC 6901 pointers to merged document. `""` is the root pointer and resolves to JSON `null` when excluded. Nonexistent exclusion paths are no-ops. Escape/unescape `~0` and `~1` precisely; distinguish missing key from key whose value is `null`; support numeric array indices, never interpret malformed pointers loosely. No app-specific validation.
5. Remove any reserved `clientIds` metadata from final resolved output, including a client override that attempted to add it. This is final output preparation; avoid stripping legitimate non-reserved nested application keys.
6. Only then select requested JSON Pointer path(s); for multi-path, collect all errors and fail atomically. Owner template mode can select paths inside `clientIds` because owner is authorized.
7. Return JSON envelope with correct version and UTC `lastUpdate`. `Cache-Control: no-store`; no response-body logging.

**Owner entry removal:** The owner has a separate `ownerId` and is not an overlay client. If a `clientIds` key exactly matches the owner's external identity representation, strip that key during ingestion. Do not invent an owner overlay or require owner to be present in `clientIds`. Document identity comparison; because `ownerId` is a UUID and `clientId` is opaque, exact string equality is the default. Preserve original template as submitted for audit only if separately encrypted; active normalized snapshot must exclude owner overlay.

**Reserved structural constraints:** top-level `clientIds`, when present, must be an object; each member must be an object; `$exclude`, when present, must be an array of valid JSON Pointer strings; `$callbackUri`, when present, must be HTTPS URI passing policy. These are CCS protocol constraints, not business validation. If top-level `clientIds` absent, treat as empty object. Configuration itself may be any JSON value; if it is not an object, there are no overlays. Preserve arbitrary application property values and nulls. Limit payload size, nesting depth and number of clients for abuse resistance; make limits configurable and test them.

## 5. PostgreSQL schema and integrity rules

Create real SQL migrations with consistent naming. Every table, including infrastructure tables, has `id` PK and `last_update TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP`, with UPDATE maintenance. Do not use table-name prefixes on PKs. Additional `created_at` is unnecessary unless a concrete audit need is documented; `last_update` is not a replacement for immutable event timestamps. All JSON API properties camelCase; SQL uses snake_case.

**Core tables** (columns abbreviated; flesh out constraints/indexes):

- `configurations`: `id`, `last_update`, `app_id UUID UNIQUE NOT NULL`, `owner_id` FK to `owners.id`, `current_version_id` nullable FK to `configuration_versions.id`, `version BIGINT NOT NULL DEFAULT 0`, `revoked BOOLEAN NOT NULL DEFAULT FALSE`, `state` (`pending|active|failed`), optional lifecycle metadata.
- `owners`: `id`, `last_update`, `owner_id UUID UNIQUE NOT NULL`, scoped owner principal; configuration ownership referenced by `configurations.owner_id`. Keep **one** authoritative ownership relation, no `is_owner` on clients. Ensure owner/config association is unambiguous and unique per configuration.
- `clients`: `id`, `last_update`, `configuration_id` FK, `client_id TEXT NOT NULL`, `revoked BOOLEAN DEFAULT FALSE`, `callback_uri` nullable; `UNIQUE(configuration_id,client_id)`; preserve historical rows.
- `configuration_versions`: `id`, `last_update`, `configuration_id` FK, `version BIGINT`, `encrypted_document BYTEA`, `encrypted_dek BYTEA`, `nonce BYTEA`, `auth_tag BYTEA`, `key_id TEXT`, `committed_at TIMESTAMPTZ`, `source_version` nullable for revert, `UNIQUE(configuration_id,version)`. Versions immutable; do not update snapshot fields. `last_update` for immutable rows is insert timestamp unless operational metadata changes (prefer none).
- `credentials`: `id`, `last_update`, `principal_type`, `principal_id`, `credential_identifier`, `secret_hash`, `revoked`, `valid_from`, `valid_until`, rotation lineage, uniqueness; use database checks to prevent ambiguous owner/client reference and securely support overlap. Use cryptographic random secret (>=256 bits) and password-hash/HMAC strategy appropriate for high-entropy secrets; constant-time comparison and rate limiting.
- `operations`: `id`, `last_update`, `operation_id UUID UNIQUE`, `configuration_id`, `idempotency_key UUID`, `canonical_request_digest`, `type`, `status`, `expected_version`, `result_version`, `callback_uri`, `errors` sanitized JSONB, encrypted pending payload reference, terminal timestamp; globally unique idempotency key or scope by principal/app with unambiguous rules; never delete idempotency identity. Initial bootstrap operation must persist before 202.
- `operation_payloads`: `id`, `last_update`, `operation_id` FK UNIQUE, encrypted payload, wrapped DEK and crypto metadata; no plaintext secrets in PG or RabbitMQ. For retry, persist durable encrypted input and initial generated identities/credential-verification material. Never expose owner credential again after initial response.
- `outbox_events`: `id`, `last_update`, `event_id UUID UNIQUE`, `operation_id` nullable FK, `event_type`, `payload_reference`, `published_at`, `attempts`, `next_attempt_at`, `status`; transactional insert with state transitions.
- `notification_deliveries`: `id`, `last_update`, `delivery_id UUID UNIQUE`, `operation_id` nullable, `configuration_id`, `client_id` nullable FK, `event_type`, `callback_uri`, `status`, `attempts`, `next_attempt_at`, `last_http_status`, `delivered_at`, `terminal_at`, `signature_key_reference`; immutable minimal event payload or reproducible reference; no secrets.
- `credential_results`: `id`, `last_update`, `principal_id`, `operation_id` nullable, encrypted one-time secret, wrapping metadata, `expires_at`, `consumed_at`, `authorized_retriever`; delete ciphertext on consumption while retaining nonsecret audit metadata.
- `audit_events`: `id`, `last_update`, `configuration_id`, `actor_type`, `actor_id`, `action`, `outcome`, `correlation_id`, sanitized metadata; append-only.
- `key_rotation_jobs`: `id`, `last_update`, `key_family`, `old_key_id`, `new_key_id`, `status`, `cursor`, `verified_at`, sanitized error metadata.
- `backup_jobs` / `restore_verifications`: `id`, `last_update`, destination, artifact identifiers, status, verified_at, errors (sanitized).

**Circular FK handling:** create `configurations` and `configuration_versions` in migration-safe order; add `current_version_id` FK afterward. Enforce current version belongs to same configuration (composite FK or transactionally checked constraint). Enforce owner association and unique owner per config. All client upsert/revoke and version activation occur in one PostgreSQL transaction. A client may be revoked without deleting rows. Keep credentials separate from immutable version snapshots.

**Timestamp/version invariants:** PostgreSQL `TIMESTAMPTZ` and ISO 8601 UTC `Z` in APIs. A `DEFAULT CURRENT_TIMESTAMP` does **not** auto-update; use consistent update trigger or explicit writes. Use `version` for concurrency, not timestamp. Lock configuration row (`SELECT ... FOR UPDATE`) or atomic compare-and-swap; compare `expectedVersion`, commit exactly one next version; never commit two versions with same number.

## 6. Asynchronous PUT lifecycle, replay, and notifications

**Acceptance path (API):** validate transport/auth, UUIDs, operation shape, callback SSRF policy and size limits; generate initial IDs/credential or idempotency key as needed; canonicalize request for digest (include action, callback URI, template bytes/semantics, expected version and principal); check idempotency atomically; encrypt complete pending operation payload; transactionally persist operation, payload, initial reservation/identifiers, and outbox event; COMMIT; return 202 only after durable commit. RabbitMQ publish happens from outbox dispatcher, **not** inside the database transaction. Never place config/credential plaintext in message body; broker messages carry event/operation references only.

**Worker path:** consume durable reference; acquire lease/lock; detect duplicate/terminal operations; decrypt pending payload; validate reserved CCS structural fields; lock configuration; check `expectedVersion` for subsequent operations; build normalized template or revert snapshot; compute new client active set; provision/revoke credentials per rules; encrypt immutable new version with unique DEK; increment version; update current pointer, revoked state, and registry atomically; write audit and notification outbox events; mark operation terminal; COMMIT; ACK broker message. On exception rollback, retry with bounded backoff or mark terminal failure; never ACK uncommitted work. Dead-letter poison work with retained failure status. Failed initial registrations remain retryable under original identifiers and credential. Concurrency must be safe across worker replicas.

**Revocation and reinstatement:** both owner-only and versioned, with `expectedVersion`, callback and audit. Revoking configuration sets `revoked=true`, keeps owner credentials and client credentials unchanged, makes effective client registry `{}` for client authorization. Reinstating sets `revoked=false` and restores access to clients that are still individually active, with same credentials. Individually removed clients stay revoked until reintroduced via template PUT or revert; on reintroduction issue **new** credentials. Do not accidentally regenerate all credentials during configuration-level reinstatement.

**Revert:** `revertToVersion` references immutable historical encrypted template. Create next version from that snapshot; synchronize client registry to historical set; preserve credentials of clients active in both, revoke removed, issue new for restored previously revoked clients. Keep current owner/credentials. Revert may not roll back credential values or authentication state from history. No mutation of old snapshots.

**Operation callbacks:** persist delivery task for every terminal accepted operation: completed, failed, version conflict, background rejected. JSON body includes `eventType`, `deliveryId`, `operationId`, `appId`, `status`, `errors`, and `version`/`lastUpdate` when committed; no secrets. **Client change callbacks:** on every committed version, enqueue delivery for each active client with `$callbackUri`, independent of PUT callback. A revoked configuration should not notify inaccessible clients with sensitive details; send only permitted lifecycle metadata according to defined event policy, no config payload. Persist exact delivery event so retries are identical except timestamp/delivery-attempt metadata. HMAC signature header includes key identifier, timestamp, delivery ID and signature over canonical framing + raw bytes; document verification example and replay window. Signatures and secret keys are per recipient, provisioned through secure credential channel; rotate safely.

**Delivery worker:** HTTPS only, DNS resolve and filter every A/AAAA, pin validated destination to avoid DNS rebinding, verify TLS hostname/certificate, no redirects (3xx failure), bounded body and timeouts, private allowlist explicit and narrowly scoped, no proxy bypass; retry transient 408/429/5xx/network failures with jittered exponential backoff within configurable window; terminal non-retryable 4xx may be marked undelivered per policy. Record attempt counts and final undelivered state. Notification delivery failure does not undo commits. Do not use RabbitMQ as direct HTTP client.

## 7. Authentication and key management

- Owner principal identified by `ownerId` UUID and `appId`; client principal identified by externally supplied opaque `clientId` scoped to `appId`. `clientId` is not necessarily a UUID. Never authorize from caller-supplied client ID alone; derive identity from authenticated principal.
- Use CCS-issued, asymmetric **Ed25519/EdDSA JWT** with `kid`, `iss`, `aud`, `sub`, `iat`, `nbf`, `exp`, `jti`, app scope and principal type. Enforce fixed accepted algorithm (no `alg:none` or algorithm confusion), audience/issuer, clock skew, signature and key state. Default lifetime 900 seconds; no refresh tokens. Obtain new JWT by authenticating long-lived credentials.
- JWT valid signature does not override live revocation: check current configuration/client/credential authorization on every sensitive request, including before returning a decrypted config. Configuration revocation blocks clients but **never** blocks owner administrative authentication. Individual client revocation blocks its access even with unexpired JWT. Credential revocation must invalidate previously minted JWTs through credential generation/epoch or live credential status, not merely prevent new JWT issuance.
- Generate long-lived secrets with cryptographically secure RNG; display once, hash securely with per-secret salt/pepper strategy, never log. Support rotation overlap and self-service client rotation; owner may manage any client. Avoid plaintext secrets in DB. For asynchronous newly created client credentials, securely store one-time encrypted delivery result and grant retrieval only to owner/entitled client. For initial owner credential, return once with 202 and persist only secure verification material; any pending encrypted operation payload must not make it retrievable as plaintext via ordinary API.
- JWT private keys and encryption master keys are distinct, encrypted at rest, in protected Docker secret/mounted volume outside PostgreSQL and outside Git/images. Support multi-instance key access, coordinator/leader lock for rotation, `kid` retention until all issued JWTs expire plus skew. Automatically rotate on configurable schedule. Protect startup from missing/invalid keys; fail closed, do not silently generate a new key when existing encrypted DB cannot be decrypted.
- Envelope encryption: random unique 256-bit DEK per immutable version; AES-256-GCM with unique 96-bit nonce and authenticated additional data binding app/version/record identity; encrypt DEK with separate versioned KEK, use authenticated wrapping and store wrapping nonce/tag where needed. Do not reuse AES-GCM nonces under same key. Background rewrap all retained DEKs on KEK rotation, track progress, verify, keep old KEKs for surviving backups. Ensure encryption of pending operations and one-time credential results as well.
- Harden HTTP: TLS validation, security headers, rate limiting (auth, PUT, GET), bounded JSON depth/body size, prepared SQL, no secret caching, audit without payloads, structured error responses, no stack traces. Apply SSRF protection to operation and client callbacks at registration **and** delivery time. Document threat model and trust boundaries.

## 8. Backup, restore and operational requirements

- Automated consistent PostgreSQL backups with retained encrypted configuration versions, clients, owners, operations, idempotency, outbox, delivery status and audit. Do not copy live PG data files as a backup strategy. Document PITR/WAL approach if adopted and restore boundaries.
- Backups encrypted; support mounted local destination and S3-compatible storage (AWS S3/MinIO). Default schedule daily; retention tiers: daily 30 days, weekly 12 weeks, monthly 12 months, configurable. Preserve master keys required for **all retained backups**, including keys retired from active writes.
- Weekly default isolated restore verification from an actual backup artifact: restore PG and correct keys, decrypt a sample spanning old and recent versions, validate schema/constraints, replay pending outbox in isolated mode without contacting production callbacks, and emit signed/structured audit and failure alert. Provide manual backup and restore-test CLI commands. Keep restore environment network-isolated from production and avoid delivering duplicate real notifications.
- PostgreSQL is recovery source for accepted work. After restore, republish unfinished outbox and process idempotently; no RabbitMQ backup required for correctness. Clearly document RPO/RTO as measured, not guessed.
- Health checks for API, DB, RabbitMQ, worker lag, outbox age, failed deliveries, crypto rotation, backups; Prometheus-style metrics with no secrets. Structured JSON logs with correlation IDs. Admin config via environment/secrets; validate at startup. Graceful shutdown and worker leases; bound queues and apply backpressure with 429/503 **before** accepting operations if persistence cannot be guaranteed.
- Docker: multi-stage pinned images, non-root containers, read-only filesystem where practical, minimal Linux capabilities, restricted networks, no Docker socket mount, health checks, resource limits, durable PG/RabbitMQ volumes, secret mounts, documented TLS reverse proxy. Compose dev and production profiles; sample fake-only `.env.example`.

## 9. Required automated tests — implement and RUN

Use `tests/Unit`, `tests/Integration`, `tests/Security`, `tests/Concurrency`, `tests/Recovery`, `tests/load`. Every bug fix gets a regression test. Use disposable Docker services and fake credentials; do not run destructive/stress tests against production.

### 9.1 Unit tests (PHPUnit)

- Deep merge: object/object, missing property insertion, nested insertion, arrays replace, scalar type change, empty objects/arrays, explicit null vs absent, Unicode keys, large/deep documents within limits.
- Reserved fields: top-level `clientIds` removed from resolved output; owner key removed at ingestion; `$exclude` and `$callbackUri` never leaked; nested ordinary keys preserved; malformed reserved metadata rejected.
- JSON Pointer RFC 6901: root `""`, `/`, escaped `~0`/`~1`, empty key, numeric array index, invalid escape, missing path, null value, exclusion no-op, root exclusion => null. Resolve before selection; multi-path all-or-nothing; collect every missing/invalid path error; no partial values.
- Owner modes template/base/resolved, historical read authorization; ordinary clients never see other clients' overlay; revoked config effective clients `{}`.
- Response envelopes: exact camelCase fields, errors always array, UTC `Z`, version numeric, valid null no error; invalid appId UUID rejected, opaque clientId accepted.
- Idempotency canonicalization same request vs different, generated UUID, stable original operation result, indefinite record retention; version conflict semantics.
- JWT: expiration, wrong issuer/audience, unknown kid, forged signature, disallowed algorithm, revoked client/config, owner exception on revoked config, no refresh token.
- Crypto: AES-GCM roundtrip, tamper detection, wrong key/AAD, DEK uniqueness, rewrap preserving document ciphertext, key retirement checks.
- Callback HMAC: raw-body tampering, timestamp skew, replay delivery ID, wrong recipient secret, valid signature, no redirects, DNS policy, retry classification.

### 9.2 PostgreSQL integration tests

- Every table has PK exactly `id` and nonnullable `last_update` default current time; `last_update` advances on UPDATE. Correct unique/FK constraints and no orphan current-version pointers.
- First registration durable reservation and single owner; owner not in overlay; initial credential generated before accepted response and never re-exposed; failed registration retry preserves identifiers.
- Atomic upsert/revoke client set; owner unaffected; reinstated client retains internal `id` and receives new credentials; config-level revoke/reinstate preserves existing client/owner credentials.
- Immutable version snapshots, sequential numeric version, `lastUpdate` UTC, revert makes new version; historical owner GET only; rollback doesn't resurrect old credentials.
- Encrypted snapshot and pending payload: DB inspection finds no fake plaintext secrets. One-time credential retrieval atomic and irreversible. Credential hash verification, rotation overlap, and revocation.
- Outbox/operation insertion atomic; rollback leaves no accepted orphan; unique idempotency identity persists indefinitely.

### 9.3 Broker/fault integration tests

- Duplicate RabbitMQ deliveries and competing workers commit exactly once.
- Kill API before/after PostgreSQL commit, kill worker before/after commit/ACK, restart broker, interrupt outbox dispatcher; accepted work recovered, no duplicate versions.
- Retry transient errors, poison message to DLQ, mark terminal outcome and queue callback. Simulate failed initial registration then retry same operation ID.
- Callback success/failure/rejection/conflict all produce terminal notification; retry exhaustion marked undelivered without rolling back committed version. Client callback independent of PUT callback; private/loopback/cloud metadata blocked, redirects never followed, DNS rebinding prevented.
- Key rotation interrupted mid-rewrap resumes and old key retained; backup/restore decrypts history and safely replays pending outbox without contacting real endpoints.

### 9.4 Concurrency tests

- 2/10/100 duplicate same-idempotency initial requests => one operation and owner; differing request same key => conflict. Note: initial requests without a caller-supplied key are separate registrations, as designed.
- 100 concurrent PUTs against same `expectedVersion`: at most one committed next version, all others conflict or deduplicate; no lost update.
- GET while commits occur: each response from exactly one immutable committed version, no torn merge or mixed metadata.
- Concurrent client revoke/token use and config revoke/token use; immediately deny after commit, even if JWT unexpired; owner remains authenticated.
- Concurrent rotation, callback retries, version revert, and idempotency replay without deadlocks or duplicated commits.

### 9.5 k6 load, stress, soak and recovery tests

Create executable parameterized scripts under `tests/load/` and `compose.load.yaml` or equivalent, with conservative defaults, hard safety caps, synthetic data, and teardown. Separate acceptance throughput from **completed** write throughput.

1. GET full and single-/multi-path: documents 1 KB, 10 KB, 100 KB, 1 MB; VUs 1/10/100/500/1000 as machine permits. Measure RPS, p50/p95/p99, errors, CPU/RAM, DB pool, crypto cost.
2. PUT acceptance across independent appIds: 202 latency, outbox transaction throughput, queue lag, rejection/backpressure.
3. End-to-end PUT completion: track operation IDs to terminal, committed PUT/s, acceptance-to-commit p50/p95/p99, callback latency, failure rate, retry backlog.
4. Hot app contention: hundreds of competing expectedVersion PUTs; verify one winner per version, deterministic conflicts and no duplicate versions.
5. Mixed read/write at 95/5 and 80/20; varied JSON sizes and client counts.
6. Bursts 10x baseline; controlled 429/503, bounded resource use, zero loss of acknowledged operations.
7. Soak 1–4 hours on test host; detect memory leaks, connection exhaustion, queue growth, latency drift and retained idempotency overhead.
8. Chaos under load: API replica kill, worker kill, RabbitMQ outage, DB outage, key-rotation restart, callback endpoint 3xx/4xx/5xx/timeout, S3 outage. Verify eventual recovery and durable status.
9. Horizontal scale comparisons 1 vs 2+ API and worker replicas; report bottlenecks, not invented linear scaling claims.

**Benchmark reporting:** record CPU, RAM, disk, network, Docker/DB/RabbitMQ versions, dataset cardinality, scripts, duration, target and achieved VUs/RPS, p50/p95/p99, errors, successful commits, conflicts, backlog, and raw k6 JSON summary. Do not claim an arbitrary SLA; propose measurable targets based on actual hardware. Nonnegotiable correctness gates: zero cross-client leaks, zero successful unauthorized access, zero lost accepted operations in fault tests, zero duplicate commits per idempotent operation, zero plaintext secrets in DB/broker/logs, and all tests green.

### 9.6 Security and quality gates

Run `composer audit`, static analysis at strictest practical level, lint/format checks, SAST, dependency and container scans, secret scanning, OpenAPI validation, migration-up/down tests, fuzz/property tests for JSON Pointer/merge, and TLS/SSRF abuse tests. Never silence a failing test or relax security assertions merely to pass CI. Critical/high findings require remediation or explicit documented owner acceptance.

## 10. Repository layout

```text
project-ccs/
  AGENTS.md
  PROJECT_CCS_AGENT_SPEC.md
  README.md
  composer.json
  phpunit.xml
  compose.yaml
  compose.test.yaml
  compose.load.yaml
  .env.example
  Makefile
  openapi/ccs.yaml
  docs/architecture.md
  docs/threat-model.md
  docs/operations.md
  docs/backup-restore.md
  docs/decisions/
  src/Api/
  src/Auth/
  src/Configuration/
  src/Crypto/
  src/Persistence/
  src/Messaging/
  src/Notifications/
  src/Operations/
  src/Workers/
  src/Cli/
  database/migrations/
  tests/Unit/
  tests/Integration/
  tests/Security/
  tests/Concurrency/
  tests/Recovery/
  tests/load/
  docker/
  scripts/
  .github/workflows/
```

## 11. Agent execution order and proof-of-work

1. Read this entire spec and `AGENTS.md`; produce a requirement traceability matrix mapping each numbered requirement to code and tests. **Do not reopen settled architecture decisions.**
2. Write concise ADRs for implementation details not explicitly fixed here (HTTP framework, schema FK implementation, HMAC framing, crypto wrapping format, backup tool). Choose secure, portable defaults; do not ask the owner unless there is a genuine mutually incompatible requirement.
3. Draft schema migrations, state machine, trust-boundary diagram and OpenAPI. Review internal consistency, especially first-credential one-time response, retry identity, version locks, owner preservation, and async callback delivery.
4. Implement pure resolver with exhaustive PHPUnit tests. Then PostgreSQL schema and constraints with integration tests. Then crypto/auth/JWT/credential lifecycle. Then synchronous GET. Then durable PUT/outbox/RabbitMQ workers. Then callback delivery. Then rollback/revocation. Then backups/restore/rotation.
5. After each milestone run relevant tests and fix failures. Never report unexecuted tests as passing. Use human review checkpoints for security-sensitive changes; retain oversight of agent-generated code.
6. Run full unit/integration/security/concurrency/recovery suites and stress/soak tests on isolated stack. Capture machine-readable reports and exact commands, exit codes, test counts, measured latencies and throughput. Identify unresolved findings honestly.
7. Deliver deployment docs, fake sample config, token/callback verification examples, incident recovery procedures, key backup, monitoring and CI.

**Final acceptance report format:** requirement coverage; implementation inventory; exact executed commands and pass/fail counts; security findings; benchmark hardware and results; restore-test evidence; known limitations; production-readiness verdict with justification. No unsupported claims.

## 12. Implementation clarifications (defaults, not new questions)

- **`last_update` and immutable snapshots:** use numeric version for optimistic concurrency and `last_update` for row modification time; `configuration_versions.committed_at` is authoritative immutable commit time surfaced as GET `lastUpdate` for that version. This prevents maintenance updates from changing a historical version's apparent commit time.
- **Owner identity in `clientIds`:** `ownerId` is the owner identity and must not be treated as a client overlay. If a key exactly matches the owner's UUID string, drop it on ingestion. A separate owner `clientId` is not required.
- **Revoked configuration:** keep stored template and client rows intact; effective client registry is `{}` for authorization. Owners retain administrative and historical access, but ordinary client GETs fail rather than returning a base document.
- **Credential rotation overlap:** overlapping credentials remain valid only within explicit configured window and subject to individual client/config revocation. Initial owner credential is never reissued from server.
- **Initial retry:** idempotency key + original credential authenticate a restricted retry of the failed pending registration. Preserve `appId`, `ownerId`, `operationId`; update operation attempt state, not immutable logical identity. The initial response is the only time the permanent owner secret is displayed.
- **Callbacks:** if callback endpoint is unreachable, keep retrying within configured window, then mark undelivered; operation status stays final and correct. 3xx never followed.
- **History and backups:** indefinite in-database configuration and idempotency history; finite configurable **backup** retention. Distinct policies.
- **GET transport:** POST to logical `get` endpoint allows path arrays in body and avoids ambiguous URL encoding. Document that GET is the logical operation name; HTTP method choice is deliberate.
- **Security-sensitive unavoidable nuance:** initial registration is unauthenticated, so apply admission controls (rate limiting, quotas, abuse protection) and prevent unbounded resource consumption; do not require an unagreed external identity provider or registration credential.
