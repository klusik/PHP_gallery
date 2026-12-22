# Issue #362 B1.1: universal thumbnail-batch protocol benchmark

The ratified production-facing design contract is documented in
[B1.3 thumbnail batch v1](issue_362_thumbnail_batch_v1.md).

Historical experiment. Apply the [production thumbnail-batch contract](issue_362_thumbnail_batch_v1.md) to live work. Prototypes and rollout proposals below are historical evidence.

## Scope, provenance, and non-goals

This document describes an **isolated experimental protocol**, not a shipped
app-linking capability. B1.1 changes no production controller, service,
authentication scope, database schema, media cache, WinApp transport, or
Tkinter surface. The original single-thumbnail endpoint remains unchanged.

- Source branch: `feature/362-b1-thumbnail-batch-protocol-benchmark`.
- Baseline: `develop` at `cd8f2b3d98c5bad1623d951c94979de777d7d2c7`.
- PHP/Python integration benchmark: GitHub Actions
  [run 43021485434](https://github.com/klusik/PHP_gallery/actions/runs/43021485434),
  exact source `3321a0d925e278ec896b354255e1d05dee7c6bb4`,
  all three jobs passed.
- Reproducible owners: `tools/perf/issue_362_b1_producer.php`,
  `tools/perf/issue_362_b1_protocol.py`,
  `tools/perf/issue_362_b1_benchmark.py`,
  `tests/test_issue_362_b1_protocol.py` and
  `.github/workflows/issue-362-b1-protocol.yml`.
- This is a GitHub-runner, file-backed **transport simulation**, not an HTTP,
  proxy, TLS, authorization or production-server qualification.

### Tested environments

The focused workflow uses Linux PHP 8.1 and PHP 8.5 independently,
Python 3.14 on Linux, and Python 3.14 on Windows.
Pillow generates deterministic random-pattern JPEG/WebP images only on
disposable Linux CI runners. No binary fixture is committed. The producer
requires `GITHUB_ACTIONS=true` and
`GALLERY_WORKFLOW_ENABLE=disposable-only`, and runs only in PHP CLI.
No Composer, framework, Redis, daemon, cron, external server or persistent
database is required.

## Protocol alternatives

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_protocol_benchmark.md#L38-L60).

### Optional ZIP STORE alternative

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_protocol_benchmark.md#L61-L70).

## Proposed wire contract v1

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_protocol_benchmark.md#L71-L76).

### Shared item schema

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_protocol_benchmark.md#L77-L107).

### Binary framed response

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_protocol_benchmark.md#L108-L129).

### multipart/mixed response

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_protocol_benchmark.md#L130-L152).

### Required limits and timing policy

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_protocol_benchmark.md#L153-L174).

## HTTP responses and error boundaries

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_protocol_benchmark.md#L175-L196).

## Reproducible correctness and safety

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_protocol_benchmark.md#L197-L219).

## Benchmark design and metric interpretation

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_protocol_benchmark.md#L220-L245).

## Measured results

These values are from the successful [PHP 8.5 B1 run
43021485434](https://github.com/klusik/PHP_gallery/actions/runs/43021485434),
using exact SHA `3321a0d925e278ec896b354255e1d05dee7c6bb4`.
The equivalent PHP 8.1 and all modes, p95 and memory values are retained
as JSON and Markdown artifacts attached to the same workflow run.

### Serialized sizes and overhead

| Images | Source image KiB | Framed wire KiB | Framed overhead KiB | MIME wire KiB | MIME overhead KiB |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 8 | 688.7 | 690.7 | 2.0 | 691.5 | 2.8 |
| 16 | 1377.4 | 1381.3 | 3.9 | 1382.9 | 5.5 |
| 24 | 2066.3 | 2072.2 | 5.9 | 2074.5 | 8.2 |
| 32 | 2754.9 | 2762.8 | 7.9 | 2765.9 | 11.0 |

Values are rounded to 0.1 KiB. The actual artifact includes integer
byte counts and avoids rounding ambiguity. Overhead is all bytes above
the original image payload, including JSON metadata.

### PHP 8.5 monotonic times, simulated 65,536-byte reads

| Images | Framed PHP p50 / p95 ms | MIME PHP p50 / p95 ms | Framed parse p50 / p95 ms | MIME parse p50 / p95 ms |
| ---: | ---: | ---: | ---: | ---: |
| 8 | 1.23 / 1.29 | 1.23 / 1.25 | 0.86 / 1.23 | 0.93 / 0.94 |
| 16 | 2.34 / 2.37 | 2.33 / 2.35 | 1.65 / 1.71 | 1.80 / 1.82 |
| 24 | 3.43 / 5.38 | 3.41 / 3.60 | 2.60 / 3.56 | 2.66 / 2.75 |
| 32 | 4.53 / 4.56 | 4.56 / 4.62 | 3.37 / 3.44 | 3.59 / 3.61 |

At 32 images on this runner, first verified-item parser time is
approximately 0.07 ms p50 in both formats for simulated large chunks.
This measures **local parsing after a synthetic response already exists**,
not the first image reaching a client over a network.

For 32 images, PHP allocator peak is 2.00 MiB in this test, while Python
`tracemalloc` peak for 65,536-byte delivery is about 0.71 MiB in both
formats. When the caller buffers the entire 2.7 MiB response, tracked
Python peak rises to about 5.73 MiB. This illustrates why the receiving
HTTP library's buffering choice matters even when the parser is incremental.

## Portability and response buffering

HTTP servers, proxies, CGI/FPM gateways and TLS stacks may hold output
without immediately forwarding a PHP `flush()`. Neither candidate depends
on flushing each item. Both parse an arbitrarily chunked response or a
complete buffered response. The first-image advantage of true streaming
exists **only if** the delivery infrastructure actually forwards useful
bytes early. A buffered proxy may provide no first-image latency benefit
from one batch, and larger requests can occupy a PHP worker longer.

No vendor-specific configuration is a prerequisite. A compatible future
hosting environment needs PHP 8.1+, HTTPS, normal request-body handling,
a bounded response path and existing application storage/authorization.
There is no required proxy brand, worker count, PHP `memory_limit`,
`max_execution_time`, external queue or HTTP/2 support assumption.
Actual effective body limits and timeout policy must be observed at
runtime or in isolated staging evidence before activating larger batches.

A response containing 16 MiB is not a goal. It is an experimental
hard ceiling to reject pathological allocations. B2 should default
conservatively, honor individual-image limits and admit smaller batches
when resource evidence warrants.

## Preliminary protocol recommendation

**Prefer the versioned binary framed stream for B2 design exploration.**
It has a smaller, simpler deterministic envelope and supports safe
per-image yield. The measured 32-image wire savings relative to
multipart are only about 3.1 KiB, however, and synthetic parser times
are not enough to establish faster real HTTP. If integration with
standard MIME tooling becomes materially safer or simpler,
`multipart/mixed` remains a valid second candidate. Do not select
ZIP STORE by default.

The decision remains provisional pending actual HTTP buffering behavior,
security review and controlled staging measurements, without tests
against any production gallery installation.

## Remaining B1.2 and B1.3 work

[Original experimental method, decision or result](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/performance/issue_362_b1_protocol_benchmark.md#L325-L349).
