# Hardening verification after the evaluation snapshot

The GitHub evaluation download is the single-commit snapshot `6bd9c91b989c722acc522cf1c26a32aac90b7d3a`. This later local working tree changes JWT and JSON validation, moves subscription destination checks outside write transactions, and adds reproducible image checks and an exact-image staging installer. Production deployment is deferred.

## Tested images

| Linux/amd64 service | Single-platform manifest SHA-256 |
| --- | --- |
| CCS | `1a06ff0d1271d370b8da9c0be4f259c927b43deb4cff234b9688aefea7bcaa5a` |
| PostgreSQL | `8331cc60d461af277dc465b8cabe955fc059fed4866bc8d3873102172207dce0` |
| RabbitMQ | `42e14221ceee0f071e31bb1341e1b0d45259e0707a66475f64b6d12443b15582` |

The 48 packaged runtime files matched the source checkout. The SHA-256 of the sorted runtime file manifest was `a82f52e515afcf00b8cd8062a85b25ce4ce0a5c060983af6257e75bc559d3036`. The build receipt records package graph digests and local image names. Compute the manifest over the files in `bin`, `database`, `public`, `src`, `bootstrap.php` and `composer.json` using the line format specified by the preceding candidate receipt. [Build receipt](test-results/hardening-build.json)

## Results and limits

| Gate | Result |
| --- | --- |
| JWT | The packaged suite checked supported signed tokens, key selection and rotation, time boundaries, malformed encodings, signatures, unsupported headers, duplicate names, invalid identities and result scope. Failures return the generic authorization error. The guarantee assumes the CCS signing keys remain protected. |
| HTTP and JSON | The HTTP fixture exercised the front controller with case-varied `application/json`, parameters, wrong media type, duplicate and escape-equivalent names, excessive nesting and body size. Existing null, array, large number and bearer-scheme behavior passed. Duplicate and wrong media type requests returned 400 and 415 respectively. |
| Write concurrency | An independently connected writer acquired both the operation and configuration locks while the first worker was validating a subscription. The winning version committed and the stale worker returned a conflict. A second test failed and retried a registration while a previous validator was still running. The earlier result could not finalize the new attempt. Delivery-side destination checks and receiver deduplication still apply. |
| Packaged regression and analysis | PHP 8.6.0 and PHPUnit 12.5.1 passed 55 tests with 1,749 assertions and zero errors, failures or skips. PHPStan 2.1.32 passed at the configured level 5. This verification covers the selected fixes. The broader strict-analysis and independent review work remains open. |
| Build comparison | Two original Dockerfile builds from the same checkout disagreed at two layer positions. A file comparison identified APK's time-stamped installation log. The revised Dockerfiles remove build-time log contents in the layer that creates them. The release gate compares fixed-time platform manifests and package identity checksums, including compiler inputs. Both clean builds matched for all three images. Each refresh still relies on upstream repository availability. Keep the tested image TAR and verify its checksum before use. |
| Scans and installation | Offline Trivy scans of all three exported images reported zero OS-package findings and zero secret findings. A disposable Windows installation and rerun checked eight application services, both database containers and the broker against the receipt. The seven protected files and existing version survived. Removing a required secret stopped startup. The transfer archive contained all three exact manifests and reloaded successfully on the qualification host. A separate staging host and its TLS chain remain to be verified. |

An independent source-directory copy repeated the full build gate on the same Linux/amd64 Docker engine. All six resulting manifests matched the first run, yielding four matching clean builds per service. The two directories shared the engine, clock epoch and reviewed package set. Separate-host rebuild verification remains an external check.

The negative installer test changed one manifest in a copy of the receipt. Installation refused that receipt before creating any project containers, networks or volumes. The exported three-image transfer TAR was 259,125,760 bytes with SHA-256 `80128c0fd88311d37307a4c704aa32f45885437f012e82dcaf716024e2ee56f6`.

The worker commit/acknowledgment boundary, broker loss and database restart checks passed. Local and isolated MinIO restores both reauthenticated the owner and client, rejected revoked access, replayed two operations and preserved a deferred operation. The MinIO fixture resumed the same archive after its storage outage. The timed isolated verifications took 2.249 and 4.026 seconds respectively. These durations cover a small synthetic dataset.

All 21 short performance profiles passed their correctness checks, including the duplicate-submission race, the 16-profile load matrix and the four replica comparisons. In the shared-host matrix, 100 callers reading 1 MiB configurations saw 6.10-second HTTP p95. A follow-up alternated the previous API image and this revision on the same data services for three runs each. The previous image ranged from 5.21 to 8.36 seconds, and this revision ranged from 5.14 to 6.16 seconds. That spread makes a precise regression estimate unreliable. Test your target payload sizes and latency limits on staging.

The one-hour soak on the CCS manifest listed above ran for 3,600.942 seconds. Two callers completed 23,385 iterations of the 10 KiB mixed workload. All 51,110 checks passed with zero HTTP failures. PostgreSQL accounted for one bootstrap and all 1,140 accepted writes. Of those writes, 1,119 committed and 21 returned expected version conflicts. The outbox drained, all operation audit records had correlation IDs and all five application services stayed up. HTTP p95 was 85.92 ms. Time from submission to observed commit was 347.80 ms at p95. The machine-readable [verification record](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/hardening-verification.json) identifies the images, report hashes, runtime and other gates. The [sanitized workload aggregates](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/hardening-mixed-soak.json) preserve the measured distribution.

## Reproduce the increment

1. From a disposable checkout run `powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File scripts/verify-build.ps1`. Use Docker Desktop with the containerd image store and Linux/amd64. The script uses fresh local tags and compares two uncached builds for each platform manifest. Its default output is `docs/test-results/local-build-check.json`.
2. Set `CCS_RELEASE_IMAGE` to the CCS image identified in the build receipt. Use `deploy/compose.test.yaml` and `deploy/compose.release-test.yaml` with a unique test project, a synthetic database password and the approved PHPUnit PHAR. The [existing test instructions](requirements.md) describe the full suite. Run `tests/System/http-contract.php` against the disposable API with the tests directory mounted separately.
3. In a clean temporary checkout run `tests/System/installer.ps1 -VerifiedBuild docs/test-results/hardening-build.json`. It creates fresh mounts and volumes and removes them after verification. Use the local package scan and [soak procedure](release-qualification.md#exact-image-soak-on-windows) with the new image references. Scan each exported image against a current Trivy database before release.
4. Follow the [staging setup](staging.md) to verify DNS, certificate and hybrid TLS, trusted proxy parameters, alert delivery and off-host recovery. Production sign-off still requires human review of authentication and key custody, operating targets for traffic, recovery point and recovery time, and the staging results.
