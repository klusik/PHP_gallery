# Issue #362 B1.2: HTTP transport and failure qualification

The production-facing request, authorization, limits and rollout contract is
documented in [B1.3 thumbnail batch v1](issue_362_thumbnail_batch_v1.md).

Historical experiment. Apply the [production thumbnail-batch contract](issue_362_thumbnail_batch_v1.md) to live work. Prototypes and rollout proposals below are historical evidence.

## Scope, immutable evidence and non-goals

B1.2 qualifies the **experimental, hosting-independent** thumbnail batch
wire candidates over real disposable loopback HTTP, including incremental
delivery, buffering, faults, resource use and a single-request reference.
This is **not** a production endpoint, authorization implementation, WinApp
transport update, capacity test of a deployed host or general-purpose HTTP
client library.

- Issue: [#362](https://github.com/klusik/PHP_gallery/issues/362).
- Branch: [feature/362-b1-thumbnail-batch-protocol-benchmark](https://github.com/klusik/PHP_gallery/tree/feature/362-b1-thumbnail-batch-protocol-benchmark).
- Baseline: `develop` at `cd8f2b3d98c5bad1623d951c94979de777d7d2c7`.
- Predecessor: [B1.1 protocol specification and file-backed benchmark](issue_362_b1_protocol_benchmark.md).
- Historical B1.1 exact-source verification: [B1 run 43021741798](https://github.com/klusik/PHP_gallery/actions/runs/43021741798) and [BASIC 43021741960](https://github.com/klusik/PHP_gallery/actions/runs/43021741960), both `d8aa4694e8746927173752acf5d924f3e1a67662`.
- **Frozen numerical measurement source for tables below:** [B1.2 run 43028800438](https://github.com/klusik/PHP_gallery/actions/runs/43028800438), **SUCCESS** on exact `5b38d9464d8daca126ec168ec57d3f46b3e069be`, alongside [BASIC run 43028800499](https://github.com/klusik/PHP_gallery/actions/runs/43028800499), **SUCCESS** on the same SHA.
- Retained [PHP 8.1 numerical JSON/Markdown artifact](https://github.com/klusik/PHP_gallery/actions/runs/43028800438/artifacts/13859172425) and [PHP 8.5 artifact](https://github.com/klusik/PHP_gallery/actions/runs/43028800438/artifacts/13859112524). They report more fields and p95 values than the compact tables here. This historical measurement stays attributable to its original exact source, even after subsequent test-evidence changes.
- The B1.2 code also adds single-reference Python memory measurement and cancellation-duration evidence after this historical run. These **later-source fields must be accepted from their own successful exact-SHA run**, not inferred from the historical artifacts.

No production controller, route, rate policy, authorization scope, database,
media cache, thumbnail generator, viewer, WinApp, deployment or release
changes are part of this work. No local user-machine tests, hosting-provider
configuration, installation, composer, framework, Redis, queues, daemons,
background cron or production traffic are required.

## Test infrastructure and reproducibility

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_http_transport_benchmark.md#L30-L70).

## Candidate wire protocols and HTTP profiles

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_http_transport_benchmark.md#L71-L87).

### Streaming versus full buffering

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_http_transport_benchmark.md#L88-L106).

## Measurement methodology

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_http_transport_benchmark.md#L107-L137).

### Input distribution

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_http_transport_benchmark.md#L138-L153).

## HTTP benchmark results: cold, real loopback

The tables below are the published measurements of PHP **8.5.12**,
Python **3.14.10**, exact SHA `5b38d946...`,
[run 43028800438](https://github.com/klusik/PHP_gallery/actions/runs/43028800438).
Durations are p50 milliseconds. Each batch variant made exactly
**one** HTTP request, the reference made **N** sequential requests.

| Count | Framed stream first / complete | Framed buffer first / complete | MIME stream first / complete | MIME buffer first / complete | Raw single first / complete |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 8 | 1.67 / 3.39 | 4.92 / 4.94 | 1.85 / 3.21 | 3.50 / 3.52 | 0.41 / 5.55 |
| 16 | 2.02 / 4.76 | 7.43 / 7.48 | 2.54 / 5.52 | 6.09 / 6.12 | 0.40 / 10.99 |
| 24 | 2.79 / 6.86 | 13.74 / 13.88 | 3.08 / 7.73 | 14.40 / 14.46 | 0.40 / 16.31 |
| 32 | 3.29 / 8.81 | 17.19 / 17.40 | 3.75 / 10.47 | 18.53 / 18.61 | 0.42 / 22.09 |

The comparable, successful PHP **8.1** run on the same workflow
demonstrated version-dependent timing, not identical host conditions:

| Count | Framed stream first / complete p50 ms | MIME stream first / complete p50 ms | Raw reference first / complete p50 ms |
| ---: | ---: | ---: | ---: |
| 8 | 5.60 / 8.26 | 4.17 / 6.22 | 0.51 / 9.21 |
| 16 | 7.38 / 12.08 | 7.02 / 11.30 | 0.55 / 19.61 |
| 24 | 10.27 / 17.54 | 9.97 / 16.53 | 0.51 / 28.11 |
| 32 | 13.29 / 23.12 | 13.12 / 22.13 | 0.52 / 36.59 |

Neither candidate is uniformly faster for *first* image than the raw
reference: a small raw HTTP request can finish earlier, especially
on a low-latency loopback. Batching's observed benefit here is fewer
requests and shorter **whole-set** completion at larger counts,
particularly with actual streaming. If an intermediary fully buffers
a response, the early-image advantage disappears.

### Transferred body bytes and framing overhead

| Count | JPEG/WebP source KiB | Framed body / overhead KiB | Multipart body / overhead KiB | Raw single body / framing KiB |
| ---: | ---: | ---: | ---: | ---: |
| 8 | 688.7 | 690.7 / 2.0 | 691.5 / 2.8 | 688.8 / 0.0 |
| 16 | 1377.4 | 1381.3 / 3.9 | 1382.9 / 5.5 | 1377.4 / 0.0 |
| 24 | 2066.3 | 2072.2 / 5.9 | 2074.5 / 8.2 | 2066.3 / 0.0 |
| 32 | 2754.9 | 2762.8 / 7.9 | 2765.9 / 11.0 | 2754.9 / 0.0 |

Rounding explains a slight discrepancy between some source and raw
reference numbers. For 32 items binary framed saves about **3.1 KiB**
relative to MIME, a small gain compared with image payload size.
This supports simpler framed semantics, **not** a claim of major HTTP
wire-throughput superiority.

## Mixed warm-cache measurements

These are synthetic protocol results with 25% new bytes and 75%
`not_modified`, not authenticated production caching.

| Count | Framed body KiB | MIME body KiB | Raw reference body KiB | Framed stream complete p50 ms | MIME stream complete p50 ms | Raw sequential complete p50 ms |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 8 | 14.3 | 15.2 | 12.6 | 0.93 | 1.11 | 5.31 |
| 16 | 28.6 | 30.3 | 25.2 | 1.36 | 1.61 | 10.58 |
| 24 | 42.9 | 45.4 | 37.8 | 1.71 | 2.05 | 15.81 |
| 32 | 57.2 | 60.6 | 50.4 | 2.03 | 2.54 | 21.05 |

A conditional raw single transfer still incurred one HTTP request
per image; most returned HTTP 304 without an image body. A batch
consolidated those validators into one response. This benchmark
explicitly does **not** model grant revocation or independent
authorized cache proof.

## Buffering, slow consumers and PHP worker exposure

On the PHP 8.5 32-image **cold framed** scenario:

| Metric | Stream | Fully buffered |
| --- | ---: | ---: |
| First verified image p50 | 3.29 ms | 17.19 ms |
| Entire batch p50 | 8.81 ms | 17.40 ms |
| PHP allocator peak | 2.00 MiB | 9.40 MiB |
| Python tracked allocation peak | 0.62 MiB | 8.36 MiB |
| PHP producer time p50 | 3.98 ms | 6.37 ms |

PHP full buffering's memory increased with response size: at 8/16/24/32
cold framed images approximately **4.00 / 6.00 / 8.06 / 9.40 MiB**,
versus the observed **2.00 MiB** in the stream mode. Python full-body
allocation likewise rose to approximately
**2.32 / 4.32 / 6.38 / 8.36 MiB**, versus approximately **0.61 MiB**
in streaming mode. These are allocator and tracked-allocation numbers,
not universal PHP/OS RSS limits.

A controlled 25 ms per-item producer delay highlighted the hazard of
assuming `flush()` guarantees early delivery. On PHP 8.5,
32-image cold framed completion was approximately **8.51 seconds**
and first validation approximately **28.49 ms** in the deliberately
slow-read/fragmented case, while the PHP producer's measured delayed
duration was approximately **0.81 seconds**. Client read size,
producer delay and local TCP buffering interact here. These
observations are reproducible on the sampled runner but are not
portable predictions of a particular proxy or production host.
A request holding a PHP process while a client reads slowly remains
a capacity concern; this built-in server does not quantify an FPM
worker pool or concurrency limit.

### CPU and per-item SHA-256

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_http_transport_benchmark.md#L252-L261).

## HTTP failures and cancellation

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_http_transport_benchmark.md#L262-L314).

### Bugs discovered by real negative controls

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_http_transport_benchmark.md#L315-L330).

## Fallback and backward compatibility contract for B3

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_http_transport_benchmark.md#L331-L360).

## Preliminary batch-size and timeout recommendation

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_http_transport_benchmark.md#L361-L390).

## Portability and unknowns

**Demonstrated:** PHP 8.1/8.5 syntax and producer interoperability
on separate hosted Ubuntu runners, Python 3.14 portable policies on
Windows, strict B1.1 framing in real localhost HTTP, client behavior
under intentionally induced buffering/fragmentation/corruption,
bounded per-item validation and deterministic error/fallback
classification. Both protocols parse all-at-once bytes or arbitrary
fragments without weakening integrity.

**Not demonstrated:** any production-provider configuration; HTTPS
latency or TLS handshake; mod_php/FastCGI/FPM behavior; reverse-proxy
stream flushing; HTTP/2 multiplexing; effective PHP worker count;
cross-user concurrency; network loss and retry behavior; production
auth/grant revocation, cache proof or content permissions; server
disk-cache effects; UI rendering and Tkinter paint time; real upload/
thumbnail generation; deployment readiness. Do not transform a
localhost microbenchmark into a universal latency/worker guarantee.

A fully buffering intermediary can remove the time-to-first-image
benefit of streaming. The protocol must remain correct in that case.
Conservative timeout and response-size negotiation must not depend
on a specific proxy brand, hosting company or runtime configuration.

## Concrete B1.3 scope

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_http_transport_benchmark.md#L415-L446).
