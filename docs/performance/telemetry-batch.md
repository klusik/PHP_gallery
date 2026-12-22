# Bounded database telemetry persistence

The request-local database observer still groups executed statements by route,
operation, table and normalized fingerprint. It retains the existing per-query
rounding, slow threshold, failures, sums and maximum latency. SELECT row counts
remain deliberately zero. Raw SQL, bound values and driver errors never enter
aggregate parameters.

The telemetry model now writes up to 64 aggregate rows per parameterized INSERT
into `telemetry_db_query_metrics`. Its thirteen columns use 832 placeholders at
that bound. For N nonempty buckets this requires ceil(N / 64) statements. Keep
response finishing, session release and shutdown ordering with their
existing owners. [Original statement-count and detach observations](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/performance/telemetry-batch.md).

SQL ownership stays in `app/models/telemetry.php`. The existing MySQL/MariaDB
`ON DUPLICATE KEY UPDATE` dialect adds supplied counters/sums and takes the
greatest latency. There is no schema, index, setting or migration change. The
placeholder bound also stays below SQLite's historical 999-variable limit,
but this writer already uses MySQL-specific SQL: this change introduces no
SQLite execution support or untested driver-specific fallback.

The historical single-aggregate writer delegates to the same batch owner.
Malformed row widths are rejected before any statement is prepared. Empty
batches perform no SQL. The observer clears its buffer before persistence and
suppresses all self-observation for the complete flush. A database exception
still stops subsequent work and leaves the request fail-open; suppression is
released in `finally`. Completed batches remain committed under the existing
connection semantics. The model retries only the exact failed UPSERT statement,
at most once, when MySQL/MariaDB reports a known deadlock or lock-timeout
rollback and the connection is not in a transaction. The retry waits at most
5 ms. It never replays earlier committed chunks, starts a transaction, or retries
preparation, missing schema, connection loss, or unknown errors. An exception
after a server commit has an ambiguous outcome and is dropped rather than
replayed, avoiding double counting. Other failed batches are dropped explicitly;
this is bounded best-effort telemetry, not a durable queue, and observed counts
may under-report during a prolonged database outage.

Flush failures report a bounded category, SQLSTATE, integer driver code,
aggregate count and chunk count through the shared incident lifecycle. SQL,
bound values, DSN, credentials and exception text remain excluded. One
recovery check follows every later positive flush, so a new PHP request can close
an incident persisted by a failed prior request. The central incident owner
checks its fixed slot and acts only on active state; recovery logging itself
remains suppression guarded and cannot change the result of a successful
telemetry write.

The registered `telemetry_database_observer_contract_test.php` exercises the
real model through a capturing PDO boundary: exact aggregation parameters,
placeholder batching across the bound, empty and malformed batches, recursive
suppression, privacy, deadlock and lock-timeout retry, permanent and ambiguous
failure handling, partial multi-chunk success, and incident recovery. It does
not execute database SQL. Cross-request recovery is modeled by clearing the
observer's request-local state between the failed and successful flushes.
The existing registered `telemetry_storage_compaction_database_test.php` also
executes the real UPSERT through its validated disposable MySQL/MariaDB
connection and temporary shadow table. It covers duplicate keys within one
statement, duplicates across the configured 64-row boundary, independent route
and fingerprint identities, exact counter/sum/max/timestamp values, and both
single-row compatibility writers. Required and optional database fixture environments remain distinct.
Current hosted candidate and target-host observations own actual database
qualification and performance claims.

<a id="collection-and-archive-follow-up-574"></a>

## Collection and archive ownership

| Producer | Admission and storage | Report and retention |
| --- | --- | --- |
| Browser usage, timings, cache and client errors | First-party HTTP batch, privacy settings and sampling. The model commits normalized raw events, session deltas and hourly measurements together. | Raw rows support error, recent-event, photo-session and cache-phase reports. Sessions own unique-session measures. Hourly rows supply rolling metrics and the daily archive. |
| PHP thumbnails, originals and downloads | The authorized delivery owner records the observed response once. Successful responses use the existing hourly identity. The optional media-detail preference also records a raw row. | Counts, bytes, variants and technical traffic segment remain in the hourly metrics and daily trends. Recent events show samples retained as raw rows. |
| PDO execution | Lightweight groups by route and operation. Full diagnostics adds table and normalized fingerprint, with excess groups recorded as route and operation totals. Off pauses new SQL observations. | Active modes retain duration, slow-query and failure totals. Fingerprint reports use the retained detailed data. Both active modes use the same SQL retention policy. |
| Scheduled telemetry maintenance | The existing database advisory lock, job lifecycle, deadline and durable checkpoints retain ownership. | Bounded retention uses validated policy. Hourly deletion requires a completed daily archive. An unchanged provisional archive performs no row replacement. |

The browser receipt acknowledges validated observations committed by the server.
An unconfirmed persistence result remains explicit. Browser sampling is per
event, including session-start events. Captured session rows describe observed
sessions. A zero sampling probability disables the corresponding observations.
Daily totals use the same receive-time basis as hourly totals. Client timestamps
remain available in retained event detail.

### Raw event index assessment

Keep the original primary key and nine secondary indexes, including
gallery/image FK support and source-cleanup paths. Query plan evidence for
one workload cannot authorize removing an unused-looking index.
[Original exact plan and cardinality evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/performance/telemetry-batch.md#raw-event-index-assessment).

| Secondary key prefix | Source use and decision |
| --- | --- |
| `occurred_at` | Expiration, recent events and time-bound cache diagnostics. Retain the range access path. |
| `event_name, occurred_at` | Client errors, photo-session/origin diagnostics and cache-phase filters. Retain the range access path. |
| `gallery_id, occurred_at` | Gallery reference cleanup, FK support and gallery-specific raw diagnostics. Retain. |
| `image_id, occurred_at` | Image reference cleanup and FK support. Retain. |
| `session_hash, occurred_at` | Session grouping is used by raw-photo diagnostics. The observed queries chose the event/time index. Keep until selective session access and deployment evidence justify a change. |
| `route_name, occurred_at` | Route is displayed and grouped in reports. No standalone leading-route filter was found in the audited code. |
| `request_id` | Local event correlation is stored. No current SQL lookup by request identity was found. |
| `cache_result, occurred_at` | Used as reported data. Audited cache queries filter by event/time and group results. |
| `error_kind, occurred_at` | Error summaries group after filtering by event/time. |

Index removal and further compaction are deferred. Even an in-place index drop
needs a table metadata lock. Shared-hosting lock waits, temporary capacity and
server capabilities must be known before introducing an update that depends on
DDL. The collection changes work with the existing schema, including the
retained aggregate identities. Upgrade seeds two preferences in one statement
through the existing migration runner. Fresh installations and upgrades default
to Lightweight SQL diagnostics and aggregate-only media collection. The Setup
Wizard uses the same installation preferences. Explicit collection and SQL Off
settings are preserved. The migration can replay after an interruption and
preserves subsequent choices. The two detail preferences are independent.

<a id="matched-local-http-evidence"></a>
<a id="growth-under-constant-media-traffic"></a>

[Original paired HTTP, archival parity and growth evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/performance/telemetry-batch.md#matched-local-http-evidence)
records exact computations, fixture shapes, source identities and retained
measurements. Observe SQL statements independently of TTFB, engine/host
identity, worker scheduling and actual disk allocation. Reserved InnoDB extents
are included in allocated bytes. Use matched input traffic and verify equal
hourly/daily totals and retained raw-event semantics before making a claim.
