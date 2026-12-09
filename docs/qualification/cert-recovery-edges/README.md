# PostgreSQL 18.7 certificate-only recovery and decision-edge qualification

At this checkpoint the frozen CCS application and its Xdebug derivative both passed the certificate-only recovery drill and decision-edge coverage was below 90%. A subsequent run on the same images exercised additional dependency failures and passed the threshold. [Subsequent qualification results](../rc4-edge-completion/README.md)

## Certificate-only recovery

Each run created two disposable PostgreSQL clusters, used their mapped certificate identities, and verified the signed backup downloaded from local MinIO. Four additional archives were independently enrolled in the fixture checkpoint store. Each carried a different damaged database record.

| Archive contents | Result |
| --- | --- |
| Pending operation with a JSON null envelope | Verification failed. |
| Authenticated pending payload that could not complete replay | Verification failed. |
| Pending operation with its payload row missing | Verification failed. |
| Historical version with a JSON null envelope | Verification failed. |

The tests checked the verifier's failure status, empty standard output, unchanged checkpoint bytes, and cleanup of both the scratch database and restored key directory. The original checkpoint then verified again. The healthy recovery decrypted two historical versions, replayed one operation, preserved a deferred operation, and verified a new authorized write. The restored client was refused base configuration reads, another client’s configuration and credential revocation. Its own configuration remained readable. The release image's 200-read sample measured p95 of 130.99 ms through the service and database on the local host. The staging workload measures the deployed TLS proxy and PHP-FPM path. [Checks and image digests](profile.json) · [Restore fixture](../../../tests/Recovery/restored-access.php) · [Installation and certificate reproduction](../pg-cert-login/README.md)

## Measured coverage

| Metric | Covered | Applicable | Result | Required |
| --- | ---: | ---: | ---: | ---: |
| Executable lines | 2,466 | 2,525 | 97.66% | 95% |
| Basic blocks | 3,140 | 3,328 | 94.35% | 90% |
| Decision edges | 2,559 | 2,897 | 88.33% | 90% |

Both images passed 188 tests with 3,195 assertions. The fresh run observed 2,559 decision edges across 361 completed processes (160 from the regression and signing suites, 103 system, 7 broker and 91 PostgreSQL certificate-profile receipts). The cumulative report combines those with 663 previously verified receipts for the same source and graph. It adds 42 hits to the previous 2,517. The gate requires 2,608. [Regression results and receipt counts](regression.json) · [Fresh measurement](fresh-coverage.json) · [Cumulative measurement](coverage.json) · [Previous candidate measurement](../cert-edge-review/README.md)

The callback fixtures verified that superseding a claim prevented the old notifier from sending, an untrusted local TLS certificate left delivery pending, and restoring trust allowed the pending delivery to succeed. A client could rotate its own callback key and was refused rotation for another recipient. The installer tests verified rejection of the retired administrator password and required the mounted replacement credential to resume.

## Why the remaining exits differ

The instruction inventory identifies each uncovered exit by production file, function, block, exit slot, target and end opcode. The following counts describe the observed graph with the packaged PHP 8.6.0 VM, Xdebug 3.6.0alpha1 and native dependencies.

| Uncovered exits | Count | Behavior on this profile |
| --- | ---: | --- |
| Namespace fallback, `JMP_FRAMELESS` | 132 | The VM selects the global built-in because the packaged namespace defines no replacement function. |
| Array iteration setup, `FE_RESET_R` | 60 | Both empty and populated arrays advance to the fetch instruction. That instruction handles the end of iteration. |
| Finally entry, `FAST_CALL` | 21 | The VM jumps to the cleanup handler. A subsequent `FAST_RET` performs the return. |
| External exception target, `CATCH` | 19 | The driver marks an edge by matching its target to a subsequent opcode in the function. Propagating an exception yields no opcode at the external sentinel. |
| String switch jump table, `SWITCH_STRING` | 7 | Xdebug's coverage handler advances to the comparison chain. Each arm and the default can execute through that chain. |

The separate probe ran all five switch cases plus its default, handled the matching exception and observed a different exception propagate. The raw hit flags show zero for the switch table destinations and for the catch sentinel. The probe also covers empty and populated arrays, normal and exceptional cleanup, and a built-in function. Its counters are separate from production measurement. [Probe source](../../../tests/coverage/driver-probe.php) · [Raw observations and flags](driver-probe.json)

The review attributes another 56 exits to native dependency guarantees or earlier application checks. Each row states its assumption. For example, the isolated restore has already validated its database name, and a successful sodium secretstream initialization returns two strings. With those 56 assumptions and the 239 VM/driver exits above, covering all other exits would yield at most **2,602 of 2,897 (89.82%)**. This is a conditional bound for this profile. A dependency fault fixture can invalidate a native-result assumption. The release report counts every exit, including the 43 with no reachability conclusion. [All uncovered instructions and review notes](uncovered-instructions.csv)

## Reproduction

Use the recorded image identities, fixture hashes and qualification procedure. The coverage reporter validates the digest of every production file and the topology of each function before merging process receipts. Its exit code is 1 when it has written a valid report below threshold. [Procedure](../reproduce-hardening.md) · [Fixture hashes](fixture-inputs.sha256)

For the driver calibration, run the following inside the coverage image with the checkout's tests mounted at `/app/tests`.

```sh
php -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.optimization_level=0 tests/coverage/driver-probe.php
```

The VM handlers are in `Zend/zend_vm_def.h` in the image's `/usr/src/php.tar.xz` (SHA-256 `5f84beaa3d763aee1e4feed99bf54ec692c383b322e25626807b589238c3a087`). The driver's switch handler and branch marker are in `src/coverage/code_coverage.c` and `src/coverage/branch_info.c` of the pinned Xdebug source archive (SHA-256 `5f464dfbba2f2aec384f9a10cb42cbfb2b3c07274b70491c46080b707271fcde`).
