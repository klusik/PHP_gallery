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
