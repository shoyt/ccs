# Runtime and storage decisions

CCS uses PHP's native extensions and PostgreSQL transactions. Docker pins the PHP build and runtime images by digest. The operator's existing proxy fronts PHP-FPM. The local development profile exposes PHP's development HTTP server on loopback.

The application keeps separate PostgreSQL owner, client, version, credential, operation, delivery and audit records. The current-version foreign key covers configuration identity, version and historical row identity together. A locked configuration row serializes each commit. Status, registry, snapshot and outbox changes share the transaction.

RabbitMQ's bundled STOMP plugin carries UUID references. The dispatcher waits for a persistent send receipt. A consumer explicitly acknowledges a message after the corresponding database commit. The outbox retains references until completion, allowing re-publication if the broker loses its state. Processing failures can enter the durable dead-letter table after bounded retries.

Uploads to S3 use the signing support bundled with PHP's cURL extension. The backup writer publishes the completion manifest last. A verifier on an internal Docker network restores to a newly generated database. Archived data includes an encrypted recoverable copy of the external key ring. The private ML-KEM recovery recipient stays separately protected.
