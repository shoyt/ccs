# External decisions and access

The staging operator completed OA-01 on December 25 and OA-04 on December 26. Both warm promotions finished. [Two-host promotion results](../qualification/rc8/recovery.md)

## OA-02 · Establish production custody and delivery routing

**Why**: Only the deployment owner can designate real recovery custodians, administrative receivers and subscriber routing, trusted signers, service identities and enabled fleet endpoints.

**Completed**: CCS supports a separate signed administrative receiver, certificate-only service identities, encrypted and signed backups, independent checkpoints and stale-state refusal. Disposable endpoints exercised notice delivery.

**Action and access**: For the intended site, designate a custodian, protect separate copies of recipient material and trust checkpoints, provision service certificates, and provision a separately controlled HTTPS notice endpoint and HMAC key if enabling recovery notices. Size and verify off-host durability against the declared RPO. Enroll the intended subscriber routes and alert recipients. Exercise recovery using the actual site custody process before production use.

**Evidence and verification**: Signed custody records, verified service mappings and rotation, confirmed recipient delivery, receiver deduplication, off-host freshness monitoring and measured retrieval. Inspect sanitized receipts without publishing secret files.

**Gates and parallel work**: Fleet transport, custody and production readiness. Synthetic qualification can proceed.

## OA-03 · Protected release approval and external review

For the current candidate, supply the independent review of critical mutation catalog scope and survivors, the protected builder attestation and the independent implementation and provider review with findings dispositions. Include production fleet evidence from OA-02. The nine prepared reports and the four pending gates are listed by image digest in the [current gate index](../qualification/rc8/post-soak-gates.json).

**Why**: Protected builder policy, organization-level repository settings, signing authority and independent professional judgment belong to the owners of those systems.

**Completed**: Repository release verification binds the exact source, images, evidence and gate reports. The reviewer can reproduce local tests from the recorded master revision.

**Action and access**: GitHub reported `protected: false` on master on December 26. In Settings → Rules → Rulesets, review the default branch target and enforce the approved status checks and push restrictions consistent with the direct-to-master workflow. Supply the active rule and protected builder attestation to the release signer. An authorized repository administrator verifies the effective protections and builder identity. The designated signer compares the private handoff manifest with the committed SHA-512 and verifies the backup signer pin through the custody channel. Sign the final release manifest only once all mandatory reports pass. Return the public receipt and certificate fingerprint through the established channel. The owner's decision to forego OSTIF stands. A stable release still requires an independent reviewer under the current stable contract, or a separately documented owner change to that contract. No new outreach is requested.

**Evidence and verification**: Protected build attestation, signed release with independently enrolled pin, and applicable review disposition. Verify the manifest with the existing release verifier and compare the immutable digests.

**Gates and parallel work**: Stable provenance, independent review and production authorization. An internally tested release candidate can proceed without a stable designation.
