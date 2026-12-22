# Admin log archive recovery and rollout

Use this guide to prepare a rollout, observe archive maintenance, and verify
recovery on your installation.

## Before deployment

1. Keep the current hosting files and database as the recovery baseline. Make a
   coordinated backup of the application data directory and database, and
   confirm that the backup can be read.
2. Record the number of eligible live rows and a read-only inventory of
   `data/admin-log-archives/`. If the archive directory exists, record its
   file count and total logical bytes. Record available filesystem capacity
   if the environment reports it. Keep the collection time and tool so the
   measurements can be compared after rollout.
3. Check that the application can write to its archive and maintenance state
   directories, and that maintenance has a configured cron trigger or eligible
   requests. Archive mode requires PHP ZipArchive. Verify these capabilities
   on the installed runtime.
4. Serve the application through its public document root or configure
   equivalent access rules that protect the archive and maintenance state
   directories. Verify that direct requests to private archive paths are
   denied and that authenticated Admin downloads work.
5. Deploy the qualified package through the installation's normal update
   process. Keep the current retention settings during the rollout and let
   maintenance reconcile any existing work files.

## Verify after deployment

1. Sign in as an administrator and open **Logs → Maintenance & archives**.
   Existing archive days appear as discovery finds them. Browse by date with
   the list pagination and open a day's parts in place. Compare storage totals
   once discovery completes. Use **Advanced maintenance diagnostics** to
   record active work, observed orphans, eligible files, unknown data, confirmed
   removals, timing and reasons for deferral.
2. Keep the archive and database backup until the maintenance status is clear.
   The installed retention and cleanup choices continue to apply. Where no
   completed-archive cleanup preference was saved, expiration stays disabled.
   Archive age is measured from verified publication. Live log retention and
   expired-row processing remain separate settings.
3. Let normal maintenance ticks continue and observe the next status. Use
   **Run maintenance step** to request a bounded maintenance opportunity. Review
   the displayed effects first. The step can expire verified ZIPs or delete
   expired live logs when the corresponding policy has been explicitly enabled.
4. When the backlog reaches `caught_up`, check that the eligible row count
   is zero and the scheduler has returned to regular maintenance. Re-record
   the file count, logical bytes and any available free-space measurement
   using the baseline method. Filesystem allocation, sparse files, hard links
   and concurrent writes can make logical reclamation differ from free space.
5. If the inventory remains blocked, grows unexpectedly, or reports unknown
   data, preserve the current files and status evidence and investigate the
   named reason before changing policy. Do not manually clear the directory.
   A day that reaches the per-job byte or segment limit remains queued with
   its live records intact.

## Maintenance diagnostics workflow

Use the [compact archive layout](ADMIN_DESIGN.md#admin-information-density).
Keep advanced diagnostics in a collapsed disclosure and keep filters, detailed
policy and diagnostics on demand on narrow layouts. Preserve authorized access
to historical and segmented archives independently of cleanup. Distinguish
confirmed removal receipts from current inventory observations. Keep existing
server-backed routes, navigation and actions.

Open **Advanced maintenance diagnostics** below the archive list. **Archive
processing** shows the recorded state, eligible live rows, progress, last
publication, and next eligible opportunity. Published counts show completed
work. To see whether the backlog is shrinking, compare eligible counts over
time with the same retention settings.

**Inventory & cleanup** shows the temporary inventory phase, when cleanup last
confirmed a removal, and the next scan. Read the retry context beside the
affected work. The next eligible opportunity indicates when processing can
continue after a wait.

Open **Evidence and troubleshooting** for job counts, attempt times, retry
codes, ZIP discovery, and removal receipts. A partial inventory covers the
files observed so far. An unknown value indicates missing evidence. A reported
zero indicates a measured count or size. Removal receipts report confirmed
files and their logical bytes.

## Policy controls

Live log retention supports 2, 7, 30 and 90 days or Forever. Expired live rows
are archived to ZIP by default. **Delete without archiving** is a separate,
irreversible opt-in and requires its confirmation when first enabled. Archive
failure, invalid settings, or missing ZIP support never selects direct deletion.

Automatic cleanup of completed archives takes effect when explicitly enabled.
The inactive period offered for a missing preference is 30 days. Choices are
7, 14, 30, 60, 90, 180 days or Forever. Unverifiable archives, unknown files
and archives needed by active reconciliation remain protected.
The cleanup status aggregates ordinary progress; it does not create one warning
per removed file.

## Zero orphaned archive artifacts

Reconcile under the archive lease before allocation. Test hard process loss
and repeated failures independently of exception cleanup. Publish and verify
archive segments before deleting their exact represented row identities.

A retry must have one deterministic, durably owned workspace for its archive
job. Before allocating or writing any retry data, the worker reconciles the
stored owner, phase, dataset identity, checkpoints and workspace contents. A
valid workspace resumes in place. A workspace is reclaimed only after the
worker proves that it is no longer active or recoverable and rechecks the exact
file identity immediately before removal. A retry must not allocate another
complete JSON, HTML or ZIP set while prior work is unresolved.

After success, compression or verification failure, remove every invalid ZIP
and unnecessary working HTML and JSON file. Preserve live records until a
published segment has passed verification. When the slice deadline expires,
retain only bytes needed to continue from a durable checkpoint. After a hard
process exit, the next opportunity reconciles the workspace before new work.
That recovery uses persisted ownership even when PHP cannot run its cleanup
handlers. A failed unlink defers the next attempt under backoff.

PHP ZipArchive on the supported runtime provides file-backed entry input and
read streams for existing entries. The writer finalizes ZIP parts from bounded
HTML and JSONL files in the same workspace. This keeps individual compression
and verification work bounded and leaves a single deterministically owned
location to recover. Each published part contains its own index and member
hashes. The Admin JSON view streams an array from the verified JSONL member.
Where ZipArchive is unavailable, the scheduler can still reclaim proven legacy
scratch and expire completed files whose receipts independently prove their
identity and age.

Inventory classifies active or recoverable work, confirmed obsolete leftovers,
unknown files and files protected for reconciliation separately. The archive
browser advances a read-only discovery checkpoint through the same bounded
traversal. Status requests are passive with respect to the maintenance
scheduler. Catalog reads validate the visible records against archive storage.
Authorized links use the normal archive artifact checks. A blocked cleanup
records its reason and retry time and holds the workspace. Count logical bytes
as confirmed removed after unlink succeeds and the expected path is absent.
Filesystem allocation and other writers can change the independently measured
free-space delta.

When every eligible live-log day is caught up, there must be no obsolete orphan
archive artifacts. A current or recoverable job remains explicitly owned, and
unknown or identity-mismatched data stays protected and visible. Maintenance
resumes at the next configured cron invocation or eligible request. The
[reliability evidence](PRODUCTION_RELIABILITY.md) records the qualification
fixtures and historical incident measurements.
