# Reproduce the release hardening checks

Use the checkout for the release you are reproducing and a disposable Docker project. Superseded coverage, load and inventory reports are available in the [archived evidence tree](https://github.com/shoyt/ccs/tree/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs). Keep generated run output under the ignored docs/test-results directory and link the reviewed totals and workflow run from the current candidate record. Keep raw reports, fixture credentials and signing material outside Git. The qualification workflow builds the candidate, runs maximum-level PHPStan and measures coverage. Local instructions below use the same test entry points. A failing threshold returns a nonzero exit and leaves the report available for review.

## Coverage and mutation tests

For 1.0.0-rc.4, select the pinned application and coverage images and use the qualification checkout containing the measured fixtures. Run the commands below with those image names. Keep the inventory and process receipts under the same measurement directory for the final system report. [Image digests](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/cert-recovery-edges/profile.json) · [Measured results and fixture hashes](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/rc4-edge-completion/README.md)

Build the candidate and the test-only Xdebug derivative. The second image uses the same production PHP files. Its additional Zend extension is pinned by the SHA-256 of the Xdebug 3.6.0alpha1 source distribution. PHP 8.6 is supported in the 3.6 series. [Compatibility matrix](https://xdebug.org/docs/compat)

For comparison with the local rc.3 results, select the application and test derivative identified in the evidence manifest. The commands below use Windows PowerShell, Docker Desktop, the existing local service images, and the disposable PostgreSQL 18 image prepared by `scripts/build-postgres18.ps1`. Place the approved PHPUnit 12.5.1 PHAR and MinIO fixture executable in the temporary directory under the names shown below. The test runners verify both file digests. [Measured images and fixture hashes](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/post-rc3-coverage/evidence.json)

```powershell
docker build --target extensions -f docker/Dockerfile -t ccs-coverage-compiler:local .
docker build -f docker/Dockerfile -t ccs-hardening-q:review .
docker build -f tests/coverage/Dockerfile -t ccs-coverage-q:review tests/coverage
$phar = (Resolve-Path (Join-Path $env:TEMP 'ccs-phpunit-12.5.1.phar')).Path
$minio = (Resolve-Path (Join-Path $env:TEMP 'ccs-test-minio-20250907')).Path
$instrumented = 'ccs-coverage-q:review'
foreach ($image in 'ccs-hardening-q:review',$instrumented) {
    $project = 'ccs-test-' + [guid]::NewGuid().ToString('N')
    $output = [IO.Directory]::CreateDirectory((Join-Path $PWD ('.local/' + $project))).FullName
    $env:CCS_RELEASE_IMAGE = $image
    $env:CCS_TEST_PASSWORD = [guid]::NewGuid().ToString('N')
    $stack = @('compose','--project-directory','.','-p',$project,'--profile','tests','-f','deploy/compose.test.yaml','-f','deploy/compose.release-test.yaml','-f','tests/System/pg18-tests.compose.yaml')
    $command = @('php','tests/run.php')
    if ($image -eq $instrumented) {
        $command = @('sh','tests/coverage/run.sh','/app/docs/test-results/measurement','--collect')
        $measurement = Join-Path $output 'measurement'
    }
    try {
        docker @stack run --rm -T --pull never -v "${phar}:/tmp/phpunit-12.5.1.phar:ro" -v "${output}:/app/docs/test-results" tests @command
        if ($LASTEXITCODE) { throw 'Regression or collection failed.' }
    } finally {
        docker @stack down --volumes
    }
}
$receipts = Join-Path $measurement 'runs'
powershell -NoProfile -ExecutionPolicy RemoteSigned -File tests/System/pg-cert-login.ps1 -Image ccs-hardening-q:review -MinioBinary $minio -MeasureReads
if ($LASTEXITCODE) { throw 'Ordinary certificate-login exercise failed.' }
powershell -NoProfile -ExecutionPolicy RemoteSigned -File tests/System/pg-cert-login.ps1 -Image $instrumented -CoverageDirectory $receipts -MinioBinary $minio
if ($LASTEXITCODE) { throw 'Certificate-login exercise failed.' }
powershell -NoProfile -ExecutionPolicy RemoteSigned -File tests/System/service-transport.ps1 -Service rabbitmq -Image $instrumented -CoverageDirectory $receipts
if ($LASTEXITCODE) { throw 'Broker exercise failed.' }
powershell -NoProfile -ExecutionPolicy RemoteSigned -File tests/coverage/system.ps1 -Image $instrumented -Measurement $measurement -MinioBinary $minio
```

The collector compiles each production PHP file without executing its entry point. Instrumented callers and subprocesses record which executable lines and Xdebug basic blocks ran. A separate decision-edge count records which exits were taken at branches with multiple destinations.

To locate the remaining decision edges, run the following command inside the matching instrumented image with the source and tests at `/app`. The mapper verifies every recorded source digest and control-flow graph before reporting the corresponding PHP lines.

```sh
php -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.optimization_level=0 tests/coverage/locate-edges.php /path/to/coverage.json > uncovered-edges.csv
```

To identify the PHP instruction behind each exit, run both commands in the same instrumented container. The listing uses the production paths and source ranges to identify closures. Disabling timestamp validation allows OPcache to dump scripts with the reproducible build's epoch timestamps. These commands read the completed coverage report.

```sh
php -d opcache.validate_timestamps=0 -d opcache.file_update_protection=0 -d opcache.file_cache= -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.optimization_level=0 -d opcache.opt_debug_level=0x20000 tests/coverage/locate-edges.php /path/to/coverage.json >/dev/null 2>/tmp/ccs-opcodes
php -d opcache.validate_timestamps=0 -d opcache.file_update_protection=0 -d opcache.file_cache= -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.optimization_level=0 tests/coverage/locate-edges.php /path/to/coverage.json /tmp/ccs-opcodes >uncovered-instructions.csv
```

Format 2 identifies a block by its position among the blocks of its function. PHP can assign different opcode offsets to the same block in different processes. Before combining hits, the reporter compares both the source hash and a fingerprint of the complete graph against the inventory. The fingerprint includes source lines, ordered exits, exit slots and their destinations. An incompatible receipt fails collection. A format 2 comparison requires a fresh inventory and fresh measurements for both test suites.

The bootstrap, API front controller, administrative commands and all PHP classes participate in the security boundary. The critical scope therefore includes all production PHP. The gate requires 95% executable lines, 90% basic blocks and 90% decision edges. Process termination can leave a partial measurement. The report identifies those receipts and returns a failure. Open `measurement/system-report/index.html` or inspect the per-file uncovered lines and branches in `coverage.json`.

The routine CI command runs the seven configuration mutations and the critical-boundary catalog after the control suite. Each critical mutation runs against an isolated source copy. Its control and mutant have separate JUnit files. A syntax error, exception in the runner, missing report or skipped test cannot count as a detected mutant. Inspect `summary.json` for every outcome. The catalog measures selected faults in specified tests. Additional trust and transaction boundaries require their own cases.

## Combined database and broker outage

The compound outage drill runs on the local Docker engine with disposable volumes and synthetic credentials. It selects a new project name and removes that project when the exercise finishes. Use the three single-platform images from your clean-build receipt and an unused report filename.

```powershell
$build = Get-Content -LiteralPath docs/test-results/local-build-check.json -Raw | ConvertFrom-Json
$result = Join-Path ([IO.Path]::GetTempPath()) ('ccs-outage-' + [guid]::NewGuid().ToString('N') + '.json')
.\tests\Recovery\compound-outage.ps1 -Image $build.images.app.localImage -Postgres $build.images.postgres.localImage -Rabbitmq $build.images.rabbitmq.localImage -Report $result
```

## Strict staging workload

Complete candidate engineering, local qualification, recovery exercises and review before the final staging workload. Keep each earlier candidate's receipts with its original image digest. Repeat the short preflight on the final candidate under the predeclared policy before starting its 24-hour workload. Retain the final signed evidence and review the result before publication.

Run `bash tests/load/collector-finalization.sh` to verify the collector using synthetic records on a host with Bash and PHP. The test starts no containers. A failed workload still produces independent continuity and database results in `collector.json`. Preserve this file, both service snapshots, the database samples and the workload summary.

Use the [Ubuntu qualification procedure](ubuntu-rc2.md) to install the digest-pinned candidate, supply the staging service objectives, and run the one-minute preflight followed by the full 86,400-second workload. The listener discovers the FastCGI port published by the dedicated staging project. The harness checks all seven running service images against the repeat-build receipt.

Each caller creates a synthetic application, renews its token, reads base and resolved configurations and verifies each asynchronous partial write. The driver verifies TLS 1.3, the hybrid group, the ML-DSA signature, the CA, hostname, leaf public key and CRL. It refuses HTTP, redirects and proxy fallback. The collector samples container resources, disk I/O, database size, connections and queue backlog and reconciles accepted writes with committed versions. A separate exercise must cover interruption and recovery under sustained traffic. The operator reviews trends, saturation and agreed resource limits before signing any result.

## Collector and process evidence

For the final signed candidate, pass its reviewed repeat-build JSON as the fifth argument to `tests/System/apache-strict-staging.sh --soak PROJECT POLICY NEW-OUTPUT REPEAT-BUILD-RECEIPT`. The older four-argument invocation selects the historical receipt. The collector verifies the two matching manifests for each role, retains the supplied receipt and samples PostgreSQL via the API's configured service identity. Include `tests/load/database-sample.php` with the listener, collector and driver in a diagnostic kit.

Run `bash tests/load/collector-finalization.sh` for the seven synthetic collector outcomes. This uses local files and PHP. The finalizer writes `collector.json` with the caller exit code, service continuity, database reconciliation and the combined verdict. Keep that file alongside the policy, caller summary, before/after service snapshots and database samples for each actual run.

The ordinary callback termination test sends SIGKILL directly. In the instrumented callback fixture, SIGUSR1 first records the live coverage counters and then sends SIGKILL before resuming application code. Both variants check the lease, exit signal, redelivery and signature. Every unexpected interruption still leaves a pending receipt and fails the coverage gate. [Local evidence](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/qualification/pre-soak-review/README.md)

## Stable release evidence

Set the transport metric `postgres187CertificateOnly` to the boolean `true` only after the candidate passes `tests/System/pg-cert-login.ps1` on the pinned PostgreSQL 18.7 service. Include the drill log in the transport report’s hashed evidence and retain the source and image identities. The `postgres18-certificate-only` qualification job also requires SQL regression, installation, migration and fenced fallback.

A stable version requires thirteen named reports. Their exact names and typed criteria are defined in `src/Recovery/ReleaseQualification.php`. The build, schema migration, signing, recovery and operator evidence must apply to the source and image digests in `metadata.json`. Keep raw supporting files under `reports/<gate>/`. Each `reports/<gate>.json` contains `gate`, `status`, `sourceCommit`, `images`, `metrics` and an `evidence` map of filename to SHA-512 digest. Each report is limited to 1 MiB. Supporting logs may be larger. Store them under custodian access controls.

```sh
php scripts/qualify-release.php metadata.json reports bundle/qualification.json
```

Review the reports and their underlying artifacts in the protected build environment. A matching hash establishes artifact identity. The custodian must also establish who produced the evidence and validate the conclusions. Make the reviewed reports available read-only to the offline signing command through `CCS_QUALIFICATION_REPORTS`. Stable signing verifies the report hashes, supporting artifacts, source and image identities and numerical thresholds. Recipients verify the signed qualification manifest and the independently enrolled release checkpoint before installing. The protocol for protected inputs and credentials is described in [key custody](../key-custody.md).

## Independent recovery and review

Use a separate host, external escrow and independently retained archive checksums. Fence the source deployment and verify the latest checkpoint before starting the recovery timer. Recover the signed archive and recipient key through their respective custodians. Restore PostgreSQL and the encrypted key ring to an empty isolated target, then verify the fresh wrapping generation and retired historical counters before enabling workers.

Exercise an authorized read, a revoked credential rejection, a versioned write and asynchronous completion on the recovery host. Compare restored versions, pending operations, audit history and revocation state to the last externally recorded source checkpoint. Record the age of the last recoverable write and the time to a fully functional restored service. A complete DR receipt needs both measurements, the predeclared objectives and the fencing evidence. [Recovery runbook](../backup-restore.md)

Supply the exact candidate hashes, threat model, trust inventory, ADRs and reproducible results to the independent reviewer. Retain the signed review and disposition of each finding outside the ordinary build workflow. [Threat model](../threat-model.md)
