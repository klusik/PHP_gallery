# Bounded database telemetry persistence

The request-local database observer still groups executed statements by route,
operation, table and normalized fingerprint. It retains the existing per-query
rounding, slow threshold, failures, sums and maximum latency. SELECT row counts
remain deliberately zero. Raw SQL, bound values and driver errors never enter
aggregate parameters.

The telemetry model now writes up to 64 aggregate rows per parameterized INSERT
into `telemetry_db_query_metrics`. Its thirteen columns use 832 placeholders at
that bound. This reduces N nonempty aggregate buckets from N INSERT executions
to ceil(N / 64). The observed local 33-bucket workload would require one rather
than 33 INSERTs; the observed production 78-bucket workload would require two
rather than 78. These are query-count predictions, not measured latency gains.
The reported local shutdown tail was about 40 ms; the production observation
contained 78 UPSERTs before FPM detach and 130/331 ms timings. Batching does not
move response finishing, release a session or change shutdown ordering.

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
single-row compatibility writers. Its existing required/optional environment
and safety checks are unchanged. The observer fault contract was run locally on
PHP 8.4 and passed. The real storage-compaction fixture also passed against a
test-owned disposable MariaDB database. Exact-candidate hosted database results
and target-host latency measurements remain required before claiming qualified
database compatibility or observed performance gains.

No TeX manual impact: this internal persistence optimization changes neither
administrator controls, metric semantics nor documented operating procedures;
this reference records its implementation and qualification limits.

## Collection and archive follow-up (#574)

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

The fresh and populated schemas contain the primary key and nine secondary
indexes from the original telemetry migration. Gallery and image index prefixes
support the deployed foreign keys and reference cleanup in the gallery mutation
owner. On the 200,000-event MariaDB 10.11 and MySQL 8.4 fixtures, retention and
recent-event plans chose the time index. Client-error and photo-session plans
chose the event-name/time index. The sampled plans support retaining these paths.
Removal of an unchosen index requires evidence beyond the sampled queries.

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

### Matched local HTTP evidence

The disposable MariaDB 10.11 fixture ran the same seeded pages, twenty
repeated browser batches and fifty prebuilt WebP thumbnail requests per arm.
SQL totals come from database statement logs. Browser batch settings SELECTs
exclude schema introspection. Other test workloads ran on the same host, so the
latency samples describe this environment and its load.

| Workload and metric | Base `bba47d34` | Candidate |
| --- | ---: | ---: |
| 20 batches of 20 events, executed SQL | 4,001 | 421 |
| Same batches, settings SELECTs | 2,540 | 20 |
| Same batches, raw / session / hourly write statements | 400 / 400 / 400 | 20 / 20 / 20 |
| Same batches, observer writes | 20 | 20 |
| Same batches, p50 / p95 | 170.9 / 209.7 ms | 45.1 / 70.0 ms |
| Same batches, PHP peak allocated memory | 4 MiB | 4 MiB |
| 50 WebP responses, executed SQL | 1,599 | 1,001 |
| 50 WebP responses, settings SELECTs | 598 | 50 |
| 50 WebP responses, raw / hourly write statements | 50 / 50 | 0 / 50 |
| 50 WebP responses, p50 / p95 | 46.2 / 73.6 ms | 35.6 / 70.3 ms |

Both engines passed the bounded real-SQL rollback and daily archive parity
tests. The MySQL 8.4 browser runs also executed 4,001 and 421 statements
respectively, with the same per-table write counts. The MySQL p50/p95 fell from
351.0/441.1 ms to 52.1/79.4 ms in this sample. PHP peak allocated memory changed
from 6 MiB to 4 MiB. Capacity checks at 200,000 and over one million raw events
on both engines included 100,000 SQL metrics, 40,000 sessions, 30,000 hourly and
40,000 daily rows. With that fixture schema already current, migration replay
accepted concurrent browser writes. The later two-row configuration seed was
tested separately on each engine. It leaves the measured persistence owners
and data-table layout intact.

### Growth under constant media traffic

The replay used 1,000 media requests per simulated day, with 50 new browser
sessions, across ten days. The production Lightweight settings match the
benchmark arm with SQL enabled, fingerprints off and media detail off. Here
are the new rows after 10,000 media requests on both engines.

| Mode | Raw events | Sessions | Hourly | Daily | SQL metrics |
| --- | ---: | ---: | ---: | ---: | ---: |
| Baseline | 12,230 | 500 | 4,820 | 273 | 21,640 |
| Lightweight | 2,230 | 500 | 4,820 | 273 | 2,090 |
| Full diagnostics with aggregate media | 2,230 | 500 | 4,820 | 273 | 22,600 |
| Full diagnostics with per-transfer media | 12,230 | 500 | 4,820 | 273 | 23,960 |

With 16 KiB InnoDB pages, data and index growth fell from 100 to 18 pages at
1,000 requests and from 1,372 to 291 pages at 10,000 requests (21.2%). The two
Full diagnostics arms used 788 and 1,372 pages at 10,000 requests. Allocation
grew by 19.34 MiB for Lightweight on MySQL and 19.52 MiB on MariaDB, against
43.54 and 43.72 MiB at baseline. File allocation includes reserved extents.
Hourly measures and the daily archive kept the same totals, including all
551,285,000 media bytes. Most remaining Lightweight pages belong to hourly
aggregates and browser events used in error, session and cache reports.
