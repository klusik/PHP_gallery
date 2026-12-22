# Visitor-started automatic updates

Enable automatic stable updates and select five minutes in Admin > Updates.
The default is five minutes; explicitly saved 15/30/60-minute choices remain
supported. The first eligible GET/HEAD at or after that interval checks for a
new stable version. A normal gallery visit is sufficient. Login and browser
JavaScript are unnecessary. Admitted robots count; the SEO guard rejects blocked
requests before the update trigger. Five minutes is the discovery interval,
not a guarantee that downloading and installing every package finishes by then.
GitHub rate-limit waiting remains mandatory.

Stable eligibility comes from GitHub's published latest stable release, not a
branch version marker. The release must be published, non-draft and
non-prerelease, use the canonical `v_<version>` tag, and contain exactly one
uploaded `production.zip` with a positive size and provider SHA-256. Discovery
resolves the exact tag ref, including annotated tag objects, to a full commit
and records the release id, asset id, canonical download URL, byte count and
digest before transfer. The updater verifies downloaded length and raw
SHA-256, then checks archive layout and target version before installation.
Stable jobs download this exact production package directly.
Missing, draft, unpublished or incomplete metadata remains unknown and creates
no job, regardless of branch reachability. Normal discovery does not depend on
mutable branch markers; an explicit Force check may show them as diagnostics,
but they never authorize a stable install. Advanced tools may still install an
explicitly chosen full commit from a beta, develop or feature branch.
Automatic stable installation requires a version strictly newer than the
installed version; same-version or older published releases remain available
for explicit stable return.
Release selection does not change production membership, updater file ownership
or local-file cleanup policy. Existing durable jobs retain their persisted
package identity and checkpoints instead of being rebound to this discovery
result.
The production ZIP may be larger than a source archive; byte savings are not
guaranteed.

Discovery creates a durable job. Workers continue through validation, staging,
backup, activation, migration and cleanup. The browser may close immediately.

The installation origin must be reachable from its own server. HTTPS uses
normal certificate verification. The transport never uses the incoming Host
header, never follows an arbitrary URL, and waits at most one second for
connection/write admission, without waiting for the child response. A host must
have enough PHP capacity to serve independent requests. Single-worker built-in
development servers retain the ordinary visitor-driven fallback.

## Discovery and background execution

Automatic stable updates also create `trigger=background` jobs. Discovery and
package processing are deliberately separate invocations, so a slow metadata
probe cannot be followed by a second long package slice in the same request.
Safe normal page requests may advance a small slice through
`application_autoupdate_maybe_run()`. After a successful visit the Core
maintenance
boundary registers a shutdown handoff for a running automatic stable job.
The deferred `updates_background.php` owner holds single-use hashed tickets and
a
nonblocking installation-wide chain lock. The existing configured-origin
maintenance transport carries each ticket under its private token; the
controller validates both before loading the worker. Each independent request
advances three seconds of normal checkpoint work and dispatches its successor
without waiting for the successor's response. No idle timer or browser poll is
needed. A live chain lease keeps other visitors out of heavy updater work.
Private maintenance requests bypass all implicit request maintenance before
authentication. Manual jobs, beta operations, blocked SEO requests and failed
visitor responses cannot start this chain. Caught background failures wait at
least
60 seconds, then pass through `application_update_retry_job()` so package-stage
failures discard untrusted partial artifacts before another worker attempt.
`scripts/application_update.php` provides a bounded CLI cron runner for idle
sites. Unattended background runners refuse to advance Admin/manual jobs,
including beta installs. A true long-lived background worker is not assumed on
shared hosting.
For failure handling, see [recovery admission](#recovery-admission).

**Automatic discovery cadence (issue #198).** Admin > Updates > Automatic
updates
stores one `application_autoupdate_interval_seconds` preference with the
explicit
allowlist 300/900/1800/3600 (5/15/30/60 minutes). The fallback is 300 seconds
for new and existing installations with no saved preference, including upgrades.
Existing saved choices take priority. The enable checkbox is separate, and the
new interval never turns disabled automatic installation back on. GET/HEAD
request-triggered discovery, explicit Admin check-due, and the bounded CLI
runner
use the same normalized interval. Every automatic attempt compares the most
recent automatic or manual discovery timestamp under the existing nonblocking
`cache/update-discovery.lock`, preventing duplicate probes when multiple PHP
workers, CLI cron and Admin collide. Manual force/dry checks bypass the local
interval, not GitHub `Retry-After` or primary-quota reset. An active resumable
installation advances before fresh metadata throttling and remains on its
bounded
worker budget; passive Admin GET and media/mutation routes never initiate
network discovery. GitHub 403/429 without explicit backoff now applies bounded
exponential secondary-limit delays. Conditional ETag/304 reuse and existing
GitHub API diagnostics remain in the sole `app/services/github.php` gateway.

For an unattended shared-hosting installation where PHP CLI is available, an
operator can configure an external five-minute cron entry (paths vary by host):

```cron
*/5 * * * * /path/to/php /path/to/gallery/scripts/application_update.php --time-budget=8
```

Running this command every five minutes does **not** force five-minute remote
network traffic: disabled automatic updates, beta installations, outstanding
resumable jobs, the saved discovery interval and GitHub backoff still govern
behavior. Without cron, a low-traffic site can be late until an eligible page
request arrives. A healthy one-API-call five-minute cadence is approximately
12 unauthenticated requests per hour per installation; the standard anonymous
GitHub REST limit is 60 requests/hour **per shared egress IP**, so other
installs,
fallback requests, and forced checks matter. Successful authenticated
conditional
304 responses have a documented primary-limit exemption, but unauthenticated
304 responses must not be assumed free. Authentication is optional and
server-side.

## Administrator version emails

After the updater durably completes an upgrade to a newer version, it attempts
one short email to each saved administrator address. The fixed template contains
the version, its GitHub release link and the project link, in the last remembered
administrator interface language. The completion receipt prevents ordinary worker
replay or status reads from sending again. Reinstalling the same version,
rolling back and beta-commit installs do not announce a new stable version.
There is no mail queue or automatic delivery retry; interruption during delivery
can leave an email unsent. Delivery failure never fails a completed upgrade.

The **Gallery update emails** switch defaults ON for existing and new accounts
and is shared by Features and Account. Accounts with an address get no reminder.
An administrator without an address sees a compact notice after sign-in; its link
opens the existing account email field. Saving a newly entered or changed address
requires the existing current-password check and sends the current-version
template as a sample, even when automatic announcements are OFF. The address is
saved regardless of transport acceptance; a failed sample is reported visibly.
No verification link or viewer-account notification is implemented.

PHP `mail()` is attempted by default, using the host's sender if no application
sender is configured. SMTP is used only when selected and configured in Account.
The shared sender/transport settings also serve password recovery, whose enable
switch remains independent. Transport acceptance is not proof of inbox delivery.
Missing/unknown email schema suppresses announcements and the address reminder;
mail configuration and safe delivery events remain in Account and Admin logs.

`admin_release_email.php` owns the fixed template and reuses
`configured_mail.php`. Query verified nonempty email only for role `admin`.
The canonical `release_email_notifications` capability owns Features and
Account; the Account change saves via the shared mutation envelope.
`translations.php` stores `admin_interface_language.<user-id>` on Admin use or
language change. Missing history falls back to installation language and
missing catalog entries to English. Public language overrides never change
this history. Run after committed files/migrations/cleanup or a successful
Account write. Passive maintenance does not load mail.

## Download source and interrupted transfers

Stable jobs pin the published release and asset identity and download its
canonical `production.zip` directly. New Advanced explicit commit jobs pin one
full GitHub commit and use only its source archive. The downloader refreshes PHP's stat
cache before measuring an existing partial archive and after writing response
bytes. A supported HTTP Range continuation appends to that verified source and carries
the stored `ETag` or `Last-Modified` using `If-Range`. A successful HTTP 200
replaces the full prefix. Admit only successful 200/206 data responses. Positive short writes in the PHP stream fallback
are errors, and unresolved redirects are not ZIP data.

GitHub's source-archive endpoint may ignore Range. Previously persisted jobs
that already use the source-to-release fallback can select the published
`production.zip` only when release metadata and the exact tag ref prove it
belongs to their original pinned commit. The asset must have its canonical
repository/tag URL, positive byte count and provider SHA-256; drafts,
prereleases, duplicate assets and missing identities are refused. Existing
partial bytes are discarded only after this binding succeeds. New Advanced
beta/commit jobs remain on their selected source archive and never switch to a
production asset. Both the ordinary source wrapper and flat production ZIP
layout remain supported for their respective persisted job types.

The published archive must match its saved byte count and raw SHA-256 before
extraction, independently of the optional per-file publisher verifier. Archive
retries preserve the job's immutable release identity and completed checkpoints.
Provider `Retry-After` and rate-limit windows always take priority. After three
bounded retry opportunities, a failed job with proven untouched installation
state releases its active slot and keeps its artifacts and receipt evidence. A
later due discovery opportunity may retry the same immutable artifact after its
cooldown; it never substitutes a moving branch or silently switches release.
Deterministically invalid artifacts are not automatically retried as the same
package. A failure after activation or migration intent continues through the
existing forward-recovery path; database migration rollback behavior is
unchanged. An asset source that repeatedly ignores Range fails rather than
chaining forever. Unpublished beta snapshots may have no matching release
asset; they cannot borrow another commit's package. Use a complete manual
deployment and **Finish FTP update** if the chosen source cannot be downloaded
within hosting limits. Request timeouts are not extended.

This mechanism starts working only after its complete release is installed.
An older installed downloader still performs the first upgrade using its own
code. Publishing new updater files does not repair an older client's download
loop before it has received those files. Verify that first hop on an owned
copy of the actual installed version, or use the supported complete manual
deployment if it cannot finish.

For an installed 1.8.10 updater that cannot complete its first hop, upload the
complete published `production.zip` as an overwrite-only FTP deployment, then
use **Finish FTP update** to reconcile the installation. Preserve `config.php`,
media, database contents and updater backups. This first-hop recovery is separate
from evidence that subsequent updates run unattended on the installed host.

Each handoff needs the existing private maintenance token and a random,
single-use continuation ticket. Only the ticket's SHA-256 hash is stored.
The controller requires an exact POST envelope and rejects mixed worker modes,
query-string tickets and malformed tickets before worker execution. Both the
installation chain and the individual updater worker use nonblocking locks.
The private endpoint performs no implicit maintenance before authentication.

The `updates_background.php` service belongs to the deferred `updater-work`
module. Loading the ordinary updater job entry must not load this service.
The updater-only transport loads its existing single-worker admission policy
explicitly before calling it; routine telemetry transport keeps that policy's
storage/model closure deferred. Generated runtime plans and real route include
ratchets verify these ownership boundaries without increasing their budgets.

`cache/updates/background-chain.json` retains the job identity, ticket hash,
lease deadline, last dispatch, actual last arrival and a redacted failure code.
Its contents are private installation state. A complete socket write proves
dispatch only; `last_arrival_at` proves an authenticated worker consumed its
ticket. A live queued/executing lease keeps ordinary visitors out of heavy
updater work. Lost arrivals become recoverable after 120 seconds. Failed
dispatch admission is retried no faster than thirty seconds; ordinary visits
still retain the previous bounded worker fallback.

Failed worker stages stop chaining. A killed slice leaves a durable open-slice
receipt; the next exclusive worker converts it to a caught transient failure.
An abandoned manual slice is inspected after its ten-minute recovery deadline;
an ordinary paused manual job remains owned by its Admin/API caller.

## Recovery admission

Recovery completes an already requested operation regardless of automatic,
Admin/API or Advanced commit-ID origin. It does not enable automatic discovery
or change the saved channel. Capability OFF stops all installer work. Running
manual jobs retain their owner; failed manual jobs participate in safety repair.
Automatic installation of a future release still requires autoupdate ON and the
stable channel. Beta availability remains metadata-only.
An admitted automatic retry durably marks repair continuation so further slices
can finish that original manual job without changing its trigger. An ordinary
paused manual job without a prior failed-repair admission is never taken over.

Transient failures admit three automatic retries after 60, 120 and 240 seconds.
The total budget survives successful intermediate slices and explicit retries.
Undefined functions, deterministic integrity failures and legacy reference
`F05D71A153A2` never repeat the same defective package automatically. New jobs
resolve the trusted source to a full immutable GitHub commit; retries keep it.
A legacy moving-branch download without that identity stays stopped.

When the historical transient retries stop, the 30-minute hard-reset window
starts at the last failure. An eligible visit or hosting cron can then
automatically release the active pointer for a stopped pre-activation job only
when the installation is proven untouched and no live-write intent exists; no
Admin click is required. The job, backups, trusted package bytes and completed
checkpoints remain. After the window, a valid transient candidate can resume
immediately from those saved bytes and checkpoints, subject to provider waits.
Deterministically invalid same artifacts stay excluded, while enabled stable
discovery can find a newer release after the slot is released. An old job
already at `activate` needs complete original-byte proof: every planned original
and backup must match and every originally absent path must remain absent. Once
live-write intent begins, automatic release is forbidden and recovery proceeds
forward. This does not change manual FTP/repair policies or the separate
ten-minute inspection deadline for a killed manual slice.

### Live file replacement

Ordinary HTTP and CLI requests do not consult updater state or take updater
locks. Previous `maintenance.lock`, `cache/updates/activation.json` and rollback
window files are historical evidence. They cannot change the public response,
even if empty, interrupted or unreadable. The updater serializes writes with
the existing active pointer, start lock and per-job worker lock. Its private
HTTP handoffs still require the maintenance token and a single-use ticket.

The prepared package is copied one file at a time into the current installation.
Each intact sibling temporary file is verified and renamed over its destination.
Publish dependencies before the generated module map and entry points.
A retry of the same immutable job skips destinations with the expected bytes.
A release must support the brief coexistence of previous and new code and
schema. Preserve needed old files and compatible function signatures while
older requests can still use them, and use replay-safe forward migrations.

The updater records migration intent before invoking the runner. Before an
ordinary first write it verifies schema and installed migration evidence,
including format-2 ledger timestamps, declared file hashes and explicitly
retired migration files. Installation backups keep original bytes and prior
settings. A failed post-write job can retry the selected package or proceed
through a verified compatible replacement. Live reads and writes make
automatic application-file rollback unsafe. Prior isolated rollback jobs are
preserved as evidence. Database migrations proceed forward.

Migrations and finalization must complete before the updater records
`runtime_committed` and begins resumable cleanup. Public traffic continues
through preparation, activation, retries and cleanup.

Integrity progress uses the durable verified-file cursor and file count for
each package slice. Entering a new checkpoint resets the previous counters and
message, so extraction's 100% is never displayed as verification progress.
The normal interaction stays Update followed by automatic continuation. Details
label the lifetime `attempts` value as **Processing runs** and explain that it
counts short worker requests, including waits, rather than errors or Retry
clicks. Retry continues the same job and retains that count. Unknown local files
outside updater ownership are preserved and do not become
installation blockers merely because they are PHP files.

`update.worker_failed` is emitted by the worker, including non-Admin paths. It
records job/stage/reference, exception class, owner basename/line, processing
and automatic-retry counts and activation/backup/migration receipts. Migration
evidence failures add a validated version identity and missing/changed reason.
The same bounded receipt stays privately in `job.json`, outside public result
data. Confirmed Admin log insertion is checked; unavailable logging falls back
to PHP's error log without blocking checkpoint persistence. Raw exception text,
paths, SQL, credentials and tokens are excluded. Supported historical missing
migrations produce a nonblocking notice with their ledger identities.

### Integrity, discovery and operations

`update.autoupdate_started` reports the target version and says installation is
still running; its context includes installed/target versions and branch.
`update.autoupdate_completed` is emitted only after a background stable job is
durably completed, with previous/installed/target versions and copied-file count.
Reading an already completed job does not emit completion again. Log insertion
failure cannot convert a completed update into failure.

`APPLICATION_UPDATE_PACKAGE_INTEGRITY_ENABLED` defaults to `false` until an
explicit future change enables it. The publisher verifier remains implemented,
but package and ready stages do not run its file sweeps, including FTP diagnostics.
The Admin calls this short stage **Preparing package**. Installation uses the
selected trusted archive bytes and pins exact copy hashes during staging and
activation. Required runtime files, archive ownership/paths, transport limits,
backup/DB recovery evidence and removal policy remain enforced. Release-time
manifest generation, package-build checks and the separate Integrity tool remain
available. Re-enabling the flag restores the retained publisher verifier for
newly validated jobs; it does not reinterpret already staged checkpoints.
Only already persisted legacy jobs retain their prior compatibility reader.
Staging and backup work remains bounded and activation rechecks prepared bytes.
Missing/changed backup
metadata or bytes stop before active file mutation.

After the bounded same-artifact retry budget is exhausted and an untouched
attempt is released, later due discovery may offer that same immutable artifact
after cooldown. If it is deterministically invalid, discovery excludes that
identity and may offer a different strictly newer stable release. It also
excludes up to 32 recent failed full commits, without deleting any failure
evidence. An explicit manual selection remains possible under its usual
validation. A failed job that cannot be safely repaired still permits
independently throttled metadata checks; it is displayed as failed with
guidance, never as ordinary pending/continuing.

No idle worker waits through backoff. On a host without a worker successor or
configured cron, the next eligible visit provides the opportunity to retry
after cooldown.
Passive status reads do not advance installation. Configure
`php scripts/application_update.php` from hosting cron for idle sites.
Updater work requires a writable private cache and working `flock`; the
website can serve requests independently of those updater resources.

### Disposable and installed acceptance

- On a disposable host, verify separate 5/15/30/60 minute preferences, the
  299/300 second boundary, unchanged enable state on interval saves, live
  cadence changes, failed input, deployed cron and concurrent Admin/CLI/GET
  admission. An existing background job takes priority over discovery.
  Verify provider Retry-After, reset and 403/429 behavior in controlled
  fixtures or logs without consuming a live quota.
- Verify one successful anonymous request or admitted crawler starts actual
  independent HTTP arrivals after the browser closes. Compare authenticated
  gallery access, idle cron, an unreachable configured origin with later
  bounded recovery and an SEO-guard 503 that starts no work. Inspect redacted
  `cache/updates/background-chain.json` arrival/failure evidence. A socket write
  alone cannot prove arrival. Check TLS, proxy behavior and complete activation
  separately from the isolated cleanup fixtures.
  Admit only allowlisted non-passive HTML GET/HEAD with final 200–399 and no
  fatal error. The isolated HTTP fixture checks 200, 503 and unauthenticated
  403. Keep redirect and fatal-output observation separate.
- Close and reopen the same job during download, validation, staging and
  backup. For an archive beyond 500 entries, verify retained
  `archive_validate_index` across slices. Refuse corrupt/traversing/symlinked
  archives, entries above 32 MiB, an oversized expanded archive, missing or
  unlisted managed paths and hash/version refusal before activating. Preserve
  the old files. For ordinary rollback preflight, reject a managed symlink
  target or a backup source file above 128 MiB.
- Exercise two Admin sessions, stale lock text without a live OS lease,
  interruption before and after the first replacement, explicit pause,
  same-job resume and recorded migration replay. Check desktop/narrow
  Updates, no-script Continue/Retry, ordinary enhancements without navigation,
  synchronized Advanced/Status progress and a passive status retry with no
  install or discovery. Test `php scripts/application_update.php --time-budget=8`
  with background work and require refusal to advance Admin/manual jobs.
  A superseded job cannot run, retry or cancel while another job owns the
  active pointer. Clearing requires exact owner comparison. Ordinary Retry
  retains immutable asset identity and URL and rechecks the digest. Manual
  FTP package validation resets applicable local verification and transport
  checkpoints and re-verifies installed bytes.
- Use `autoupdate_interval_policy_test.php`, `autoupdate_background_chain_test.php`,
  `autoupdate_background_http_test.php`, `autoupdate_request_latency_safety_test.php`,
  `updater_metadata_budget_test.php` and the registered download/recovery
  owners. Keep cURL/HTTP adapters, disposable PHP/DB and installed evidence
  distinct. Preserve safe generic errors and bounded references. Never run
  destructive fixtures against an actual installation.

## Already stuck installations

### Overwrite-only FTP completion

Extract the complete verified `production.zip` over the installed application
directory, preserving local configuration, galleries, data and updater records.
The upgraded entry point serves normal pages even if the old job is stuck in
`migrate`. After a successful HTTP response it removes `maintenance.lock` when
hosting permissions allow. Legacy private job records and backups remain.
The 1.4.3 to 1.5.0 transition adds no database migrations.
A background or explicit worker handling a superseded older job releases that
job's active pointer once it observes the newer on-disk version. The previous
job and backup remain available. Avoid overlapping a manual upload with a
worker that is already writing application files.

Use **Reset updater / finish FTP update** when the installed tree needs forward
migrations or an explicit reconciliation. It checks the uploaded installation,
waits for competing installer workers, preserves the previous jobs and backup,
and retires accessible legacy markers after retaining identical bytes. Visitors
continue using their normal routes, including while the action is interrupted.

**Install stable** selects a verified published stable release in Advanced tools,
including when the
installed version is current or a job is stopped, paused or running. It performs
the same ownership replacement, pins the release's exact tag commit and
overwrites every packaged application file. No FTP step,
newer-version check, comparison against the damaged installation, historical DB
rollback witness or old job checkpoint is required. It preserves configuration,
media, unlisted local files and backups; obsolete-file pruning is skipped.

When the optional verifier is enabled, explicit Admin manifest checks are advisory. A missing,
malformed, stale or version-mismatched manifest is logged as
`update.recovery_validation_warning`; recovery continues. Content differences
are warning receipts with repository-relative file identity and expected/actual digests,
shown in the job and logged as `update.file_integrity_warning`. The actual
selected bytes remain pinned through staging and activation. With the flag
disabled, both the ordinary sweep and these diagnostics are skipped. Trusted HTTPS download,
safe ZIP paths, bounded extraction, required application files, installer ownership
and actual migration execution remain enforced. Publisher metadata is not a
prerequisite: an optional inventory selects existing safe files, with safe source
enumeration when it is unavailable. Staging pins the actual selected bytes,
including the manifest itself, independently of diagnostic results.
A failed FTP retry restarts installed-file verification, never archive download.
A new reset supersedes even an interrupted recovery. Old DB effects are retained;
there is no automatic rollback from an explicit recovery with no old DB witness.
Interrupted takeover reuses its journaled zero-slice child, including a partially
linked predecessor, without cancelling that child or overwriting original receipts.

Newer manually installed code takes precedence over an older downloaded job. The installed version is read from disk rather than
an already-loaded old bootstrap constant. New jobs also retain their starting
installed version; legacy jobs retain validated target evidence. Old source
identities and backups remain available for diagnosis after manual completion.

**Pause** requests the next safe checkpoint in every stage, including activation
and migrations. It never kills PHP inside a file rename or SQL statement. Visitors continue using the available files while a job is paused. **Continue update** resumes the
same ID; it does not clear rollback or migration evidence. An in-flight browser
continuation cannot replace a newer explicit paused state. Advanced commit-ID
installation accepts older supported release commits as well as newer commits;
it pins the chosen code. The installer refuses historical packages that would restore the visitor maintenance gate.

Publishing a release cannot install this mechanism into an older stuck updater.
An old job also lacks the new proof. In particular a migrated `0.144.1` failure
with reference `F05D71A153A2` is **not automatically repaired**, including by
copying only new updater files. Do not edit a job's target/package or infer
database compatibility from a successful file restore.

An administrator can perform a coordinated manual forward repair:

1. Stop visitor, cron and private workers; enable hosting maintenance mode.
   Preserve a consistent database/files backup and all updater job, archive,
   activation-marker and rollback evidence.
2. Inspect actual applied and partially executed migration effects against the
   selected release. An unrecorded migration can already have committed DDL.
   Establish compatibility or obtain a migration-specific repair; do not reverse
   migrations or restore application files alone.
3. Verify and deploy the **complete compatible fixed release** using supported
   manual deployment, preserving configuration, media and updater evidence.
   Use **Finish FTP update** to verify the uploaded tree and complete forward
   migrations, preserving local extras and the old recovery records.
4. Verify schema/application and completed channel metadata in maintenance mode.
   The completion job preserves and retires matching legacy marker evidence. Restore scheduling and fresh discovery.

If compatibility cannot be established, retain maintenance mode and obtain
specialist repair or coordinated database/files restoration. This is a manual
administrator operation. Real hosting, external DDL, deployment permissions and
proxy/PHP termination remain installation acceptance work; automated tests use
only owned disposable resources.

The optional `scripts/application_update.php` runner remains supported for
installations that already use external scheduling. It is not required for the
visitor-started chain. Normal installations receive recovery through a complete
release; older stuck installations need the assessment above.

<a id="recovery-of-the-reported-c2e2bc77-installation"></a>

### Pre-overlay recovery assessment for older installations

1. Isolate the older host externally, stop cron/private workers and drain PHP. Before overlay, preserve the installed release/metadata identity, manifest, consistent database/files backup, full retained job (ready/extracted/original backups), pointers, activation/window markers and chain diagnostics. Preserve lock files. Stale lease metadata cannot authorize deleting a kernel lock.
2. Compare migrations declared by the installed manifest, migration files on disk and the complete deployment ledger. Verify actual schema without deleting earlier rows. Retrieve the private log when available. Under the applicable old-host start/worker/runtime ownership, compare original/obsolete backup hashes, absence of created paths and exact activation/migration evidence before deploying. Missing proof or a changed byte requires partial-activation and DB assessment. Older affected source cannot automate this proof.
3. With separate authorization, deploy a verified complete compatible published package using [overwrite-only FTP recovery](#overwrite-only-ftp-completion). Keep configuration, data, galleries, jobs and backups. Never overlay only updater/bootstrap files or retarget Retry to a different immutable package. On an owned staging copy, first exercise the historical ledger case.
4. Keep external maintenance active through **Finish FTP update**, forward migrations, schema/login/gallery reads and integrity checks. Verify reconciled release and no active old job before restoring administrator preference/scheduling and performing fresh discovery. Production locks and actual installed recovery remain operator acceptance.

Integration, publication and production deployment require distinct approvals. Snapshot and fixture evidence do not establish live recovery.
