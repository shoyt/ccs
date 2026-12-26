# CCS release qualification, December 6, 2026

For current rc.8 engineering and gate status see the [candidate record](qualification/rc8/README.md). For the completed 24-hour staging soak see the [rc.6 qualification record](qualification/rc6/README.md#remaining-qualification). The results below apply to the December 6 images and source. The [hardening register](qualification/hardening-matrix.md) tracks the subsequent work.

For a 24-hour run, pass `-Hours 24` to both `tests/load/soak.ps1` and `scripts/verify-release-soak.ps1`. The default duration is one hour. The verifier checks elapsed time and recorded workload duration. The Compose harness exercises internal HTTP. Final v1 qualification also requires measured traffic through the intended strict TLS boundary, using the signed release image and agreed workload.

This record applies to the local hardening candidate built from the working tree based on `fb8c76f0cf21e8d596c611a93b65bd4429d86aaa`. Its immutable local Docker reference is `ccs-review@sha256:c86656b7fdffb5a36fa3b0b7bbd1b107a555fd03736f559ddc406eabf0689bee`. The published `1.0.0-beta.1` tag identifies the earlier December 5 build. Releasing this candidate and deploying it are separate decisions.

## Local verification

The candidate passed a 3,601.29-second soak starting at 16:42:54 UTC. Two virtual users exercised 10 KiB configurations with a 5% target write share. All 53,801 checks passed over 24,583 iterations, with zero HTTP failures or application service restarts. PostgreSQL counted the initial registration and all 1,198 accepted updates. It committed 1,178 updates, recorded 20 expected version conflicts, and finished with zero outbox rows or missing audit correlations. HTTP p95 was 72.04 ms and observed completion p95 was 284.15 ms. The earlier beta recorded 61.82 ms and 273 ms respectively. Host sharing and workload variation limit comparisons across the two runs. [Candidate receipt](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/candidate-qualification.json) · [Workload aggregates](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/candidate-mixed-soak.json) · [Database samples](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/candidate-soak-database.json) · [Resource samples](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/candidate-soak-resources.json) · [Package inventory](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/candidate-packages.json)

The 48 packaged runtime files under `bin`, `database`, `public` and `src`, plus `bootstrap.php` and `composer.json` in that inventory, matched the checkout byte for byte. Tests mounted the harness separately from the packaged application. The five long-running CCS services used the candidate digest. Docker had six CPUs and 4,018,249,728 bytes of memory. Several independent fixtures shared that host during the sustained run.

| Check | Evidence and scope |
| --- | --- |
| API and isolation | The HTTP contract exercised enrollment, lost-response recovery, replay, exact JSON numbers, partial writes with explicit nulls and whole-array replacement, authorization header casing and input limits. The separate production-profile FastCGI probe confirmed an authenticated version read, an unauthenticated 401, cache exclusion, protected metrics and request-to-audit correlation. |
| Queue and admission | Broker loss, stale leases, worker termination before commit and after commit but before acknowledgment each recovered on the candidate. Redelivery produced one committed version and one audit event for the tested write. Two independent API processes shared the authentication budget and ignored untrusted forwarding headers. The burst test submitted 30 requests. Three were accepted and committed, 24 returned 429 and three returned 503. |
| Callback finalization | A local TLS receiver recorded an event and held its response. A separate process confirmed that the notifier had no open DB transaction. In independent tests, the harness then killed the notifier or terminated its PostgreSQL connection. Both left a durable claim. Making the lease due allowed another notifier to deliver the same event ID and bytes and finalize successfully. Receivers must deduplicate that ID to avoid repeating their own side effects. |
| Backup and restoration | A local archive and a synthetic MinIO archive restored into isolated empty PostgreSQL databases. The tests authenticated owner and client, denied access after revocation, checked historical versions, exercised one-time credential results, compared the application's audit history and pending callback, closed pre-restore bootstrap recovery, and resumed pending work. The MinIO test resumed the same backup after storage became available. These small fixtures measure local verification time. Site recovery includes retrieval, fencing, reconciliation and promotion. |
| Installation and upgrades | Two clean-installer invocations produced two authenticated FastCGI reads. All eight application service references were checked. Seven protected files and the original version survived rerun. Removing a required secret stopped installation. The upgrade fixture exercised a published-beta database, including interrupted password-file promotion. A cached source rebuild reproduced all 21 ordered application filesystem layers, with a different image index. Mutable package repositories still limit independent rebuild reproducibility. |
| Runtime and secret handling | All five application services ran as UID 10001 with read-only roots, all Linux capabilities dropped, no-new-privileges and memory limits. They received the runtime database credential. Trivy 0.77.0 found zero reported OS-package vulnerabilities on local exports of CCS, PostgreSQL and RabbitMQ using its December 6 advisory database. Four synthetic secret values were absent from two database scans and seven service logs. The image scan and source report cover their specific inputs. |
| Quality gates | PHPStan 2.1.32 passed at configured level 5. The level 6 run reported 72 diagnostics, and the maximum level reported 401. The project manifest validated with Composer. The runtime declares PHP extensions and has no Composer package dependencies. Composer audit returned its empty-package condition. Executable line coverage was not measured. |

An initial PHPUnit invocation returned a nonzero exit without a retained diagnostic. Three complete runs of the original 51-test suite subsequently passed with 1,681 assertions each. After adding the two callback interruption cases, two fresh database runs passed with 51 tests and 1,703 assertions, zero failures, errors or skips. A further run produced the same green JUnit summary but its Windows command wrapper failed when Docker wrote cleanup progress to standard error. The two fresh runs checked the suite and cleanup exit codes independently.

The first interrupted-upgrade probes also exposed a test harness issue. A cached rebuild replaced the local image index while Compose retained the running platform image. Docker returned exit 125 when the test tried to start the probe using the old index. The revised test verifies that the probe and running API have the same platform manifest digest. The complete beta-upgrade and resume test then exited successfully, including the check that the retired password was refused.

At 1,032 operations and 1,013 versions, PostgreSQL used indexes for operation status, idempotency and historical version lookups. Those reads took 0.096 to 0.277 ms. Both due-work reads used their pending-work indexes against empty queues. A large backlog or many configurations can produce different plans. Four concurrent admission processes submitted 1,000 requests against one source address and then 1,000 against four addresses. The shared-address p95 was 1.091 ms and 13 of 48 samples observed a lock wait. The four-address p95 was 1.178 ms with no lock waits in 46 samples. These are database admission measurements, separate from HTTP response times.

The soak collected 63 database samples and 378 container resource samples. The database samples saw four to six connections. The [separate load comparison](https://github.com/shoyt/ccs/blob/2793a7729d2b40fe1cc73d6f5279fe4ab9820eec/docs/test-results/candidate-load.json) records each workload's HTTP percentiles, rates, write outcomes and beta comparison together with the service image IDs used in that run. Smoke, concurrent registration and writes, all 16 matrix profiles and all four replica profiles passed. At 100 virtual users reading 1 MiB configurations, HTTP p95 was 5.13 seconds (beta 5.20 seconds). One API and one worker sustained 34.8 read iterations/second, increasing to 64.6 with two of each. Independent writes committed 75 and 136 updates respectively in the short comparison. The single-replica write workload's HTTP p95 increased from 775 to 923 ms, while its commit p95 was 334 ms. These short runs do not establish a production capacity or latency commitment. Validate that tail with repeated trials against the agreed staging workload.

The final offline Trivy secret scan covered all 208 files in the intended release inventory and reported zero findings. The report-containment check accepted 56 JSON reports, including the six new candidate files. All five artifact hashes matched the receipt. The PDF consistency check verified all 12 pages.

## Gates for production

| Responsibility | Work left before a production release |
| --- | --- |
| Engineering and API owner | Settle handling of duplicate JSON members, unsupported JOSE header parameters, claim time consistency, HTTP content types and error compatibility. Move callback destination resolution during configuration normalization outside the configuration write lock while preserving revalidation. Review strict-analysis findings, release automation, retention and representative high-cardinality database workloads. See CCS-004 through CCS-014 in the engineering register. |
| Security reviewer | Review enrollment and replacement authority, database grants, JWT validation, encryption context bindings, key rotation and the complete backup key-establishment construction. Record findings and the disposition of any accepted residual risk. Local scans do not establish independent cryptographic assurance. |
| Staging operator | Provide a reachable staging hostname and the existing HTTPS-to-FastCGI proxy. Verify certificate chain and name, negotiated hybrid TLS group, authorization forwarding, trusted client addresses, cache and log policy and real alert delivery. Use synthetic data and the candidate digest. |
| Recovery owner | Exercise off-host backup storage and independently held recovery material. Fence the old writer and senders, restore and promote a replacement, verify authorization and version continuity and measure the recovery point and elapsed service recovery time. Agree explicit RPO, RTO and traffic and latency objectives. |
| Release owner | Review containment of old synthetic credentials and retained test storage. After the release gates close, verify the source snapshot, public branch and registry tag/digest independently. The previous beta's evidence remains separately identified. |

## Repeating the checks

1. Use a clean disposable checkout, local Docker images and fresh synthetic passwords. Record the Git base, working-tree differences, image reference, platform and package inventory. A source build produces a new candidate that needs its own qualification.
2. Set `CCS_RELEASE_IMAGE` to the exact local immutable reference. Run PHPUnit with `deploy/compose.test.yaml` and `deploy/compose.release-test.yaml`. Mount the pinned PHPUnit PHAR for an offline run. Use a unique test project and its disposable `ccs_test` database for every independent repetition.
3. For the development-topology fixtures, use a disposable copy of the Compose files with the application image reference set to that digest. Run Compose with `--no-build --pull never`. Mount only the tests where a standalone probe needs the harness. Use a distinct project per destructive fault test. The [verification instructions](requirements.md) list the HTTP, queue, recovery, scan, installer and performance commands.
4. Start a dedicated production-profile project with fresh protected administrator, runtime, backup and broker files. Expose the k6 HTTP listener only on the disposable test network and exercise production FastCGI independently. Record the start time immediately before running `tests/load/soak.ps1`. Run `tests/load/query-plans.ps1` during the sustained workload. Run `scripts/verify-release-soak.ps1` against the same live project, image and start time before teardown. It reconciles the load-generator and database outcomes, checks image identities and rejects service restarts.
5. Use `tests/Recovery/verify-backup.ps1 -ExerciseReplay` for restored access. Add `-MinioBinary` with the approved, digest-checked local fixture to exercise storage interruption. Use `tests/System/installer.ps1` and `tests/System/database-upgrade.ps1 -BetaCheckout` with a trusted checkout of the published beta for installer and upgrade evidence.
6. Retain aggregate reports only. Hash the artifacts, run `tests/Security/report-containment.php` against every new JSON file, run the source secret scan on the intended release inventory and check the PDF using `php scripts/build-guide.php --check`. Keep raw transcripts and generated credentials in private disposable storage.

### Exact-image soak on Windows

Run the block in Windows PowerShell from a **fresh disposable copy of this revision** with no `.env` or `secrets` directory. It writes the standard soak reports in that copy. Docker must already contain the candidate by its immutable reference, the PostgreSQL and RabbitMQ images listed in the package inventory, and the k6 image named in `deploy/compose.load.yaml`. The local name `ccs-review` is available on the qualification host. Supply your own immutable reference for a different build.

```powershell
$ErrorActionPreference = 'Stop'
$project = 'ccs-system-soak-' + [guid]::NewGuid().ToString('N')
$image = 'ccs-review@sha256:c86656b7fdffb5a36fa3b0b7bbd1b107a555fd03736f559ddc406eabf0689bee'
if ((Test-Path .env) -or (Test-Path secrets) -or (Test-Path qualification.json)) {
    throw 'Use a fresh disposable checkout.'
}
$env:CCS_FPM_PORT = '0'
$files = 'postgres-password','runtime-password','backup-password','broker-password'
$services = @{}
foreach ($name in 'init','api','dispatcher','worker','notifier','maintenance') {
    $services[$name] = @{image=$image}
}
$services.api.environment = @{CCS_INTERNAL_HTTP='1'}
$services.api.command = @('php','-S','0.0.0.0:8080','-t','public','public/index.php')
$root = (Get-Location).Path
$overlay = Join-Path $root 'qualification.json'
$stack = @('compose','-p',$project,'-f','compose.yaml','-f','deploy/compose.production.yaml','-f',$overlay)
$dir = New-Item -ItemType Directory -Path (Join-Path $root 'secrets')
try {
    foreach ($file in $files) {
        [IO.File]::WriteAllText((Join-Path $dir.FullName $file),[guid]::NewGuid().ToString('N'))
    }
    [IO.File]::WriteAllText($overlay,(@{services=$services} | ConvertTo-Json -Depth 5))
    docker @stack up -d --no-build --pull never --wait --wait-timeout 180
    if ($LASTEXITCODE) { throw 'Soak setup failed.' }
    $start = [DateTimeOffset]::UtcNow.ToString('o')
    powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File tests/load/soak.ps1 -Project $project
    if ($LASTEXITCODE) { throw 'Sustained workload failed.' }
    powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File scripts/verify-release-soak.ps1 -Project $project -ReleaseImage $image -StartedAt $start
    if ($LASTEXITCODE) { throw 'Release identity or database reconciliation failed.' }
} finally {
    if (Test-Path -LiteralPath $overlay) {
        docker @stack down --volumes
        if ($LASTEXITCODE) { throw "Cleanup failed for disposable project $project." }
        Remove-Item -LiteralPath $overlay
    }
    foreach ($file in $files) {
        $path = Join-Path $dir.FullName $file
        if (Test-Path -LiteralPath $path) { Remove-Item -LiteralPath $path }
    }
    [IO.Directory]::Delete($dir.FullName)
}
```
