# Web production reliability

The stabilization branch started at `34af916`, the shared `develop`,
`main`, and `v_1.11.2` revision on 9 December 2026. The baseline below
uses the aggregated incident counts supplied in the production audit.
Individual production records and the exact installed revision for each
historical event were unavailable. Regressions use disposable data.

## Event evidence

| Event | Supplied count | Current source and regression evidence |
| --- | ---: | --- |
| `auth.schema_inspection_unavailable` | 169,275 | `app/security.php` and `app/services/auth_persistence.php` used to inspect before checking the cookie shape. The restore path now has a zero-query fast return and retains a well-formed cookie through transient refusal. `app/models/auth_persistence.php` rechecks revocation, expiry and the Admin role under a current lock before establishing identity. The authentication schema, viewer, delegated-session and MariaDB session-route fixtures passed. |
| `seo.request_guard_rejected` | 396 | `app/controllers/public_tags.php` emitted a pagination key forbidden by `app/services/seo_request_guard.php`. The guard now admits a single valid value and the public canonical reflects the effective page. Guard, tag view-model, Lightbox and Smart Gallery regressions passed. Physical gallery URLs retain their own narrower query contract. |
| `update.worker_failed` | 41 | Historical download/extract failures preceded activation. Current release identity, Range validation, checkpoint, lock and recovery code already covered most signatures. The retained change carries safe transport codes through `app/services/github.php` and `app/services/updates_jobs/download.php`. Transport, resumable state-machine, latency, safety and activation tests passed. |
| `cache.automatic_status` | 29 | Severity in `app/services/cache_lifecycle/observability.php` was tied to cumulative counters. The current finding now controls warnings and the registry keeps historical counters. The registry and cache diagnostics fixtures passed after simulating confirmed recovery. |
| `seo.request_guard_log_limit_reached` | 14 | The old settings counter raced across requests and produced warning noise when sampling reached its cap. The request guard now emits fixed reason observations into the shared incident slots. The SEO status and policy tests cover the lower-bound display and honor the administrator's logging preference. |
| `telemetry.database_observer_flush_failed` | 5 | `app/services/database_observer.php` previously discarded pending aggregates after the first failed flush without safe DB classification. `app/models/telemetry.php` retries one statement only after a known rollback. Ambiguous writes and unavailable schema have a bounded drop policy, and a later successful flush provides recovery evidence. Observer fault injection and disposable MariaDB compaction passed. |
| `app_linking.browser.browser_request_missing` | 5 | `app/controllers/app_linking.php` used this warning for an ordinary browser GET with no paired request. The idle page now records an ordinary page outcome, while a submitted claim still requires its session-bound handle. The linking security contract passed. |
| `update.job_failed` | 4 | The updater lifecycle already separates a transient worker attempt from terminal job failure. Current recovery and activation fixtures passed, including retries, missing assets and the boundary where rollback becomes subject to activation evidence. The supplied counts alone cannot determine the terminal cause of each historical job. |
| `gallery.folder_move_failed` | 4 | The reported catalog and disk collisions were deliberate no-clobber checks in `app/services/gallery_mutations.php`. The editor now surfaces the destination conflict. The MySQL concurrency regression verifies that a competing application move leaves row, source and destination intact. An independent process with parent write access can still race POSIX directory rename. |
| `cache.automatic_failed` | 3 | The registry previously collapsed catalog refusal into a generic exception. `app/services/cache_lifecycle/inventory.php` now checkpoints a bounded catalog, and the registry preserves explicit deadline, density, metadata, unreadable, integrity and I/O outcomes. Cache lifecycle, scheduler and registry fixtures passed with yielded, corrupt and changed-directory states. |
| `gallery.public_trashed` | 2 | `app/controllers/admin_public_inline.php` now marks an individual receipt completed only after complete root, row and folder accounting. `app/models/gallery_trash.php` rolls back a changed delete count. The Trash model regression passed with complete and incomplete outcomes. |

## Operational diagnostics

Admin Logs shows recent checkpointed incident state alongside historical
rows and their manual review workflow. A confirmed live probe can recover
an active incident. Quiet incidents retain their last confirmed state.
Expected security refusals appear as sampled informational summaries.
Successful gallery Trash operations retain individual audit rows with their
actor and subject. Partial Trash and permanent deletion follow the
existing review policy.

The fixed diagnostic slots cover persistent-login restore, other
authentication schema operations, database-observer flushes, and SEO
request-guard refusals, plus the archive-maintenance recovery incident.
Each slot contains an atomic checkpoint of at
most 4 KiB, a single lock file and one reusable scratch path.
Persistent login uses one additional cooldown marker. Reason keys and
diagnostic fields are fixed by the emitting policy. The slots store
counts, timestamps, severity, a fingerprint and a short correlation
value. Restore always checks current schema and credential state before
establishing identity.

The request buffer counts accepted observations in memory. A shared
nonblocking checkpoint admits samples at most once per slot every
five seconds. Observations from other requests in the interval, lock
contention, write failures and process interruption can leave gaps.
Displayed counts are lower bounds. The five-second restore probe
interval admits a live check after a transient fault without relying on
a previously good schema result.

Receipts use the existing Admin log writer. Operational slots publish
at most once per five minutes, and expected security traffic publishes
at most once per 24 hours. An observation can reach a later receipt
through the archive or scheduler opportunity. An uncertain SQL outcome
can repeat the same snapshot after the cooldown. The snapshot is a
cumulative count and repeated historic receipts must not be summed.
Locally committed checkpoint state remains visible when receipt storage
is unavailable. Lost or unwritable checkpoint storage can reduce
diagnostic coverage while requests continue to enforce their ordinary
authentication and access contracts.

## Verification budgets

| Work | Bound |
| --- | --- |
| Absent or malformed remember cookie | Zero persistent-login schema inspections or token queries |
| Active restore fault | One admitted live probe per five seconds per installation with a writable spool |
| Incident storage | Five fixed slots, 4 KiB per checkpoint or scratch file |
| Incident writes | One normal checkpoint per slot per five seconds, plus lifecycle changes and receipt claims or acknowledgments |
| Operating log receipts | One publication attempt per slot per five minutes, or 24 hours for expected SEO refusals |
| DB observation retry | One retry of the affected statement after a known rollback, with a five-millisecond delay cap |
| Cache catalog | At most 4,096 root names, 64 MiB metadata, 64 KiB write buffer, 180 ms normal slice and up to one second of existing catalog borrow |

The 200,000-observation MariaDB fixture performed one SQL insert for the
burst. A second workload with 200,000 independent request buffers in the
same checkpoint window performed zero additional inserts. The initial
checkpoint occupied 493 bytes and the first burst grew the measured PHP
heap by 3,432 bytes. The SQLite copy under syscall tracing also ran its
lock, interruption, recovery, recurrence and receipt-retry scenarios. The
trace for the incident paths recorded 200,100 metadata calls, 47 opens, 46
reads, 10 writes, nine renames and 12 lock calls. Most metadata calls came
from resetting the stat cache once per simulated request. The old writer
path attempted an individual insert per accepted warning and the production
baseline contained 169,275 auth schema warning rows. A separate legacy-shaped
MariaDB workload ran 200,000 individual INSERT statements and verified
200,000 resulting rows in one disposable test transaction.

See `tests/admin_log_incident_test.php` and
`tests/auth_schema_policy_test.php` for the two stress fixtures.

## Large diagnostic and complete log exports

The production TXT export exceeded the installation's 90-second PHP request
limit. The available output contained 17,933 complete entries, including
17,430 from the group with 169,275 recorded occurrences. The original exporter
used bounded keyset reads and serialized each selected row in the same request.
Diagnostic TXT now reports the sampled count alongside each
selected group's full count, date range and signatures. Complete TXT uses
authenticated maintenance jobs and exposes a download only after all
selected identities, content hashes and the final artifact are verified.
The controller opens the artifact before committing its response headers.
The legacy ZIP endpoint refuses oversized requests before allocating an
archive.

The export job service creates `data/admin-log-exports/.htaccess` when it first
opens job storage. The release includes the parent guard at `data/.htaccess`.
Git ignores the generated export guard and the job service's runtime files by
path.

The job keeps a stable ID high-water mark with bounded keyset reads. It compares
source fingerprints before and after assembly and stops if the selected rows
change during either verification pass. Appends above the high-water mark stay
outside the job. A transaction started before the job can commit a lower ID
after a verification pass has moved beyond that ID. Each database transaction
ends within its owning request. The job caps slices at two seconds,
source rows at 64 KiB of raw text, the artifact at 128 MiB, retained storage at
448 MiB for two jobs, and a job at 2,048 segments. The artifact expires after
24 hours. Limits keep an incomplete job unavailable to download.

The MariaDB load fixture verified all 200,000 exported IDs, including the
169,275-row incident group. It observed 600 opportunities, at most 2.114 seconds
per slice, 858.186 aggregate seconds and 3,504 SELECTs. The 1,167 segments
assembled into a 74,196,720-byte TXT. The only write was the fixture's
concurrent append. The job preserved its checkpoints across requests, excluded
the append and refused a mutated source dataset.

## P0 historical archive recovery

The hosting report cited 826G in the 2026 archive tree, with 15,567 November
entries and visible scratch sets repeating about every three minutes. The
last visible completed ZIP was dated 18 November. The large authentication
incident occurred the following day. The oldest visible scratch set was
from 27 November. After partial manual cleanup, the reported remaining
filesystem usage was about 162 GiB and the MariaDB backlog about 150 MB.
These are supplied production observations.

On the historical implementation, three externally terminated serialization
attempts against 200,000 synthetic rows left nine work files totaling
2,887,665 bytes and reread 1,485 fully emitted records before interruption.
The subsequent successful request serialized all 200,000 rows again, published
a 5,060,591-byte verified ZIP and removed the archived rows. Source introduced
in `c53abc6` allocated three random names and relied on `finally` for cleanup.
Each failed request retained the eligible rows, so the oldest day was selected
again. The reproduction establishes this amplification mechanism. The precise
production termination cause and installed revision during the incident
remain unknown.

A maintenance lease now serializes bounded legacy orphan cleanup, archive
retention and live work. The scheduler records a retry fence before expensive
work. The segmented writer reconciles its deterministic workspace, caps one
segment at 500 rows, and uses independently verified archive parts and durable
exact-row deletion receipts. Backlog slices make the owner due again after
60 seconds and caught-up schedules it after 24 hours. These are admission
times for the next eligible request or cron, so an idle installation waits
for an opportunity. The [archive recovery guide](ADMIN_LOG_ARCHIVE_RECOVERY.md)
describes the invariant, compatibility and rollout measurements.

The disposable MariaDB acceptance reached `caught_up` and independently
verified all 200,000 IDs in 401 ZIP segments across two historical days. It
deleted every eligible row in 401 SQL statements and retained 5,000 new
ineligible rows. It recorded 1,206 maintenance opportunities including replay,
with a 0.9084-second maximum request, 55,050,240 peak worker bytes and
12,953,997 peak workspace bytes. The repeat recorded zero deletes and inserts,
an identical archive hash map and an empty working directory. Successful
catch-up restored the daily cadence. The fixture advanced its due time between
eligible requests while checking each persisted interval.

An independent repeat with the Admin storage counters enabled reproduced
the exact 200,000-row cleanup and 401 unchanged ZIP segments. Its longest
worker call took 1.1305 seconds. Disposable process-loss checks also killed
one worker after publication and a second after its SQL commit while the
receipt write was blocked. Later maintenance kept the published ZIPs and
accounted for the already absent rows before completing exact cleanup.

The failure fixture exercised 1,000 controlled retries, including 167 refused
writes on Linux `/dev/full`. The peak was 7,340,093 logical bytes, with 61
checkpoint bytes after the final retry. Sparse fixtures recorded 1,225,858,269
logical bytes reclaimed across the attempts. The active workset limit is
128 MiB including scratch reservations. High-entropy or oversized days can
reach the cap and pause with their live records preserved.

All nine actual HTTP lifecycle probes passed the existing route budgets.
The Admin overview loaded 218 PHP files at its existing ceiling. The
authenticated storage maintenance tab loaded and rendered its own database
panel on demand.

The first hosted FULL found 165 files in the static public gallery plan,
one above the existing ceiling. The shared logger eagerly included the incident
ledger. The existing request diagnostics owner now supplies the ledger at
incident, recovery and Admin boundaries. The generated plan passes the
structural ratchet with 164 gallery files. Incident slots and checkpoint path
validation have one shared policy owner.

## Runtime and hosting compatibility

PHP 8.1.34 parsed all 92 changed PHP files and passed scheduler, legacy ZIP,
workspace admission, orphan cleanup and retry tests. With PHP 8.1.34 and
MySQL 8.4.13, the maintenance owner caught up across two eligible dates,
the interrupted publication and deletion-receipt fixture recovered, and
retention passed in a child without ZipArchive. The no-ZIP retention fixture
also passed on MariaDB 11.4. The full 200,000-row archive acceptance used
MariaDB 11.4.

The provider-neutral review covered feature code, configuration, translations,
the unreleased notes, operating guides and all four manuals. Archive admission
uses the available PHP extensions, actual filesystem operations and the
scheduler's request or cron opportunities. Deployment instructions describe
how to verify those capabilities and check protection of private archive paths.
