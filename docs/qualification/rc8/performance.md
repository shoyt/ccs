# rc.8 performance observations

On 24 December 2026, `tests/System/pg-cert-login.ps1 -MeasureReads` exercised the source at `4a6fe1b` with PHP 8.6 and PostgreSQL 18.7 on Docker Desktop. The development image was `sha256:345344b3eb8bc95118a32794252c1f7b1106798b734158fe1356e509755b6fc7`. Clean builds were sharing the workstation.

| Measurement | Sample | Result |
| --- | --- | --- |
| Authenticated 10 KiB configuration read through the handler and certificate-authenticated database | 10 warmups, then 200 reads | p50 47.747 ms, p95 88.882 ms, p99 472.936 ms |
| Isolated restore to first authorized read | One run | 1,343.682 ms |

These timings exclude public HTTP transport, external custody retrieval, fencing and promotion. The latter elapsed time cannot establish RTO. The final staging run must capture end-to-end throughput, error rates, resource consumption, database growth, callback latency and queue behavior. No production capacity claim follows from these measurements.
