# Ubuntu staging qualification for CCS 1.0.0-rc.2

Use an Ubuntu amd64 staging host with Docker Engine, Compose, OpenSSL supporting ML-DSA-65, and the existing Apache modules for SSL and FastCGI. The commands use synthetic callers and a separate Compose project named `ccs-system-qualification-rc2`. Apache listens on loopback port 19447 during each run. The public Apache service can continue serving its existing sites.

## Install the exact candidate

Paste this into PuTTY. The checkout and its test scripts must be readable by the container service user. Application, PostgreSQL and RabbitMQ manifests must match the two recorded clean builds. The installer can rebuild the two service images from pinned base references. If Alpine packages have moved, the digest check stops the install.

```bash
(
  set -eu
  umask 022
  cd "$HOME"
  git clone --depth 1 --branch 1.0.0-rc.2 https://github.com/shoyt/ccs.git ccs-rc2
  cd ccs-rc2
  sudo -H bash scripts/ubuntu-qualification.sh prepare
)
```

If the service digest check fails, transfer the two exact service images from the qualification workstation. The prepared TAR contains only the PostgreSQL and RabbitMQ images. On the workstation that holds the prepared TAR, open PowerShell in the project directory. Enter the staging SSH destination and the path to your PuTTY key when prompted.

```powershell
$destination = Read-Host 'Staging SSH user@host'
$keyPath = Read-Host 'Path to your PuTTY .ppk file'
& 'C:\Program Files\PuTTY\pscp.exe' -i $keyPath '.local\ubuntu-rc2\ccs-rc2-services.tar' "${destination}:ccs-rc2-services.tar"
```

Then paste this into PuTTY. Matching the TAR hash verifies the transfer. Staging checks each image's platform manifest again before use.

```bash
(
  set -eu
  cd "$HOME"
  printf '%s  %s\n' 0b80755b6600264a2cd2a0b46945cf453fa62bcf2827593fa6011597f6ab5f32 ccs-rc2-services.tar | sha256sum -c -
  sudo docker load -i ccs-rc2-services.tar
  cd ccs-rc2
  sudo -H bash scripts/ubuntu-qualification.sh prepare
)
```

## Private policy file on Ubuntu

The published rc.2 collector can stop after successful TLS and readiness checks with a PHP file-read permission error. The policy copy is private to the staging operator, while the validation container uses a different Unix UID. The local collector fix feeds the receipt and policy into the validation containers through standard input. It preserves the original file permissions and image digest checks.

For the tagged checkout, transfer the corrected `tests/load/strict-soak.sh` from the qualification workstation. Its SHA-256 is `12f7b6e7caae9a0bba75c7d41712c6ef87a375754b09d9520621dd7821d2400e`.

If the earlier permission fix is already installed and Docker reports `map has no entry for key "Digest"`, run the following in the staging checkout. Docker exposes the OCI manifest field as lowercase `digest` in the combined resource-limits template. Apply the same spelling to the recovery script.

```bash
sed -i 's/ImageManifestDescriptor\.Digest/ImageManifestDescriptor.digest/g' \
  tests/load/strict-soak.sh scripts/ubuntu-qualification.sh
printf '%s  %s\n' \
  12f7b6e7caae9a0bba75c7d41712c6ef87a375754b09d9520621dd7821d2400e tests/load/strict-soak.sh \
  4420507252bef17e246e048b8472c79fdaf9f4e38c0df02dac268e19b88b86ea scripts/ubuntu-qualification.sh | sha256sum -c -
```

Restart preflight with a fresh results directory. The collector records the hash of the actual script used alongside the policy hash in each run's `inputs.sha256`.

## Run the 24-hour workload

For the notifier comparison image that passed the Ubuntu preflight, use the updated `tests/load/ubuntu-startup-preflight.sh` inside a fresh extraction of its verified kit. Supply the checkout, `--full-after` and the completed run's `preflight` directory. This launcher validates the workload inputs, prior policy and summary, service continuity and database counts before switching staging services. It creates a new results directory, sets the workload duration to 86,400 seconds, and restores rc.2 on exit. Keep the PuTTY session open and respond if sudo needs to authenticate during restoration. The `full/workload/summary.json`, `full/resources.txt` and `full/database.jsonl` files support review of this image.

The procedure below applies to the original tagged rc.2 image.

Choose the required completed reads per second, maximum p95 read latency and maximum p99 write-completion latency before starting. Base these on the consuming service's needs and the resources assigned to staging. Two synthetic callers use 10 KiB configurations, request a read every 250 ms when latency allows, and submit a versioned write every twentieth iteration. Each receives its own application. The read mix exercises both base configuration and client overrides.

Use the ordinary login account. The first command prompts for those three numbers and runs a one-minute preflight. It records both policies and checksums. The full run uses the saved policy and verifies the preflight marker and source revision.

```bash
(
  set -eu
  cd "$HOME/ccs-rc2"
  bash scripts/ubuntu-soak.sh preflight "$HOME/ccs-rc2-results"
  bash scripts/ubuntu-soak.sh full "$HOME/ccs-rc2-results"
)
```

Keep PuTTY connected until the run finishes. A disconnected or interrupted workload needs a fresh results directory and preflight. Read the client counts, latency percentiles and elapsed seconds with the command below. The database samples and resource log support separate review of connection use, backlog, memory, disk I/O and storage growth.

```bash
sudo cat "$HOME/ccs-rc2-results/full/workload/summary.json"
```

## Rehearse signed recovery on this host

Run after the workload. Capture temporarily pauses the staging consumers, creates a populated access and revocation fixture, signs a backup, and enrolls its checkpoint. The consumers resume afterward. The restore creates a new internal network, a fresh PostgreSQL target and temporary key storage. It exercises historical and authorized reads, revoked access, audit history, idempotency, pending work and a new versioned write. It checks that the restored system has one active wrapping generation and retired historical budgets.

```bash
(
  set -eu
  cd "$HOME/ccs-rc2"
  state=/var/lib/ccs-qualification-rc2
  sudo -H bash scripts/ubuntu-qualification.sh capture
  sudo -H bash scripts/ubuntu-qualification.sh restore "$state/archive" "$state/trust" "$state/recipient"
)
```

The command prints the restore receipt location and removes the disposable restore database. Capture intentionally refuses to overwrite an existing backup or custody directory. A repeat restore can use the existing inputs.

## Qualify independent recovery

A second host and independent custody are required to measure deployment loss. Before the exercise, declare the required recovery time and maximum lost-write interval. Keep an external record of the source writes and their timestamps, build revision, image manifests and the checkpoint obtained by the recovery custodian.

Have the archive operator transfer the encrypted archive directory and sealed synthetic access fixture to the recovery host. Have the trust custodian supply the separately retained certificate and checkpoint. Have the recovery-key custodian deliver the synthetic recipient private key through its own protected channel. The source signing private key stays with the writer. On the recovery host, use `/var/lib/ccs-dr-input/archive`, `trust` and `recipient` beneath a root-only parent. Preserve the source file ownership and permissions for the UID 10001 verifier. The encrypted payload files inside the archive stay readable by that UID.

When the custodians confirm availability and the source is dedicated to this drill, start the loss timer and fence the source on its own host.

```bash
cd "$HOME/ccs-rc2" && sudo -H bash scripts/ubuntu-qualification.sh fence
```

On the recovery host use the same tagged checkout, Docker image access and verified service images. The restore command runs without staging source containers.

```bash
(
  set -eu
  cd "$HOME/ccs-rc2"
  input=/var/lib/ccs-dr-input
  sudo -H bash scripts/ubuntu-qualification.sh restore "$input/archive" "$input/trust" "$input/recipient"
)
```

Record the recovered version and latest confirmed write against the external source record. Measure total elapsed time through recovery of keys and routing, startup of the intended service and the first successful external authenticated read and write. The disposable verifier times the database and application checks. Promotion, external routing, real custody and objective sign-off are additional steps in the off-host exercise. [Custody procedure](../key-custody.md) · [Recovery runbook](../backup-restore.md)
