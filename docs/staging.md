# Set up a CCS staging site

## Prepare the owner recovery preview

Use the preview checkout and the published preview-2 application with the rc.6 database and broker. Pass the preview application build receipt to the staging verifier. It checks the running image of every service and the five PostgreSQL certificate sessions. The following example assumes a dedicated project named `ccs-system-owner-recovery`. [Preview manifests and qualification record](https://github.com/shoyt/ccs/tree/main/docs/qualification/owner-recovery)

```powershell
./scripts/verify-rc6-staging.ps1 -Project ccs-system-owner-recovery -ApplicationReceipt ./docs/qualification/owner-recovery/build.json
```

Once the preceding release checks are complete, run the final soak on calare.org from the reviewed checkout. Use a fresh result directory and the same isolated project in both commands. The last argument selects preview-2 and its three-image build receipt. Reuse the predeclared targets of 5 reads/s minimum, 250 ms maximum read p95 and 1,500 ms maximum write-completion p99.

```sh
bash scripts/ubuntu-soak.sh preflight "$HOME/ccs-owner-preview2-soak" ccs-system-owner-recovery owner-recovery-preview-2
bash scripts/ubuntu-soak.sh full "$HOME/ccs-owner-preview2-soak" ccs-system-owner-recovery owner-recovery-preview-2
```

## Prepare an rc.6 staging handoff

Install the three digests in the [rc.6 candidate record](qualification/rc6/README.md) on a separate Linux/amd64 project with the PostgreSQL 18.7 certificate profile. Use the latest reviewed verification checkout for the following command. On Ubuntu, run it as an operator with access to the local Docker daemon. Substitute the actual staging project name.

```powershell
pwsh -NoProfile -File ./scripts/verify-rc6-staging.ps1 -Project ccs-system-qualification-rc6
```

The check compares each running database, broker, API, worker, dispatcher, notifier and maintenance container with the rc.6 build receipt. It opens a database session from each running application service and checks PostgreSQL 18.7, TLS 1.3, certificate authentication, the service certificate subject and the mapped runtime role. Save the output with the checkout revision. Fleet revocation, failover, backup and recovery need their own exercises.

Use `scripts/prepare-staging.ps1` to record the reachable HTTPS endpoint, access route, public trust references, permission for synthetic writes, alert destination and window, off-host restore target and recovery objectives. Keep private material in the staging stores. The [review handoff](qualification/rc6/README.md#remaining-qualification) lists the additional decisions and who makes them. The December 12–13 rc.6 run completed preflight and the 24-hour workload on the same project. Use its receipts for this candidate. [Workload and continuity](qualification/rc6/staging-soak-20261212.json) · [Resource measurements](qualification/rc6/soak-resources-20261212.json)

## Earlier evaluation kits

The [Ubuntu rc.2 soak and recovery commands](qualification/ubuntu-rc2.md) apply to the rc.2 evaluation.

Use a separate x86-64 staging host. The earlier local installation qualification used Windows with Linux containers. Ubuntu Server can host the matching Linux/amd64 images using Docker Engine, a compatible Compose plugin and your existing HTTPS proxy. Keep PostgreSQL, RabbitMQ and FastCGI off the public network. Use synthetic configurations and a staging-only backup destination.

For 1.0.0-rc.2, use the tagged checkout and application digest in the [user guide](CCS-guide.html#install). The kit and checksums in the following Ubuntu procedure belong to the earlier token-migration exercise. For current strict-profile checks, use the [release qualification procedure](qualification/reproduce-hardening.md).

## Ubuntu Server

The staging operator confirmed Ubuntu 26.04.1 LTS on x86-64, Docker Engine 29.10.1 on linux/amd64, and Docker Compose v5.8.1. The server version check succeeded using sudo. The operator verified the checksum list and both archives, loaded all three images and started CCS. Docker published the API FastCGI port on 127.0.0.1:19000. The operator subsequently verified the HTTPS hostname and chain from the host. A temporary loopback Apache listener passed the CCS readiness check. When managing this staging project with sudo, use `sudo docker image load` and `sudo -H bash "$sourceDir/scripts/stage-ubuntu.sh" "$sourceDir"` in the installation block below. This keeps the protected project state under `/root/.ccs-auth-review-v1`. Use the same account and sudo invocation on reruns.

On this staging host the operator reported Apache 2.4.66 serving two existing HTTPS virtual hosts. The operator enabled mod_proxy and mod_proxy_fcgi on disk and Apache returned `Syntax OK`. Activation in the live process is pending. The owner selected the existing apex hostname for testing. Its certificate lists that exact name. The operator used OpenSSL 3.5.5 with the Ubuntu trust bundle and verified the existing site's hostname on loopback port 443. Both the default TLS 1.3 handshake and the handshake requiring X25519MLKEM768 exited 0 and negotiated that group with TLS_AES_256_GCM_SHA384. The peer signed with ecdsa_secp256r1_sha256. This passes the local hybrid key-exchange check and leaves the strict post-quantum peer-authentication gate open. On December 6 at 20:25:38 UTC the operator used a separate listener on 127.0.0.1:19443 with the existing certificate. A hostname-verified GET to /health/ready reached CCS via FastCGI on 127.0.0.1:19000. It returned HTTP 200, {"status":"ready"}, Cache-Control: no-store, a correlation ID and application/json. The probe then stopped.

From the Windows qualification workstation a certificate-verified TLS 1.3 HEAD request to the existing public website returned HTTP 200. From WSL on that workstation, OpenSSL 3.5.5 verified the apex hostname and chain on port 443 in two handshakes. One offered only X25519MLKEM768, the other only X25519. Both succeeded with their offered group and an ECDSA P-256 peer signature. This listener permits classical-only key exchange. The private tunnel check below covers off-host readiness. The authenticated-read procedure below also passed on the private route. Strict transport on the eventual deployment requires separate verification.

The staging operator confirmed that Ubuntu OpenSSL 3.5.5 lists X25519MLKEM768 and the ML-DSA-65 TLS signature scheme. To exercise the installed Apache with both, run `bash tests/System/apache-strict-staging.sh` from an updated checkout on that host as a normal user. The test creates a one-day disposable trust root and leaf in a private tmpfs directory. It starts an isolated Apache on 127.0.0.1:19443, checks the negotiated group and peer signature, rejects a classical-only group, a classical-only signature and a wrong hostname, then requests CCS readiness through FastCGI. The test trusts the root only for its own client connections and stops the listener on exit. Record the handshake and the final PASS line or the failing check. On December 6 the staging operator completed the test. Apache 2.4.66 and OpenSSL 3.5.5 negotiated TLS 1.3 with X25519MLKEM768, an ML-DSA-65 peer signature and TLS_AES_256_GCM_SHA384. The client verified the hostname and disposable certificate chain. All three rejection checks passed, and CCS returned HTTP 200 with the expected ready body and no-store header. The subsequent certificate lifecycle drill below covers the disposable staging CA.

**Workstation check using PuTTY.** In the authenticated staging session open Change Settings → Connection → SSH → Tunnels. Select Local and IPv4, enter source `127.0.0.1:29443` and destination `127.0.0.1:19443`, click Add, then Apply. Leave “Local ports accept connections from other hosts” unchecked. If the Event Log reports “Name or service not known”, compare the active rule with the two addresses above. Each field begins with the digit 1. Remove any rule containing a leading backtick, re-enter both values, then click Add and Apply. Run `bash tests/System/apache-strict-staging.sh --workstation` on Ubuntu as the staging user. After the local checks pass it displays the disposable leaf certificate's SHA-256 fingerprint and waits up to ten minutes. Pass that public fingerprint to the workstation operator over the authenticated session.

From PowerShell in the updated checkout, run the following using the local Docker Desktop engine. The client checks the presented leaf against the supplied fingerprint before sending an HTTP request. It verifies the hostname, hybrid group, ML-DSA-65 signature, HTTP status, readiness body and cache policy. On December 6 the workstation probe passed over the PuTTY tunnel with the pinned staging certificate, X25519MLKEM768, ML-DSA-65 and HTTP 200 on /health/ready. Production issuer custody and client revocation-list distribution require separate evidence.

```powershell
$fingerprint = (Read-Host 'Paste the 64 hex characters from PuTTY').Trim()
$probe = (Resolve-Path 'tests/System/strict-workstation.sh').Path
$image = 'ccs-auth-review-706e12c6@sha256:d6ce53766b13ea1f4d5e529a63370a64b9c76ea30eb7217bac3064d8fa536afe'
docker run --rm --pull never --read-only --tmpfs /tmp --mount "type=bind,source=$probe,target=/probe,readonly" --entrypoint sh $image /probe $fingerprint
```

**Authenticated configuration read.** Use the same tunnel and run the staging script with `--authenticated-read`. This mode also forwards local POST requests for registration, token exchange and configuration reads. It enables FastCGI forwarding of the Authorization header on those routes. To start the temporary listener from the Windows checkout, run this in PowerShell and paste the resulting clipboard contents into PuTTY as the staging user.

```powershell
$serverProbe = Get-Content -Raw -LiteralPath 'tests/System/apache-strict-staging.sh'
Set-Clipboard -Value ("bash -s -- --authenticated-read <<'CCS_APACHE_TEST'`n" + $serverProbe.TrimEnd() + "`nCCS_APACHE_TEST`n")
```

Use the new fingerprint displayed in PuTTY. From PowerShell in the checkout run the following block once against the synthetic staging installation.

```powershell
$fingerprint = (Read-Host 'Paste the 64 hex characters from PuTTY').Trim()
$checks = (Resolve-Path 'tests/System').Path
$image = 'ccs-auth-review-706e12c6@sha256:d6ce53766b13ea1f4d5e529a63370a64b9c76ea30eb7217bac3064d8fa536afe'
docker run --rm --pull never --read-only --tmpfs /tmp --mount "type=bind,source=$checks,target=/checks,readonly" --entrypoint sh $image /checks/strict-workstation.sh $fingerprint --authenticated-read
```

Each run creates one retained synthetic configuration. The workstation keeps the issued credential and token in process memory, waits for the owner token exchange to succeed and verifies an unauthenticated 401. The owner read must return HTTP 200, version 1 and the exact registered app ID and configuration. Every API response must carry Cache-Control: no-store. On December 6 the live workstation run passed all four checks through the staging Apache proxy (202, 200, 401, 200). The test reports only status and verification results.

After the client finishes, press Enter in PuTTY to stop the listener. Remove the forwarding rule in Tunnels and click Apply. [PuTTY port forwarding](https://the.earth.li/~sgtatham/putty/0.83/htmldoc/Chapter3.html#using-port-forwarding)

### Certificate issuance, rotation and revocation

Run this drill as the ordinary staging operator with CCS listening on loopback FastCGI port 19000. It uses the installed Apache and OpenSSL, a private staging CA in tmpfs and a separate loopback HTTPS listener on port 19444. The client runs on Ubuntu. A normal PuTTY shell is sufficient.

In Windows PowerShell, from the CCS checkout, copy the command to the clipboard:

```powershell
$probe = Get-Content -Raw -LiteralPath 'tests/System/apache-strict-staging.sh'
Set-Clipboard -Value ("bash -s -- --certificate-lifecycle <<'CCS_CERT_TEST'`n" + $probe.TrimEnd() + "`nCCS_CERT_TEST")
```

Paste at the Ubuntu shell prompt and press Enter. From an updated checkout already on Ubuntu, the equivalent command is `bash tests/System/apache-strict-staging.sh --certificate-lifecycle`.

The test issues two one-day ML-DSA-65 leaf certificates for the same name under the same CA with different keys and serial numbers. It activates the replacement key and certificate together, gracefully reloads the temporary Apache instance, checks the served fingerprint on a fresh TLS connection and checks CCS readiness. It revokes the first serial as superseded and signs a new certificate revocation list (CRL). It then replays the retired certificate on that temporary listener and requires an explicit certificate-revoked error from the client. Finally it restores the replacement and requires HTTP 200, the expected readiness JSON and no-store with CRL checking enabled. The test exits automatically and cleans up the test instance and material.

Record the final PASS line or the failing phase. On December 6, 2026 the staging operator completed the drill on Ubuntu. The client rejected revoked serial 02 and retrieved CCS readiness with replacement serial 03 under the same updated CRL. The result covers the disposable staging CA and fresh, CRL-checking clients. Production issuer custody and CRL distribution and refresh across clients remain open. The following drill covers resumed staging sessions. [OpenSSL CA and CRL commands](https://docs.openssl.org/3.5/man1/openssl-ca/) · [Apache graceful restart](https://httpd.apache.org/docs/2.4/stopping.html)

### TLS session resumption after rotation and revocation

Use the ordinary Ubuntu PuTTY shell with staging CCS running on loopback port 19000. This drill starts a separate Apache on 127.0.0.1:19445 with session tickets enabled and its own shared-memory cache. The disposable CA, keys, session files and client traces stay in a private tmpfs directory until cleanup.

In PowerShell in the checkout, copy the following test to the clipboard. Then paste at the Ubuntu prompt and press Enter. A tunnel and elevated privileges are unnecessary.

```powershell
$probe = Get-Content -Raw -LiteralPath 'tests/System/apache-strict-staging.sh'
Set-Clipboard -Value ("bash -s -- --session-resumption <<'CCS_RESUME_TEST'`n" + $probe.TrimEnd() + "`nCCS_RESUME_TEST")
```

The drill first requires positive evidence that a ticket resumes. After rotation it offers a separate unused original ticket and expects a new handshake with the replacement fingerprint. To test revocation independently of a reload, it temporarily serves the still-valid original certificate again, captures new tickets, proves resumption works, then revokes that certificate. With the updated CRL it checks both a fresh handshake and a ticket offer. The latter sends no HTTP request or early data. After rotating back to the replacement, it tests another unused retired ticket, resumption with a replacement ticket and CCS readiness.

On December 6 the staging operator completed the drill. The updated CRL rejected a fresh handshake, but an unused ticket resumed before any reload. Following certificate rotation and graceful reload on this listener, an older ticket required a new handshake with the replacement; a replacement ticket resumed and CCS readiness returned HTTP 200. This failure establishes the resumption-enabled baseline for the strict profile below. Record the PASS, FINDING and FAIL lines on reruns. A full handshake prints New and a resumed one prints Reused. Reuse tied to a retired certificate counts as a failed qualification check, even if the replacement and readiness checks succeed. Resumption uses a pre-shared key established by the earlier connection. A client checking a CRL on a new certificate handshake can behave differently on resumption. This single-proxy test does not cover ticket keys shared across replicas, established connections or 0-RTT. [TLS 1.3 session resumption](https://www.rfc-editor.org/rfc/rfc8446.html#section-2.2) · [OpenSSL session options](https://docs.openssl.org/3.5/man1/openssl-s_client/)

### Strict session retirement

Use the private staging listener to qualify the [strict Apache TLS configuration](../docker/apache-ccs-strict.conf). This fixture creates a separate instance on port 19446 with CCS FastCGI on 19000. A disposable resumption-enabled control must first reuse a ticket. The fixture then stops that instance, starts the shipped profile with the same certificate, and checks that the prior ticket requires a full handshake. Under the strict profile, any newly issued ticket must also require a full handshake. Without a further reload, a CRL update must reject the revoked certificate on a fresh connection and with available old tickets. Finally, the replacement must authenticate and return CCS readiness. Keep the earlier `--session-resumption` diagnostic as the baseline.

In PowerShell from the CCS checkout, copy the current configuration and test into the clipboard:

```powershell
$probe = Get-Content -Raw -LiteralPath 'tests/System/apache-strict-staging.sh'
$policy = [Convert]::ToBase64String([IO.File]::ReadAllBytes((Resolve-Path 'docker/apache-ccs-strict.conf')))
Set-Clipboard -Value ("bash -s -- --strict-session-policy $policy <<'CCS_STRICT_TEST'`n" + $probe.TrimEnd() + "`nCCS_STRICT_TEST")
```

Paste once at the ordinary Ubuntu prompt in PuTTY and press Enter. With a current checkout on the host, the equivalent command is `bash tests/System/apache-strict-staging.sh --strict-session-policy`. Record the controls, revocation results, replacement readiness and final status. On December 6, 2026 the operator passed the strict drill on this Ubuntu listener. The client rejected the revoked leaf without a proxy reload, including when offering a pre-cutover ticket or a previously offered strict-era ticket. The replacement returned HTTP 200 with its public key pinned. The current script adds a separate unused strict-era ticket. The [qualification report](qualification/v1.md) distinguishes the two runs. Fleet-wide deployment depends on qualifying all intended TLS endpoints. Production deployment remains deferred.

For a new host, run these read-only commands and share the output with the evaluator. Also provide the proxy product and staging hostname when available. [Docker Engine on Ubuntu](https://docs.docker.com/engine/install/ubuntu/)

```bash
(. /etc/os-release && printf '%s\n' "$PRETTY_NAME")
uname -m
docker version --format 'Engine {{.Server.Version}} on {{.Server.Os}}/{{.Server.Arch}}'
docker compose version
```

The available candidate targets `linux/amd64`. An ARM server would require a separate build and qualification. Use a local daemon and image store that retain OCI platform manifest digests. The Windows installer uses NTFS permissions. The Bash installer below provisions a new dedicated staging project using Linux permissions. Local fixture tests cover its installation decisions. The staging operator also ran it successfully on native Ubuntu.

1. Copy the token-review kit files `ccs-ubuntu-stage.zip`, `ccs-ubuntu-images.tar` and `SHA256SUMS.txt` into a new, private directory on the server. The ZIP contains the Bash installer, Compose definitions and provider probes. The TAR contains the tested ML-DSA-65 application, PostgreSQL and RabbitMQ. Keep the older Windows kit in a separate directory.
2. Run the following block in that directory as your staging Docker operator. It checks both archives before loading the images or executing the installer. It creates project `ccs-auth-review-v1`, uses port 19000 on loopback, and keeps protected files in `~/.ccs-auth-review-v1`. Rerun with the same account to reuse those protected files. Keep an independent protected recovery copy. The SHA-256 values protect transfer integrity. Signed v1 release distribution is a separate gate.

```bash
(
  set -eu
  umask 077
  printf '%s  %s\n' f260225ec25eaa49b94ecc869a7b05b8007914282c376edc4ee6a000c3fa45f7 SHA256SUMS.txt | sha256sum -c -
  sha256sum -c SHA256SUMS.txt
  sourceDir=$(mktemp -d "$PWD/ccs-review.XXXXXXXX")
  unzip -q ccs-ubuntu-stage.zip -d "$sourceDir"
  docker image load -i ccs-ubuntu-images.tar
  bash "$sourceDir/scripts/stage-ubuntu.sh" "$sourceDir"
)
```

3. Point the existing **host-local** TLS proxy at `127.0.0.1:19000` using the FastCGI parameters in this guide. A proxy in a separate VM or container needs its own reviewed private route. From a separate authorized client verify DNS, certificate trust, hostname, `/health/live`, `/health/ready`, and a 401 with `Cache-Control: no-store` on an unauthenticated JSON read. Keep the TLS private key with its custodian.
4. For the v1 evaluation, record the actual TLS 1.3 key-exchange group, CertificateVerify signature, algorithms of the verified chain and origin of the trusted anchor. Test normal clients and offers limited to classical groups or signatures. Also exercise certificate rotation, revocation and resumption. Record software versions and sanitized observations. A successful X25519MLKEM768 handshake with a classical certificate leaves the strict authentication gate open.
5. Agree a load target, acceptable data loss and recovery time. Use a separate client for the 24-hour strict-image soak, a staging alert recipient, an independent backup destination and a fresh restore target. Record the time to an authenticated restored read, revoked access, pending-operation replay and old-writer fencing. The final run must wait for the reviewed strict image. [V1 qualification and release blockers](qualification/v1.md)

The earlier token-migration installer can also use the authenticated Docker Hub pull by its published digest. The PostgreSQL and RabbitMQ images still come from the verified kit. The older installer inside the original ZIP uses the kit's local application image name.

## Prepare the host and name

1. Reserve a staging hostname under a domain you control, for example `ccs-staging.your-domain`. In your DNS service, create an A record for the staging proxy's IPv4 address. Add an AAAA record only if the proxy serves IPv6 there. An internal DNS zone and a VPN are sufficient.
2. Have the administrator of your existing proxy create an HTTPS site for that exact hostname on port 443 and install its certificate and full intermediate chain using your normal certificate service. Keep the private key on the proxy. Restrict access to your evaluation network or VPN.
3. Copy the supplied staging source ZIP, image TAR and `SHA256SUMS.txt` into a new directory on the test host. Compare the hash of the checksum file against the value delivered separately in the handoff. The source ZIP includes the guides and `docs/test-results/hardening-build.json`. The TAR contains the qualified CCS, PostgreSQL and RabbitMQ images. The GitHub evaluation snapshot has a separate revision and qualification record.

## Install on the staging host

Open Windows PowerShell in the directory containing the two archives and checksum file. The block verifies the files before extraction. The installer creates the project's secrets, initializes storage, provisions roles and starts the backup and verification services. Rerun the installer from the extracted directory with the same project name, port and verified build receipt to preserve that installation.

```powershell
$expectedListHash = Read-Host 'Paste the SHA-256 for SHA256SUMS.txt from the staging handoff'
if ($expectedListHash -notmatch '^[0-9A-Fa-f]{64}$' -or
    (Get-FileHash -LiteralPath .\SHA256SUMS.txt).Hash -ne $expectedListHash) { throw 'Checksum list mismatch.' }
$checksums = Get-Content -LiteralPath .\SHA256SUMS.txt
foreach ($file in 'ccs-staging-source.zip','ccs-staging-images.tar') {
    $hash = (Get-FileHash -LiteralPath $file).Hash.ToLowerInvariant()
    if ($checksums -cnotcontains "$hash  $file") { throw "Archive verification failed for $file." }
}
Unblock-File -LiteralPath .\ccs-staging-source.zip
Expand-Archive -LiteralPath .\ccs-staging-source.zip -DestinationPath .\ccs-staging
Set-Location .\ccs-staging
docker load --input ..\ccs-staging-images.tar
if ($LASTEXITCODE) { throw 'Image import failed.' }
powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File .\install.ps1 -Project ccs-staging -FpmPort 19000 -VerifiedBuild .\docs\test-results\hardening-build.json
if ($LASTEXITCODE) { throw 'Staging installation failed.' }
docker compose -p ccs-staging ps
```

## Connect the existing HTTPS proxy

Configure the site to forward requests using **FastCGI** to `127.0.0.1:19000` on the staging host. Set `SCRIPT_FILENAME=/app/public/index.php`, `SCRIPT_NAME=/index.php`, `HTTPS=on` and forward the original `REQUEST_URI`, `QUERY_STRING`, `REQUEST_METHOD`, `CONTENT_TYPE`, `CONTENT_LENGTH`, `SERVER_PROTOCOL` and `HTTP_AUTHORIZATION`. Set `REMOTE_ADDR` from the trusted network peer. Disable caching and logging of request or response bodies and authorization headers. Use the configured 2 MiB body limit. Enable TLS 1.3 and X25519MLKEM768 on the site according to your proxy's settings. Reload the staging site. A proxy in a separate container needs a private FastCGI upstream on its own network because its loopback address refers to itself.

From a machine that should reach staging, enter the actual hostname and run the following checks. Both health requests should succeed. The unauthenticated configuration read should return 401 with `Cache-Control: no-store`.

```powershell
$stagingName = Read-Host 'Enter the staging DNS name'
$base = "https://$stagingName"
Resolve-DnsName $stagingName
Test-NetConnection $stagingName -Port 443
Invoke-RestMethod "$base/health/live"
Invoke-RestMethod "$base/health/ready"
curl.exe --silent --show-error --include -H 'Content-Type: application/json' --data '{}' "$base/api/v1/get"
```

Check the actual TLS handshake from a trusted client using the proxy's TLS diagnostics or the OpenSSL client in the supplied CCS image. With a public CA, the following check must complete with certificate verification OK and show X25519MLKEM768. For an internal CA, provide its public trust bundle via a read-only mount and pass its path to `-CAfile`. Also confirm normal clients negotiate the expected group when they use their ordinary settings.

```powershell
$image = (Get-Content .\docs\test-results\hardening-build.json -Raw | ConvertFrom-Json).images.app.localImage
'' | docker run --rm -i --pull never $image openssl s_client -connect "${stagingName}:443" -servername $stagingName -verify_hostname $stagingName -verify_return_error -tls1_3 -groups X25519MLKEM768 -brief
if ($LASTEXITCODE) { throw 'Staging TLS verification failed.' }
```

## Hand off staging for verification

Set up a staging alert recipient and an off-host backup destination with staging-only credentials. Keep an independent protected copy of the recovery material. Agree how many minutes of lost writes and how much downtime the service can tolerate. The drill measures those limits using an authenticated read after restoring to an isolated instance.

In the CCS checkout, run `powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File .\scripts\prepare-staging.ps1`. Enter the reachable staging URL, proxy name, and the requested non-secret references. Answer yes to replacing old answers if they describe the previously empty staging setup. Approve synthetic writes and test alerts only for this staging environment. Give the evaluator the staging URL, proxy product and approved access route, or make the generated `.local/staging-handoff.json` available in the shared workspace. Keep passwords, tokens, certificate private keys and signed backup URLs in your protected staging stores.
