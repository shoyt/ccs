# Local notifier candidate verification

The local Linux/amd64 candidate passed 115 PHPUnit tests with 2,586 assertions. The coverage gate failed. These measurements apply to application image `sha256:979cdd825177db00fd8c5e07c5043366f426b73c0704acbad67531e1364e9480`. The working tree contained changes. The image digest, per-file production hashes and test input hashes identify the measured subject. [Comparison](comparison.json) · [Regression receipt](regression.json) · [Input and evidence hashes](inputs.sha256)

## Before and after

Both suites ran against the same packaged production PHP, in separate local Docker projects. Both used the corrected collector and included the system and recovery exercises. All 43 production PHP files count toward the security-critical thresholds. The revised suite also ran on the original application image without Xdebug and returned the same test and assertion counts.

| Measurement | Original tests | Revised tests | Qualification threshold |
| --- | ---: | ---: | ---: |
| PHPUnit tests / assertions | 92 / 2,429 | 115 / 2,586 | Zero failures, errors or skipped tests |
| Executable lines | 2,215 / 2,437 (90.89%) | 2,261 / 2,439 (92.70%) | 95% |
| Basic blocks | 2,785 / 3,198 (87.09%) | 2,839 / 3,198 (88.77%) | 90% |
| Decision edges | 2,068 / 2,779 (74.42%) | 2,137 / 2,779 (76.90%) | 90% |
| Interrupted coverage receipts | 1 | 1 | 0 |

The revised run observed one additional executable line in the backup command and one in the key store. Every production source and control-flow graph fingerprint matched between the two runs.

The callback crash test kills the delivery process after the receiver accepts its event. Both runs verified redelivery, the stable event identifier and eventual durable completion. The killed PHP process cannot write its shutdown receipt, so the recorded coverage is a lower bound. The ordinary receiver now shuts down through its parent control pipe. [Per-file coverage](coverage.html) · [Uncovered lines and exits](coverage.json)

## Behavior verified

- A scripted loopback STOMP peer checks the acknowledgement identifier and the order of work, dead-letter confirmation and acknowledgement. Interrupted work, incomplete frames and missing confirmations leave the message unacknowledged.
- Successful legacy credential authentication upgrades its hash. A rejected login leaves the stored hash intact. Invalid registration recovery requests preserve the credential generation and receipt count.
- A partial write that exceeds the document limit only after merging and a revert to an unavailable version both leave the stored snapshot intact. A real PostgreSQL row-lock timeout during client replacement rolls back the tentative client and keeps the outbox entry. After the lock is released, redelivery commits one version and issues one credential result.
- The signing-key rotation test verifies that a retained verifier accepts an existing token. After its retirement deadline, reopening the key store prunes the old verifier and continues to accept the active signer's token.
- The archive reader rejects incomplete and out-of-bounds frames. The stable release signer requires reviewed reports and binds the qualification document to a signed bundle. The test uses temporary keys and synthetic evidence.
- The backup command burns an allocated sequence and discards the private staging directory after failing to capture keys. Retention preserves the newest complete archive and ignores unrelated directories and symlinks. Restore rejects an occupied key directory and conflicting recovery modes.
- The local signed object-store restore decrypted four versions, replayed two operations, verified a deferred operation, and completed an authorized write. The fixture recovered from a storage interruption and retired the old wrapping budgets. Independent infrastructure, custodian key recovery and deployment-wide RPO/RTO remain separate release gates. [Restore receipt](restore.json)
- PHPStan 2.1.32 reported zero diagnostics at maximum level on the packaged production entry points. Twelve critical mutations and seven configuration mutations were detected. This score covers the selected catalogs. [Critical cases and controls](mutations.json)
- The packaged PHP and OpenSSL implementations verified ML-DSA-65 signatures in both directions. The RFC 9964 JWS vector passed and the verifier rejected changed input and signature bytes. An isolated TLS provider exercise verified the hybrid key exchange, ML-DSA-65 peer authentication and rejection of the wrong hostname and classical-only offers.

## Reproduction and open work

Follow the [coverage and mutation procedure](../reproduce-hardening.md) with PHP 8.6.0, PHPUnit 12.5.1, the specified candidate and its Xdebug 3.6.0alpha1 derivative. Supply the approved MinIO binary through the system runner's `-MinioBinary` parameter to exercise object storage. Run the original and revised suites in fresh, separate test databases. Machine-readable coverage includes the source and graph fingerprints for each file.

Coverage format 1 merged raw opcode offsets. Multiple layouts for one function could inflate denominators and split hits. Format 2 checks each file's complete graph before merging counters, including source lines and outgoing edges. Both cohorts above matched on every file. Historical reports retain their original values.

The largest remaining decision-edge gaps are in operation processing (71), the backup command (56), and signed bundles (51). The strict Ubuntu workload, independent disaster recovery, transport and custody evidence, protected release provenance, and independent review remain tracked in the [qualification register](../hardening-matrix.md).
