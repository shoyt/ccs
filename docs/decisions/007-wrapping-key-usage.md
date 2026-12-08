# Wrapping-key usage limits and recovery

**Approved and implemented in the local signing candidate.** The evaluation image uses a random 96-bit IV and a 128-bit GCM tag. It generates a fresh data key per envelope. The long-lived key that wraps data keys is shared across processes, and the root key wraps data keys for key-ring updates. Time-based rotation alone leaves both invocation counts unknown. V1-003 remains open. [Envelope](../../src/Crypto/Envelope.php) · [Key store](../../src/Crypto/KeyStore.php)

## Decision

Keep the envelope format. Charge every attempt to encrypt under a reusable wrapping key against a durable budget **before encryption**, including rewraps and attempts followed by a failed database transaction. A reservation that a process abandons stays spent. The limit applies collectively to all writers that possess the same key material. NIST SP 800-38D section 8.3 sets an aggregate ceiling of 2³² authenticated encryptions per key for this IV construction. The approved operating ceiling is 1,048,576. The application begins normal key rotation at approximately 90% of that limit. Independent cryptographic review remains open. [NIST SP 800-38D](https://nvlpubs.nist.gov/nistpubs/Legacy/SP/nistspecialpublication800-38d.pdf)

For application wrapping keys, use a monotonic reservation counter per key generation in PostgreSQL, separate from the caller's rollback domain. A writer commits one reservation on a separate synchronous connection before each wrap. Counters identify actual key generations across all API, worker and maintenance processes. A forked child must acquire its own reservation. If allocation has an ambiguous outcome, abandon it and reserve again before use. On exhaustion or allocator failure, encryption stops. Historical decryptions can continue.

For the filesystem root, registration of a fresh generation and every key-ring write need a crash-durable reservation under the key-store lock. The record must be on the same protected shared store for all writers. Persist and synchronize the reservation before invoking GCM. Include initial provisioning, concurrent startup, signing-key upgrades and recovery tooling. Keep one-way transitions restartable if a process dies between changing the root record and publishing the new ring.

## Restore and promotion

Treat restored counters and process reservations as stale. Fence the old deployment and invalidate all outstanding leases before promotion. Use fresh root and application wrapping keys for **every** new encryption, including the first ring write and any outbox replay in the verifier. Import historical keys as decryption-only. Install this restriction before replay or key migration. A clone bearing the old keys cannot safely start an encryption-capable worker from its restored counters. An incomplete transition leaves the target isolated.

The current verifier can migrate the signing ring and replay pending writes on an isolated copy. A network fence prevents external effects, but those local encryptions still count against a reused key. Introducing the budget therefore requires a coordinated change to verification, restoration and bootstrap. Existing installations have no historical counters. Start with new encryption keys at cutover.

## Alternatives and acceptance tests

During service startup the read-only rotation check can use the request's already authenticated PostgreSQL connection in autocommit. A caller with an open transaction gets a fresh reader so an older transaction snapshot cannot conceal committed usage. Enrollment, retirement and reservations use separate synchronous connections. The request connection is never captured by the envelope reservation callback.

- Counting committed envelopes misses crashes, failed transactions and rewraps. Counting age or versions also misses credential and operation envelopes.
- Deterministic IVs would move the same cross-replica and rollback problem into nonce allocation and require a migration of the encryption implementation. Time-based rotation can remain an additional bound.
- A separately operated key service could provide non-rollbackable counters. It adds a service and custody dependency to the supported deployment.

WrapBudgetTest exercises concurrent last-slot acquisition, abandoned reservations, worker death, root exhaustion and interrupted root publication. The recovery drill checks isolated replay with historical keys. The host-loss drill must fence every old writer and any older database primary. Operator alerting, production latency and off-host failover remain qualification gates.

For a uniformly random 96-bit IV and a maximum of 2²⁰ invocations per key, the birthday-bound probability of any IV collision for that key is at most q(q−1)/2⁹⁷, below 2⁻⁵⁷. This calculation assumes independent random draws. The durable counter limits draws across replicas. Decryption uses no reservation. Restore retires the restored generations before new encryption. [NIST SP 800-38D](https://csrc.nist.gov/pubs/sp/800/38/d/final)
