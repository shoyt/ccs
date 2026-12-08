# Reproduce the release hardening checks

Use a fresh checkout and disposable Docker project. Keep raw reports, fixture credentials and signing material outside Git. The qualification workflow builds the candidate, runs maximum-level PHPStan and measures coverage. Local instructions below use the same test entry points. A failing threshold returns a nonzero exit and leaves the report available for review.

## Coverage and mutation tests

Build the candidate and the test-only Xdebug derivative. The second image uses the same production PHP files. Its additional Zend extension is pinned by the SHA-256 of the Xdebug 3.6.0alpha1 source distribution. PHP 8.6 is supported in the 3.6 series. [Compatibility matrix](https://xdebug.org/docs/compat)

```powershell
docker build --target extensions -f docker/Dockerfile -t ccs-coverage-compiler:local .
docker build -f docker/Dockerfile -t ccs-hardening-q:review .
docker build -f tests/coverage/Dockerfile -t ccs-coverage-q:review tests/coverage
$project = 'ccs-test-' + [guid]::NewGuid().ToString('N')
$output = [IO.Directory]::CreateDirectory((Join-Path $PWD ('.local/' + $project))).FullName
$env:CCS_RELEASE_IMAGE = 'ccs-coverage-q:review'
$env:CCS_TEST_PASSWORD = [guid]::NewGuid().ToString('N')
$stack = @('compose','-p',$project,'--profile','tests','-f','compose.test.yaml','-f','compose.release-test.yaml')
try {
    docker @stack run --rm -T -v ("${output}:/app/docs/test-results") tests sh tests/coverage/run.sh /app/docs/test-results/measurement --collect
    if ($LASTEXITCODE) { throw 'Coverage collection failed.' }
    $env:CCS_RELEASE_IMAGE = 'ccs-hardening-q:review'
    docker @stack run --rm -T -v ("${output}:/app/docs/test-results") tests php tests/run.php
    if ($LASTEXITCODE) { throw 'Candidate regression suite failed.' }
} finally {
    docker @stack down --volumes
}
powershell -NoProfile -ExecutionPolicy RemoteSigned -File tests/coverage/system.ps1 -Image ccs-coverage-q:review -Measurement (Join-Path $output 'measurement')
```

The collector compiles each production PHP file without executing its entry point. Instrumented callers and subprocesses record which executable lines and Xdebug basic blocks ran. A separate decision-edge count records which exits were taken at branches with multiple destinations.

Format 2 identifies a block by its position among the blocks of its function. PHP can assign different opcode offsets to the same block in different processes. Before combining hits, the reporter compares both the source hash and a fingerprint of the complete graph against the inventory. The fingerprint includes source lines, ordered exits, exit slots and their destinations. An incompatible receipt fails collection. A format 2 comparison requires a fresh inventory and fresh measurements for both test suites.

The bootstrap, API front controller, administrative commands and all PHP classes participate in the security boundary. The critical scope therefore includes all production PHP. The gate enforces 95% lines and 90% branches. Process termination can leave a partial measurement. The report identifies those receipts and returns a failure. Open `measurement/system-report/index.html` or inspect the per-file uncovered lines and branches in `coverage.json`.

The routine CI command runs the seven configuration mutations and the critical-boundary catalog after the control suite. Each critical mutation runs against an isolated source copy. Its control and mutant have separate JUnit files. A syntax error, exception in the runner, missing report or skipped test cannot count as a detected mutant. Inspect `summary.json` for every outcome. The catalog measures selected faults in specified tests. Additional trust and transaction boundaries require their own cases.

## Combined database and broker outage

The compound outage drill runs on the local Docker engine with disposable volumes and synthetic credentials. It selects a new project name and removes that project when the exercise finishes. Use the three single-platform images from your clean-build receipt and an unused report filename.

```powershell
$build = Get-Content -LiteralPath docs/test-results/local-build-check.json -Raw | ConvertFrom-Json
$result = Join-Path ([IO.Path]::GetTempPath()) ('ccs-outage-' + [guid]::NewGuid().ToString('N') + '.json')
.\tests\Recovery\compound-outage.ps1 -Image $build.images.app.localImage -Postgres $build.images.postgres.localImage -Rabbitmq $build.images.rabbitmq.localImage -Report $result
```

## Strict staging workload

Use the [Ubuntu qualification procedure](ubuntu-rc2.md) to install the digest-pinned candidate, supply the staging service objectives, and run the one-minute preflight followed by the full 86,400-second workload. The listener discovers the FastCGI port published by the dedicated staging project. The harness checks all seven running service images against the repeat-build receipt.

Each caller creates a synthetic application, renews its token, reads base and resolved configurations and verifies each asynchronous partial write. The driver verifies TLS 1.3, the hybrid group, the ML-DSA signature, the CA, hostname, leaf public key and CRL. It refuses HTTP, redirects and proxy fallback. The collector samples container resources, disk I/O, database size, connections and queue backlog and reconciles accepted writes with committed versions. A separate exercise must cover interruption and recovery under sustained traffic. The operator reviews trends, saturation and agreed resource limits before signing any result.

## Stable release evidence

A stable version requires thirteen named reports. Their exact names and typed criteria are defined in `src/Recovery/ReleaseQualification.php`. The build, schema migration, signing, recovery and operator evidence must apply to the source and image digests in `metadata.json`. Keep raw supporting files under `reports/<gate>/`. Each `reports/<gate>.json` contains `gate`, `status`, `sourceCommit`, `images`, `metrics` and an `evidence` map of filename to SHA-512 digest. Each report is limited to 1 MiB. Supporting logs may be larger. Store them under custodian access controls.

```sh
php scripts/qualify-release.php metadata.json reports bundle/qualification.json
```

Review the reports and their underlying artifacts in the protected build environment. A matching hash establishes artifact identity. The custodian must also establish who produced the evidence and validate the conclusions. Make the reviewed reports available read-only to the offline signing command through `CCS_QUALIFICATION_REPORTS`. Stable signing verifies the report hashes, supporting artifacts, source and image identities and numerical thresholds. Recipients verify the signed qualification manifest and the independently enrolled release checkpoint before installing. The protocol for protected inputs and credentials is described in [key custody](../key-custody.md).

## Independent recovery and review

Use a separate host, external escrow and independently retained archive checksums. Fence the source deployment and verify the latest checkpoint before starting the recovery timer. Recover the signed archive and recipient key through their respective custodians. Restore PostgreSQL and the encrypted key ring to an empty isolated target, then verify the fresh wrapping generation and retired historical counters before enabling workers.

Exercise an authorized read, a revoked credential rejection, a versioned write and asynchronous completion on the recovery host. Compare restored versions, pending operations, audit history and revocation state to the last externally recorded source checkpoint. Record the age of the last recoverable write and the time to a fully functional restored service. A complete DR receipt needs both measurements, the predeclared objectives and the fencing evidence. [Recovery runbook](../backup-restore.md)

Supply the exact candidate hashes, threat model, trust inventory, ADRs and reproducible results to the independent reviewer. Retain the signed review and disposition of each finding outside the ordinary build workflow. [Threat model](../threat-model.md)
