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

Use `tests/admin_log_incident_test.php` and
`tests/auth_schema_policy_test.php` for fixture ownership.

## Large diagnostic and complete log exports

Diagnostic TXT reports the sampled count alongside each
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

<a id="p0-historical-archive-recovery"></a>

## Archive recovery and orphan reclamation

A maintenance lease serializes bounded legacy orphan cleanup, archive
retention and live work. The scheduler records a retry fence before expensive
work. The segmented writer reconciles its deterministic workspace, caps one
segment at 500 rows, and uses independently verified archive parts and durable
exact-row deletion receipts. Backlog slices make the owner due again after
60 seconds and caught-up schedules it after 24 hours. These are admission
times for the next eligible request or cron, so an idle installation waits
for an opportunity. The [archive recovery guide](ADMIN_LOG_ARCHIVE_RECOVERY.md)
defines the archive and recovery invariants.

Current workset cap is 128 MiB including scratch reservations; preserve live
rows if high-entropy or oversized days cannot fit.

Keep HTTP and structural qualification separate. Load the incident ledger
only at incident, recovery and Admin boundaries. Preserve shared checkpoint
and slot ownership and on-demand database-panel loading.

## Runtime and hosting compatibility

Archive admission depends on available PHP extensions, actual filesystem
operations and request or cron opportunities. Verify those capabilities and
separate private archive path protection against the deployment.

### Registered web remediation coverage

Use the central registry for authorization, telemetry semantics/privacy,
segmentation and page/image/media/cache/DB observations, including
`public_media_authorization_contract_test.php`,
`telemetry_dimension_normalization_workload_test.php`,
`telemetry_daily_rollup_consistency_test.php`,
`legacy_download_cache_health_test.php`,
`thumbnail_compatibility_model_test.php`,
`admin_gallery_report_semantics_contract_test.php`,
`site_maintenance_diagnostics_contract_test.php` and
`gallery_audit_remediation_stage11_contract_test.php`. The latter name identifies
the existing fixture; it is not a staged release policy. Require measured
table rows, data/index bytes, growth, horizon/retention, dimension cardinality
and request-local sanitized query/EXPLAIN evidence before changing indexes or
retention. The workload keeps image-level dimensions while collapsing
irrelevant page-view dimensions. Never switch long-window reports to daily
storage while completed-day consistency is missing or mismatched.

### Thumbnail format compatibility

`thumbnail_format_metadata_consistency_test.php`,
`thumbnail_compatibility_model_test.php`, `public_thumbnail_markup_test.php`,
`public_thumbnail_rendering_model_test.php` and
`thumbnail_warmup_model_test.php` retain the owner boundary. Default or explicit
modern mode advertises only WebP in both progressive and responsive markup,
including with valid historical JPEG records/files. Explicit legacy supports
valid JPEG and WebP. Authorized cleanup removes stale JPEG metadata whether or
not its file exists. Old modern-mode JPG requests never generate bytes or
change settings.
