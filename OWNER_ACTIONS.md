# External decisions and access

The staging operator completed OA-01 on 25 December 2026. [Two-host promotion results](docs/qualification/rc8/recovery.md)

## OA-02 · Establish production custody and delivery routing

**Why**: Only the deployment owner can designate real recovery custodians, administrative receivers and subscriber routing, trusted signers, service identities and enabled fleet endpoints.

**Completed**: CCS supports a separate signed administrative receiver, certificate-only service identities, encrypted and signed backups, independent checkpoints and stale-state refusal. Disposable endpoints exercised notice delivery.

**Action and access**: For the intended site, designate a custodian, protect separate copies of recipient material and trust checkpoints, provision service certificates, and provision a separately controlled HTTPS notice endpoint and HMAC key if enabling recovery notices. Size and verify off-host durability against the declared RPO. Enroll the intended subscriber routes and alert recipients. Exercise recovery using the actual site custody process before production use.

**Evidence and verification**: Signed custody records, verified service mappings and rotation, confirmed recipient delivery, receiver deduplication, off-host freshness monitoring and measured retrieval. Inspect sanitized receipts without publishing secret files.

**Gates and parallel work**: Fleet transport, custody and production readiness. Synthetic qualification can proceed.

## OA-03 · Protected release approval and external review

**Why**: Protected builder policy, organization-level repository settings, signing authority and independent professional judgment belong to the owners of those systems.

**Completed**: Repository release verification binds the exact source, images, evidence and gate reports. The reviewer can reproduce local tests from the recorded master revision.

**Action and access**: GitHub reported `protected: false` on master on December 26. In Settings → Rules → Rulesets, review the default branch target and enforce the approved status checks and push restrictions consistent with the direct-to-master workflow. Supply the active rule and protected builder attestation to the release signer. An authorized repository administrator verifies the effective protections and builder identity. The designated signer compares the private handoff manifest with the committed SHA-512 and verifies the backup signer pin through the custody channel. Sign the final release manifest only once all mandatory reports pass. Return the public receipt and certificate fingerprint through the established channel. The owner's decision to forego OSTIF stands. A stable release still requires an independent reviewer under the current stable contract, or a separately documented owner change to that contract. No new outreach is requested.

**Evidence and verification**: Protected build attestation, signed release with independently enrolled pin, and applicable review disposition. Verify the manifest with the existing release verifier and compare the immutable digests.

**Gates and parallel work**: Stable provenance, independent review and production authorization. An internally tested release candidate can proceed without a stable designation.

## OA-04 · Authorize the refreshed staging drill on Calare

The December 25 drill used the December 24 manifests. An ordinary SSH session can stage and observe the new drill. Calare requires an interactive sudo authentication to create its isolated Docker target. The staging operator runs the supplied command once in a terminal on Calare. The observer measures the two bounds and collects receiver, credential and backup receipts. Check the target log and compare the measured image digests with the [refresh record](docs/qualification/rc8/refresh.md). This blocks refreshed off-host qualification and the final soak. Repository and hosted checks can proceed.
