# Telemetry repair included in Version 0.105.1

Author: Rudolf Klusal

Source baseline: `php-gallery-deploy(20260920-092837).zip`.
The original repair introduced no migration or production setting change.

## Independent retention and archival

`telemetry_run_maintenance()` owns a nonblocking database lock, independent
scheduling, bounded deletion and daily checkpoint. Full site maintenance
invokes the telemetry wrapper independently of the thumbnail lock/window.
Scheduler-only site and cache-only modes leave telemetry to its own owner.
Master telemetry OFF leaves retained data untouched.

Current supported defaults in `app/configuration_defaults.php`:
(The original repair used a three-second budget and an hourly completed
interval.)

| Setting | Default | Meaning |
| --- | ---: | --- |
| `telemetry.maintenance_time_budget_seconds` | 10 | Cooperative slice budget |
| `telemetry.maintenance_delete_batch_size` | 5000 | Maximum rows per DELETE |
| `telemetry.maintenance_delete_batches` | 8 | Maximum DELETE batches per target |
| `telemetry.maintenance_rollup_days` | 7 | Maximum stable dates archived per slice |
| `telemetry.maintenance_retry_seconds` | 300 | Retry/catch-up interval |
| `telemetry.maintenance_interval_seconds` | 300 | Normal completed-slice interval |

Rotate the first independent purge target through durable
`telemetry_purge_next_table` even on exhausted deadlines. Visit one DELETE
per target per round, up to 8 rounds/40,000 per target. Missing/unknown cursor
starts at the first allowlisted target; read/write errors stop. Separate hourly
purge uses the same per-table cap and a durable checkpoint. All phases share
the cooperative deadline. Maintenance Center uses four seconds; CLI and
Telemetry action use the configured default and same fair batches.

[Visitor scheduling](REQUEST_SCHEDULER.md#admission-and-recovery) now owns
ordinary PHP opportunities and its bounded worker handoff. One selected
telemetry task uses `site_maintenance_telemetry_worker_run()`, which rechecks
capability, collection preference, DB throttle/lock and strict Maintenance
Center claim. Unknown or active claim refuses mutation. Force bypasses timing
only. Public render does no retention scan and exposes no secret. Optional
cron can advance due work without visits.

The original legacy trigger still serves its isolated compatibility fixture.
It accepts successful public Home/Gallery/Smart Gallery GETs only, excludes
preview/redirect/failed/HEAD/POST/media, and hands off by authenticated
`telemetry_only=1` POST to the configured origin. Its nonblocking lock and
configured retry marker (five minutes by default) also throttle failed sends.
The private token header, verified HTTPS where applicable and one-second
socket bounds remain. Failed handoff can retry at a later opportunity.
[Original trigger and transport evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/TELEMETRY_0105_REPAIR.md#independent-retention-and-archival).

Deadlines are checked between statements. They are not a database-side query
cancellation guarantee. Retention ages remain the existing administrator
settings.
The configured age is displayed separately from the observed overdue-row count.
Deleting rows does not promise immediate filesystem shrinkage of InnoDB files.

Raw events and other independent retention targets are cleaned before archival.
Hourly data is deleted only when older than both its retention limit and the
persisted exclusive archival checkpoint. A day is upserted before the checkpoint
advances. After partial deletion, a resumed worker must not re-upsert that day
from its incomplete hourly input. A checkpoint read failure or malformed stored
date refuses replay and hourly deletion instead of pretending this is the first
run. Retention-setting read failures similarly do not become destructive
defaults.

The archival boundary matches the collector's 86400-second late-event horizon,
including local daylight-saving transitions. Recently completed but still
changeable dates are refreshed separately. The current partial day is not rolled
into a completed daily total. Long-window reports have not been switched to
daily
storage merely because archival now works; consistency remains observable first.

`telemetry_job_runs` now receives a started record and a completed/failed
terminal
record for actual admitted slices. A leftover started record is reconciled as
interrupted only after exclusive lock admission. Job completion means that the
bounded slice finished, not necessarily that its historical backlog is empty.
The result's `has_more` flag distinguishes those cases. Operational failures
expose
bounded codes rather than SQL or database exception messages.

## Measurement and reporting

- Activation-origin SQL contains actual whitespace, not literal backslash-n.
  Query failure is distinguishable from an empty result. Both daily consistency
  query families are admitted by the profiler rather than returning unavailable
  without executing.
- Page-load collection runs in a task after the load event finishes, including
  a collector loaded after the document is complete. Missing/nonfinite/zero
  measurements are not accepted as zero-millisecond loads. Historical page-load
  aggregate buckets containing invalid zeros are excluded, not rewritten.
- Complete Overview and standalone traffic exports use canonical event counts
  for page/photo activity. Legacy session counters remain available as
  diagnostic
  evidence. Session duration, bounce and cohort-based entry/exit counts retain
  their existing semantics and are explicitly described as such.
- The four traffic segments are all, non-bot-classified desktop/tablet/phone,
  bot-classified, and unclassified. Neither recognized desktop nor a bot
  substring
  is proof of a person's identity. Server media events classify a transient UA
  into bounded device/browser/OS values without storing that UA. Old unknown
  media is not retroactively reassigned to people or bots.
- Decoded-cache observations distinguish current preview and current full-source
  lookups. Background preloads without navigation ownership are not added to
  visible lookup ratios. Hits are emitted only for a resolved usable cached
  image;
  failed preloads that fall back to a fresh load emit one miss instead. Late
  resolutions from superseded navigation do not produce a new hit/miss
  attribution.
  Phase detail uses the retained raw-event window, not the longer aggregate
  window.
- Historical high-open sessions are retained and explicitly described, including
  their share of all opens in the selected session cohort. No heuristic deletes
  the 7833-open session or claims to reconstruct its real human activity.

## SQL observations and scope

Common public gallery/page requests prime one bounded shared schema snapshot.
Cover/background readiness and thumbnail-column discovery reuse the canonical
cache and its existing migration invalidation. This does not weaken
missing/unknown
schema handling, media authorization, or image visibility checks. Public media
requests retain their existing post-session-unlock priming path.

DB telemetry exposes separate slow, high-volume and failed fingerprint tables,
plus the first/last observed hourly buckets. Those database totals are
installation
operations, not bot-filtered visitor statistics. Newly collected affected-row
counts exclude metadata statements and failed executions; returned-row counts
are labelled unmeasured. Historical misclassified affected-row counters are not
rewritten. Optional `IF [NOT] EXISTS` keywords no longer become a table named
`if`.

The large SELECT volume on `images` in the supplied report is not enough to name
or safely remove every expensive caller. No speculative authorization-sensitive
image lookup cache was added. Compare fresh high-volume fingerprints and fixed
workload measurements before treating this part of performance work as complete.
Production ZIP-cache filesystem permissions are also outside this source patch.

## Applying and checking the patch

[Original 0.105.1 source-review patch and deployment/check sequence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/TELEMETRY_0105_REPAIR.md#L159-L192). The patch is not an updater package. Current package and canonical manifest ownership are in [production files](PRODUCTION_FILES.md). Retain deployment backup and repository-relative file placement; keep test/work-log material out of an FTP deployment.

With telemetry enabled, invoke the existing maintenance cron around every five minutes or run a bounded CLI slice from app root:

```sh
php scripts/telemetry_maintenance.php
```

A failed slice exits nonzero. `has_more: true` retains work. Manual action requires POST and CSRF. Do not introduce manual destructive SQL or credentials.

Inspect successive job records, overdue counts, stable-day progress and completed-date consistency. Check when thumbnail work is busy or outside its window. For measurements, inspect photo navigation before delayed decode/after cache reuse, positive settled page-load values and actual activation-origin rows. Compare all four segments and standalone/Overview canonical page totals at a common cutoff. Preserve historical unclassified media scope and account for arrivals between exports.

## Verification boundary

Use the central runner for the complete source audit:

```sh
php scripts/audit.php --profile=full
```

The central registered telemetry suites cover strict checkpoint/retention
reads, injected interruption/replay, late beacons, lock/throttle/OFF, SQL
construction/profiling, canonical counts, privacy, navigation and async cache
accounting. `telemetry_daily_rollup_consistency_test.php` and
`telemetry_database_retention_test.php` own current archival/retention checks;
`request_scheduler_test.php` covers the current admission seam. SQL
construction mocks provide no live MariaDB or installed qualification.
The [original repair handoff](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/TELEMETRY_0105_REPAIR.md#verification-boundary)
records the old local verification scope and temporary report pointer.
