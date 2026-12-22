# PHP Gallery Architecture

## Start here

Use the [task map](CODEMAP.md#task-routing) and [PHP scope rules](app/AGENTS.md)
to choose source and verification owners.

| Concern | Current contract |
| --- | --- |
| Layering and runtime | [Core design](#core-design-principles), [entry points](#runtime-entry-points), [request graph](#runtime-plan-review) |
| Schema and DB ownership | [Database layer](#database-layer), [migration authoring](DATABASE.md#migration-authoring-guidelines), [schema safety](docs/AGENT_SCHEMA_POLICY.md) |
| Admin mutations | [Capabilities](#canonical-capability-policy), [mutation completion](#canonical-admin-mutation-completion-pipeline) |
| Public presentation | [Generated HTML](#generated-html), [assets](#public-assets), [localization](#localization-model) |
| Upgrades and verification | [Updater operation](docs/AUTOUPDATE.md), [compatibility register](docs/COMPATIBILITY_LIFECYCLE.md), [test routing](TESTING.md#start-here) |

## Administrator release email

See [administrator version emails](docs/AUTOUPDATE.md#administrator-version-emails)
for template, Account/Features ownership, recipient/localization policy and
completion receipts. Passive maintenance readers must not acquire the mail
owner.

## Gallery request read paths

Smart Gallery HTML can release a previously established anonymous session
after finding the published definition and restoring presentation state. The
controller admits only ordinary GET navigation with a persisted CSRF token
and recognized public localization keys. A different request mode, principal,
remember credential, or session key keeps the writable lifecycle. The live
source gallery and NSFW policies still run before content is selected. This
boundary permits subsequent HTML requests to render concurrently without
persisting any state from an unlocked session.

Capability policy reads reuse the canonical registry's immutable structural
declarations without translating Admin labels. The localized/default registry
API still resolves current labels on every call. Configured values, domain
adapters, effective dependencies and authentication remain live; structural
metadata is never an enabled-state or authorization cache. See
[capability metadata](docs/performance/capability-registry.md).

Public image route construction computes from the current row fields on every
call. Host/mount/rewrite/preview and source/derivative revision handling remain
live in their existing URL owners. The bounded route-path memo experiment was
rejected after paired measurements; its negative evidence is retained in
[route-path context](docs/performance/route-path-context.md).

Smart HTML primes the existing bounded thumbnail ownership/metadata loader for
the authorized page before card preparation. Verified metadata variants build
their public URLs through one call-local image route/revision context; legacy
static eligibility and serving authorization keep their existing owners.
Rewrite marker compatibility is a bounded request observation keyed by its
actual environment and live preference. Current marker writers advertise
pre-mutation invalidation and latch bypass before actual copy, removal,
activation or policy replacement, including failures. Their declaration-only
presence in a public route closure permits reuse. Loaded unmarked legacy owners
retain conservative bypass so older in-memory policy writes remain visible.

The immediately preceding raw grouped Smart source result can supply the image
count only after the count owner resolves an equal current rule/access/NSFW
scope. This synchronous read proof is removed before presentation and must never
cross mutations. It is separate from localized source-summary display filtering;
other count callers retain the model COUNT. No persistent authorization or HTML
cache is introduced.
An ordinary Smart HTML render queries the first GPS match for its map action.
The same rule, source, inherited GPS, visibility and NSFW scope still supplies
exact counts for Admin Test runs and the actual map payload.
The shared signed-in browser entrypoint loads Admin Test-run probes when the
server renders the active diagnostic panel. The existing start form submits
before the probe module is needed, so routine gallery renders omit that fetch.

Music catalog/repository and attachment-usage readiness can prime snapshots for
their own already-requested requirement maps. Normal three-state checks remain
authoritative. One request-local optional-primer failure flag prevents repeated
bulk failures; schema reset clears it, and the original startup primer remains
independent. See [domain schema snapshots](docs/performance/domain-schema-primer.md).

Database telemetry still groups numeric counters by privacy-safe fingerprint.
Its model persists at most 64 aggregate rows per statement, preserving sums,
counts and maximum latency under the existing fail-open observer suppression.
Batching does not move response detach or release a PHP session. Admin Test-run
storage publishes compact validated report metadata with atomic replacement and
per-report locking. Missing/stale/corrupt or legacy summaries retain the full
authoritative read; complete JSON/ZIP exports and ownership checks stay intact.

See the [baseline](docs/performance/issue_404_baseline.md),
[thumbnail URL context](docs/performance/thumbnail-context.md),
[rewrite observation](docs/performance/rewrite-observation.md),
[count scope](docs/performance/smart-count-scope.md),
[telemetry batching](docs/performance/telemetry-batch.md), and
[report metadata](docs/performance/report-summary.md) for ownership and evidence
limits. Active Smart Admin Test runs retain selected nested profiler spans;
their counters do not replace central SQL observations or establish worker exit.

## WinApp desktop composition

Use [WinApp source ownership and tests](CODEMAP.md#winapp-source-ownership) and
[Qt composition](docs/WINAPP_GUI_BACKENDS.md#composition) for launcher, capture,
Import, AI, Photos and report presentation. The stable
`gallery_watch_upload.pyw` handles early flags before composition. The launcher
keeps headless CLI independent and supervises the same executable's Qt child
with bounded nonce-bound readiness. One onedir runtime, executable, interpreter,
profile and updater own startup. Failed Qt launch reports repair. No selector
or Tk/Tcl fallback. Qt Quick's virtualized grid and retained Lightbox depend on
host graphics support.

Keep `app_linking.py`, `flight_report.py` and `flight_report_translations.py`
as supported navigation/import facades. Their owners are `uploader/linking/`,
`uploader/flight/reports/` and `uploader/translation_catalog/` respectively.
`qt_operator_views.py` and `qt_flight_reports.py` own Flight presentation.
Preserve existing saved profile formats and use the binding
[Qt-only runtime policy](docs/WINAPP_GUI_BACKENDS.md#development-and-support-policy)
for retired code, coverage and historical proof.

## WinApp updater and installed verification

`self_update.py` owns release discovery and verified download. `qt_update.py`
and `qt_update_progress.py` own Qt presentation. `update_helper.py` owns the
external installer handoff. `qt_settings.py` owns Settings presentation.
Use [update and native process safety](winapp/README.md#updating-the-windows-application),
[process compatibility](docs/COMPATIBILITY_LIFECYCLE.md#winapp-update-process-exit)
and [installer change detection](RELEASE.md#windows-installer-change-detection).
`winapp/qualify_installer_updates.py` owns installed verification. Separate
native predecessor/upgrade evidence from source-mode and headless checks in
[Testing](TESTING.md#headless-installer-dependency-checks).

## Native gallery presentation and single-field editing

WinApp keeps per-gallery order and aspect choices in its existing verified
site/account `.view.json` file. `gallery_view_order.py` reverses a complete
bounded read-only catalogue and pages it locally; fresh snapshots reapply the
rule to new uploads. The server receives no presentation preference.

The existing fixed media POST delegates to `app/services/app_linking_gallery_edit.php` for
`gallery_edit_read` and `gallery_edit`. An exact Admin Photos scope must include
new browser-approved `gallery:edit` authority. A full text/revision snapshot is
read before editing. Writes carry exactly one of title, description, NSFW or
listing plus the reviewed revision. The existing model owns SQL, the service
owns the shared writer lease, live-grant transaction, revision comparison,
unrelated-field guard, content invalidation and canonical sidecar publication.
A post-commit sidecar/readback failure is unconfirmed, never a rollback or an
automatic retry. Display-title edits retain physical folders and stable URLs.
Visibility retains its existing specialized mutation and recovery protocol.
No new route, migration or logical runtime module is introduced. The
implementation estimate was one service file within the existing Admin-auth
closure; hosted preparation establishes the actual plan, with structural
changes reported for review.

## Public native-client discovery

Use the [discovery HTTP contract](docs/APP_LINKING_PHASE_0.md#discovery-route-contract)
for version 1 at `index.php?page=app_linking_discovery`. Exact issuer/mount
comes from the saved website address; explicit nonempty legacy issuer/secret
overrides take precedence. Install/update provisions `app_link_installation_key`;
discovery only reads it. Confirm all required schema; unknown optional storage
hides only that operation. GET/HEAD use matching representation headers, HEAD
has no body and other methods return 405. Disclosure remains readiness only:
no identities, credentials, galleries, DB/settings or internal capability detail.
Skip visitor maintenance; gallery-scoped `pgu_` remains independent. GUI owners
follow [WinApp desktop composition](#winapp-desktop-composition) and
[Qt-only policy](docs/WINAPP_GUI_BACKENDS.md); pre-2.2.0 Tk implementation is
historical.

Discovery reuses the `public-robots` HTTP closure and lazily loads the linking
owner via its recorded deferred call; other robots/public/media routes do not
eager-load it. Authorized presentation and track reads load
`gallery-pdf-documents` after live scope and public policy checks. Linking adds
no music catalogue dependency; ZIP can load playlist helpers separately.
Admin authentication reuses its public-access closure. Native typeahead uses
the public query parser and authorized SQL metadata matching. Follow
[runnable checkout handoff](#runnable-checkout-handoff) for generated routes,
including disabled capabilities, hosted exact-SHA output and localhost smoke.

Negotiated `galleries:tree-v1` extends the existing GET listing with exclusive
`tree=1` and optional 64-character revision. Follow the [exact complete/unchanged
envelopes and pagination fallback](docs/APP_LINKING_PHASE_0.md#experimental-linking-implementation-and-operating-prerequisites).
Keep the existing listing controller/service/model and one bounded ordered
authorized SELECT, 10,000 rows/4 MiB complete response cap, final grant/account/
scope check and private no-store reply. A matching revision saves transfer,
not authorization or current catalogue work. No new scope, module or schema.

**Connect website** suggests installation address from the saved API endpoint
and keeps browsing choice separate from upload target. Use [issuer and old
profile compatibility](docs/COMPATIBILITY_LIFECYCLE.md#identity-linking-and-legacy-uploads).
Confirm configured issuer and exact mount from the public request path,
independent of rewrite `SCRIPT_NAME`. Start/login/consent use verified public
issuer; owner-only inspection does not depend on issue readiness. Use verified
HTTPS or literal direct `http://localhost` with both loopback endpoints, exact
authority/mount and no redirects; scheme is binding. Legacy offline requires
HTTPS. Preserve Apache `mod_fastcgi` bearer-header forwarding and linking
controller fallback to `REDIRECT_HTTP_AUTHORIZATION`.

Follow the [browser exchange](docs/APP_LINKING_PHASE_0.md#experimental-linking-implementation-and-operating-prerequisites):
POST exact issuer for short-lived non-authorizing hashed claim/PKCE handoff.
Remove its handle from the visible URL, bind it to the logged-in Admin session
with CSRF, then show exact permission/expiry choices. Only Approve/Cancel
starts one-use exchange; duplicate, mismatched, expired and replayed handles
fail. Access lasts at most 15 minutes. Request listing and conditional
client/server-supported upload; explicit `rolling_access offline_access` on
compatible servers, temporary link otherwise. Load first page and show
verified address beside picker, but select Watcher/Import target independently.
macOS stores the mode record under its private locked profile; temporary token
stays in memory. Advanced permissions and link management belong to Settings.

Browser claim, consent and revoke use same-origin cookies/CSRF, reject redirects
and POST only site-root as referrer. This preserves exact Origin in Firefox
without page path/query; navigation to loopback keeps document no-referrer.
The [bounded Security log contract](docs/COMPATIBILITY_LIFECYCLE.md#identity-linking-and-legacy-uploads)
retains request, browser, claim, consent and exchange phases. Controllers classify
outcomes and resolve Admin ID when available; service filters fixed reasons,
registered scopes and loopback IP families. Separate attempt/exchange
references correlate handles and PKCE. Diagnostic admission never governs
linking and a prepared callback does not prove WinApp received it.

Only explicit `link:identity galleries:list` lists server IDs, parent IDs and
titles, including Admin-private/unpublished galleries. Each page rechecks
grant, exact issuer, bearer, expiry and current Admin role in the same query;
invalid authority refuses rather than returning an empty list. Listing or
selection cannot upload; explicit `gallery:upload` covers ordinary Admin
galleries. See [grant storage and mixed-width scope](DATABASE.md#phase-9-securityauthentication-schema-capabilities)
for hashed refresh generations, user/grant/family/token lock order, replay
revocation, rolling seven-day refresh deadlines/pruning and 4,096 cap versus
legacy absolute 30-day and idle seven-day bounds. Experimental source is not
installed/deployed qualification.

The separately consented `gallery:read` scope, combined with identity and
listing and optionally with upload and offline access, permits a selected
gallery detail read. It returns only ID, title, revision and stored visibility,
access mode and listing mode; these are not effective inherited permissions.
The query rechecks the live grant and Admin role. A read already past that
check can still complete after a concurrent revocation; revocation does not
cancel an in-flight response. Old grants do not acquire the new scope, and an
older server may not support it; the client does not silently downgrade.
Real Windows, HTTPS deployment and database behavior remain unqualified.

Use [M5 source media policy](docs/APP_LINKING_PHASE_0.md#current-m5-media-and-presentation-source).
Public export uses verified `galleries:list` (legacy `media:read` accepted),
direct non-NSFW photos and all-public/listed/normal-access/non-NSFW ancestry.
Only express `media:admin` grants Admin hidden/unpublished/NSFW lane; recheck
issuer, live Admin/grant, readiness and exact direct ownership for every read.
Admin-only bytes remain transient no-store. Separate `presentation:read`
authorizes settings and up to 32 visible MP3/WAV tracks; consent offers only
supported rolling scopes. Retain 8-item legacy and 64-item opt-in metadata,
16 MiB binary/validators, and 600/IP and 3,600/global per five-minute photo/
thumbnail caps. HTTP 429 pauses speculative work until Retry. Prefer configured
derivative and only existing public display fallback within limits. No new
schema; earlier WinMM/AppKit integration remains in the pinned Tk evidence below.

The optional exact capability `media:thumbnail-batch-v1` uses the
Admin > Features `thumbnail_batch` preference and defaults ON for fresh
installations and upgrades without a saved choice. The canonical persisted
key is `feature_flag.thumbnail_batch.enabled`; saved `0`/`1` values take
precedence over the legacy `PHP_GALLERY_THUMBNAIL_BATCH_V1` fallback, which
applies only while the setting is absent. Its fixed-page bearer POST
reuses the existing media authority and adds no grant. It accepts up to 32
photos, with an 8 MiB whole response and 4 MiB per-image ceiling; every response
is `private, no-store`. A SHA-256 digest verifies emitted bytes but grants no
cache authority. The existing Admin preload opt-in remains independent. The
route charges N requested photos to the existing 600/IP and 3,600/global
five-minute budgets and adds 600/account per five minutes. The server buffers
at most one 4 MiB image while hashing exact bytes and completing final authority
checks; it does not buffer the whole bundle. When negotiated, WinApp begins
with groups of eight and can use sixteen after a healthy group, returning to
eight after slow, large or exceptional groups. The four-item GUI queue remains
independent; unverified originals keep their single-read confirmation path.
Host FPM, proxy and HTTPS acceptance remains unknown; the configured default
is not evidence of target-host acceptance.

Upload inventory and originals have independent authenticated rate budgets,
described in [the uploader queue contract](docs/UPLOADER_QUEUE.md). A separate
pre-authentication guard bounds both routes. The verified grant/account/gallery,
account, IP and global subjects reuse the existing bounded HMAC rate store;
no schema migration is introduced. Actual refusals propagate Retry-After and
pre-storage admission evidence rather than erasing their phase.
The model accepts an optional atomic work cost, defaulting to one for existing
Viewer/public callers. Upload binding limits count requests; account/IP/global
storage limits charge every multipart original, preserving the existing API cap.

Use the [uploader queue](docs/UPLOADER_QUEUE.md) for v2 durable capture, FIFO,
profile/target leases, exact Finish cutoff and required final scan, receipt
review and uncertain outcomes. Capture's `discovery.py` producer and shared
head-only consumer remain independent. `watcher/recovery.py` verifies immutable
receipt review/skip tokens under current upload leases and persists decision
intent before linked history and queue publication. Repair interrupted
decisions idempotently; filesystem observations and remote previews/hashes
cannot acknowledge uploads. Retain existing Resume preview, blocked Finish,
explicit stop/retention and unblocked Hide.

Force finish fences exact operation/generation and publishes terminal queue
decision and capture-plan abandonment before clearing only that UI operation.
The original request keeps its leases until actual termination; stale callbacks
cannot restart finalization or claim a capture. Exit remains bounded after
durable decision, retains unknown outcomes. Ordinary Finish waits for captured
plans/final scans, not all Watcher threads. Refresh cannot create an empty
Finish or resume a terminal session.

Use [Qt composition](docs/WINAPP_GUI_BACKENDS.md#composition) and
[profile/upgrade compatibility](docs/WINAPP_GUI_BACKENDS.md#profile-and-upgrade-compatibility)
for supervised Qt-only launch, saved state and bounded native EDR. Restart
settles AI and waits for active Import or Flight PDF writers. Capture/update
continuation requires original verified profile, target, queue and checkpoint;
review unfinished Import on its same saved binding only.

Photos opens by default (`--startup` stays in the tray). Keep the photo
selection separate from Watcher/Import upload targets. Use the last explicit
account gallery or the initial-gallery policy. On disconnect use the existing
address/browser flow. Restore rolling grants by rotation from macOS Keychain
or Windows Credential Manager, binding verified issuer, account and scope.
macOS also accepts a legacy temporary listing grant until expiry. An explicitly
approved Admin Photos upgrade replaces only its matching binding and reloads
permissions/data.

`gallery_catalogue_cache.py` validates bounded IDs, parent IDs, titles and revision.
It isolates exact issuer/account/scope, atomically writes complete snapshots
using user-scoped DPAPI or private POSIX files, and uses worker I/O. Cached
metadata confers no authority. Create/recovered receipts admit only exact rows
in the current session; a stale session cannot populate the catalogue. Receipt
acknowledgment never selects an upload destination. The host checks fresh rows,
same immutable descriptor and upload permission independently; refusal stays
visible in the Photos context. Tree responses use exact revision, with paged
fallback for invalid/unsupported optional data. Authentication, cancellation and
throttling stop instead. Prune and persist only a complete current catalogue.

Current Photos binds work to live session/gallery and cancels superseded
generations. Default Subgalleries shows direct child folders with the first
authorized direct thumbnail or neutral fallback. Cursor pages append; scroll
and layout coalesce, visible work precedes bounded adjacent renders, decoding
runs off GUI and generation/descriptor/gallery fences reject stale results.
Session gates retain renewal and serialized transport. A bounded disk-only
hit worker independently verifies public bytes; misses return to serialized
network work and the disk lane serves no private bytes. Decode/identity limits
belong to the [Qt and shared policy owners](docs/WINAPP_GUI_BACKENDS.md#composition).

`LinkingSession` owns one idle HTTP/1.1 media connection and one lazy verified
SSLContext. Transfer completed validated sockets out of cancellation ownership
before reuse. Revoke leases on uncertainty/renewal/close; never pool incomplete
responses or server-closed connections. A stale borrowed GET may reconnect
once before headers within its initial deadline. Upload and mutation transports
stay independent. Cancelled waiting tickets withdraw without interrupting
active owners. Current detail/page work leads refresh; adjacent Lightbox
preparation leads grid thumbnails. `MediaReadTimings` observes cache,
admission/renewal, transport, decode, queue and rendering without authority
or photo titles/paths.

Keep content digests for server-opted-in cached bytes. `gallery_media_cache.py`
owns the 262,144-entry/4-GiB default thumbnail pool and separate 4,096-entry/
1-GiB detail/audio pool under a shared lock and explicit retention. Matching
authorized ETags revalidate after 60 seconds. Tracks reuse bytes only against
authorized SHA-256, size and MIME. Native playback uses local files, prepares
the next track and shares bounded album order with slideshow/manual navigation.
The first authorized photo page precedes optional presentation; foreground
detail/page/audio and a bounded thumbnail turn lead that request. JPEG/MPO
decoder reduction precedes RGB conversion without weakening transfer, pixel
or display bounds.

`gallery_preload.py` prepares direct-photo renditions off GUI. Thumbnail-only
covers the selected direct gallery, resumes from currently authorized disk
proofs and retains throttle. It never asserts full cache completeness. Full
preload owns two-rendition completeness, publishes confirmed counts and
reconciles at final verification. Both modes yield to active GUI demand
before catalogue pages and image reads, revalidate stale bodies and preserve
private live checks. Speculative queues must not indefinitely yield explicit
preload. A selection adopts its matching in-flight prefetch instead of reading
the same body again.

`thumbnail_cache_index.py` owns SQLite totals, indexed eviction and dirty-
before-mutation bounded reconciliation under the media lock. It confers no
authorization or substitute for hashing. Same-operation receipts skip repeated
hashes only for the exact safe unchanged file. Report indexed count/bytes
before slower retained/RAM totals; keep coverage, pins and decoded memory
distinct. `process_memory.py` reports process Windows working set/macOS RSS;
unsupported RAM/VRAM is unknown. Inventory of retained bytes uses bounded
generation-keyed metadata, without body reads or holding the image lock.
Keep saved inspector/divider widths through temporary clamps and restore;
store bounded view geometry atomically.

Keep preloaded uses hashed retained directories outside ordinary LRU limits.
Explicit Admin preload is issuer/account-bound and requires saved intent.
Fresh session-bound catalogue proof plus exact strong ETag admits same-account
thumbnail cache reuse for at most 60 seconds. Normal HTTP/cache reads and
preload require full body digest and fresh response age. In the optional
default-OFF saved-snapshot viewer path, a hash-verified body can be displayed
regardless of original response age only with fresh live catalogue proof for
the same issuer, account, gallery and photo. Refresh stale proof by requesting
its metadata group, not automatically the binary. Missing/corrupt files use
normal transport. Auth/account changes, cancellation, refusal or opt-out block
reuse. No new capability or offline grant; `stored_at` and HTTP freshness are
unchanged. Only a newer matching ledger observation can supersede mounted
descriptor age; caller timestamps cannot extend authority.

Eligible interactive Admin reads use the verified binary lane. Full private
persistence needs explicit intent; eligible viewed thumbnails use the ordinary
issuer/account pool, ignoring retained pins absent that user's opt-in.
The server retains ordinary no-store; the separate opt-in checks the photo
and full ancestry are non-NSFW. Retry delays stay bounded/cancellable without
raising quotas. Live session cache may reuse up to 16 first-page metadata
snapshots for 60 seconds while revalidating; preserve rows and proof timestamps,
and update equal rows without rebuilding their view. One request per viewport
thumbnail. Context panels fetch exact gallery/photo Admin details on demand;
an authorized lightweight album revision can reconcile loaded descriptors and
cache. Persist expansion locally per site/account.

Native creation/visibility use normal server mutation owners. Deletion uses
saved `media:admin` (including historical `media:delete` links), rechecks live
authority and every direct image under the gallery writer lease and uses the
web Admin deletion owner. Load bulk code only for that authorized POST. A
contextual Watcher action verifies the existing upload mode and binds its
temporary key to the live link and physical gallery. Finish drains uploads and
reports before revocation without ending the separate Photos session. Saved-key
Finish keeps `legacy_revoke` through server confirmation and operation-bound UI
acknowledgment. ModeAdmission exchanges its only current ticket for a
ConfigStore save reservation; operation/config generation rejects stale
callbacks. Ordinary Stop keeps the legacy credential and cannot be upgraded
during execution.

Qt owns current grid/Lightbox, fullscreen, focus restoration, decoded media
state and native EDR. Preserve direct-source authorization and bounded view
preparation, local window/display bootstrap, and independent Activity
persistence. [Historical Tk implementation and measurements](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/ARCHITECTURE.md#public-native-client-discovery)
retain earlier rendering lanes, memory limits, WinMM/AppKit integration and
unqualified installed Windows/audio observations for provenance. Apply current
[Qt owner contracts](docs/WINAPP_GUI_BACKENDS.md) and qualify actual installed
platform behavior.

Visibility changes use the existing gallery edit revision and writer lease;
they add no schema. A v2 filesystem marker binds unchanged gallery columns and
the exact original/private/target sidecar hashes across the separate database
and file writes. The default operator inspection is read-only. An explicit
review fingerprint can reconcile only matching eligible sidecar evidence and
retire its marker after synchronized readback, without writing the database row
or revision. V1 markers remain inspection-only. This recovery path does not
enable the separately consented `gallery:visibility` scope: its readiness gate
remains false pending exact-candidate qualification. Disposable HTTPS PHP/MySQL
8.0.44 recovery evidence exists; installed WinApp, MariaDB and deployed evidence
do not.

The experimental source supports separately consented `galleries:create`.
Its registered bundles require verified wide scope storage; existing grants
do not gain creation authority. Its narrow gallery owner holds the
existing writer lease and a caller-owned database transaction, inserts only the
new gallery and assigns only its canonical URL. It refuses occupied targets,
catalog drift and a catalog over 10,000 rows including the new row. Slug search
checks at most 128 candidates. These are count limits, not time limits. A
durable operation claim precedes work and the
gallery row and completed receipt share the database commit. Filesystem writes
cannot be rolled back by that commit, and external filesystem changes are not
atomically excluded. Uncertain work remains pending for explicit reconciliation.
The client retains a confirmed receipt until explicit acknowledgement and
does not treat an unanswered request as permission to create again. Before
using a saved receipt as an upload target, it requests status from the server
again and requires the same result; the receipt's title is a historical
creation value, not a live gallery detail. The server verifies that its ID,
title and parent still match; a changed or unavailable reference prevents
selection. Local file flushes do not establish power-loss durability. Real database concurrency,
HTTPS and Windows behavior of creation have not been qualified.

[Scope-capacity migration](DATABASE.md#phase-9-securityauthentication-schema-capabilities)
validates each request, code, grant and refresh-family scope column before
widening 64→255 binary bytes without rewriting grants. Verify either width for
short-scope compatibility; unknown/incompatible fails closed. All four wide
columns are required for wide readiness, never new permission. Replay partial
DDL; older exact-64 readers may refuse and automatic narrowing is prohibited.
Five-second metadata-lock cap preserves stricter settings and verifies
restoration. It is not a DDL deadline. Advisory lease ends before the runner's
checkpoint; it cannot serialize competing checkpoint writers by itself.

The legacy upload controller retains `pgu_` authorization and response
ownership. Its shared upload service owns the existing gallery lock, storage,
scan, checksum, client thumbnails and optional camera metadata; server
derivatives still follow after that lock. A separate bearer upload controller
rechecks the live Admin, grant, scope, issuer and selected target before using
that workflow; it does not synthesize a `pgu_` key. A separately authorized,
bounded recovery probe offers only positive byte evidence from direct regular
files. `present` means a matching SHA-256 was observed during the read, not
that image registration completed; `unknown` is not proof of absence or
permission to retry. The probe rechecks authority while holding the existing
gallery and writer leases. Local filesystem changes outside those owners are
not atomically excluded. Its time budget is checked between filesystem calls,
not enforced as a hard deadline on a blocking call. PHP may parse multipart
before the controller runs: proxy, web-server and PHP request limits must
enforce resource boundaries upstream.

The browser-link controller owns the active Admin session, CSRF validation
and pending claim ID. It passes the verified account, session identity and
claim ID explicitly to the push service, which binds them to the issuer and
delegates atomic claim and consumption to the model. The session handler must
hold its normal exclusive request lock throughout these transitions.

The Windows linked Watcher and Import source capture a transient issuer, Admin and
gallery binding, isolates its upload history from legacy unbound hashes, and
uses a per-target exclusive lock file. Before sending it records uncertainty;
an ambiguous result must not be replayed or used to delete a source without
manual review. A stale lock is not automatically stolen. Linked flight data
stays local and must not trigger legacy-key AI or PDF delivery. The Windows
Credential Manager integration and refresh crash fence have not been qualified
on Windows. Local filesystem semantics and power-loss durability require
separate verification; see
`docs/APP_LINKING_PHASE_0.md` for recovery and deployment boundaries.

## Gallery identity and rename ownership

The source title owns the sanitized physical gallery leaf. Explicit creation
and editor title saves may keep the same display title as another gallery.
When a registered gallery occupies the desired sibling path, the shared path
service looks for the first free numbered leaf, starting at `-2` and checking
both disk entries and catalog subtrees. The existing gallery writer protects
selection through mutation. Editor saves retain a compatible numbered leaf
in the same parent. The root title and complete descendant path map commit
together in the mutation model. The folder field is informational. Public URL
assignments reserve compatible stored slug slots in the current parent before
allocating new ones. Date-organized children keep their exact-path workflow.
For an absent target, gallery path containment anchors the final leaf to its
resolved existing parent, so a configured root reached through a filesystem
alias remains usable. Existing unresolved entries are refused, and parents
outside the resolved root remain prohibited. Creation separately requires a
successful directory observation; these checks do not lock out unrelated
filesystem writers.

Explicit consistency reporting is owned by `gallery_consistency.php` and its
inspection/repair parts. Its model owns source keysets and catalog leases;
the controller owns session checkpoints, CSRF and non-replayed receipts. The
Maintenance Center tab separates analysis from selected repairs. Names-only
checks omit photograph queries and physical I/O; file/header work is batched
under a time admission budget, while checksum/pixel decoding is opt-in.
Proposal presentation shares the actual repair name policy and retains slashes
as hierarchy, showing both final segment and complete paths. Older completed
reports reconstruct proposals from their captured catalog without a new scan.
The result view groups reasons and known source variants, retaining exact counts
and manual ownership boundaries. The controller passes bounded displayed IDs
through the consistency service, which validates gallery membership through the
existing image model; names-only receipts perform no photo lookup. Contextual
help explains before/reason/after without changing the captured findings,
exported evidence or server-owned repair selection.
Successful repair queues remove their confirmed findings and retain the same
report for another subset. Remaining proposals use a refreshed catalog snapshot,
with no photo rescan. Batch admission advances the sequence; old delayed repair
requests cannot start another batch. Exported receipts preserve prior work.
Thumbnail repairs issue session-owned image/variant tickets to the existing
browser worker pipeline. Source ZIP selection and uploaded publication are
restricted by that ticket. The server holds the writer lease, validates source
bytes and confirms persisted variants before advancing; it never generates
pixels for consistency repair. Upload acknowledgements reconcile lost replies.
Discovery and import resolve primary titles through `gallery_disk_source_title`.
The physical leaf wins a conflicting sidecar and accepts a compatible numeric
suffix. Consistency reports and repairs share that rule. New import leaves are
normalized deepest first by the existing subtree mover after destination
preflight.
See [consistency scope and repair policy](docs/GALLERY_CONSISTENCY.md).
Explicit jobs defer journal/cache calls to the existing dashboard maintenance
owner, keeping discovery's direct file ownership unchanged apart from new
feature files. Browser dictionaries reuse identical locales and overlay string
keys without merge's combined-count preallocation; larger Admin catalogs do not
require a public-route memory allowance increase.

Shared updater discovery uses opaque references and the unchanged safe error
reducer from `updates_job_lookup.php`; these reads do not load updater workers.
Installation-only branches follow the existing explicit Admin/updater-work
loader. The guarded legacy subsystem snapshot observes only already-loaded
worker presentation. Native legacy includes still expose the same declarations.

Media Renamer stages verified exclusively owned thumbnails before changing
originals. It publishes those unchanged cache bytes only after the persisted
destination source owns the derivative identity. Ambiguous/locked artifacts
retain explicit invalidation/warning fallbacks. Gallery AJAX applies reuse the
bounded selection planner and report confirmed 15-image slices; completion
bubbles from the retained editor container through the shared mutation owner,
refreshing image metadata without replacing settings drafts.
Gallery and site-wide forms use one required inline review checkbox, checked
again by the AJAX owner and server, without a duplicate native dialog.
Completion notices distinguish preserved thumbnails from invalidated stale
derivatives instead of combining their counters under an invalidation label.
They also report names already matching the pattern and filename conflicts
separately from other skipped rows. Physical apply counts verified matches
toward batch progress. Matching names without warnings need only a count.
Preview and execution recognize a numbered filename when rebuilding the current
pattern and sequence produces that exact name with its collision suffix.
The refreshed workspace owns the single live completion notice; the canonical
success envelope leaves its global message empty to avoid duplicate banners.

## Visitor progress and content evidence

`public_gallery_visit_progress()` prepares one authorized projection only after
a successful Home/Gallery/Smart/Tag document. It checks the actual Admin
identity,
independently of preview flags. The gallery lookup service seeds its canonical
request cache from one bounded gallery inventory before applying existing
listing/password/NSFW policy. Invalid physical parent chains and invalid Smart
relationships are excluded. Direct unlisted navigation adds only its authorized
branch; unrelated listings receive no unlisted/private hierarchy.
Tag cards may independently seed an authorized listed branch without creating
a direct visit or disclosing an inaccessible ancestor.

The existing gallery/Smart models own runtime content membership SQL. The
standalone `gallery_visit_content_migration.php` model owns initial seeding on
the migration's explicit PDO. Its independent filename and symbols tolerate an
older gallery model already included before updater activation; `require_once`
cannot reload that older model. Frozen admission limits and migration-owned
attachment reads avoid coupling to old runtime adapters. Content owners
then reconcile identified physical sources or Smart definitions only. Pending
scopes and a generation lease prevent interrupted/concurrent work from becoming
false evidence. Original mutations and locks remain owned by their existing
content services. No global database observer, shared writer release hook,
visitor write, worker or polling loop is introduced.
The gallery model owns transaction-state inspection. Physical move notifications
remain inside the owned operation; the public writer wrapper only acquires,
delegates and releases its lease. Isolated catalog tests capture the semantic
post-commit notification independently of the visitor-index regressions.
Catalog mutations capture bounded source assignments from explicit gallery,
album and song identities before removing links; the committed notification
retains snapshot sources and shared-album consumers even after dirty markers
have been cleared. Cosmetic edits introduce no additional content scope.

Photo lanes retain complete membership independently of NSFW reclassification,
plus safe availability and restricted presence. Smart members retain their
addition revision across source moves while they remain members. Compact zero
lanes record previously authorized sources, allowing old items made newly
available to differ from harmless source moves. PDF/music identities use the
existing ready attachment digest projection. Cosmetic saves and deletion-only
diffs do not mint membership additions. The synthetic `r:0` root observes new
top-level placements; it is never a visit or a notification entry.

The native browser module derives progress/New bottom-up from current nodes and
edges. Storage contains direct-open flags, compact watermarks and a reset epoch;
computed states, titles, URLs and photo identities are absent. A visible,
non-prerendered successful detail acknowledges only its own media and incoming
placement edges. Parent opens retain unopened descendant alerts. Explicit
notification acknowledgement advances the complete received authorized graph's
watermarks without setting visit flags. The separate footer action marks every
real node seen unless all are already seen, then marks all unseen. Both visit
directions preserve content baselines and unrelated history. Web Locks and
storage-event union preserve concurrent visits; ordered epochs prevent stale
writes from resurrecting reset history.
Clicking a card's progress icon resets its complete currently authorized branch
to Unseen, including attached Smart items but not their physical sources.
Content baselines remain intact. Each affected record retains an ordered local
reset token so stale tabs cannot restore old visit flags; later genuine visits
can set them again. Shared Smart placements continue to share one direct flag.

Admission limits live beside the gallery model: 2048 nodes/placements, 128 Smart
definitions, eight definitions per SQL batch, 20000 source images, 50000 scoped
memberships, 8192 public lanes and 64 pending scopes per authoring continuation.
Overflow or dirty evidence suppresses New and its bulk acknowledgement without
claiming that no new content exists. Browser history admits 4096 records, 16384
lanes and one Mi UTF-16 units; no silent history expiry is applied.
The notification panel follows the mandatory shared UI contract: compact and
translucent, anchored to the bell, with outside/Escape dismissal, focus return
and 44px narrow/touch actions. There is no modal backdrop.
Panel height follows the actual CSS viewport, independently of item count and
browser zoom. Long panels shift upward and only the compact list scrolls after
the viewport bound is reached; the heading and actions remain visible.
Notification acknowledgement sits directly above that list and appears only
with verified unread entries. With no unread entries, the complete news heading
and section disappear; the compact panel's accessible name follows its visit
action. Missing/unknown/dirty evidence also omits the optional
news area without a public technical warning or a false empty-state claim;
existing schema diagnostics remain authoritative. The footer visit toggle
remains available independently. Blocked storage changes only its quiet
local-history note to explain the current tab's lifetime.

The migration-only model is loaded by its callback, outside ordinary HTTP
dependency roots. Existing gallery, Smart, layout and presentation-policy owners
retain runtime responsibilities. The implementation-era plan estimate was 98
modules. Current hosted preparation establishes the actual plan, and structural
deltas are reviewed against the trusted base. Source BASIC and local browser
smoke do not establish FULL qualification.

## Unified visitor scheduler

`request_scheduler_register_visit()` is the single maintenance lifecycle entry.
Its foreground phase preserves indexed scheduled publication before rendering;
the small `request_scheduler_trigger.php` owner keeps the planner and passive
task observations out of ordinary rendering and denied/media responses.
After a successful HTML response it admits at most one existing background
owner through `request_scheduler_tick()`. Visitors and optional token-protected
hosting calls use this same due-only tick. A nonblocking flock, expiring
single-use handoff and fair dispatch order preserve independent owner policies.
The Admin Cron Overview uses passive one-second snapshots, separate CSRF POST
actions and a dense sortable table. See the authoritative
[task inventory and operations](docs/REQUEST_SCHEDULER.md).


## Visitor-triggered gallery publication

The gallery row owns its nullable UTC `scheduled_publish_at` deadline.
The existing Admin date-picker module enhances only the marked publication
input into a browser-local native picker with an explicit IANA timezone label.
The original named input remains the UTC hidden transport; a visible UTC
preview exposes the exact chosen instant. Native current-time suggestions now
refer to the displayed local zone. New nonexistent spring wall times are
refused. Autumn edits use the browser's earlier occurrence and expose its UTC
equivalent; an unchanged stored later occurrence is preserved exactly.
Without JavaScript or a usable browser timezone, the existing UTC-labelled
native input remains supported. No user timezone is persisted.
The existing `models/galleries.php` owner contains the SQL primitives;
`services/gallery_access.php` owns lightweight schema/time policy. Reusing
these already-loaded gallery owners avoids extra files on the no-due route.
The maintenance bootstrap admits ordinary PHP GET/HEAD
requests before dispatch, including anonymous visitors and crawlers, while
excluding read-only media and explicit maintenance transports. The central
scheduler handles heavy maintenance separately in bounded owner
slices after the response; foreground publication does not run those owners.

The existing `site-request-trigger` root owns the indexed due check. An empty
result loads no publication writer/sidecar dependencies. A nonempty result
loads the existing `site-maintenance-work` owner and calls
`gallery_editor_publish_due`; loading this owner does not run unrelated tasks.
The common zero-wait gallery writer lease serializes editors, Trash and this
runner. Under that lease it re-reads each live identity, checks its exact
deadline/revision and the existing PDF guard, then atomically changes canonical
visibility, restores listed discovery and consumes the timestamp, matching
explicit manual Publish. It preserves NSFW, passwords, tokens and other
settings. Missing folders and deleted rows are skipped.
Fresh numeric and child-list caches, plus cached clean-path identity resolution,
let the triggering render observe the transition. Sidecar writes use the
existing canonical writer and bounded, non-secret failure diagnostics.

Historical source-plan review for this feature recorded 98 modules, 4,072
direct entries, 446 unique files and 3,626 repeated entries. Those counts and
the former 98-module/3,653-duplicate ceilings are not current policy. The
feature reused existing roots and added two unique PHP owners. Current
qualification compares exact base/candidate plans and routes structural growth
to review; graph invariants and declared absolute resource limits remain hard.

Historical Server error recovery regenerated the plan after registering the
injected publication loader in `runtime_dynamic_dependencies.php`. The then
prepared plan contained 98 modules, 4,094 direct entries, 448 unique files and
3,646 duplicate entries. This records the implementation-era output, not a
current ceiling. Shipping an authored hook without its generated closure can
cause an undefined-function HTTP 500 before dispatch; source BASIC alone does
not exercise that request path.

The first hosted integration measured the two separate publication files above
the then-existing Home/Gallery/Admin relative include thresholds. Their
functions now live in the established gallery model/access owners with
unchanged SQL and deferred work. This is retained as historical evidence;
current structural changes receive review rather than relative count gating.

Updater-owned prune-trash now has an independent scheduled consumer before the
site-maintenance thumbnail window/enable gate. Maintenance Center dispatches the
same owner under its approved cache task. The updater start lock, validated
relative depth checkpoint and bounded deletion primitive remain the authority;
live jobs, rollback and unknown cache data are preserved. See
[cache ownership and incident limits](docs/CACHE_MAINTENANCE.md).

PHP Gallery is a plain-PHP, filesystem-backed photo gallery CMS designed for
normal shared hosting. It avoids frameworks and build steps while still keeping
the application organized into controllers, services, views, migrations, and
public assets.

This document is intended to help future maintainers and AI coding agents
understand the application without rediscovering the same structure from source
every time.

## Current Application Version

The runtime version is defined in `app/bootstrap.php`:

```php
const CMS_VERSION = '1.15.6';
```

Update-related code uses:

```php
const CMS_GITHUB_REPOSITORY = 'klusik/PHP_gallery';
const CMS_UPDATE_BRANCHES = ['main', 'master'];
```

## Selective media ownership

Thumbnail delivery depends on the existing complete `public-media` owner.
The compiler requires its full closure to remain contained in
`public-thumbnails`; this edge adds no PHP files or logical roots. The failed
archive-media candidate historically had 98 modules, 4,109 direct file entries,
446 unique files and 3,663 duplicate entries, above the then-used 3,653
duplicate threshold. Sharing the contained owner was expected to remove 44
direct duplicate entries; the thumbnail route used seven transitive modules
including its root. These figures explain the earlier repair and are not
current growth limits. Current exact-plan review handles structural changes.

## Gallery music ownership

Use [music](docs/GALLERY_MUSIC.md), [PDF/OFP](docs/GALLERY_PDF.md),
[Smart source union](docs/SMART_GALLERIES.md#music-from-physical-sources) and
[music storage](DATABASE.md#gallery-music-storage). These contracts own
playback, quotas, live albums, sidecar/repository compatibility, multipart album
upload, storage reporting and safe reconciliation. This section identifies cross-
domain activation, runtime and accounting boundaries.

Attachment accounting uses `app/models/admin_storage_statistics.php` for SQL and
its derived ledger. PDF/music writers publish committed original byte/count data
under their file lock through the PDF settings service. SimBrief publishes after
its manifest. Import missing categories once via the deferred attachment owner
without overwriting concurrent mutations; later jobs aggregate rows. Sidecars
remain delivery/integrity authority. Reporting failure cannot roll back media.
Use photo derivatives then physical-gallery keysets, at most two galleries per
step; count bounded original sizes without hashing/recurse, including hidden,
locked, disabled and photo-free galleries. Smart unions add no bytes. Keep
separate PDF/audio counts/bytes within `total_media_bytes`, partial diagnostics
for unreadable index/file and passive cached totals. See
[accounting](docs/GALLERY_PDF.md#admin-storage-accounting).

The passive `app/runtime/storage_observer.php` and private refresh diagnostics
part observe only each explicit phase window, persist merged counters across
requests and report sanitized terminal state after saving it. Models/media
readers need not import workflow orchestration. Register typed callback sites
individually. Native file counts do not prove OS I/O; timings overlap.
Checkpoint v2 shares terminal run ID and reports current stage, phase work and
step duration. Complete/partial summary retains full v1 data. Site maintenance
before/after thumbnail snapshots live in public state; historical events may
retain top-level copies. Database maintenance owns bounded source-word and SQL
timing analysis: prepare vocabulary once, separate lexical/test/production SQL
and require table/column co-occurrence in the same complete literal. Preserve
legacy regex semantics for non-ASCII/punctuation, fresh schema/source/rule counts
and no persistent analysis cache.

The gallery editor shares a chooser for images, PDF and audio with separate
existing upload owners, nested Music/PDF/Presentation tabs and guarded native
form ownership (including sticky Save). Images preloader replaces only its
container. Music refresh replaces outer `data-music-editor="1"`, never inner
player/catalog scopes. Preview and bounded album paging remain authenticated
read-only and never promote originals. Query bounded candidate IDs only.
Serial writes retain CAS revisions and canonical mutation completion. Playback
uses the activated scope's playlist and disposes detached audio. Controller
writes safe Admin-log receipts with stage, selected identity, committed state
and correlation; no raw exceptions, SQL or absolute paths. On storage failure
use PHP logs. Distinguish dirty legacy source from absent after verified
resolution fails; never promote/reconcile dirty snapshots implicitly.

Use gallery media capabilities `gallery_pdf_documents` and `gallery_music`
independently. Default ON including missing upgrade preferences; saved OFF
survives replay and blocks dedicated routes, historical OFP alias, editor
actions and public discovery before loading attachments. SimBrief can update
text/route with PDF OFF and retain an old original. PDF/music load the full
existing `gallery-pdf-documents` owner only where needed; authorized flight
report status/attachment checks acquire it on demand, ordinary photo upload
does not. No borrowed partial closure. Retain fixed loader/lexical media-ticket
callback sites; request input chooses no target. Historical closure observations,
former allowance, estimates and scope remain in the
[immutable implementation evidence](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/ARCHITECTURE.md#gallery-music-ownership).
Use current hosted comparison and absolute resource checks for qualification.

Authorized photos and Lightbox capability gate the physical or Smart
presentation link. Shared hero renders wrapping translucent PDF/audio cards
with the existing metadata queue, serialized duration reader, native
disclosure fallback and same-identity reopen after canonical replacement.
`gallery-media-panels.js` owns bounded top-layer geometry, copy/selectable URL
and compact launcher; miniplayer stays outside the list and forms remain in
their gallery. Use existing Lightbox scheduler including sparse photo one and
temporary soundtrack. Desktop fullscreen refusal keeps CSS stage; mobile
keeps its existing shell. Smart hero shares prepared HTML row and launcher
without importing the physical Markdown/link wrapper; Smart descriptions are
escaped plain text. Smart URLs include locale/source filter, omit pagination/
preview, start at matching first photo. Its canonical full result determines
sources; shared attachment service rechecks listing/access, excludes hidden
PDFs even for Admin, uses source-qualified DOM IDs and protected physical URLs.
Exact-byte music union keeps its independent default-off autoplay; explicit
launch choices do not rewrite ordinary Smart slideshow state.

Physical `galleries.presentation_json` is nullable/versioned and uses existing
schema and gallery revision/CSRF writer. Native associated Media form retains
mounted/direct/no-JS behavior. Autoplay defaults ON. The share disclosure
registers a snapshot (autoplay/music/fullscreen/exclusive controls and both
speed presets) by CSRF POST to an already authorized gallery.
`gallery_lightbox_mode.php` canonicalizes options, deduplicates SHA-256 and
bounds collision retries. `models/galleries.php` owns insert-only
`presentation_links`; `controllers/http_helpers.php` serves both kinds.
Unique fingerprint covers kind, stable gallery ID, options, locale and Smart
source filter; unique code is eight lowercase hex characters. Identical
requests reuse rows; collisions never overwrite. Serve `/presentation=<code>`
or `index.php?presentation=<code>` with rewrite disabled. Lookup reads only
kind/ID, then public dispatch/auth and Smart guards precede settings/media.
Use escaped browser metadata and keep the compact URL. Reserve hex-code slugs
and presentation prefixes without restricting display titles. Password/age
forms retain/check code scope. Final return storage failure preserves grant
and opens ordinary gallery. Missing/unknown link storage safely refuses, leaves
long links/normal galleries usable, and reports through lazy System Health.
Snapshot options override later edits; missing/unknown gallery defaults keep
previous enabled/music/medium behavior and unchanged media authorization.

One existing advance timer owns a launch-only one-second black hold on decoded
photo one then reveals it, without a synthetic item. Exclusive UI requires
explicit choice and retains Escape. If sound/fullscreen activation refuses,
hold black and present a compact confirmation outside idle HUD. On click request
shared audio then fullscreen before any await. The initial confirmation remains
available in exclusive mode. Only settled launch/reveal starts advance;
close/stop invalidates pending work. No extra viewer or audio.

`gallery_music.php` and private projection/repository parts own sources,
revisioned changes and one-original migration. Model owns v1/v2 atomic
sidecar; immutable new bytes in protected `data/music/` use
`music_repository.php`; SQL catalog owns logical identities, metadata, albums,
stable links and song tags, not bytes. Gallery references keep local order/
permissions; live album edits update effective playlist and public revision.
Batch requested source metadata and verify selected original via protected
gallery delivery. Never reconcile/hash a whole library in public reads.
Maintenance `music.repository` is optional/default-on after explicit approval:
analyze without moving, migrate at most one verified original per step,
switch reference before journaled local cleanup, preserve central originals
through Trash/delete, and count unique central bytes once plus local copies.
Protect identity when deleting a catalogued legacy selection by verifying
central copy under gallery lock/revision first. Only confirmed pre-catalog
schema permits original-only deletion; partial/unknown refuse. Analyzed
post-migration pruning handles at most 20 unbacked songs per step; lock/recheck
asset rows and active or dirty references, retain audio/registered assets; FK
cleanup of dependent metadata and reported counts remain. Old plans are stale.

The optional derived card count uses ready, unique PDF/music digests and live
album references over accessible descendants; gate visibility, hidden state
and capabilities. Dirty/unknown omits badge; no original reads/hashes.
Use the [one-time media-only scheduler](docs/REQUEST_SCHEDULER.md#task-inventory-and-authoritative-owners),
durable `gallery_attachment_usage.background_state`, first successful
home/gallery/Smart HTML GET after response, authenticated configured-origin
`site_maintenance_cron`, and the existing private worker with attachment
module. Up to 25 galleries per hop; later qualified request retries busy/
interrupted jobs after bounded lease. Completion needs a failure-free full pass.
Neither periodic nor general maintenance. Invalidate before owned mutations;
manual filesystem changes need the existing bounded reconciliation, optional
and default selected, up to 25 galleries and one <= 25 MiB legacy OFP hash per
step. Apply atomic manifest update under source lock, original bytes unchanged.
Music reconciliation uses private `.gallery-music/.lock`; analysis stays read-only.
Insert ready-zero only for a new empty gallery with no source metadata.
Public cards stack nonzero counts below photo indicator; when enabled the
gallery action bar shows them beside its photo count.

Use the [exclusive player and upload boundaries](docs/GALLERY_MUSIC.md#playback-and-duration-lifecycle)
for sync Audio before fullscreen awaits, one separate bounded silent duration
reader, audio partition before image decode, exact-retry acknowledgments,
default-false per-track download and protected controller. The catalog controller
delegates upload/album to `music_catalog.php`; model owns revision transactions.
Keep PHP upload provenance, existing validation/quota/repository, exact-byte
reuse without identity merges, registration and append in one transaction
and serial JS with fresh revisions and one owned fragment refresh. Ambiguity
waits for passive reload. Use GET/HEAD/ranges shared audio responder; scope
catalog/album player data independently and keep repeat, seeking and paging
semantics with [Admin playback](docs/GALLERY_MUSIC.md#administrator-playback-and-seeking).
Catalog capability gates navigation/routes. Resolve gallery path metadata in
bounded batches and prepare localized links/mutation contexts centrally, omit
missing gallery URLs. Reuse taxonomy runtime root. `tags.media_type` isolates
music; PDF reserved and existing image slug namespace globally unique.

`admin-bulk-actions.js` owns Shift range selection by exact name, native form
and visible list; ignore hidden/disabled and detached anchors, emit normal
change. The Images module retains its own presentation.

## Runtime slideshow timing controls

`app/views/public_gallery_lightbox.php` renders exactly two native
three-position ranges when the prepared
`slideshow_allowed` flag permits playback. The existing `lightbox.js` viewer
owns their independent interval/blend
values and the existing HUD lifecycle. Presets run left-to-right as
Slow/Medium/Fast and use double/default/half of the rendered 2000 ms
stable-display and
1000 ms transition defaults. Nothing is stored in Admin settings, gallery
metadata or the database.

Interval input uses the existing scheduler's timeout cancellation, preload abort
and generation token. Scheduling
waits for navigation phase `displayed`, so adjusting a range during metadata
loading or an active blend cannot start
an overlapping automatic navigation; terminal presentation schedules with the
latest interval. Transition input
updates the duration read once by the next blend and leaves its current
CSS/timeout pair intact. Actual pointer,
focus and keyboard input restarts the HUD inactivity timer; only an active
pointer drag holds it visible. Mere retained
focus/hover cannot pin the HUD. Hidden fullscreen controls and the slideshow
developer overlay use visibility as well
as opacity and reject pointer input. Automatic advances leave the inactivity
window intact. The CSS-only mobile fullscreen shell applies the same idle
visibility and pointer-input rules to speed ranges and the soundtrack panel;
its existing stage-tap handler reveals them without stopping playback.
Range keyboard input
bypasses photo-navigation and voting shortcuts. The deferred lightbox
loader already propagates the content asset revision, including this changed
module.

## Local website-address configuration

`config.php` remains the sole storage owner for `base_url`. The Settings hub's
dedicated `site` section delegates URL validation and filesystem persistence to
`app/services/site_url.php`; the controller owns administrator authentication,
CSRF validation, and the redirect to the new address. The service edits only a
single top-level literal value, serializes writers, checks the original bytes
before atomic replacement, preserves permissions, and invalidates OPcache. It
never uses `app_settings` for this configuration. Computed or duplicate values
and unavailable write access cause refusal with the original configuration
preserved.

## Core Design Principles

1. **Plain PHP first**
   The application deliberately uses direct PHP modules instead of Laravel,
   Symfony, or another framework. This keeps deployment simple and makes the app
   viable on cheap hosting.

2. **Filesystem-backed gallery content**
   Gallery folders and image files live on disk. The database stores metadata,
   visibility, tags, generated slugs, access rules, voting state, AI metadata,
   telemetry, and operational state.

3. **MVC boundaries are repository-wide and mechanically enforced**
   Model files under `app/models/` own SQL/data access. Service files under
   `app/services/` own reusable domain orchestration, policy, ranking,
   localization, and result shaping. Controller files under `app/controllers/`
   read requests, validate permissions, prepare view models, and own HTTP
   responses. View files under `app/views/` own HTML presentation. The strict
   MVC migration reached a zero-occurrence boundary baseline on 2026-09-14.
   The checker requires that baseline to stay empty and rejects every strict
   finding, including in unchanged source.

4. **Database migrations are append-only and prevalidated**
   Schema changes are stored as sequential PHP migration files in
   `database/migrations/`. Migrations are prevalidated as a complete pending
   set, applied in filename order, and recorded in `schema_migrations` only
   after SQL statements and optional repair callbacks succeed.

5. **Shared hosting compatibility**
   Runtime dependencies are intentionally small. The app expects PHP, PDO MySQL,
   Apache-style rewrite support when available, and writable directories for
   galleries, cache, uploads, thumbnails, and generated assets.

6. **Defensive updates**
   Release archives are checked for required runtime files, staged and
   size-verified before activation, and cleaned up only after replacement
   succeeds. Cleanup is limited to known nested project artifacts so valid
   application modules are preserved.

7. **Feature isolation**
   Recent features are usually introduced as focused controller and service
   files instead of expanding old monolithic files.

## Public content widgets: active MVC content and placement domain (#126)

The [widget contract](docs/PUBLIC_CONTENT_WIDGETS.md) owns the seven in-flow
regions, mobile/no-JS fallback, Admin editing and publication, floating
geometry, tests and open deployment gates. The widget module coalesces viewport,
font, content and protected-control geometry including the separately positioned
Picture manager action panel. Existing Admin fragment refresh rebinds public
controls then calls the same solver hook; never add a competing refresh or
dismissal pipeline.

Migration `202610100001_public_content_widgets.php` is append-only. Widget
model is the sole SQL owner; its service owns closed enums, safe Markdown/URL,
published scope and deterministic region planning. Build region plans after
gallery access, then escaped shared SSR. A widget keeps one identity and HTML
instance. Suitable desktop uses at most two fixed panels; narrow, zoom and
collision keep flow. Admin editing changes only drafts until authorized Save;
EN/CS/DE/SV controls remain independent of authored source language.

No widgets appear for empty upgrades, disabled/draft rows or blocked galleries.
Sandboxed unsaved preview uses actual Home/Gallery Theme. Separate narrow
disposable-source browser evidence from broader Theme/device/accessibility,
database-race, upgrade/backup and exact-candidate CI acceptance.

## Strict MVC Layer Contract

The long-term application flow is
`Bootstrap/Router -> Controller -> Service -> Model`, with controllers selecting
views for presentation. This is a repository contract, not a naming convention.
New code and materially refactored code must not introduce responsibility
leakage between these layers.

- `app/models/` owns application persistence. SQL strings, query construction,
  PDO calls, schema-facing reads/writes, and row mapping belong here. Models
  must not read request/session globals, emit HTTP responses, render HTML, or
  depend on services/controllers/views.
- `app/services/` owns reusable use cases and domain policy. Services may
  orchestrate models and pure/core helpers, but must not own SQL/PDO, request
  globals, HTTP response output, or views.
- `app/controllers/` owns the HTTP boundary. Controllers normalize request data,
  perform boundary authentication/CSRF checks, call services, prepare view
  models, select views, and emit JSON/binary/redirect responses. Controllers
  must not contain SQL/PDO or reusable persistence/business rules.
- `app/views/` owns HTML presentation. Views receive prepared presentation data
  and may use presentation-only helpers such as escaping and translation. Views
  must not inspect request/session globals, query persistence, decide domain
  authorization/feature policy, mutate state, or emit response headers.
- Bootstrap, routing, migrations, CLI scripts, and `app/database.php` remain
  infrastructure boundaries. Feature-specific persistence must not be hidden
  there to bypass MVC.

The contract is enforced by `scripts/check_mvc_boundaries.php`.
`scripts/mvc_boundary_baseline.json` is retained as an always-empty assertion
with `violation_count: 0`, not as a legacy allowlist. Any detected
SQL/PDO/request/transport/presentation/upward-dependency signature inside the
canonical MVC roots fails immediately. `tests/mvc_layer_contract_test.php`
protects the checker semantics, the Stage 7-13 boundary tests protect the
intermediate ownership contracts, and all central audit profiles run the
boundary checker.

The same checker also performs a non-executing whole-runtime architecture
inventory. It tokenizes every first-party PHP web-runtime file under `app/` plus
the supported public/setup entrypoints, classifies each file by architecture
role, and records bounded evidence for SQL/PDO access, request/session globals,
HTTP response APIs, filesystem mutations, presentation output, includes, and
cross-layer dependencies. These historical `review_candidates` are advisory
until their ownership is reviewed; the strict zero-baseline MVC contract remains
the hard gate. During the central audit the machine-readable result is stored as
`<run-directory>/mvc-architecture.json`, and the compact suite summary reports
both strict violations and the number of historical review candidates. Once a
reviewed candidate class reaches zero, it can be promoted into strict
enforcement without introducing a legacy baseline.

The inventory retains raw observations when a reviewed boundary accepts a
signal.
Accepted boundaries are identified by exact path and signal with their purpose;
they do not exempt unrelated behavior in the same file or permit service leaks.
PDO detection uses persistence evidence rather than treating any method named
`prepare()` as database access. `Kernel::prepare()` selects and loads route
handlers; observing an existing HTTP status without an argument is also distinct
from changing the response.

| Reviewed boundary | Owned behavior |
| --- | --- |
| `app/request_data.php` | Read-only normalized request bags; controllers may instead pass explicit semantic inputs. |
| `app/helpers_request.php` | Core request/URL transport normalization and application of prepared cookie/header intents. |
| `app/session_context.php` | PHP session reads/writes/removal and active-state observation; no session startup or domain policy. |
| `app/bootstrap/viewer_identity_context.php` | Viewer-specific session, remember-cookie and rotation transport; it does not own administrator identity. |
| `app/security.php` | Authentication, CSRF, identity/session transport and the existing CSRF hidden-field compatibility output. |
| `app/models/auth_persistence.php`, `app/services/auth_persistence.php`, `app/controllers/admin_support.php`, `app/views/admin_support.php` | One-time delegated Admin support grants with live DB authorization, strict route allowlisting, CSRF-backed management, and fragment-only bearer handling. |
| `app/runtime/Kernel.php` | Request dispatch and response completion/observation. Route preparation is not persistence. |
| `app/helpers_runtime.php` | Existing redirect response adapter; request and flash helpers use the Core adapters. |
| `app/diagnostics/admin_test_run_early.php` | Bootstrap-free request/fatal observation and bounded owned diagnostics storage before application dependencies exist. |
| `app/integrity.php` | Reviewed low-level integrity/update filesystem primitives under canonical release membership and path safety. |

Session namespace policy remains with its domain owner. Translation services own
administrator/public language preferences, translation context and missing-key
diagnostics; navigation services own Navigraph tokens, OAuth state and package
metadata; gallery-access services own NSFW acknowledgment and per-gallery unlock
timestamps. The adapter preserves existing flat keys and CLI-seeded session
data.
It does not start a session or read configuration during include. Flash messages
still require an active session and are consumed once; gallery unlock expires
only after its existing 600-second lifetime, while NSFW acknowledgment retains
its existing positive-timestamp policy.

When adding a new feature, use the strict vertical slice directly. Do not first
place SQL in a controller/service or policy in a view with the intention of
moving it later.

## Canonical Capability Policy

Optional runtime behavior is coordinated by one capability registry rather than
controller-local toggles. `app/services/feature_flags.php` remains the public
module entry point and compatibility surface; implementation is split into
`registry.php`, `adapters.php`, `policy.php`, `admin.php`, and `routes.php`.

The registry is declarative. Register stable keys in `feature_capability_definitions()`. Each capability may declare its group, user-facing
metadata, dependencies, route ownership, storage source, Admin editability,
non-destructive disable policy, operational behavior tags, and a specialized
Settings destination. Three persisted storage models are supported: the
historical `feature_flag.<key>.enabled` convention, an explicit existing
`app_settings` key, or a domain adapter that delegates to the subsystem's
established getter/setter. Derived state is read-only. This prevents a feature
master from becoming a second source of truth for an existing setting such as
Gallery Trash, public thumbnail warmup, or Development Diagnostics.

Capability state has two deliberate layers:

- **configured state** is the administrator's persisted preference and is
  returned by `feature_capability_configured_enabled()`;
- **effective state** is configured state after recursively applying declared
  dependencies and is returned by `feature_capability_effective_enabled()`.

Disabling a dependency therefore makes dependent UI/routes unavailable without
rewriting the dependent preference. Re-enabling the dependency restores the
prior configured state automatically. The historical `feature_flag_enabled()`
wrapper is retained for compatibility and intentionally exposes configured
state, while new dependency-aware runtime boundaries should use the effective
API. Unknown canonical capability lookups fail closed; legacy wrappers preserve
their historical compatibility behavior for partially deployed extension code.

Route policy is centralized before controller dispatch in
`app/bootstrap/dispatch.php`. Simple routes have one registry owner. Compound
routes use `feature_capability_multi_route_requirements()` with `all_of` or
`any_of`; for example Smart Gallery lightbox and Smart Gallery ZIP routes
require both the Smart Galleries master and the corresponding browsing/download
master. Mixed core pages, such as the updater and database-maintenance page,
remain dispatchable while their destructive/install actions enforce their own
capability boundary. This keeps read-only status, inspection, patch notes, and
dry-run diagnostics available.

Master switches are non-destructive by policy. OFF hides or rejects owned
behavior but does not delete subsystem data, clear subordinate settings, remove
translations/tags/ledger rows, or rewrite cached/local assets that are still
safe to use. Existing state must survive OFF -> ON. Fresh-install default
seeding is separate from upgrade compatibility: only writable persisted sources
may declare `fresh_default_enabled`, the lifecycle seeder runs once, and
existing explicit values always win.

Admin > Features renders a bounded health snapshot from
`feature_capability_admin_health_snapshot()`. It reports configured/effective
state, blockers, storage source type, specialized Settings links, and only
caller-supplied/already-resolved schema state. It does not independently probe
every optional schema and it never exposes raw stored values, secrets, database
exceptions, or private paths. Admin navigation entries may declare a capability
key and are filtered through the central policy. The centralized Settings
registry indexes feature ownership for discovery but does not become a second
persistence layer.

See the [Features preferences presentation](docs/ADMIN_DESIGN.md#admin-settings-reference).
Feature autosave sends only requested keys through `save_feature_flags_from_post()`.
Absent keys remain untouched. Direct/no-JavaScript complete forms retain
absence-as-disabled and explicit Save. Both writes require the registry revision,
Admin authentication and CSRF. The revision covers group membership, factory
values, editability, sources and dependencies.

Factory comparison/reset uses `fresh_default_enabled` when declared, otherwise
`feature_capability_default_enabled()`. Reset restores only editable capability
masters through their existing storage owners; subordinate preferences and
subsystem data survive. This adds no schema or second group/master setting.
A domain setter may refuse a later member after previous writes succeeded;
JSON responses always reread the complete health snapshot, including on failure.
The browser serializes writes, preserves focus and renders those authoritative
groups without navigation. A lost/malformed response locks writes until a
passive JSON GET reconciles the state; it never automatically replays a write.
Technical health stays in native anchored light-dismiss help. Dedicated settings
links use the canonical registry destinations and retain their route guards.
The feature module adds no PHP runtime owner or route dependency; existing
controller/service/view owners retain the same route closure and limits.

The permanent regression boundary is `tests/feature_policy_core_test.php`,
`tests/feature_policy_adapters_test.php`, `tests/feature_policy_admin_test.php`,
`tests/feature_policy_inventory_test.php`, and
`tests/feature_policy_stage13_contract_test.php`. They validate registry shape,
storage adapters, configured/effective semantics, route/dependency safety, Admin
health, non-destructive policy, and OFF-path query/work budgets.
`scripts/audit.php` remains the authoritative orchestrator.

## Responsive Admin navigation ownership

`app/views/admin_chrome.php` renders the existing capability-filtered groups,
localized collapse/mobile controls and named navigation landmarks from the
controller-prepared model. `public/assets/gallery-modules/admin-navigation.js`
progressively enhances that markup; `admin-navigation.css` follows legacy Admin
styles in the shared controller's stylesheet list so its scoped controls win.
The browser entry point initializes it once for the authenticated Admin shell.
No domain owner, runtime module or database setting is added.

Desktop starts expanded and can collapse to the existing icons. Both states
participate in document scrolling without an internal sidebar scrollbar or
height cap, preserving access to the final account actions. Only the narrow
hamburger surface retains its sticky trigger and bounded scrolling panel.
A localStorage preference is scoped by origin and the installation's asset
mount, so rewritten routes share it without mixing installations. Storage denial
retains a usable
in-memory choice. Cross-tab storage events synchronize the desktop preference.
At 1100px and below, an independent initially closed hamburger exposes the same
groups in a viewport-bounded contextual panel. Escape, outside click, focus
leaving navigation and destination activation dismiss it with appropriate focus
restoration. Resize preserves the desktop preference, measures the actual sticky
header and prevents a focused link from becoming hidden without a focus target.

Shell-delegated events and a direct-child observer support the Settings workflow
that replaces its sidebar after legacy-navigation changes. A class observer
keeps `aria-current` aligned with existing dashboard hash-selection styling.
Without JavaScript the original grouped links remain visible. Browser support
and permanent storage/geometry fallbacks are recorded in
`docs/COMPATIBILITY_LIFECYCLE.md`.

## Canonical Admin Mutation Completion Pipeline

Persistent mutations launched from the Admin right-side panel use one response
and completion architecture. Server mutation logic remains authoritative for
authentication, authorization, CSRF, validation, schema/path safety, and
persistence. Successful AJAX mutations describe completion through helpers in
`app/helpers_mutation.php` rather than through workflow-specific redirect
conventions.

The canonical success envelope contains:

- `ok` and `message` for the operation result;
- a typed `mutation` descriptor with `type`, `entity`, `action`, and stable
  `entity_ids`;
- optional `panel` metadata naming the mounted workflow and its authoritative
  refresh URL;
- explicit affected public `contexts`, identified by stable gallery/tag
  identity, each with a server render URL, render mode, and an observable
  `postcondition` where meaningful;
- `fallback` metadata, normally a redirect URL, used only by
  direct-page/non-JavaScript behavior.

Controllers may append workflow-specific fields for progress displays or editor
targeting, but browser completion semantics must not be reconstructed from those
fields. Batch clients such as classic upload, browser-prepared upload, and
Metadata Organizer must preserve the canonical envelope and aggregate stable
affected IDs without discarding contexts or postconditions. Expected AJAX
failures use the corresponding bounded error envelope and must not fall through
into HTML redirects.

Browser-assisted upload treats the checked browser-processing control as an
explicit execution choice whenever media files are selected. Client
capability/preparation failures stop before persistence instead of silently
switching thumbnail generation to PHP. The literal boolean `fallback === true`
is therefore reserved for an empty create-gallery submission where there are no
files to prepare; successful canonical mutation envelopes still carry `fallback`
as an object containing direct-page metadata. Browser batches that request
thumbnails also declare that prepared thumbnails are required, and PHP validates
the complete configured size/format matrix in the temporary ZIP before storing
originals. This prevents later background warmup from becoming an accidental
server-side substitute for a browser-selected upload path. Once browser upload
has started server-side persistence, a successful canonical fallback object must
never be interpreted as permission to replay the classic create/upload workflow,
because that would create a second independent gallery and upload the selected
files twice.

`public/assets/gallery-modules/admin-mutation-completion.js` owns completion
after persistence. It matches affected contexts by stable identity, selects the
authoritative server-render source independently from the visible browser URL,
fetches with `cache: 'no-store'` and cache busting, verifies the declared
postcondition before replacing public markup, performs the single bounded retry
policy for stale reads, and suppresses aborted or out-of-order panel/public
responses by operation generation. Server-rendered HTML remains the rendering
authority. A synchronization failure therefore reports that the server mutation
succeeded but the visible view could not be verified; it does not undo or
misreport persistence.

`public/assets/gallery-modules/admin-side-panel.js` owns drawer lifecycle,
dynamic form interception, workflow progress, and panel refresh callbacks. It
must not hard reload, rewrite browser history, or navigate on an enhanced
success path. Direct-page redirects remain independent fallback behavior.
Dynamic panel forms use delegated or lifecycle-safe handlers because panel
fragments may be replaced with `innerHTML`. Common source-contract regressions
are checked by `php scripts/check_admin_mutation_contracts.php`.

Public fragment replacement may also re-run `setupGalleryLightbox()` on parent
gallery-list views that currently contain no lightbox-capable photo cards. Such
a setup instance is still registered for teardown even when it returns early.
Every state value referenced by its cleanup callback must therefore be
initialized before cleanup registration and before the no-overlay/no-cards early
return. This lifecycle invariant prevents successful create/delete mutations
from being followed by a JavaScript temporal-dead-zone exception during the next
fragment refresh.

## Bounded title completion and browser lifecycle ownership

New-gallery forms receive an empty title-candidate list and an authenticated
JSON endpoint URL. The `admin_gallery_title_completion` controller owns HTTP
validation and no-store responses; `gallery_picker.php` owns normalization,
sibling/fallback ranking and fixed scan/result budgets;
`gallery_model_title_completion_rows()` owns parameterized, limited keyset SQL.
The optional endpoint never determines title uniqueness or whether gallery
creation is allowed. See
[the bounded completion contract](docs/TITLE_COMPLETION.md).

The browser completion module owns each input's cancellable request generation,
IME state, safe grapheme suffix mapping, and accessible announcement. Delegated
events cover replacement forms; accepting a title does not mutate persistent
data.

## Gallery creation and compact editor

The public-gallery `+` controls and the editor's **Create gallery here** action
route to `admin_new_gallery` with the current physical gallery as parent. The
enhanced side-panel form renders only the gallery title and the title-completion
affordance. `app/controllers/admin_galleries_discovery.php` validates the POST,
obtains an actor-bound operation key, and delegates physical creation to the
existing gallery service. A successful canonical `gallery.create` envelope opens
the newly created gallery's full editor inside the same mounted panel; the
current public URL and page shell stay in place. The default new gallery is
unpublished. The direct Admin create page remains the server-rendered fallback
and exposes description, SimBrief, source language and tags plus a collapsed
More options group. The separate create-and-upload form keeps its own upload
workflow. Creation failures re-render submitted values and the parent context
rather than silently clearing the form.

`app/models/gallery_creation_preferences.php` owns the
`user_gallery_creation_preferences` row;
`app/services/gallery_creation_preferences.php` validates supported values and
gates reads/writes on structured schema inspection. The row is scoped to one
administrator and stores only SimBrief Pilot ID, pilot name and source-content
language. Missing or unknown optional storage yields empty read defaults; an
explicit Remember request requires verified storage and is refused before
gallery mutation if storage cannot be confirmed. An editor save validates
selected defaults before the gallery update, then writes them after a successful
save. A later editor may pre-fill those controls, mark the source with a quiet
saved-default note, and clear the obsolete alternate SimBrief identifier slot
when a new single-field value is remembered.
`simbrief_description_expand_identifier_input()` maps an all-digit visible value
to the established Pilot ID field and any other nonempty value to the pilot-name
field; old two-field callers remain compatible.

Pre-create SimBrief import uses the existing authenticated endpoint in
`app/controllers/admin_simbrief.php` and a private draft in
`app/services/simbrief_description_drafts.php`. The random draft reference is
bound to the administrator and current PHP session, expires after 30 minutes,
and is stored in a bounded, permission-restricted cache file. The browser places
generated text in the editable description but does not persist the OFP until
creation. Editing the identifier invalidates the reference. The create
controller validates a supplied reference before creating the gallery, then
attempts OFP and optional route-map attachment after creation; an attachment
failure is reported as a warning without claiming the gallery creation was
rolled back. Ordinary draft generation remains useful when optional route-map
persistence is missing or unknown, while a route write still follows its
conclusive schema policy.

SimBrief draft preview for new and existing galleries returns
`route.saved: false`, endpoint-complete filed `route_text`, and OFP
`point_count`; persistence remains in the existing post-save draft attachment.
`simbrief_description_complete_route_text()` owns endpoint normalization,
retains filed instructions and runway tokens, and adds only missing airports.
Description generation preserves the complete route across all maintained
languages. The browser snapshots route text alongside descriptions, identifier
and source language before requesting the draft and rejects a response if any
captured input changed. `data-simbrief-route-status` describes staged OFP/map
attachment; the existing side-panel save and shared mutation completion own
persistence and fragment replacement.

The shared editor form renders Identity, API, Access and Display controls with
compact primary fields, on-demand `?` help, and closed advanced groups for
infrequent options. The date remains a primary Identity field.
`app/views/admin_gallery_edit_tabs.php` owns the markup; controllers prepare
labels and saved values.
`public/assets/gallery-modules/admin-gallery-compact-editor.js` handles
language-flag and copy feedback; native details elements provide local
disclosure. The API pane shows a copyable endpoint and one-time generated key,
and displays active-key rows only when present. Display starts with grid
controls; EXIF/GPS, card format, count badge, lightbox, Picture Game, responsive
thumbnail bounds and route-map text are in Advanced. Field names and server
validation remain the existing save contract.

The standalone editor and the drawer share the Gallery actions and gallery
summary disclosures. On the standalone page, `side-panel.css` stacks the open
disclosures above the sticky tabs and gallery settings Save bar.

Dynamic tab binding in `public/assets/gallery-modules/admin-tabs.js` resolves
panels within the current injected drawer body, not by global ID across a public
page that may contain another editor fragment. Its sticky offset follows the
measured header height, including wrapped titles. The gallery form's fixed Save
gallery bar remains visible across the settings tabs after the drawer animation
settles. Panel setup and save completion continue through the canonical mutation
coordinator, with versioned imports in `public/assets/gallery.js` and
`admin-operations.js` to replace cached handlers after deployment. Browser
fixture coverage exercises physical tab hit targets, save-bar position during
scrolling, fragment replacement and unchanged public URL.

The single lightbox delegates nearby-preview queue scheduling, generation,
concurrency and cancellation to `lightbox-preload-lifecycle.js`. Authorized
source selection, decoding/cache ownership, foreground navigation, zoom and
presentation stay with the existing viewer. The setup controller disposes the
queue; close/navigation reset it according to the documented
[lifecycle contract](docs/BROWSER_LIFECYCLE.md). This is not a second viewer or
refresh coordinator.

The detached-image resource owner accepts cache success only after decoding
succeeds and both natural dimensions are positive. Decode rejection and
zero-dimension responses settle as failures; a later foreground request retries
rather than reusing an invalid preview entry. The registered
`lightbox_resource_lifecycle_test.mjs` exercises both failure paths and
foreground retries.

Gallery route maps also initialize on pages with no photographs or lightbox
markup. Their Leaflet viewport and follow-location state is created before the
no-viewer early return; lazy payload loading, route markers, fit/reset controls
and existing access policy remain shared with ordinary maps. Teardown aborts the
independent map close handler, removes its Leaflet instance, hides the overlay
and clears the body state before replacement.

The existing administrator DEV switch optionally loads
`lightbox-dev-dashboard.js`. Its URL follows the content revision from
`data-gallery-asset-revision`, with the parent module revision and a versioned
direct-import fallback, so immutable browser caches cannot keep an earlier
dashboard after an application update. The viewer prepares read-only snapshots
of its live image, navigation target, quality request, canonical zoom geometry,
preload queue and retained decoded cache. The dashboard owns presentation only:
a compact overview, adjacent Freeze/Collapse/Expand controls, and separate pages
for media, preloading, graphs, viewport and lifecycle details without
scrollbars. It preserves selected pages and DOM nodes during updates. Three
colored graphs have separate labeled scales, units and explanatory legends;
cache count and active detached loads share one count scale, and frame intervals
include a 16.7 ms reference. History is capped at 90 samples; recent source
observations and events are bounded. Historical decode success does not imply
current cache ownership, and pixel memory estimates exclude other browser
allocations. URL credentials, query strings and fragments are omitted. Disabled
DEV does not load this module; closing stops monitoring and setup teardown
removes the panel. Diagnostics never initiate media or metadata requests.

## Runtime Entry Points

### Runtime plan review

Use the scoped [graph and runtime rules](app/AGENTS.md#php-runtime-and-graph).
The [trusted-base comparison and resource probes](TESTING.md#whole-tree-source-contracts)
must retain the enforced absolute request-resource ceilings and the canonical
qualification evidence. Structural growth calls for explicit review based on
actual closures and measured deltas, independently of those absolute limits.

Preserve valid references, deterministic generation and equivalent composed and
legacy loading. Shared files across routes are legitimate; duplicate route keys
are invalid. Candidates cannot approve their own changed policy or baseline.
[Runtime qualification](TESTING.md#runtime-plan-qualification) measures real HTTP
allow/deny routes, including Admin, Telemetry and Maintenance, against
per-route PHP allocation ceilings. Exact revisions, runtime/database versions,
cache and fixture identity establish comparison scope. Include/closure counts,
queries, bootstrap duration, block I/O where available and repeated timing
samples are structural or informational evidence. Absolute policy remains hard.

Setup reuses the `http-not-found` owner whose closure it already contains.
Passive maintenance readers stay separate from mail. The dispatcher applies
the Dashboard's Admin guard before loading presentation, retaining controller
defense and the anonymous redirect/JSON and request-memory contracts.
The retired ceilings and before/after inventories have
[immutable review evidence](https://github.com/klusik/PHP_gallery/blob/5cba6f71b21b66b62e0508002e09c2ff7f3dea6a/ARCHITECTURE.md#administrator-release-email).


Keep shared media-layout helpers in an existing shared view owner and pass
prepared description HTML. Leave caller-specific Markdown/link discovery with
its current owner so sharing a hero does not expand unrelated route closures.
Keep compact help and factory-value renderers used by several Admin views in
the existing shared UI owner. Review every rendering fixture's imports and
stubs when moving a helper. Preserve each caller's existing translation key,
fallback explanation and setting scope when compacting a shared control;
place long explanations in contextual help on the edited surface.
When a caller explicitly loads a deferred owner, register both its module roots
and the guarded call edges in runtime_module_roots.php; keep presence checks
before the load and actual deferred calls after it.

### Runnable checkout handoff

CI regeneration prepares its temporary checkout, not the developer's checkout.
After route/root or updater-managed input changes, persist the complete canonical
hosted `app/runtime/modules.php`, `app/production-files.json` and
`app/core-manifest.json` outputs on the authorized feature branch. Use the approved
preparation path or its exact-source-SHA artifact and review all three together.
An optional route still needs a plan entry with its capability OFF: startup
validates every registered route, including routes not advertised in discovery.

Before claiming a runnable checkout, qualify the persisted commit and compare
its generated files with that SHA's hosted re-preparation outputs. Later edits
invalidate this proof. Use [authoring and focused tests](TESTING.md#agent-execution-rule)
for source and fixture feedback. Never hand-edit the plan, compile during web
requests or bypass the stale guard.
Do not dispatch protected integration/release merely to obtain generated files.

When localhost smoke is explicitly requested, reload the exact mount and open a
content route after persistence. On `Server error`, correlate its visible
reference with the configured PHP emergency log, repair the owning state and
repeat the browser check. CI success alone is not evidence that localhost runs.

### Runtime consumers

Compact Dashboard help and factory-value rendering live in the existing
`app/views/admin_ui.php` owner, shared with gallery editors. Maintenance-only
sections remain deferred. Theme and Telemetry reuse their complete, already
included `public-policy` access closure; scoped-save responses retain the
canonical mutation owner. The implementation estimate added no PHP files or
logical modules. Hosted preparation establishes the actual plan, and the
comparator reports structural changes for review.

Telemetry's existing controller prepares preference metadata from the telemetry
settings service, including defaults and numeric bounds. Each scoped POST
passes Admin/CSRF and saves one allowlisted key through that owner, then reads
the persisted scalar before confirming completion. Legacy complete-form POSTs
remain supported. The framework-free workspace owns tab/history navigation,
anchored help and per-form pending/uncertain states. Rollup/purge remains an
explicit separate action; standalone segmented HTML reports retain their
existing report owners and open in a new tab.
The standalone export controller sends HTML with an inline disposition and a
private, no-store cache policy. This preserves the native report tab instead of
turning it into a transient download. Report URLs, segments, suggested filename
and payload remain unchanged; unavailable schema retains safe plain-text status.
Telemetry group surfaces and full-width heading strips share the existing
Features/Maintenance CSS owner. Local layout rules retain its geometry;
narrow headings grow with their contextual help targets.
The telemetry model returns optional verified public-path metadata alongside
photo rankings. The controller builds public photo/gallery destinations with
the existing URL owners; views only render prepared links. Ordinary public
authorization remains in those destination routes. Daily overview charts reuse
the existing hourly/session trend queries, adding image-only byte sums without
changing export media-byte totals. The server renders SVG bars, date tooltips
and a native daily table; charts need no new browser library or request.
Ranking preview buttons reuse `setupAdminGalleryImages()` and its single
document overlay; the existing global boot already initializes that owner.
The controller supplies a bounded ordinary public-thumbnail URL, retaining
media authorization and thumbnail-serving policy. No thumbnail is loaded by
merely rendering the ranking table.

### Public request entry

Root-level `index.php` delegates to `public/index.php`, and `public/index.php`
loads the application bootstrap.

Typical request flow:

```text
browser request
  -> index.php or public/index.php
  -> app/early_runtime.php
  -> app/bootstrap.php
  -> cms_run()
  -> Gallery\Core\Kernel
  -> Request -> Router -> RouteRegistry
  -> ModuleLoader loads the route's reviewed module plan
  -> canonical route entry in app/bootstrap/dispatch.php
  -> controller function
  -> service functions
  -> view helpers or JSON/file response
```

`app/early_runtime.php` is intentionally dependency-free and executes before the
normal bootstrap. It installs bounded uncaught/fatal error semantics and checks
the updater activation marker. While active files are being published, ordinary
new requests fail closed with a private, non-cacheable `503`; authenticated
updater recovery/status requests remain available. Once PHP can no longer change
committed headers or streamed bytes, the handler does not append an HTML error
body. Production must disable `display_errors`, because host-level warning/fatal
display can occur before application error formatting.

### Installer and recovery entry points

Root-level operational files:

| File | Purpose |
| --- | --- |
| `install.php` | Browser installer before `config.php` exists. |
| `setup-gallery.php` | Setup helper for initial deployment. |
| `reset.php` | Emergency recovery endpoint. |
| `config.example.php` | Example config used by tooling and first setup. |
| `config.php` | Local generated config, not expected in deploy ZIPs unless intentionally bundled. |

### Internal and command-line execution boundaries

True command-line entrypoints use `scripts/cli_guard.php` before bootstrap or
mutation. Direct HTTP invocation receives an empty 404; includeable tooling
keeps
its separate direct-entry boundary. Internal trees carry their own Apache 2.4
authorization denial with the Apache 2.2 access-control fallback, independent of
`mod_rewrite`. Public front controllers and query-string routing remain
available.
The updater owns the exact server-policy paths, including guards in writable
storage, without acquiring ownership of adjacent data. See
[HTTP entrypoint inventory](docs/HTTP_ENTRYPOINTS.md) for the supported
boundaries.

## Bootstrap Responsibilities

`app/bootstrap.php` is the compatibility bootstrap for the ordinary public
request. It loads the small `Gallery\Core` runtime and the shared request,
security, configuration, session, maintenance, and dispatch boundaries.
`cms_run()` delegates to the request-local `Kernel`, which preserves the
established request lifecycle while loading only the logical feature modules
needed for the selected route.

The request kernel consists of `Request`, `Router`, `RouteDefinition`,
`RouteRegistry`, `ModuleLoader`, and `Kernel` under `app/runtime/`.
`app/runtime/bridge.php` connects existing procedural helpers and dispatch code
to the kernel; `app/runtime/autoload.php` provides zero-install class loading.
The canonical route table and its security preflights remain in
`app/bootstrap/dispatch.php`. Existing procedural controller functions remain
the handlers, so the kernel changes loading and lifecycle ownership without
requiring a controller rewrite.

`app/runtime/modules.php` is a checked-in reviewed loading plan. Development
tooling compiles it from `scripts/runtime_dependencies.php` and
`scripts/runtime_module_roots.php`; `scripts/runtime_dynamic_dependencies.php`
records reviewed dynamic-call targets. Compilation detects new or stale
unreviewed dynamic callback/class-site signatures and requires explicit targets
for those sites. Ordinary dynamic method calls are covered through their
reviewed class closures. Production requests read the generated map; they do not
scan source files, compile dependency graphs, or fall back to loading every
controller, service, model, view, migration, and integrity module. PHP 8.1
remains sufficient and production installation requires no Composer or Node
build. Public requests never load the umbrella files. `app/bootstrap_full.php`
is an explicit convenience for CLI/test consumers that need the complete
procedural API; existing consumers may continue to include individual
compatibility umbrellas directly.

Early Admin Test Run instrumentation in
`app/diagnostics/admin_test_run_early.php` belongs to the public front
controller, which includes and initializes it before bootstrap. Selective domain
plans exclude this optional transport owner; direct bootstrap consumers retain
the existing guarded hook behavior. ModuleLoader records the actual
`runtime_module.<id>` include phases when early instrumentation is active.

The same opt-in trace separates `runtime_loader.metadata`, `.validate`, `.plan`,
`.execute` and `.include`. Execute contains includes and completion accounting;
subtracting include time estimates accounting/diagnostic overhead, not OS I/O.
Ordinary requests do not create a trace or write measurement files.
The dynamic-site registry reviews the private observer's exact `$operation()`
expression. Only lexical constructor/load closures invoke existing loader
methods; no request input selects a callable and no module root is added.

Every composed loader still validates the complete immutable plan, including
unselected nodes, before feature loading. Canonical order is checked by adjacent
layer/path comparisons rather than sorting a copy. One `load()` preflight checks
each selected physical path once even when several selected modules reference
it; its successful-check set is discarded before the next call. Missing files
and escaped real paths still fail before any file in that closure executes.
Completion counts and a dependency-first prefix replace repeated file-list
rescans after each include. Empty repeat loads return before scanning the global
file order. Successful/partial completion history and include-local scope stay
unchanged, and `require_once` remains the execution guard.

No validation result is shared across requests or persisted. Updates and
concurrent requests therefore need no cache key, shared writer, lock or expiry;
each request reads its shipped plan and performs full validation. Existing
updater activation gates still protect partial deployments. OPcache remains an
optional hosting optimization, independently owned by the server configuration;
its timestamp/reset policy must keep deployed PHP, including the plan, current.
The diagnostic comparison and its limits are described in
[TESTING.md](TESTING.md#module-loader-phase-measurement).

The generated schema-2 plan represents reviewed shared ownership with explicit
module `depends` relationships. A single canonical `file_order` preserves the
established layer/path include order across the transitive union, so extracting
a dependency cannot move a service ahead of a required model. The compiler
compares every compositional closure with its original complete closure before
emitting the plan; isolated module children verify ordered loading, handler
availability and absence of include-time response/session effects. Hand-built
CLI/test module definitions retain the loader's dependency-first compatibility
mode. Development-only plan comparison keeps graph validity and route ownership
hard, reports dependency fan-out and included-file counts for review, and
enforces declared absolute memory limits. Wall time remains observational.

Automatic-update request eligibility lives in
`app/services/updates_request.php`. Its active-job lookup uses
`updates_job_lookup.php` before method, preference and timer gates. This
eligibility path loads the `updater-work` module only for active or due work.
Updater administration routes may also load their owned implementation. The
legacy `updates_jobs.php` entrypoint requires the same lookup owner for
compatibility.

The bootstrap and request kernel retain this order:

1. Bootstrap defines application constants and loads core primitives, the class
   autoloader, and procedural transport boundaries.
2. `cms_run()` obtains the request-local kernel and calls `Kernel::run()`.
3. The kernel loads database observers and opted-in diagnostics, checks
   configuration, loads mandatory request policy, and starts the Admin session.
4. The existing query/pretty-URL parser creates a `Request` snapshot. Ambiguous
   numeric gallery paths explicitly load the path-lookup module before querying.
5. The registry selects route metadata before feature controller loading.
   Request initialization retains schema observation, SEO policy, translation,
   Viewer identity restoration, and security headers; read-only media then
   releases its session lock.
6. Update and maintenance triggers retain their eligibility and active-job
   ordering. Eligible updater work and scheduled shutdown work load their
   declared execution modules through the same kernel.
7. Dispatch retains crawler headers, capability checks, and public
   visibility/access/NSFW preflight before the controller can act.
8. The module loader validates and loads the selected domain plan, verifies the
   procedural handler, and dispatches it. Existing controllers keep
   HTML/JSON/file response ownership.

Shared request-infrastructure files loaded before route selection:

```text
app/runtime/autoload.php
app/runtime/bridge.php
app/bootstrap/configuration.php
app/helpers.php
app/database.php
app/security.php
app/bootstrap/routing.php
app/bootstrap/session.php
app/bootstrap/request.php
app/bootstrap/maintenance.php
app/bootstrap/dispatch.php
```

The full procedural umbrellas (`models.php`, `services.php`, `views.php`,
`controllers.php`, `migrations.php`, and `integrity.php`) are not loaded by
public requests. `app/bootstrap_full.php` is the explicit convenience for
consumers that need them together; existing CLI/test consumers that include
individual compatibility umbrellas remain supported. Feature modules are loaded
on demand by `ModuleLoader` for web routes.


## Localization Model

### Multilingual gallery and photo content

Interface catalogs and user-authored content localization are separate systems.
`app/services/translations.php` remains the authority for maintained languages
(`en`, `cs`, `de`, `sv`) and viewer preference.
`app/services/content_localization.php` uses only that set for optional
gallery/image title and description overlays.

The base `galleries.title`, `galleries.description`, `images.title`, and
`images.description` fields remain source content for compatibility. Nullable
`content_language` columns classify that source without assuming English.
`gallery_translations` and `image_translations` store one optional row per
owner/language. Gallery resolution is field-independent, so a translated title
can use a source-description fallback. An existing photo translation is one
caption variant: its blank fields remain blank rather than mixing languages; an
absent photo translation uses source content.

Public controllers localize only after access, visibility, NSFW, and pagination
policy selects safe rows. Batch loading prevents per-card queries. Translations
never affect slugs, paths, ordering, filenames, access policy, or media
authorization. Admin forms keep source fields visible and put other maintained
languages behind a disclosure. Configured OpenAI assistance inserts review-only
drafts and never auto-saves.

`content_localize_entities()` and `content_localize_entity()` default to the
same `translation_active_language()` contract as `t()`. Explicit language
arguments remain available for prepared language-specific jobs. Repeated
overlays resolve from preserved `source_title` / `source_description`. Home
cards, physical subgalleries, breadcrumbs (including ancestors), favorite
navigation, the Admin gallery workspace and editor heading, Picture Game, and
GPS map markers consume that shared contract. Map cache fingerprints include the
language and verified localization availability. Virtual Smart Gallery
definitions have no translation storage and never borrow translations from an
unrelated physical gallery with the same numeric ID; their physical provenance
and photos retain localization. The scope audit and intentional source-oriented
contexts are documented in `docs/ISSUE_93_LOCALIZATION.md`.

`app/services/translations.php` owns language normalization, pack discovery,
request bootstrap, Admin/public language persistence, JSON editing support, key
fallback, interpolation, and missing-key diagnostics.

English (`en`) is the canonical source, configured default, and runtime
fallback. English, Czech (`cs`), German (`de`), and Swedish (`sv`) are the
maintained selectable languages and their JSON catalogs are kept key-for-key
complete. Other `app/lang` JSON skeletons may remain in the repository for
future work, but pack discovery does not grant selectability. The
selectable-language allowlist is intentionally limited to `en`, `cs`, `de`, and
`sv`; missing keys still resolve from English defensively.

The two UI language contexts are intentionally separate. Admin routes resolve
`translation_admin_language()` from the Admin session and Admin language cookie.
Public routes resolve the saved `public_language` application setting. The
default-enabled `public_language_selector_enabled` setting determines whether
visitors may override that site-wide default, while
`public_language_selector_languages` stores the ordered maintained-language
subset offered to viewers. Missing settings preserve the historical behavior:
the feature and all four maintained languages are enabled. At least one viewer
language is required on write; malformed or empty persisted subsets defensively
fall back to all maintained languages.

When the viewer feature is enabled, a permitted `?lang=<code>` request override
is remembered in that viewer's public-language browser cookie. It is a
browser-local viewer preference, not an account field or site-wide language
mutation; the request session mirrors the cookie only while serving that viewer.
The shared public header renders the configured no-JavaScript language choices
and stable presentation metadata. Its locally bundled SVG flags under
`public/assets/flags/` are decorative visual cues; native language names remain
the accessible labels. Same-page links preserve route query state while
replacing only `lang`. `?lang=default` clears both public persistence layers
before returning to the site-wide default. When the feature is disabled, the
switcher is omitted, query/cookie/session viewer overrides are ignored, and
public requests use `public_language`. The cacheable `browser_i18n` asset also
carries `lang`, but bootstrap explicitly treats that as an asset cache key
rather than a viewer preference mutation. `translation_bootstrap_request()`
records the request context and `translation_active_language()` selects the
appropriate language without coupling Admin and public preferences.

The maintained catalog format is `app/lang/<code>.json`.
`translation_load_language()` prefers JSON and loads a legacy PHP dictionary
only when the JSON file is absent. The `en.php`, `cs.php`, `de.php`, and
`sv.php` dictionaries therefore exist only for compatibility and are not the
canonical catalogs. Ordinary `t()` lookups use bounded cached chunks through
the translation service itself; the maintained one-member-per-line
format is read incrementally using native JSON value decoding. Editable valid
JSON with other formatting retains the native full-decoder path. Invalid JSON
still yields an empty catalog. `translation_load_language()` materializes the
complete dictionary only for explicit bulk consumers such as browser assets.
The same cache-version invalidation applies to both lookup paths. Public pack
discovery counts distinct chunk keys directly and reads its language name from
the chunks, avoiding a transient flat dictionary for every detected language.
Metadata-only discovery releases otherwise unused language dictionaries; active
and fallback lookups retain only their own requested packs in the cache.

### Translation compatibility

The bundled Czech, English, German and Swedish JSON files are the authored
catalogs. Run `php scripts/generate_translation_fallbacks.php` and commit
generated PHP dictionaries with their JSON sources. The generator preserves
historical membership from `scripts/translation_fallback_keys.txt`. The shipped
PHP dictionaries support installations temporarily missing JSON and older direct
readers. The translation service must continue loading PHP-only custom packs
when their JSON catalog is absent. Candidate preparation verifies the checked-in arrays before deriving
the production inventory and integrity manifest.

Server-side `t()` lookup order is the active JSON/PHP pack, the configured
default pack, the supplied fallback, then the key itself. Browser catalogs
overlay the active pack on the configured default. The existing mounted Admin
JSON catalog uses English as its fallback. Placeholder interpolation uses
stable `{name}` tokens, whose names must match across the maintained packs.

Public controllers register browser message groups as they prepare controls.
The shared footer emits a single catalog URL for that document. Public visitor
groups cover Lightbox, maps, downloads, Viewer favourites, music and Visit
Progress. Authenticated inline Admin tools on a public document receive their
authorized browser message families through `admin_browser_i18n`. Standalone
Admin documents and mounted panels use their existing authorized catalogs.
During file updates, unscoped URLs still provide the previous message sets.
Ordinary document labels, accessible names and native form actions remain in
the server-rendered markup.

The Theme > Language page intersects detected packs with
`translation_supported_languages()` before building the `cms_language`,
`public_language`, and pack-editor selectors. This prevents dormant future packs
from becoming selectable just because a file exists.
`app/views/admin_language_settings.php` owns the reusable viewer-selector panel
rendered beside those choices and again in Settings > General. Both surfaces use
the same translation-service normalization and persistence. Viewer-language
filtering never removes a maintained catalog from Admin selection, the
site-default selector, pack editing, or diagnostics. The page reports coverage
relative to English. JSON pack edit/import/export stays on that specialized page
for the four supported languages. Missing-key diagnostics are collected for
authenticated administrators and can be cleared from the same UI.

Selector appearance is stored as one normalized
`public_language_selector_design` JSON setting. `app/services/translations.php`
owns the five complete preset defaults, numeric bounds, enum/color validation
(including the explicit `transparent` color value), backward-compatible
fallback, CSS-property serialization, and persistence. Global display choices
and per-preset overrides coexist in that model so resetting one preset cannot
mutate another. Settings > General submits a marked basic subset which the
registry merges into the current normalized design, preserving detailed
overrides; Theme > Language owns the compact complete editor. The Admin preview
reads the canonical defaults embedded by the reusable PHP panel; delegated
browser handlers update production-shaped markup and perform unsaved
all/preset/field resets. Both public renderers consume the same normalized
model, and malformed state falls back to Classic with flags and codes visible.

## Routing Model

Routing keeps its established route inventory and transport rules.
`cms_route_from_request()` normalizes query-string or pretty-path input, the
`Router` resolves the resulting page through `RouteRegistry`, and the existing
route entry in `app/bootstrap/dispatch.php` retains authorization and preflight
ownership. The kernel loads the route's logical module plan and invokes the
existing procedural controller function.

Two routing styles are supported.

### Query-string routing

Always supported:

```text
/index.php?page=gallery&slug=example-gallery
/index.php?page=admin_edit_gallery&id=123
/index.php?page=thumb&id=456&size=640
```

### Pretty URL routing

Supported when Apache rewrite rules are enabled:

```text
/gallery/example-gallery/
/tag/travel/
/download/example-gallery.zip
```

Pretty URL generation is controlled by URL rewrite settings in
`app/services/app_settings.php` and admin UI code in
`app/controllers/admin_dashboard.php`.

## Main Route Groups

The definitive route table and request dispatch live in
`app/bootstrap/dispatch.php`, with path interpretation in
`app/bootstrap/routing.php`. `cms_run()` remains the stable public compatibility
entrypoint and delegates to `Gallery\Core\Kernel`. Important route groups are
listed here for orientation.

### Public gallery routes

Use the [live dispatcher](app/bootstrap/dispatch.php) rather than a parallel
handler list. It owns home/gallery/tag, public search, lightbox/map metadata and
voting/game routes. EXIF GPS output uses the enabled global default and nullable
gallery overrides. See [public search](#public-search), [lightbox](#lightbox-browsing-mode-model)
and [GPS policy](#exifgps-public-display-policy).

### Media and asset routes

The dispatcher retains media/thumbnail policy and the legacy public aliases,
cover/branding/theme assets, favicon, generated CSS, robots and sitemap.
Serve original media only through [authorized entrypoints](docs/HTTP_ENTRYPOINTS.md#public-static-content-and-url-behavior);
[generated public URLs](docs/SEO_PUBLIC_URL_CONTRACTS.md) govern crawler output.

### Access and download routes

Normal password forms and share-token routes retain their own [access policy](#gallery-access-model).
[Download capabilities](#public-download-capabilities) own gallery/all archives
and the transient Picture manager selection ZIP fallback when native share is unavailable.

### Admin routes

Start from the [task-routing table](CODEMAP.md#task-routing) and the [dispatcher](app/bootstrap/dispatch.php).
The controller selection and guards cover authentication/reset/Google linking,
Account, Theme, discovered/edited galleries, bulk and hierarchy changes,
classic/browser-prepared upload and thumbnail rebuild, image/tag operations,
diagnostics/logs/telemetry, updater and browser migrations. Preserve Admin
auth/CSRF. Use [date-range ownership](#gallery-date-ranges-and-exif-suggestions),
[browser ZIP boundaries](#browser-prepared-upload-path) and [maintenance](#maintenance-center-orchestration)
when changing those workflows. EXIF/GPS settings save the global default and
may reset per-gallery overrides explicitly.

### Centralized Admin Settings ownership

`admin_settings_registry.php` discovers global ownership in stable
`general`, `appearance`, `content`, `media`, `uploads`, `privacy` and `advanced`
sections. [Settings inventory](docs/ADMIN_SETTINGS_INVENTORY.md#compact-settings-workspace)
owns source/default resolution, validation/sensitivity, readiness and specialist
links. Discovery includes features and specialist controls without copying
editable cards. Domain setters retain persistence; central writes use Admin/CSRF
and registry-whitelisted editable IDs through `admin_settings_save_editable_value()`.
Unknown IDs, specialist IDs and generic submitted `app_settings` keys refuse.

`admin_settings_registry_projection()` resolves the selected POST section and
refreshes it after saving, including current/default/inherited values. General
owns Website address; its legacy POST accepts only that group. Resolve feature
availability before mutation. Read old Website address, Admin language and
legacy uploads-menu preferences only for their owned comparisons. Browser
upload settings validate the complete tuning with defaults from their owner.
Keep language/cookie state, sidebar refresh and last-write address handoff in
order. JSON validation returns field errors without preparing a page; native
success redirects to section/new address. Full hub/search, server validation and
Setup Wizard can use the full registry. Secret state is status-only in HTML/logs.

Complex Theme, pipelines, retention, credentials, raw CSS, branding, language
packs, API keys, repair/migrations and destructive maintenance remain with their
specialists. Tag-page columns/rows inherit global pagination; description layout
inherits Theme card layout. Hero-tag choices and per-gallery description,
lightbox and GPS overrides stay independent.

`admin_settings_url()`/`admin_settings_section_id()` retain both stable
`section=<id>` and `#settings-<id>`. Href-mode tabs update the complete browser
URL; original tabs stay hash-only and normal links keep no-JS navigation.
Central Settings adds no migration and optional schema gates only its owners.

The [Setup Wizard](docs/ADMIN_SETTINGS_INVENTORY.md#setup-wizard-presentation-and-staged-apply)
uses the same registry, an Admin-bound staged draft, skips and final approval.
Intermediate steps do not persist. Only approved final values pass canonical
setters; skipped values remain unchanged. Theme preview shares the existing
owner. Centrally editable and explicitly supported Theme scalars are in scope;
credentials, asset uploads, filesystem relocation and maintenance stay out of
draft. Public base URL and physical gallery root remain distinct.

### Integration and automation routes

The [gallery-key API reference](docs/API.MD) owns external upload/token setup,
API manager delegation, gallery migration manifests/packages/status/resume and
completion. The dispatcher is the route authority for Admin OpenAI text/image
assistance, SimBrief description generation and local navigation lookup/refresh.
Use [AI](#ai-metadata-and-openai-text-assist), [aviation](#simbrief-and-flight-maps)
and [migration](#gallery-migration-and-api-transfer) for ownership and gates.

## Directory Layout

```text
.
  index.php
  public/
    index.php
    assets/
      styles.css
      gallery.js
      telemetry.js
      usage.js
      custom.css
  app/
    bootstrap.php
    database.php
    migrations.php
    security.php
    helpers.php
    views.php
    services.php
    controllers.php
    integrity.php
    lang/
    models.php
    models/
    views/
    services/
    controllers/
  database/
    migrations/
  galleries/
  cache/
  custom_css/
  data/
    navdata/
  scripts/
  tests/
  winapp/
```

## Model Layer

Models are loaded through `app/models.php` before service-layer orchestration.
The model layer is intentionally small and is introduced incrementally when an
existing subsystem is materially refactored.

Model conventions:

1. Models own PDO/SQL query construction and return raw rows or bounded
   data-access records.
2. Models may depend on `Gallery\Core` database/helpers but must not depend
   upward on controllers or views.
3. Models do not read `$_GET`, `$_POST`, session/UI state, or render HTML.
4. Services remain responsible for domain policy, capability/schema decisions,
   localization, relevance/ranking, URLs, and user-facing result models.
5. A model module may be split into a sibling part directory using the same
   entry-point rule as split services.

Current model modules:

| File | Main responsibility |
| --- | --- |
| `app/models/public_search.php` | Legacy/no-phase compatibility search SQL and schema-sensitive joined row retrieval. |
| `app/models/public_search_progressive.php` | Primary/media public-search candidate and bounded hydration SQL. |
| `app/models/public_search_progressive/deferred.php` | Descriptive/deep gallery, translation, tag-description, and AI candidate SQL. |
| `app/models/tags.php` | Canonical tag lookup, typed tag persistence, and targeted transactional photo-tag assignment updates. |

## Controller Layer

Controllers are loaded through `app/controllers.php`. The loader preserves the
legacy include contract while allowing the actual controllers to live in focused
files.

Controller conventions:

1. Public route handlers use `cms_*` function names.
2. Admin handlers validate authentication and CSRF before mutating state.
3. JSON endpoints should use small response helpers and return a stable
   `success` or `error` shape.
4. File-serving controllers must call the access-checking service layer before
   streaming originals or thumbnails.
5. Rendering-heavy admin controllers often delegate form fragments to helper
   functions in the same controller or `app/views/`.

Important controller files:

| File | Main responsibility |
| --- | --- |
| `app/controllers/public_gallery.php` | Public home/gallery rendering, breadcrumbs, gallery cards, and admin preview controls. |
| `app/controllers/public_search.php` | Public-search JSON request validation, context resolution, and service dispatch. |
| `app/controllers/admin_search_diagnostics.php` | Admin-only progressive-search benchmark/report workflow with session-owned JSON export. |
| `app/controllers/public_media.php` | Original media, thumbnail, sitemap, robots and gallery asset streaming. |
| `app/controllers/gallery_lightbox.php` | JSON lightbox payloads. |
| `app/controllers/exif.php` | Map data endpoint. |
| `app/controllers/public_tags.php` | Public tag pages and tag list rendering. |
| `app/controllers/admin_auth.php` | Login, logout, password reset, Google login start/callback and account management. |
| `app/controllers/admin_dashboard.php` | Dashboard, dev mode, migrations, rewrite/public search settings, EXIF/GPS defaults, gallery date suggestion entry point and navdata maintenance card. |
| `app/controllers/admin_theme.php` | Theme and branding settings form. |
| `app/controllers/admin_galleries*.php` | Gallery discovery, creation, edit, reorder, bulk actions and scan actions. |
| `app/controllers/admin_gallery_dates.php` | EXIF-derived gallery date-range suggestion review and apply workflow. |
| `app/controllers/admin_images*.php` | Bulk image operations and reorder actions. |
| `app/controllers/admin_public_inline.php` | Inline public-page editing for logged-in admins. |
| `app/controllers/admin_uploads.php` | Upload UI, standard server-side upload processing, dedicated upload settings page orchestration and browser-prepared ZIP batch endpoint. |
| `app/controllers/admin_thumbnails.php` | Thumbnail creation, deletion, maintenance and notices. |
| `app/controllers/site_maintenance.php` | Token-protected web cron endpoint and Admin settings for resumable scheduled maintenance. |
| `app/controllers/admin_tags.php` | Admin tag management. |
| `app/controllers/admin_logs.php` | Audit log list, filters, updates and exports. |
| `app/controllers/admin_telemetry.php` | Telemetry dashboard, settings, exports and maintenance. |
| `app/controllers/gallery_migration.php` | Pull/push gallery migration API and admin UI. |
| `app/controllers/upload_automation.php` | Token-authenticated upload automation and AI worker API. |
| `app/controllers/navigation_data.php` | Navigation data account, lookup and maintenance endpoints. |
| `app/controllers/admin_openai_text_assist.php` | OpenAI text generation and bulk image description endpoint. |
| `app/controllers/admin_simbrief.php` | SimBrief OFP and gallery description endpoint. |

## Service Layer

Use the [task map](CODEMAP.md#task-routing) for service and verification owners.
`app/services.php` provides the legacy ordered umbrella; production follows the
reviewed runtime graph. Services own policy and orchestration. Models own SQL
and storage; route controllers and views retain their own boundaries.

Gallery/media lookup and mutation, paths, grid, dates and display are separate
owners. Settings/Theme/translations, gallery assets, uploads/image derivatives,
thumbnails, access, tags, maps, AI, telemetry/privacy/rollups and Admin/update
operations use their existing domain entries under `app/services/`. Search
uses `public_search.php`, `public_search_progressive.php`, its deferred part
and diagnostic service; `app/models/public_search*` owns SQL, profiling,
EXPLAIN and index/table inspection.

Per-gallery `newest_uploads_first` defaults OFF. Enabled changed scans save
all direct photo order, including private rows, by local registration timestamp
and descending ID. Browser ZIP retains that order. The Images editor can apply
it once under the same writer lease and authenticated reorder route. Reuse its
contained `http-not-found` closure without duplicating files. Manual order lasts
until a later changed scan. Missing schema keeps historical order; preference
writes require the column. EXIF and filesystem times do not govern order;
re-imported new rows acquire new registration timestamps.

### Split Modules

When a model, service, or controller module grows past comfortable reading
length, split it into part files inside a sibling directory named after the
module, and keep the original file as the module entry point holding the module
docblock, shared constants, shared types, and an ordered `require_once` list. Do
not register part files in a top-level layer loader and do not require a part
file from outside its own module, so the historical include contract and load
order stay intact. A part file lives one directory deeper than the entry file,
so re-base every filesystem-relative expression you move into one: the project
root is `dirname(__DIR__, 3)`, and the `dirname(__DIR__, 2)` that was correct in
the entry file silently resolves to `app/` instead. Byte-identical function
bodies do not prove equivalence here, and `php -l` cannot catch it;
`tests/module_split_path_resolution_test.php` enforces the depth and the
resulting storage locations. Widen any path filter that names its own module,
such as backtrace filtering, to cover the whole part directory. Source-level
contract checks must read the whole module: tests use `module_source()` from
`tests/support/module_source.php`, and
`scripts/check_admin_mutation_contracts.php` does the same inside
`contract_file()`.

Discover private parts from the owning entrypoint's ordered `require_once`
list. This is the live include contract; directory enumeration or an old
inventory cannot authorize loading a part. The
[previous part inventory](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/ARCHITECTURE.md#split-modules)
retains historical module split evidence and ownership context.

The gallery edit page was one 984-line function rather than many functions, so
its split also introduced named phases. `controller.php` owns request
orchestration: it authorizes the request, answers the read-only JSON panel
endpoints, resolves capabilities once, hands POST requests to
`post_actions.php`,
and otherwise renders the phases in order. Identity, Access, Display, and Media
render inside one shared editor form opened and closed by `controller.php`;
Images, Organizer, File renamer, and API own their own forms after it. Schema
and
feature readiness is resolved once in `capabilities.php` and passed to every
phase, so a control cannot be hidden in one tab and writable in another.

Rules for split modules:

The Media Renamer retains one domain service owner. Its `media_renamer/preview.php`
part derives summaries and lazy filename pages from a lightweight model
projection without reading the gallery filesystem. On explicit confirmation,
`media_renamer/candidate_plan.php` stores ordered candidate IDs and their
original sequence positions. Each continuation reads the same plan's bounded
chunks. The existing gallery writer lease serializes revision checks and
physical apply. One application-settings row and one gallery naming row provide
indexed revision checks. Confirmed batches advance only their own plan, and
each batch revalidates source identity, live paths and collisions. Staging and
rollback stay with the physical executor.

`media_renamer/reports.php` owns separate, session-bound completed outcomes.
Controllers enforce Admin/CSRF, paging and canonical mutation envelopes. Views
render prepared summaries and rows. The existing module closure includes all
three parts. Hosted preparation owns its generated inventory and file hashes.
The shared 15-image batch limit belongs to the passive Core policy owner so
isolated controller declarations can load it without a full service bootstrap.

Every part declares `strict_types`, module namespace and its own imports.
Keep shared types/constants in the entrypoint before dependent parts.
Project-root path users carry a depth note in their docblock. The earlier
path-resolution, whole-module filter and source-harness contract applies.

## View Layer

`app/views.php` loads shared rendering helpers and view modules. The application
does not use a template engine. HTML is emitted by PHP functions.

Important view files:

| File | Purpose |
| --- | --- |
| `app/views/layout.php` | Page layout, shared chrome, and favorite shortcut rendering. |
| `app/views/admin_chrome.php` | Admin navigation and shared admin page shell. |
| `app/views/admin_dashboard.php` | Dashboard page composition, top-level Admin tabs, and gallery table rendering. |
| `app/views/admin_dashboard_sections.php` | Reusable dashboard overview and grouped maintenance subtab sections. |

The main Admin dashboard keeps its initial request bounded: Overview and
Galleries load their own read models. Maintenance groups live only under
Maintenance Center > System tools, whose controller explicitly loads the
existing dashboard owner before preparing its maintenance-only model. Saved
Overview maintenance query links redirect there. The authenticated legacy
`admin_dashboard_maintenance` endpoint remains for already-open older clients;
new Overview markup does not offer a second maintenance tab or placeholder.
| `app/views/admin_gallery_forms.php` | Gallery admin form sections. |
| `app/views/gallery_descriptions.php` | Gallery description rendering helpers. |
| `app/views/navigation_data.php` | Navigation data admin rendering. |
| `app/views/simbrief_descriptions.php` | SimBrief UI helpers. |
| `app/views/seo.php` | SEO-related rendering helpers. |

## Database Layer

[The database support matrix](docs/DATABASE_SUPPORT.md) defines maintained
representative series separately from legacy, unsupported and unqualified
versions. Required CI directly exercises MySQL 8.4, MariaDB 10.11 and MariaDB
11.4; the PHP 8.1 source floor does not imply database qualification. The owned
disposable engine fixture checks JSON operations and rejection, vote
constraints,
InnoDB/utf8mb4 metadata and advisory-lock exclusion alongside the existing
migration, HTTP and row-lock workflow tests. These checks do not add
engine-version
branches to production code or change the schema.

`app/database.php` exposes a single function:

```php
function db(): PDO
```

The PDO instance is cached per request. It uses configuration from
`cms_config()['database']` and enables:

```php
PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
```

Use `db()` everywhere. Do not instantiate separate PDO connections in feature
code.

Optional schema checks live in `app/services/database_helpers.php`:

```php
db_table_exists(string $table): bool
db_column_exists(string $table, string $column): bool
```

Those helpers are used by compatibility-sensitive services and older installs
that may not yet have all migrations.

### Schema readiness inspection reliability

[Schema policy](docs/AGENT_SCHEMA_POLICY.md#schema-inspection-reliability-guidelines)
owns risk boundaries: security/access, destructive/ingestion mutations and
optional presentation/reporting. Legacy boolean helpers are unsuitable where
absence and inspection failure change policy. Confirmed absence permits only
documented compatibility or migration guidance. Unknown security and destructive
state stops safely; optional reads may omit only when access and writes remain
protected. Preserve partial diagnostic results and distinguish pending migration
from inspection outage.

`schema_inspection.php` validates identifiers and binds queries against
`information_schema.TABLES`, `COLUMNS` and `STATISTICS`. Cache structured
observations, column-definition tokens and nullability per request. Preserve
individual requirements and aggregate `unknown > missing > available`.
`schema_inspection_query_definition()` owns SQL and bound database scope;
focused tests cover query definition, registration order, cache identity/reset,
predicate exclusivity and redaction. Failures contain only safe SQLSTATE or
`inspection_failed`, never exception messages.

NSFW Guard needs `galleries.nsfw_enabled` and `images.nsfw_enabled`. Complete
schema retains inherited gallery/image policy. Confirmed pre-feature schema
uses legacy behavior; unknown refuses protected gallery, media, thumbnail,
lightbox, map and metadata output before handler work. Explicit NSFW form/bulk
writes need verified schema.

The dispatcher catches `PublicSchemaPolicyUnavailableException` and delegates
to [the public schema response policy](docs/AGENT_SCHEMA_POLICY.md#schema-inspection-reliability-guidelines).
Carry only capability, state and stable code. Minimal translated HTML, JSON or
plain text according to route uses 503/no-store/retry/noindex without normal
layouts. Keep optional safe request correlation and best-effort Admin events:
`security.nsfw_schema_inspection_unavailable` for NSFW or
`security.public_schema_inspection_unavailable` for other capabilities.
Log normalized route/representation and `unknown/inspection_failed` or
`missing/partial_schema` as appropriate; never leak SQL, exceptions or secrets.
Log storage failure cannot replace or delay refusal.

`admin_schema_health_model()` supplies state, validated object identities, safe
suggested-check keys and request IDs for unknown. Keep the NSFW compatibility
wrapper. `admin_security_schema_health_statuses()` feeds both deferred System
Health and `admin_diagnostics`. Missing/unknown adds Action badges to Maintenance
and System Health. Unknown exposes only safe connection, database and permission
guidance and request reference in visible/copyable output. Disabled is distinct
and requires a real opt-out; NSFW has none.

### NSFW pilot validation before wider conversion

Object results expose `state`, `object_type`, `table`, `object`, `error_code`,
`diagnostic`; aggregates expose `state`, `feature`, `requirements`. Use the
`schema_inspection_is_*()` predicates except the Admin normalizer's bounded
diagnostic transformation. Two first-use column queries cover NSFW; all
subsequent checks in that request share those results. See [migration invalidation](docs/AGENT_SCHEMA_POLICY.md#migration-cache-invalidation)
and [immutable pilot history](https://github.com/klusik/PHP_gallery/blob/5cba6f71b21b66b62e0508002e09c2ff7f3dea6a/ARCHITECTURE.md#nsfw-pilot-validation-before-wider-conversion).

### Phase 9 security and authentication capability conversion

Apply three-state observation at authorization boundaries only; retain legacy
boolean helpers in compatible use. See [security rules](docs/AGENT_SCHEMA_POLICY.md#gallery-access-and-administrator-authentication).

| Capability | Structured status | Required schema | Missing policy | Unknown policy |
|---|---|---|---|---|
| Gallery access | `gallery_access_schema_status()` | `galleries.access_mode`, `access_listing`, `access_password_hash`, `access_token_hash`, `access_token_expires_at` | Legacy compatibility only when all five are confirmed absent | Fail closed before public output or access mutation |
| Gallery visibility | `gallery_visibility_schema_status()` | `galleries.visibility` plus verified `unpublished` enum support | Historical `draft` storage mapping | Refuse public policy/storage guess |
| Gallery share token | `gallery_access_share_token_schema_status()` | `galleries.access_share_token` | Generation/use unavailable; core hash revocation remains possible | Generation/use unavailable; core hash revocation remains possible |
| Persistent login | `auth_persistent_login_schema_status()` | `admin_remember_tokens` | Keep ordinary PHP-session login; no durable token | Refuse token issue/use, clear/refuse browser token safely |
| Admin email | `auth_user_email_schema_status()` | `users.email` | Preserve username-only login and account compatibility | Do not reinterpret as absent; recovery-email operations unavailable |
| Password reset | `auth_password_reset_schema_status()` | `password_reset_tokens` and `users.email` | Require migration before reset issue/consume | Refuse reset workflow as operationally unavailable |
| External identity | `google_auth_schema_status()` | `user_google_accounts` | Explicit migration/unavailable state | Refuse linked-account lookup, login, link, and disconnect |

#### Gallery access and visibility rules

`gallery_access_schema_is_confirmed_legacy()` requires all core access columns
confirmed absent. Partial schema fails closed rather than discarding stored
access restrictions. Only a successful definition check proving absent
`unpublished` support permits historical `draft`; unknown chooses neither.

Dispatcher visibility/access/NSFW preflights precede gallery/home/tag/share,
media/thumbnail, lightbox/map/search metadata, sitemap, branding/cover,
voting/game and download output. Sitemap/listing, favourites and sidecars
assert capability when choosing current/legacy shape. Keep
`cms_public_schema_unavailable()` and `public_schema_log_unavailable()` as the
shared response/log owners with the protections above.

#### Authentication rules

Confirmed missing `admin_remember_tokens` disables durable login only. Password
or Google authentication may establish the normal PHP session. Unknown refuses
persistent token issue/use. A syntactically valid restore cookie stays for a
later bounded probe but grants no identity. Clear verified invalid credentials
under ordinary token rules.
Handle bounded schema exceptions without discarding successful session login.

Old schemas keep username/password login. Use email only with verified
`users.email`; password reset requires both email and verified reset-token
storage. Unknown returns an operational error, never an invalid-credential or
invalid-token result. Google configuration and identity-link readiness are
separate. Use `google_auth_schema_operation_available()` for link operations;
password login stays independent. Callback logs carry only bounded operation
and exception category, never provider errors, secrets or raw DB exceptions.

#### Share-token revocation exception

Issue/use requires verified storage. Clear the validating hash once core access
columns including expiry are verified, even if encrypted display-token storage
is missing/unknown. Clear optional display bytes only when their column is
available. Revocation invalidates all external copies.

#### System Health and diagnostics

Use the shared bounded model described above. Report disabled persistent login
or Google integration only with genuine opt-out. Keep the same capabilities in
the visible and copyable reports. Regression covers current/legacy/partial/
unknown state, actual dispatcher short-circuit and response shapes, redaction,
auth compatibility, request-cache reuse and the complete health registry.

### Phase 10 destructive and ingestion mutation policy

`mutation_schema_policy.php` composes structured inspection, applies the
[mutation contract](docs/AGENT_SCHEMA_POLICY.md#destructive-and-ingestion-workflows)
and raises `MutationSchemaUnavailableException` before unsafe writes. Available
preserves operation; missing permits only proven compatibility/bootstrap;
unknown refuses or pauses before the first irreversible change.

| Capability | Structured status | Main requirements | Confirmed missing policy | Unknown policy |
|---|---|---|---|---|
| Gallery/image deletion | `gallery_deletion_schema_status()` | Core `galleries` ownership/path columns and `images.id/gallery_id` | Core requirement blocks deletion; optional dependency cleanup may skip only verified absent legacy tables/columns | Refuse before filesystem or row deletion |
| Gallery/image move or copy | `gallery_move_schema_status()` | Gallery/image path hashes, parent/cover ownership and ordering columns | Require current core migration; optional image-tag propagation may skip only verified absence | Refuse before path/file/ownership mutation |
| Duplicate review ledger | `duplicate_photo_ledger_schema_status()` | `duplicate_photo_ledger_pairs` and `duplicate_photo_ledger_galleries` with user/entity/timestamp fields | Show migration-required ledger state, no ledger mutation | Refuse ledger mutation and show temporary schema failure |
| Upload ingestion | `upload_ingestion_schema_status()` | Core gallery target and image registration columns | Require current ingestion schema | Refuse before uploaded source is moved into gallery |
| Upload automation | `upload_automation_schema_status()` | Full `gallery_upload_tokens` issuance/authentication schema | Require migration for issue/auth/use | Refuse issue/auth/use; narrow verified revocation remains independently available |
| Gallery migration | `gallery_migration_schema_status()` | Core target gallery/image identity and path columns | Require core migration; confirmed absent optional metadata is omitted | Pause resumable job before target mutation |
| Mobile WebDAV | `mobile_webdav_schema_status()` | Full `mobile_webdav_upload_tokens` authentication schema | Require migration for create/auth/use | Refuse create/auth/PUT; narrow verified deletion remains independently available |
| Thumbnail metadata mutation | `thumbnail_metadata_mutation_schema_status()` | Core `image_thumbnail_variants` metadata columns | Confirmed absent table preserves documented file-only derivative compatibility | Refuse generation/repair/deletion before derivative file changes |
| Database maintenance | `database_maintenance_mutation_schema_status()` | Inspectability of `schema_migrations` | Confirmed absence may enter the migration/repair bootstrap path | Refuse cleanup/repair planning that would mutate state |
| Update activation | `application_update_activation_schema_status()` | Inspectability of `schema_migrations` | Confirmed absence is allowed because migration bootstrap follows activation | Refuse before active application files are replaced |

#### Preflight ordering and recoverability

Check registration and thumbnail-write schema before moving classic/browser-ZIP
sources into galleries. WebDAV also verifies credential storage before target
PUT. Gallery migration checks before job preparation, target metadata/original/
derivative writes and completion; keep the resumable job on refusal. Thumbnail
generation checks core and optional write columns before creating derivative
directories or files. Deletion or move/copy checks ownership and paths first,
then explicit optional dependencies, before filesystem or DB mutation. Database
maintenance needs conclusive schema before cleanup/repair. An installer may
stage first but runs `application_update_assert_activation_schema_known()`
before `application_update_copy_files()` touches active files.

Refusal retains PHP temp uploads/prepared ZIPs, resumable migration checkpoints,
original gallery files, credentials and staged packages.

#### Optional compatibility dependencies

Use `mutation_schema_optional_table_column_available()`,
`mutation_schema_optional_table_columns_available()` or
`mutation_schema_optional_column_available()` to prove absence before skipping.
An inspection exception becomes unknown and aborts; legacy boolean existence
helpers cannot authorize a skip.

`thumbnail_metadata_preflight_write_schema()` admits file-only derivative
compatibility only for confirmed absence of the complete table. Otherwise
verify optional `derivative_version`, `gallery_id`, `thumbnail_rel_path` and
image source-geometry fields before writes. Omit confirmed-missing columns;
unknown stops the operation.

#### Credential revocation uses a narrower capability

Use complete schema for issue/authentication. Revocation can use the minimum
verified identity and disabling columns: `upload_automation_revocation_schema_status()`
needs token identity, gallery ownership, `active` and `revoked_at`, without
hash/description. `mobile_webdav_revocation_schema_status()` needs the row
`id` for deletion. Unknown required revocation schema still refuses.

#### Mutation diagnostics and System Health

`database.mutation_schema_refused` records validated feature, normalized
missing/unknown, stable operation and validated table/column names. Exclude
SQL/PDO messages, credentials, API/WebDAV secrets, and filesystem, migration or
staging paths. `admin_mutation_schema_health_statuses()` and the shared bounded
model feed the same ten capabilities to Maintenance and Runtime Diagnostics.
Missing/unknown raises Action. Unknown allows safe request correlation and
bounded connectivity/database/metadata-permission checks only.

`tests/mutation_schema_policy_test.php` protects precedence, compatibility,
narrow revoke, cache budget, absence of legacy boolean mutation probes,
health registration, preflight ordering and updater source-package contracts.
Read omission remains distinct from write refusal.

### Phase 11 optional presentation and reporting policy

`presentation_schema_policy.php` composes structured inspection under the
[optional presentation contract](docs/AGENT_SCHEMA_POLICY.md#optional-presentation-and-reporting).
Available operates normally. Missing may omit reads or show migration guidance;
writes need feature readiness except audited no-persistence compatibility.
Unknown may omit a read only when safe for access and privacy, emits bounded
degradation and cannot authorize a write. An incidental optional persistence
step may be skipped only with an independent primary operation. Disabled
reports configured OFF without inspection or feature writes.

Named capabilities cover GPS/EXIF and nullable gallery overrides, flight-route
and local nav/map data, voting and Picture Game, verified lightbox vocabulary,
OpenAI settings and optional image input, AI metadata/jobs, optional SimBrief
route persistence, navigation cache/account/token storage and narrower revoke,
telemetry settings/reporting/rollups and the complete Admin report.
Metadata-organizer capture dates inspect `images.exif_taken_at` without a new
System Health card because they derive from EXIF rather than feature settings.

#### Read degradation versus write authorization

Read helpers (`exif_gps_schema_ready()`, `flight_map_schema_ready()`,
`gallery_lightbox_browsing_mode_schema_ready()`, navigation-cache and AI
presentation) use `presentation_schema_render_available()`. Safe unknown
omission logs `database.presentation_schema_degraded` with bounded
feature/state/operation and validated object names only; exclude SQL/PDO
messages, DSNs, all credentials/cookies/tokens, CSRF and paths.

Use `presentation_schema_assert_write_available()` or the narrower
`presentation_schema_assert_known()` compatibility boundary for derived
writes. This covers voting/game (pair rendering writes), voting-enabled
gallery creation/import, explicit/inherited lightbox overrides in gallery
creation/import/metadata organizing, gallery settings, OpenAI profiles, AI
queues, nav-account persistence, telemetry settings/maintenance and map writes.
Navigraph session-only mode requires confirmed pre-account schema. SimBrief
draft fetch/render stays available when only its optional map write is
unavailable.

#### Reporting and telemetry

The Complete Admin Gallery Report uses structured inspection for every known
optional dependency and generic unavailable errors. Keep its explicit
`information_schema.TABLES` query for dynamic base-table enumeration. Picture
Game reporting separates completed `winner_image_id` selections from displayed
pairs without selection. Telemetry uses distinct settings/reporting schema:
verified settings for writes, reporting capability for dashboard/export.
Rollup/purge may no-op only with confirmed pre-telemetry schema; unknown refuses.

`telemetry_sessions` owns unique-session counts. `public.page_views` is an
explicit aggregate event. Semantics v2 distinguishes corrected counts from
historical session-row counts. `usage.js` and compatible `telemetry.js` share
byte-identical browser photo activation with bounded origins, excluding
preloads. Bot segments are classification evidence without identifying people.

Admin export identifies page load, visible decode/display, PHP media bytes,
decoded-lightbox cache and bounded PDO timing layers. Exclude query text
and values. PDO buffers request-local aggregates without recursive writes;
hourly metrics normalize irrelevant dimensions per metric family.

Storage evidence includes rows, allocation, date range, approximate growth,
retention and bounded dimension cardinality. Capture timing before sanitized
`EXPLAIN` for fixed, source-owned query families. Exclude raw SQL/values,
payloads and errors. Compare completed hourly days to daily rollups by metric
(match/mismatch/missing/no sample), excluding partial current day. These probes
never alter indexes or retention. The current 30-day export falls within hourly
retention; daily rollups beyond it require proved equivalence.

#### Lazy System Health and cache budget

`presentation_schema_health_definitions()` stores callable resolvers.
`admin_presentation_schema_health_statuses()` checks flags first and skips
metadata for OFF. Enabled resolvers share the request-local object cache.
Voting uses ten first-use probes and zero repeats; flight-map/SimBrief share
requirements. Both System Health and Runtime Diagnostics use the fifteen
entries and distinguish available, missing, unknown and disabled. Unknown
diagnostics expose only safe object names, checks and request reference.

`tests/presentation_schema_policy_test.php` retains precedence, safe reads,
write refusal, redaction, exact lazy registry and cache budgets, source audit,
dynamic-report exception, AI worker redaction and Runtime Diagnostics coverage.
The phase headings retain provenance for completed rollout, not separate plans.

## Migration System

Use [migration definitions and execution](DATABASE.md#migration-system) and
[migration authoring](DATABASE.md#migration-authoring-guidelines). Infrastructure
owns DDL; do not alter tables from controllers.

## Database Maintenance Architecture

[Administrator database audit and cleanup policy](DATABASE.md#administrator-database-audit-and-cleanup-policy) owns cleanup rules, audit/rollback, dry runs and selected-table `ANALYZE` and `OPTIMIZE`.

`app/services/database_maintenance.php` owns inspection, classification, cleanup and repair readiness. `app/controllers/admin_database_maintenance.php` prepares authenticated Admin responses and gates mutations by POST, CSRF and applicable confirmation. `app/views/admin_database_maintenance.php` renders cached audit results and selected-table controls.

Inspect `information_schema.TABLES`, `COLUMNS`, `STATISTICS`, `KEY_COLUMN_USAGE` and `REFERENTIAL_CONSTRAINTS`. Correlate results with migration/code references. Only production SQL fragments containing the table and column support schema-removal evidence. Keep lexical and test references separate and store structured results under `cache/` outside normal dashboard rendering.

Keep resumable progress in `app_settings` and process at most one bounded rule batch per request. Cleanup rules declare `filesystem_effects = false`; dry runs issue no delete, DDL or table operation.

`database/migrations/202607250001_database_maintenance_schema_repair.php` and `app/migration_repairs.php` own conditional legacy repair. Check each object before DDL and assess repair independently of cleanup. Refuse the general runner while unrelated migrations are pending. MySQL/MariaDB DDL auto-commits, so keep it separate from transactional row deletion.

## Settings System

Public tag-page presentation is stored in app_settings. The pagination service
resolves the dedicated grid columns and rows with global pagination as the
compatibility fallback, while the description-layout service resolves the
dedicated vertical or horizontal card design with the global Theme card layout
as fallback. The public tag controller applies these values only to tag-result
pages. The Edit tags contextual link carries the Appearance subsection target so
the Theme page opens Gallery tags directly.

DB-backed settings live in `app_settings` and are accessed through
`app/services/app_settings.php`.

Core helpers:

```php
app_setting(string $key, ?string $default = null): ?string
set_app_setting(string $key, ?string $value): void
delete_app_settings(array $keys): void
```

Settings are used for URL rewrites, site name, dev mode, collapsed admin state,
public search, theme behavior, telemetry preferences and related runtime
options.

`public_thumbnail_rendering_mode` is a scalar site setting owned by
`app/services/public_thumbnail_rendering.php`. Its only machine values are
`responsive` and `progressive`; missing, empty, unknown, malformed, or obsolete
values normalize to `responsive`. Admin Theme persists the setting after the
existing administrator and CSRF checks. No schema migration is required because
the setting uses the existing `app_settings` key/value table.

Theme favorite shortcuts are stored as a JSON array in
`theme_favorite_gallery_ids`. The array may contain numeric gallery IDs and the
`home` token for the main gallery page. `app/services/favorite_galleries.php`
normalizes the value, removes duplicates, validates that selected galleries
still exist before saving, and resolves public header navigation items in
configured order. Anonymous visitors only receive gallery shortcuts that remain
public and listed; the main page shortcut is always safe to render.

Breadcrumb presentation is owned by `app/services/breadcrumbs.php`. The stable
style IDs are `minimal`, `chevron`, `pills`, and `surface`;
`theme_breadcrumb_style` is stored in the existing `app_settings` table and
defaults safely to `chevron`. A physical gallery may store `inherit` or one of
those IDs in its gallery-scoped setting. Missing or invalid gallery values
inherit the Theme choice, while invalid global values fall back to the built-in
`chevron` style. Theme > Layout exposes the global default and the gallery
Display editor owns per-gallery overrides. Changing the global choice bumps
`theme_public_content_revision`. Public breadcrumb links wrap onto additional
lines on narrow screens, preserving every ancestor link and native access
without JavaScript.

Gallery hero tag presentation also uses the existing `app_settings` table and
therefore needs no schema migration. `app/services/theme.php` owns normalization
and defaults for `theme_hero_tag_visible_limit` (default 20, range 1 to 200),
`theme_hero_tag_display_all` (default off, so progressive disclosure is active),
`theme_hero_tag_scrollbar_enabled` (default on), `theme_hero_tag_scrollbar_rows`
(default 5, range 1 to 12), and `theme_hero_tag_sort_mode` (`usage` or
`alphabetical`, default `usage`). `app/controllers/admin_theme.php` persists the
values after the existing Admin and CSRF checks and bumps
`theme_public_content_revision` when this public rendering policy changes.

`app/services/tag_metadata.php` owns tag policy, normalization, candidate slug
generation, and hero usage sorting. Before its recursive sidecar tag repair
reads or writes a target, it verifies that the resolved existing file remains
inside the configured gallery root. In-root symbolic links remain usable;
unavailable or escaping targets interrupt the repair before its completion
checkpoint. It reads through an identity-checked handle, opens the write handle
without truncation, and rechecks identity and original bytes before writing
through that handle. A multiply linked inode or unusable inode identity is
refused. These observations do not lock out external filesystem changes; a
failed write or interruption after truncation can leave partial content. Repair
decodes and re-encodes the complete JSON document, so formatting and numerical
representation are not byte-preserved.
`app/models/tags.php` owns tag SQL and
transactional assignment persistence; `tag_model_mutate_image_tag_atomically()`
locks and validates the expected physical owner, applies a targeted add/remove,
reads back the direct tags, and commits or rolls back. Usage is the sum of
direct `gallery_tags` and `image_tags` assignments, restricted to tag IDs
required by the current hero. The service sorts direct and contained groups
independently, with usage descending and natural case-insensitive name ordering
as the tie-break. The public controller prepares groups and Theme settings;
`app/views/public_tags.php` renders the bounded preview across groups and calls
`view_render_public_gallery_tag_info_panel()` for both cards and headers. Header
panels contain every grouped tag; card panels also contain the prepared public
title, description and date. Group labels appear in the preview only when at
least one group tag is visible. Display-all and exact-limit headers omit
disclosure. Native `<details>` markup and the CSS row cap apply from the first
response; without JavaScript the header overlay opens below its root. The shared
delegated browser coordinator animates and dismisses one panel, restores focus
on Escape and handles replaced fragments. Positioning uses the document viewport
width excluding a classic scrollbar; CSS lifts the open header and releases
clipping without changing its dimensions. Both public entrypoints import
`hero-tags.js?v=20261005-hero-info-panel-v2`.

When adding a setting:

1. Add a named helper when the setting has validation or conversion rules.
2. Use `app_setting()` only for simple scalar settings.
3. Keep defaults in service functions, not in templates.
4. Save from admin controllers after CSRF validation.
5. Do not create new config.php values for mutable runtime options.

## Browser-Prepared Upload Path

[Upload selection](docs/UPLOAD_SELECTION.md) owns the drawer's single native
`images[]` authority, clipboard allowlist, same-queue paste/chooser/drop, local
preview memory/privacy ceilings, deliberate duplicates/order, cancellation
and [large-original transport](docs/UPLOAD_SELECTION.md#large-original-transport).
Paste never submits. Prefer open drawer target, then focused/recent visible
form, then first visible. Do not intercept text editors or append to hidden,
disabled, in-flight or unsupported inputs. Emit native input/change events;
keep names or use timestamp/sequence plus MIME extension for unnamed blobs.
Missing writable FileList/clipboard support retains picker/drop. Existing/
create drawer alone uses localized `data-gallery-upload-preview`; standalone
retains natural ordering. Keep exact original File transport, explicit
occurrence order and computed local totals (not one request's size).

`admin-upload-thumbnail.js` checks first 256 KiB for static PNG/JPEG/WebP,
24 MiB encoded, 8192 px edge and 16,777,216 source pixels. One real decoder stays
occupied until a cancelled codec returns. At most 12 pending/retained 256 px
miniatures; close the decoded bitmap and zero canvas. Bound intended RGBA
surfaces (64 MiB one original, 3 MiB miniatures) without claiming RSS. Unknown/
animated/malformed/unsupported keep original and icon. Use existing revocation,
detach/reset/pagehide/bfcache and generation/cancel safeguards. Same-name
warnings are per occurrence, recomputed on remove, never deduplicate. Bound
queue behavior against disabled fieldset and stale callback; preserve exact
lost-second-ACK fixture for reorder, retry/protection and canonical clear.

The owner `admin-operation-keys.js` (one revision/WeakMap) guards unsent
drawer closure or switch before local discard. Its locked projection is
`data-upload-selection-locked`; exact File order, operation/session keys and
prepared bytes survive unresolved replies. Prevent removal/reset/replacement
until canonical acknowledgment; use no-reload mutation completion. No new
durable drafts, endpoint, visibility or in-gallery paste.

Browser preparation is the enabled form's default. Only unchecking before
submit selects classic `admin_upload`; selected preparation with files fails
before writes, never silently falls back. `admin-browser-upload.js` and worker
create store-only ZIPs of originals+variants+metadata. Soft packing target,
admin max images and hard PHP request limit are independent. If one atomic
package exceeds soft target, singleton if within hard limit. Post through
`admin_upload_browser_batch`; JSON 413 if PHP discarded multipart. Service
`browser_uploads.php` owns authoritative ZIP/derivative validation, schema,
storage and metadata; controllers handle HTTP, Admin/CSRF and target. Settings
remain with their existing view/owner and all writes choose final safe names.

Shared compact progress separates prepared original count/package bytes,
detected EXIF/GPS, acknowledged transfer plus current attempt (reset on retry)
and wait for server after request body. Only confirmed ACK advances stored
picture/batch totals; streaming may not know final totals.

[Archive selection](docs/UPLOAD_SELECTION.md#preview-budget) and
[iCloud](docs/ICLOUD_IMPORT.md) use bounded pull/worker and saved cursor,
session and exact batch on uncertain ACK. Inspect all archives before the first
write; never send source ZIP to PHP, fill an all-images array or compare local
expanded ZIP with PHP request limit. `browser-upload-archive-stream.js`
pulls one checked image; maintain drawer or standalone order through archives.
Per-image limit, central-directory/boundary checks, CRC/signatures, supported
store/Deflate and bounded directory/expansion/ratio. Skip directories, hidden
metadata, encryption, unsupported methods/media. Refuse traversal, split/ZIP64,
oversized and invalid entries. After extraction use same manifest, variant,
upload authorization and schema contract as direct images. ZIP selection never
falls back to classic; manual visibility remains form+server, automatic import
Private/Unpublished.

Browser-assisted rebuild uses same preferences and can be switched to server
generation. Target current gallery and optional descendants, never unrelated;
stream deterministic store-only source ZIP chunks, process worker derivatives
and submit bounded variants. Server owns source/image/path validation, writes
and metadata. Bounded repair can retry missing inventory after the main pass.

## Migration Compatibility and Repairs

`app/migration_definitions.php` normalizes both modern migration definitions and
legacy plain SQL lists. `app/migration_repairs.php` contains reusable
transactional repairs for data transformations that cannot be expressed safely
as SQL alone. This compatibility layer matters during rolling or partial
deployments: an older runner may directly `require` a migration file while a
newer runner loads its definition first.

Repair migrations return an empty SQL list to the legacy runner and execute
their callback while the legacy `$pdo` variable is in scope. The current runner
executes the same callback through the validated `after` definition. A migration
version is recorded only after the callback succeeds.

## Updater Safety

[Updater operation](docs/AUTOUPDATE.md) owns eligibility, exact artifact identity,
transfer and recovery. `app/services/updates_jobs.php` runs stable, selected
commit, restore, reinstall, rollback, Admin/CLI and background jobs. Legacy
`updates_install.php` starts this same bounded job rather than doing all work
in one request. Enforce [scope boundaries](app/AGENTS.md#updater-boundaries).

[Production policy](docs/PRODUCTION_FILES.md) derives exact package and updater
membership from `app/production-files.json` via `app/release_file_policy.php`.
Schema-1 companion resources (font/license), locales (CS/DE/SV), and backend
dependencies (Qt scene, notices and shared onedir inputs) retain exact allowlists
and accepted older readers' shapes. Validate companion fields before replacing
their reader. Source archives can include uninstalled dev/companion files;
updater keeps installation-owned Custom CSS and distribution-only artifacts.
Only owned prior manifest/inventory proof can authorize removal.

Windows layout migration and updater checkpoint commits each allow ten rename
attempts and nine 50 ms delays; Unix-like installs try once. Recheck original
layout bytes on each retry to preserve replay and concurrent edits. Never
unlink the original for permission; failure removes only owned staging. Job
retry policy lives in `updates_jobs.php`, filesystem workflow in its `state.php`.

### Durable state machine and checkpoints

Stages: `download -> archive_validate -> extract -> package_validate -> plan -> stage_files -> backup -> ready -> activate -> migrate -> finalize -> cleanup -> completed`.
Atomic job JSON under private `cache/updates/jobs/<job-id>/` retains operation,
progress, attempts, timestamps, failure reference and cursors.
`active-job.json` serializes start; `last-job.json` retains completed rollback data.

Use at most 12-second normal slices, normally 7–8 seconds in Admin/CLI and
smaller request-driven work. Reserve five seconds under finite PHP limits.
[Discovery](docs/AUTOUPDATE.md#discovery-and-background-execution) honors saved
cadence/provider backoff, caps remote metadata at about eight seconds across
release/tag/asset and does not download the archive in discovery. Missing or
incomplete publication remains recheckable, never a durable denial.
Patch-note refresh allows five seconds then bundled fallback. Hosting/proxy and
OS limits can exceed assumptions; observed `set_time_limit()` and
`ignore_user_abort()` availability never governs correctness.

Patch-note services keep release metadata, offline history and source
Markdown; `app/views/admin_updates.php` owns HTML. Link references, autolinks
and plain URLs open separately with noopener/noreferrer; protect code spans/URLs
before emphasis. Discard old cached HTML passively and render retained Markdown
without remote refresh or cache deletion. Keep headings/lists/emphasis/fences.

[Transfer protocol](docs/AUTOUPDATE.md#download-source-and-interrupted-transfers)
owns pinned stable ZIP and selected commit, exact validators/range/HTTP
responses, fresh stat reads, full writes, byte count and pre-extraction digest.
Legacy persisted source fallback requires verified commit/tag and provider
asset identity before discarding bytes, never applies to new Advanced jobs.
Flat production and historical wrapper directories share ownership/validation.
Restart incomplete bytes independently without changing pinned identity or
completed checkpoints. Older installed readers and unavailable release assets
retain their documented operational limits.

Reject absolute/traversal paths, symlinks, >20,000 archive entries, >32 MiB
per file or >512 MiB unpacked. Checkpoint directory scans every 500 entries;
extract each through `.part` and persist its index. Package validation requires
complete source root and selected stable target floor, retaining stored
legacy reader. Disabled `APPLICATION_UPDATE_PACKAGE_INTEGRITY_ENABLED` skips
publisher package/ready file sweeps, not archive ownership, required files,
prepared-byte/backup/DB proof. Non-core identities and backup copies hash
exact bytes without text normalization.

Plan only owned application roots; prune galleries, cache, custom data and
host paths before recursion. Compare hashes and skip identical files.
File/directory conflicts and managed symlinks fail before backup. Stage new/
changed bytes in private `ready/`. Back up only changeable paths into
`rollback/original/`, record new paths and old channel preferences, and refuse
individual managed files above 128 MiB. Obsolete directory children already
have bounded individual entries; do not copy the whole subtree. Ready
requires complete plan, staging and backup.

Admin Status/Advanced cards share durable worker updates, show progress where
beta/restore/reinstall began and resume on reopen. A private authenticated
no-store summary compares cached discovery with installed disk version after
completion, without GitHub requests. Keep panel/URL, deduplicate reads, reject
superseded replies and offer delegated local-read retry.

### Live activation and forward recovery

[Live replacement](docs/AUTOUPDATE.md#live-file-replacement) owns stage
admission, writer locks and forward recovery. Verify/rename sibling temp bytes
in place with durable intent first; dependencies precede module map, bootstrap
and front controllers. Skip exact prepared bytes on replay. Keep previous/new
schema and code interoperable until replacement finishes; clean only owned
obsolete paths afterward. Public bootstrap has no reader admission gate;
remove old root markers only after successful response if the host permits.

Active pointer, global start and per-job locks serialize writers; kernel
leases end on owner death. Admin auth/CSRF and single-use tickets still gate
writes. Package/backup and actual schema/ledger proof precede activation.
The SQL model reads ledger; updater owns exact file identities/missing-file
witnesses. Retired, manifest-absent files require explicit absence proof;
declared missing/corrupt files refuse. Persist migration intent before one
file per checkpoint. Record success only after statements and callbacks;
replay safely. Finalize/migrate before `runtime_committed` and resumable cleanup.

Use [recovery admission](docs/AUTOUPDATE.md#recovery-admission) for open-slice
loss, same-package transient retry with 60/120/240 s backoff, mandatory provider
waits and separate 30-minute post-final-failure automatic pre-activation
release. Permit release only with untouched bytes, verified old activation
backup/new-path absence when required, and no live-write intent. Reuse trusted
package/backups/checkpoints after cooldown; deterministic invalid never becomes
retryable and a different eligible newer version may be discovered. After
live-write intent finish forward with same package or verified replacement.
Retain ten-minute manual inspection, coordinated original/legacy rollback
evidence and separate FTP/repair policies. FTP completion/Install stable
serialize with predecessor, verify legacy markers before retiring them, and
stop older work on a newer on-disk overlay. Traffic remains online.

### Browser and background execution

`app/controllers/updates.php` uses the same engine for the normal Admin update
button and recovery controls.
`public/assets/gallery-modules/admin-update-jobs.js` uses delegated submit
handling so dynamically inserted side-panel forms are intercepted too. It sends
one authenticated CSRF-protected continuation request at a time, updates the job
card in place, and automatically resumes a running job when the update UI is
opened again. Ordinary POST/redirect forms remain the JavaScript-disabled
fallback.

Automatic stable updates use the existing visitor-set scheduler and separate
discovery from durable package processing. For the private worker, configured
origin, saved cadence and retained CLI/visitor behavior see
[discovery and background execution](docs/AUTOUPDATE.md#discovery-and-background-execution).

The standalone `setup-gallery.php` first-install bootstrap is intentionally
outside this engine because the application, authentication layer, and updater
services do not exist yet. It still downloads/extracts/copies in one bootstrap
request, so a host-level timeout can require retrying the bootstrap or uploading
the release manually. This does not endanger an existing installation because
the bootstrap refuses to run once `config.php`, `cache/installed.lock`, or
`cache/bootstrap-installed.lock` exists, but it remains a shared-hosting
limitation distinct from application updates.

Cleanup does not infer that an unknown `app/` entry is invalid. Only known
nested project-copy artifacts such as `app/app`, `app/public`, and
`app/index.php` are targeted by the dedicated malformed-deployment cleanup,
protecting legitimate top-level modules added by later releases.

## Security Model

Security code is centralized in `app/security.php` and access-focused services.

Expected patterns:

1. Admin state is session based.
2. Durable login uses selector/token cookies stored in `admin_remember_tokens`.
3. Password reset tokens are stored hashed.
4. Google login requires prior account linking in `user_google_accounts`.
5. Protected galleries use password hashes or share-token hashes.
6. CSRF checks are required for admin mutations.
7. Public media routes must verify gallery and image visibility before
   streaming.
8. Output HTML must be escaped through helper functions.
9. Hidden form fields are not trusted.
10. Uploads must validate file type and destination ownership server-side.

### Dormant viewer identity and security foundation

The dormant Phases 0–0.7 installed the viewer schema and service foundations
without routes. Use [viewer security and active HTTP routing](docs/VIEWER_SECURITY_FOUNDATIONS.md#locate-an-active-boundary)
for the current feature gate, registration, account, session, ownership, abuse,
mail and collection contracts. The historical heading remains a stable anchor;
it does not describe the later reachable routes.

- `users`, `$_SESSION['user_id']`, `current_user()`, persistent Admin login and
  `require_admin()` remain Admin-only. Viewer uses `viewer_accounts`,
  `$_SESSION['viewer_auth']`, `viewer_sessions`, `current_viewer()` and its own
  CSRF. Do not query viewer state from Admin auth or grant gallery/media
  rights from viewer identity. The historic valid-Admin bypass in
  `visitor_can_access_gallery()` remains separate. Content owners use the
  explicit no-Admin-bypass policy for viewer references. Favourites/collections
  store canonical image IDs without authority snapshots. A share token admits
  only its collection container; reauthorize each gallery/media read.
- [Staging](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-05-pending-registration-boundary)
  owns a binary-unique expiring request, locked row cap, hashed invitation/HMAC
  binding, non-consuming inspection and separate recipient/client/global mail
  budgets. [Auth transitions](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-06-authentication-and-request-security-boundary)
  keep explicit session rotation and HMAC activation before the locked durable
  account cap/write, 15-character password, no auto-login, pre-lookup
  throttling/generic refusal, hashed/rotating remembered authority and separate
  reset/CSRF. Auth and reset changes revoke prior viewer authority only.
- [Lifecycle](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-07-final-lifecycle-and-content-authorization-boundary)
  binds recent reauth to the active server session and version, never restored
  remember login. Keep scanner-safe email inspect, explicit short-lived
  confirmation and locked unique address switch; physical delete revokes
  cross-owned shares, cascades owned state, detaches events via
  `ON DELETE SET NULL` and reconciles capacity in the same transaction.
  `viewer_content_foundations.php` owns authoritative image resolution, bounded
  quotas and plain-text labels. Optional real-engine
  `tests/viewer_phase07_mysql_concurrency_test.php` uses independent
  processes/connections and reports SKIP without test DSN or `pdo_mysql`.
- `app/services/client_ip.php::request_transport_is_https()` owns HTTPS for
  Admin Secure cookies, public/request-aware URL schemes and Viewer auth.
  Core `request_is_https()` loads it early for sessions;
  `viewer_request_is_https()` stays a supported wrapper. Direct HTTPS/443
  counts; `off`/`0` does not. Forwarded protocol requires exact trusted peer
  and opt-in `security.trusted_proxy_protocol_headers`; ambiguous values fail
  closed and client-IP trust stays separate. Configure exact proxy IP/CIDR and
  overwrite enabled headers at TLS termination before upgrading. Keep default
  `viewer_accounts.require_https` and configured `base_url`, never request
  `HTTP_HOST`, for trusted links. Viewer/pre-auth presence bypasses cache
  without a viewer query; bounded expiry/retention can continue while disabled
  only with verified schema.

## Authentication and Google Login

Durable admin login is implemented by:

```text
app/services/auth_persistence.php
app/controllers/admin_auth.php
database/migrations/202605310001_admin_persistent_auth_and_google_login.php
```

Google login is prepared by:

```text
app/services/google_auth.php
app/controllers/admin_auth.php
user_google_accounts table
```

Google login is intentionally account-link based. A Google account should be
linked to an existing admin account before it can authenticate that admin.

## Gallery Access Model

Gallery visibility and access are stored mostly on `galleries`:

| Field | Meaning |
| --- | --- |
| `visibility` | `unpublished`, `public`, or `private`. Some migration compatibility logic references older `draft`. |
| `access_mode` | `normal` or `password`. |
| `access_listing` | `listed` or `unlisted`. |
| `access_password_hash` | Password hash for protected galleries. |
| `access_share_token` | Legacy or display token field. |
| `access_token_hash` | Hash of share token used for lookup. |
| `access_token_expires_at` | Optional expiry. |

Use `app/services/gallery_access.php` for checks rather than repeating access
logic.

## Public Search

Public search now follows the explicit MVC boundary:

```text
app/models/public_search_progressive.php
app/models/public_search_progressive/deferred.php
app/services/public_search.php
app/services/public_search_progressive.php
app/services/public_search_progressive/deferred.php
app/controllers/public_search.php
app/views/public_search.php
public/assets/gallery-modules/public-home-search.js
```

The normal browser path uses progressive `primary`, `media`, `descriptive`, and
`deep` phases. Models own phase SQL and bounded hydration queries; services own
relevance, capability/schema readiness, localization, URL/result shaping, and
cross-source candidate merging; the dedicated controller owns JSON
request/response behavior; the dedicated view owns search-bar markup. The
historical no-phase compatibility path follows the same boundary:
`app/models/public_search.php` owns SQL while `app/services/public_search.php`
owns policy/localization/result shaping, and the browser does not schedule that
compatibility path during normal live search.

Admin-only production measurement is provided by
`app/controllers/admin_search_diagnostics.php`,
`app/services/public_search_diagnostics.php`,
`app/models/public_search_diagnostics.php`, and
`app/views/admin_search_diagnostics.php`. Progressive model queries pass through
a request-local profiling wrapper that is inert during ordinary search. An
explicit Admin run can repeat all four phases, capture per-query timing/row
counts, request `EXPLAIN FORMAT=JSON` with classic `EXPLAIN` fallback, inspect
search-table sizes/indexes, and export one portable JSON report. The diagnostics
service/controller/view do not own SQL.

Search supports minimum query length handling, context-limited search inside the
current gallery branch, gallery matches, image matches, tags and compact text.
AI-generated searchable text can participate through the metadata tables where
available.

Admin setting routes:

```text
admin_public_search_settings
admin_theme
```

## Theme and Branding Model

Site-level theme logic is in:

```text
app/controllers/admin_theme.php
app/controllers/theme_assets.php
app/services/theme.php
app/services/tag_metadata.php
app/services/custom_css.php
app/services/favicon.php
public/assets/gallery-modules/hero-tags.js
public/assets/styles.css
custom_css/*.css
```

Gallery-level branding logic is in:

```text
app/services/gallery_branding.php
app/controllers/public_gallery.php
app/controllers/public_media.php
```

Supported branding concepts include:

1. Site background.
2. Site logo and separator assets.
3. Gallery banner, logo and separator assets.
4. Separator width, height and stretch behavior.
5. Page width mode and custom width.
6. Grid columns and rows.
7. Gallery description layout.
8. Count badge visibility.
9. Lightbox browsing mode.
10. Thumbnail size bounds.
11. Gallery hero tag disclosure, ordering and row-based scrolling.
12. Custom CSS presets.

The visual CSS launcher has a visible disabled server fallback and a localized
availability explanation. Core `public_visual_preview_home_url()` builds the
initial Home URL from `request_mount_url()` and the supported rewrite mode,
independent of configured origin. Application links/assets inside marked preview
requests also use that mount; ordinary and canonical URLs retain configuration.
The synchronous Manual CSS form depends only on the small visual support module;
the optional workspace and its draft/resize/import graph load through a caught
per-editor dynamic import. Strict validation and completed setup enable the
launcher; failed loading/validation cannot silently hide it or disable the basic
Theme controls. Background File and Keep/Remove draft staging stay synchronous
through optional loading failures, and CSS AJAX completion preserves the
observed visual availability state.

Issue #127's Live Visual CSS Editor is a draft workspace over the existing
manual CSS override editor. The editor continues to own the only CSS textarea,
revision, validation and explicit save path; its deterministic visual-edit block
is merged into that textarea and is never written during preview. The public
page is rendered by the real public routes in a protected, script-disabled
same-origin frame, while the HUD remains in the parent Admin document. Preview
routes use `preview=visual` and the established `view_as=anonymous` policy, with
route-level GET/HEAD authorization, same-origin destination validation and
private no-store response handling. Denied preview markers resolve through the
ordinary public not-found controller after its module is loaded, so an
unauthorized request cannot expose the preview page or its editor metadata.
Serving public pages and media has existing
telemetry and derived-thumbnail behavior, so preview implementations must
explicitly suppress visitor/benchmark reporting and persistent repair writes
while preserving per-request gallery/media visibility checks. Width edits use
the existing Theme normalizers but stay in CSS draft state; the HUD synchronizes
its custom-width slider and numeric pixel field and reports the actual rendered
`.site-main` width from the iframe. Background assets remain pending until the
existing explicit publication boundary can safely
stage and roll back them. The stage gates, exact controllers/services, test
contracts, and manual browser matrix are maintained in
[`docs/LIVE_VISUAL_CSS_EDITOR.md`](docs/LIVE_VISUAL_CSS_EDITOR.md).

For preview renders, `app/controllers/shared_layout.php` prepares the ordered
stylesheet URLs, including the visual marker and anonymous audience where
needed; `app/views/layout.php` renders those prepared values. Bootstrap may
inherit preview context for an otherwise unmarked dependent asset request only
from an exact-origin, in-mount referrer on GET/HEAD. Cross-origin requests do
not receive that referrer. `app/services/custom_css.php` owns stylesheet
inspection, including the fail-closed `@import` refusal and the preview-only
8 MiB installed-CSS bound; `app/bootstrap/dispatch.php` runs that inspection
after preview authorization and before rendering. The parent editor maps the
typed refusal marker to localized guidance without receiving paths or file
system errors. Restoring saved CSS uses the last confirmed saved text and
revision snapshot already present in the page or returned by the last
successful save; it performs no fetch, save, or reconciliation with external
changes and clears the pending background File.

Preview stylesheet paths reuse `Gallery\Core\asset_url()` before adding the
cache query and preview/audience markers. That canonical helper accounts for
both the script URL and physical front-controller path, so deployments served
from either the repository root or `public/` use the same asset pathname in the
preview and ordinary public document.

The same shared-layout controller prepares the background layer context from
the actual public resolver and emits only typed owner/mode/target data for the
scriptless preview to inspect; the layout view renders those values without
resolving gallery state. The context distinguishes the global Theme image, a
Theme gallery fallback, a gallery-specific source, and no image. A gallery cover
fallback or explicit gallery source makes the visual editor's Theme image target
unavailable on that route, so its controls explain that Home is needed instead
of pretending a global change alters the independent image. Global Theme image
Keep/Replace/Remove remains a draft until the existing explicit CSS Save. Remove
clears only the global Theme image paths and owned files; it preserves the Theme
gallery fallback mode and every gallery source/cover. The fallback value named
`theme_background_source` describes the gallery-cover mode, not the global
uploaded Theme image.

The Admin Custom CSS controller treats background readiness separately from CSS
readiness. If the background storage lock or a configured global image cannot
be inspected for its revision, it supplies an unavailable background snapshot;
the editor disables only image Replace/Remove controls and shows the localized
background-unavailable message. Manual CSS and the existing CSS-only Keep Save
remain usable. An empty but readable background state is different: it is ready
for the first image upload. If a safe preview URL cannot be prepared, the visual
launch stays hidden; the CSS editor and background draft controls still
initialize, but the UI does not claim that an actual preview is available.

Theme background fit and position use managed CSS on the permanent
`body.public-page .theme-background-image` layer. The closed fit values are
`cover` and `contain`; position uses two integer percentage axes from 0 to 100.
The editor initializes from the actual computed layer values and reports values
outside this grammar instead of silently coercing them. Position has
synchronized integer sliders and numeric inputs whose effective values include
percent units. The editor compares computed output against requested and managed
values and surfaces a conflict when stronger hand-authored CSS prevents an
override from taking effect. Reset removes only its corresponding managed
declaration and reveals the Theme baseline. These properties are draft CSS
saved through the existing explicit override action, not persisted Theme
settings.
If computed position cannot be represented safely, the editor leaves it intact
until both axes are explicitly supplied.
Gallery-specific backgrounds are rendered separately on the gallery hero and
remain outside these controls. An empty but ready Theme image state still
permits fit/position drafts for a pending image without implying that an image
is currently visible.

## Lightbox Browsing Mode Model

The public lightbox supports three browsing modes:

1. `single`, the legacy focused single-image lightbox.
2. `picture_strip`, the picture-strip lightbox with a centered primary image and
   de-emphasized nearby images below it.
3. `3d_carousel`, a focused layered carousel where a small number of neighboring
   images sit behind the active photo on the left and right.

The older `strip` value is accepted as a legacy alias and normalized to
`picture_strip` before new settings or sidecars are written.

Configuration is split across Theme defaults and per-gallery overrides:

```text
app/controllers/admin_theme.php
app/controllers/admin_galleries_edit.php
app/services/gallery_lightbox_mode.php
app/services/theme.php
app/services/gallery_sidecars.php
```

`theme_lightbox_browsing_mode()` reads the site-level default from
`app_settings.theme_lightbox_browsing_mode`.
`gallery_effective_lightbox_browsing_mode()` resolves the effective public mode
by reading the nullable `galleries.lightbox_browsing_mode` override first, then
falling back to the Theme default, then to `single`. A `NULL` gallery value
means inherit, matching the existing description-layout and count-badge override
model.

Public rendering emits the resolved value as `data-lightbox-browsing-mode` from
the physical or Smart Gallery's view model. Browser behavior is owned by
`public/assets/gallery-modules/lightbox.js`; the visual treatment is owned by
`public/assets/styles/lightbox.css` and mobile fallback rules in
`public/assets/styles/mobile-gallery.css`. Slideshow, fullscreen, map overlays,
votes, inline editing, and image ordering share the same metadata window. Both enhanced
modes share the same neighbor-selection logic in JavaScript, while CSS decides
whether the neighbors render as a flat strip or as a layered 3D carousel.

The `picture_strip` and `3d_carousel` modes select adjacent images from
already-rendered gallery cards and lazily request sparse lightbox metadata when
a neighbor is missing. Neighbor previews are preloaded opportunistically and
navigation remains index-based, so paginated or partially hydrated lightbox data
degrades to the available nearby photos instead of failing. The carousel skips
rendering a duplicate active thumbnail, because the main stage itself is the
active state.

### Public viewer data (#522 P2-B)

The physical and Smart Gallery controllers prepare the authoritative context for
the visible result or fragment. `public_gallery_lightbox.php` serializes the
context once on `data-lightbox-config`. The authorized lightbox JSON window
carries the equivalent fields once in its response envelope. Each sparse item
retains its ordered index and physical source identity.

| Data | Producer and consumer contract |
| --- | --- |
| Description overlay | The existing PHP overlay service supplies gallery deviations from its built-in defaults and photo deviations from the effective gallery. Smart Gallery pages and windows use the virtual gallery's presentation. The browser combines the shared defaults and per-photo values before passing them to the shared renderer. Null or missing photo fields inherit, and explicit false and zero override differing inherited values. Stored provenance and Admin reset behavior stay with the existing resolver. |
| Immediate image sources | Cards and lazy items carry the full authorized URL and a distinct authorized preview URL when available. Missing preview uses the full URL. Quality dimensions are keyed by `preview` and `full` and describe the exact selected derivative or media source. The browser pairs them with those same URLs. Native `src`, `srcset`, dimensions, alt text and revisioned URLs continue to serve browser scheduling and direct navigation. |
| Navigation | Visible photo cards use their native `href`. Detached cards carry the authorized photo URL. Physical galleries provide one canonical return URL for direct photo entry. Smart Gallery cards or windows may retain a physical return URL when it differs from their source link. The viewer restores the exact entry URL for paginated and filtered views. |
| Photo maps | A card or lazy item supplies coordinates and any popup title or thumbnail that differs from its existing data. The browser reconstructs the marker using its photo identity and native or lazy route. The existing gallery-map endpoint supplies the authorized marker collection and flight path at map open. The browser reuses the result within the current fragment and can open the photo's marker without a matching gallery marker. |

The viewer retains its immediate first paint, full-resolution and HDR preload
path, and existing sparse-window request budget. Legacy card and window fields
can still be read during a cached-client transition. A keyed Admin refresh
adopts the server's canonical photo link and shared viewer context on retained
nodes. Public pagination links and the authorized Admin action row keep their
existing theme hooks. Empty action rows and default vote values require no
initial markup.

Gallery-map photo markers use the same viewer pipeline. Map payloads carry the
canonical authorized photo-page URL plus image and gallery identifiers. When a
selected image belongs to the active physical gallery but is outside the current
pagination window, `gallery_lightbox_data` accepts `target_image_id`, resolves
its position through the same authorized ordering, and returns a bounded window
containing that image. The public SEO guard permits this parameter only on that
endpoint. The browser merges that window into the existing sparse `cards` cache
and opens the lightbox item without rebuilding metadata from DOM cards. Cache
resets remain explicit setup, close, and authoritative order-change boundaries.
A fullscreen split map remains mounted while only the photo pane changes; a
body-level map overlay closes before the lightbox is revealed. Each popup
selection owns an abort controller from click scheduling through target lookup
and commit. A newer selection, ordinary viewer navigation, map/viewer closure,
fullscreen exit, or component teardown cancels that intent; cancelled or
superseded work cannot merge target metadata, change the photo, or navigate to a
fallback. Target requests are separate from shared nearby-range requests, so
superseding a selection does not cancel unrelated preloads. Cross-gallery,
unavailable, or genuinely failed enhanced targets retain the canonical
photo-page fallback while their selection is still current. A map marker never
becomes a separate media-authorization route.

Persistence details:

```text
database/migrations/202606010001_gallery_lightbox_browsing_mode.php
database/migrations/202606010002_gallery_lightbox_browsing_mode_carousel.php
galleries.lightbox_browsing_mode ENUM('single','picture_strip','3d_carousel') NULL
gallery.json key: lightbox_browsing_mode
```

## Lightbox Client Zoom Model

[Browser lifecycle](docs/BROWSER_LIFECYCLE.md#lightbox-zoom-and-media-ownership)
is canonical for single-viewer stage, gestures, authorized quality and required
browser/PHP/JS verification. Its [navigation transaction](docs/BROWSER_LIFECYCLE.md#lightbox-navigation-transaction)
owns crop and fade preparation, retained photograph, same-task guarded commit
and cancellation under mode/viewport changes.

`public_gallery_lightbox.php` renders normal/HUD controls for one
`data-lightbox-stage`, one growing `.lightbox-zoom-surface` and active
`data-lightbox-img`. Model `lightbox-zoom-model.js` owns 1–4 scale, 0.25
steps and canonical dimensions/pan anchor independent of the 120 ms transition.
The centered fit uses real width/height with translation-only pan. Ordinary
stage can overflow the original fit, fullscreen clips with X/Y pan and HUD/close
above the surface. Keep controls outside the zoom target. Wheel pans the
enlarged photo, Ctrl+wheel/trackpad pinch zooms, Safari stage gestures remain
fallback and Cmd-wheel browser-owned. Keyboard/discrete zoom uses a valid
remembered pointer or center. `openAt()` resets every new photo path; close
clears zoom/pointer, pure fullscreen preserves scale/reclamps. One-finger swipe
at 100%, pan above; pinch-to-pan clears the swipe candidate.

Fit starts ON; both frame toggles switch within session and reset to 100%.
Inspect only the active authorized decoded source: opaque RGBA sample, max
256 px edge, cache at most 64 normalized rectangles keyed by detector version,
image ID, authorized URLs and indexed dimensions. Require sustained low-variance
near-black bands and transition. Matched opposite bands can admit sustained
dim varied content without strict brightness on either edge. Permit at most two
blended boundary lines. Preserve uniform fades, uncertain/logo/subtitle/
gradient pixels, excessive bands and differently framed derivatives. Pixel-read
refusal keeps full frame. Release sample canvas immediately; no model, rewrite,
scan or extra request. Commit synchronously under navigation guard. Crop
coordinates represent visible bounds over full-source proportions/offsets and
drive normal/fullscreen/map fit, pan, fade and quality math. Preserve outgoing
geometry until coordinated crop/source/stage commit; incoming viewport cover
retains source proportions and unconstrained maxima, fades jointly and refits
for mode/resize. Keep captions above media, remeasure after decode and clear
only owning fade styles on cancellation.

`lightbox_zoom_quality_candidates()` in `thumbnail_bundles.php` supplies
bounded aspect-preserving unique authorized URLs via physical and Smart cards
(`data-lightbox-quality-sources`) and lazy controller (`quality_sources`) after
gallery/image/NSFW checks. Demand at 100% uses fitted CSS width, bounded density
and 1.5 detail factor; target full-source pixels behind crop. Explicit >100%
assigns authorized `data-full-src` to the same live image synchronously, after
invalidating prior passive/preview work; remove competing `srcset`/`sizes`.
No detached decode, frame, fullscreen or debounce wait. Match image/navigation/
quality tokens, keep geometry, restore verified preview on failure and never
preload neighboring originals. `setLightboxQualityLoading()` scopes aria-busy,
translated label and pointer-transparent byte status; clear on navigation,
close, teardown or completion/error.

`lightbox.css` owns zoom/HUD/focus/reduced motion; `mobile-gallery.css` retains
safe-area layout. No persistent zoom state, URL/cookie/DB/telemetry changes
or alternate media gate. Keep server-rendered fallback. Shared
`asset_dependency_revision()` hashes dependency bytes, so a newer unrelated
mtime cannot suppress a changed module revision.

## Thumbnail Model

Thumbnails are generated and served through the thumbnail service family.

The public image and thumbnail controllers resolve HEAD with read-only
derivative access. Successful responses send representation and cache headers,
including Content-Length, before returning without streaming or media-transfer
telemetry. Conditional matches return 304 during header evaluation.
Ordinary public GET resolves existing derivatives as well. Authorized
administrator browsing retains inline repair, and scheduled maintenance and
warmup continue to own background generation. An unavailable legacy variant
returns the existing opaque not-found response.

Important concepts:

1. Thumbnails are derived files, not source data.
2. Source images remain in gallery folders.
3. Generated thumbnails can be JPEG and sometimes WebP depending on source and
   PHP imaging support.
4. Thumbnail bounds can be configured globally, per gallery and per image.
5. Admin maintenance screens can generate or delete thumbnails. Gallery-scoped
   thumbnail rebuilds launched from an injected gallery-editor side panel remain
   browser-batched, but the final JSON batch also emits the canonical mutation
   envelope for that gallery. The affected context set includes the edited
   gallery plus its owning parent/root so a repaired cover thumbnail is
   refreshed whether the drawer was opened from inside the gallery or from its
   gallery card. `admin-thumbnail-progress.js` keeps ownership of progress
   markup and forwards only those affected public contexts to the shared
   side-panel completion coordinator. The direct-page POST/redirect path remains
   unchanged, and JSON authentication/CSRF failures stay JSON instead of falling
   through to the Admin login/plain-text response path.
6. Scheduled site maintenance calls the same thumbnail generation service in
   bounded cron-safe batches, records progress after each image, reuses valid
   existing thumbnails and only repairs missing, stale or invalid-ratio
   variants. Automatic maintenance runs only inside the configured UTC window
   and can chain safe web slices until the cycle completes or the window ends.
7. Public thumbnail cards always keep server-rendered semantic picture/img
   markup; renderer policy only changes how candidate URLs become active.

### Public Thumbnail Rendering Pipelines

`app/services/public_thumbnail_rendering.php` is the renderer-selection boundary
for selected-gallery photo cards. It owns the setting key, allowed values, safe
default, normalization, mode-specific initial loading policy, and final choice
between `thumbnail_picture_html()` and `thumbnail_progressive_picture_html()`.
`app/controllers/public_gallery.php` does not duplicate card rendering or
perform renderer string comparisons. Access checks, URLs, lightbox attributes,
votes, maps, tags, pagination, thumbnail bundles, and media-manifest preparation
remain shared.

The **progressive** pipeline is the site default and fallback for
selected-gallery photo cards. The **responsive** pipeline remains the permanent
legacy option. `thumbnail_picture_html()` emits the complete available WebP/JPEG
srcsets and the existing `sizes` hint during responsive server rendering, with
the 300 px request as the preferred fallback. The browser therefore chooses the
suitable bounded/generated candidate during HTML parsing. The responsive loading
policy is unchanged: cards 1 and 2 are eager/high priority, cards 3 through 8
are eager/auto, and later cards are lazy/low. JavaScript is not required.

The **progressive** pipeline is permanent and is now the Admin-facing default.
`thumbnail_progressive_picture_html()` emits a real small `src` and small-only
active srcsets, plus larger bounded candidates in `data-progressive-srcset`. The
first small card is eager/high, the second is eager/auto, and later small
thumbnails are native lazy/low. Stored `display_width`/`display_height`, with
legacy `width`/`height` fallback, are emitted as intrinsic dimensions without
opening originals during rendering. Existing public thumbnail background styling
provides a stable painted placeholder, and progressive code intentionally adds
no required animation, so reduced-motion users do not receive extra motion.

Browser activation is conditional. `public/assets/public-gallery.js` dynamically
imports `progressive-thumbnail-renderer.js` only when progressive markers exist
on anonymous markup; logged-in public pages use the same conditional import from
`gallery.js`, while Admin-only pages do not load it. Two IntersectionObservers
distinguish visible cards from a 720 px near-viewport margin. Larger work is
scheduled only after the small image loads, prefers `requestIdleCallback` with a
bounded timeout, and falls back to a short timer. A single exported concurrency
constant limits preload/decode work to 2. Visible queued cards are prioritized
over merely near-visible cards, duplicate jobs collapse, disconnected nodes are
removed, and ResizeObserver can reconsider only currently relevant cards.

`progressive-thumbnail-upgrade.js` measures the rendered card width, multiplies
by device pixel ratio capped at 2, and selects the smallest adequate available
candidate above the currently active width. It uses the native `Image` loader
and `decode()` where available. Live `source/srcset` or `img/srcset` attributes
change only after the replacement is ready. Failed upgrades leave the small
image untouched. No `fetch()`, Blob URL, byte-progress mechanism, page reload,
or navigation is involved. Teardown aborts late DOM mutations and disconnects
observers before reinitialization.

When Admin replaces a public gallery fragment, the browser selects responsive
candidates from the new HTML. The active progressive renderer's MutationObserver
unregisters removed images, cancels their scheduled work and registers the new
progressive images.

The renderer setting currently applies only to selected-gallery photo cards.
Subgallery covers, subgallery collage cells, home-page gallery cards,
search/card contexts that reuse gallery covers, and Admin/maintenance thumbnails
remain responsive intentionally. This avoids repaint waves in collage cells and
keeps the primary feature boundary narrow.

Both pipelines consume the same request-local `thumbnail_bundles.php` variants
prepared through `public_gallery_media_manifest.php`, respect
`thumbnail_bounds.php`, and preserve `thumbnail_warmup.php` authorization
metadata. SEO remains server-rendered: image elements, alt text, direct
photo/gallery links, JSON-LD, social metadata, and media URLs retain their
existing ownership. Security gates run before bundle/URL construction for
restricted NSFW photos, and password/gallery visibility plus media endpoint
authorization are unchanged. JavaScript-disabled progressive pages remain
navigable with their small thumbnails.

Use the service family instead of hardcoding thumbnail paths:

```text
thumbnail_sources.php
thumbnail_generation.php
thumbnail_bundles.php
thumbnail_html.php
public_thumbnail_rendering.php
thumbnail_maintenance.php
thumbnail_bounds.php
```


## Automatic Cache Lifecycle

[Cache maintenance](docs/CACHE_MAINTENANCE.md#persistent-rotating-regions) owns
rotation, producer proof, space/timing, detachment, observability and recovery.
The model `cache_lifecycle_registry.php` owns regional SQL; registry
storage bridges passive results into the authoritative DB checkpoint, while
catalog/plan journals remain filesystem-owned. Keep due-region/root discovery
rotation, completed measurements, receipts, failed-region backoff, and drained
tombstone pruning.

Admin authentication reuses the whole preexisting `request-maintenance`
closure. Dashboard remains passive and public request admission must not
eagerly load worker/registry storage. Only successful normal home/gallery/Smart
Gallery GETs offer work after rendering through `site-maintenance-work`.
Thumbnail preferences do not gate cached-artifact opportunities. Seed the
canonical Features preference only if absent; OFF preserves checkpoints and
manual operations.

Follow [visitor and worker admission](docs/CACHE_MAINTENANCE.md#automatic-visitor-opportunities-and-optional-scheduler-monitoring):
retain 30-second opportunity throttle, hourly healthy-region due times,
unfinished cursors, fair early reclamation, exact work limits and private
single-use configured-origin continuations. Blocking calls may exceed deadlines;
finishing the response does not release the PHP worker. Foreground leases,
new arrivals and nonblocking scheduler/site/lifecycle locks mean visitors
never wait on those locks. PHP pool backlog is unobservable. Unknown central
claim storage fails closed. A socket write does not prove worker arrival.
Recover abandoned hops on later suitable visits or external scheduling. No PHP
mechanism promises restart after all hosting processes stop. Coalesce removal logs
at most every five minutes without file paths or idle messages.

## Scheduled Site Maintenance

Scheduled site maintenance is configured from Admin > Maintenance > Media. It is
enabled by default and starts a daily cycle at the configured UTC time, with
00:00 UTC as the default. The default overall maintenance window is three hours.
Normal public or Admin page requests can opportunistically trigger maintenance
after the page response when the current UTC time is inside that window. The
triggered slice can then queue the next hidden safe slice directly, so one
visitor request can keep the daily cycle moving until the gallery is finished or
the window ends. This request-triggered mode does not require a visible cron URL
or browser JavaScript, but a completely idle site still needs hosting cron or
CLI cron.

The service `app/services/site_maintenance.php` owns the persisted state,
non-waiting filesystem lock, daily completion marker, hidden public cron token,
thumbnail batch cursor, UTC maintenance window, chained-slice queueing,
request-trigger throttle and cleanup phase. It intentionally reuses
`create_image_thumbnails_result()` so upload-time thumbnails, Admin thumbnail
generation, public warmup and scheduled maintenance all use the same thumbnail
code path. Maintenance mode disables the heavier Imagick WebP metadata writer
and saves the cursor before each source image so one hazardous file cannot keep
the cycle repeating the same earlier images.

Thumbnail reconciliation loads the raw variant rows for one image together,
checks the physical files and compares the fields that the active schema
stores. Matching variants require no mutation. Changes are written only while
the observed source identity still matches the current image row. The
`metadata_rows_refreshed` counter counts durable variant changes and
`metadata_rows_unchanged` counts observations that matched existing rows.

Each thumbnail slice persists its final checkpoint before emitting its progress
or failure summary. The step dispatcher also persists cleanup completion, and
the thumbnail owner persists the transition to cleanups before logging it.
An active cycle records when it first pauses outside the window and clears the
marker when it resumes. Repeated polls of the paused cycle reuse that marker.

Available runners:

```text
normal GET request to home, gallery, tag, share or Admin pages after the UTC schedule
?page=site_maintenance_cron&token=<admin-generated-token>
scripts/site_maintenance.php --quiet
```

The hidden cron endpoint must never be called without its generated token. The
CLI runner is preferable when hosting exposes PHP CLI and completely unattended
execution is required on a site with no traffic. The web endpoint remains
available for shared hosting control panels and for the internal
request-triggered runner.

## Gallery Trash Bin

Administrator-initiated gallery deletion is recoverable by default.
`app/services/gallery_trash.php`
keeps the filesystem as the source of truth by moving the selected gallery
subtree out of
`galleries_root()` into persistent `data/gallery-trash/<token>/payload/...`,
then deleting the live
DB subtree in the same lifecycle transition that marks the trash entry
`trashed`. Public discovery,
search, sitemap, downloads and normal gallery scans therefore need no
soft-delete filters.

`gallery_trash_entries` stores one durable operation record and a versioned
metadata snapshot. The
lifecycle is an explicit state machine:
`preparing -> trashed -> restoring -> restored` or
`preparing -> trashed -> purging -> purged`, with `broken` reserved for
ambiguous states that
maintenance cannot reconcile safely. Filesystem movement and DB transitions fail
closed. Stale
`preparing`, `restoring`, and `purging` rows are reconciled by scheduled
maintenance; ambiguous
states are preserved for administrator inspection instead of being deleted
speculatively.

The Trash feature is enabled by default and controls only future administrator
delete actions.
Disabling it returns those future deletes to the legacy hard-delete path but
does not hide, purge, or
otherwise mutate existing trash entries. Manual restore, permanent per-entry
deletion and Empty
Trash remain available. Retention-based automatic purge is a separate setting
and is disabled by
default. When automatic purge becomes active after being paused, current
recoverable/in-flight
entries receive a fresh full retention window before scheduled deletion may
resume.

The trash store is persistent runtime data, not cache. `gallery_trash_root()`
refuses any configured
layout where the trash store overlaps `galleries_root()`, the runtime
`.htaccess` denies direct HTTP
access, deploy tooling excludes token payloads, and only the release-owned
policy file may ship.
The authoritative restore snapshot remains in the database; the adjacent
`manifest.json` is a
sanitized recovery aid and must not contain password hashes or bearer/share
credentials.

## AI Metadata and OpenAI Text Assist

There are two related but distinct AI areas.

### Local or worker-based image analysis

Implemented by:

```text
app/services/ai_image_analysis.php
app/controllers/upload_automation.php
image_ai_metadata
image_ai_analysis_jobs
```

This stores machine-generated image metadata and searchable text, with queue
state and worker claim management.

### OpenAI text assistance

Implemented by:

```text
app/services/openai_text_assist.php
app/controllers/admin_openai_text_assist.php
user_openai_text_settings
```

This supports admin-controlled OpenAI API key storage, model selection, optional
image input permission, single-generation actions and bulk image-description
generation.

Do not call OpenAI directly from templates. Go through the service/controller
pair.

## SimBrief and Flight Maps

Aviation-related gallery features are intentionally modular.

| Feature | Files | Storage |
| --- | --- | --- |
| SimBrief descriptions | `simbrief_descriptions.php`, `admin_simbrief.php` | Gallery description and saved OFP artifacts. |
| Flight route maps | `flight_maps.php`, `exif.php` | `gallery_flight_maps`, `flight_map_nav_points`. |
| Navigation data | `navigation_data.php`, `navigation_data.php` controller, navdata view | `navigation_data_cache`, `navigation_data_accounts`, bundled CSV data. |

SimBrief drafts can be generated during gallery creation or from an existing
gallery editor. The editable Markdown description uses the selected source
language; when gallery translation storage is ready, maintained-language
description fields are filled as well. Draft references remain private and
session/admin-bound. Saving the gallery attaches the OFP and available route
coordinates afterward, so an optional flight-data failure does not undo the
gallery save. The route map should prefer explicit coordinates from OFP data
when available, with local nav points or cached provider lookup as fallback.

The public saved SimBrief OFP PDF viewer is owned by
`public/assets/gallery-modules/simbrief-ofp-viewer.js` with its layout in
`public/assets/styles/lightbox.css`. It is an independent PDF.js document
sequence with gallery-authorized links, bounded high-DPI canvas rendering,
generation-based stale render cancellation, stage-scoped zoom/pan, and no
interaction with the photo-lightbox page sequence. Native Left/Right auto-repeat
has a 150 ms minimum interval and admits the next held-key page only after the
preceding keyboard render completes; discrete presses retain one-page semantics
and the existing generation guard. There is no internal key-repeat timer or
pending repeat queue. Keyup, blur, document hiding, fullscreen transitions,
close and focus moving into an editable control or another dialog retire the
held-key context. Document acquisition failures expose the protected PDF
fallback without leaving a rejected keyboard task. First/last page actions are
no-ops. The stage remains focusable for document shortcuts and native scrolling,
with its browser outline removed only on the OFP stage; real controls retain
visible keyboard focus and native tab traversal. Its modal dialog contains one
fullscreenable non-dialog `.simbrief-ofp-root` holding both the PDF stage and
its controls, because HTML `<dialog>` cannot be the Fullscreen API target. The
document viewer manages `F` and `Escape`, native fullscreen transitions and a
CSS fallback, an overlay HUD with idle timeout and focus/hover safeguards, and a
single shared scale/fit model for fit width/page/actual size, buttons,
Ctrl+wheel or trackpad pinch zoom, and touchscreen pinch. Unmodified physical
mouse-wheel and two-finger trackpad input scroll the PDF in either axis through
its native stage scrollbar. Safari's stage-scoped GestureEvents provide a
trackpad pinch fallback; touch input stays within the PDF stage, with one-finger
pan and pinch-to-pan handoff. PDF-relative pointer anchors preserve viewport
focus during zoom; the header and toolbar retain a fixed high-contrast palette
and UI scale above the scrollable stage even in fullscreen. The view/download
actions are compact and separate from the administrator's CSRF-protected
conversion form, whose localized help is revealed by hover, focus or tap. The
lifecycle aborts document-only listeners and timers when closed. The original
locally saved PDF is streamed by `cms_gallery_ofp_pdf()` in
`app/controllers/public_media.php` through the distinct `gallery_ofp_pdf` public
route; the old overloaded `media&ofp=1` form remains supported.
`public_gallery_ofp_document_url()` generates a root-relative same-origin
`index.php` link using the actual script mount path rather than configured host
or the legacy image-ID route. The service
`simbrief_ofp_visitor_access_allowed()` permits clean-cookie anonymous reads of
direct-link-accessible public and unpublished source galleries, applies
inherited password/share/NSFW authorization, denies private galleries without a
normal visitor grant and private generated page children, and limits
administrator-only bypass to verified administrators outside anonymous preview.
The controller authorizes before resolving the symlink-safe local manifest and
PDF; both forbidden and true-missing cases return an identical no-store,
binary-safe text 404 with no filesystem disclosure. The explicit route,
public-policy loader and URL generation are covered by a real isolated HTTP
fixture for root and subdirectory installations. Before an automatic fit is
measured, the shared page renderer updates the pan layout to remove manual
viewport-sized gutters. Reset, fit-width and fit-page therefore use current
automatic padding rather than stale zoom margins, including after stage
resizing; the same generation guard and bitmap swap remain authoritative.

Independent gallery PDF originals are owned by `gallery_pdf_documents.php` in
the denied `.gallery-pdf-documents/` source-gallery sidecar, with a compact
index and exact original bytes. General-document links carry gallery and
document identity through the protected same-origin PDF route; OFP links still
use the separate OFP manifest. `gallery_pdf_conversion.php` owns the optional
administrator conversion lifecycle and stores markers in the source gallery's
denied `.gallery-pdf-conversions/` sidecar for both child and append targets.
The marker carries the target gallery identity. The browser renders sequential
PNG pages with local PDF.js and passes them to the existing bounded, resumable
ZIP uploader, which owns progress, acknowledgments and cancellation. Conversion
can create a reserved private child or append after the source gallery's final
ordinary photo. Appending preserves existing photo files and visibility; child
output stays private until explicitly published. Both modes bind conversion
state to source document identity and retain the original PDF. Existing JPG
child galleries remain independent. The former
`simbrief_action=convert_pdf_pages` browser request responds with HTTP 409 and a
reload prompt; its server-rasterizer helper remains only for CLI and test
compatibility consumers and is not called by browser actions. Photo ZIP exports
and gallery-migration transfers do not enumerate manual-document sidecars. Full
filesystem backups must include hidden sidecar directories to preserve originals
and markers; there is no document-specific import/restore flow.


## Browser large-original transport

`app/services/browser_uploads/settings.php` remains the canonical owner of the
effective PHP upload limit, safe request payload (`original_request_bytes`) and
fragment payload (`fragment_bytes`). The latter reserves room for multipart
fields, follows the existing configured ZIP target and is capped at 16 MiB.
`browser_uploads/large_files.php` owns private transfer state and bounded
fragment admission, replay, assembly, integrity verification and expiration.
The authenticated `admin_upload_browser_batch` route dispatches
`large_file_action` commands. Gallery write authorization and actor/gallery
binding apply during begin, fragment admission and finalization. Completed
originals flow through existing canonical PDF, image or attachment registration
owners. The existing ZIP path carries batches of complete images and variants.

General gallery PDF originals and staged images have a 64 MiB logical maximum.
music retains its existing 64 MiB maximum and per-gallery quota. SimBrief OFP
and WinApp/API report limits remain separately scoped at 25 MiB. These logical
source policies apply independently of the HTTP request ceiling. The server
hashes and acknowledges each fragment and bounds its payload to 16 MiB. Finalization
checks exact size and SHA-256 before registration. Staging is private, capped at
64 active records, 512 records and 512 MiB reserved bytes, with a maximum of
4096 fragments per transfer. Receiving sessions expire after 24 hours idle and
committed receipts after seven days. Admission and the existing Maintenance
Center cache task reclaim a bounded number of expired records per pass.

## Admin Gallery Discovery

Filesystem gallery discovery is handled by
`app/controllers/admin_galleries_discovery.php`,
`app/services/admin_gallery_discovery.php`,
`public/assets/gallery-modules/admin-refresh-progress.js`, and
`public/assets/gallery-modules/admin-thumbnail-progress.js`. The Admin dashboard
button starts an Ajax job instead of submitting a long blocking request. The
service stores a short-lived session job, scans a bounded number of directories
per request, tracks candidate folder paths, and returns plain-language review
rows to the browser. The completed table lets the admin import folders in place,
move discovered photo files into an existing gallery folder, or delete selected
unmanaged folders from disk. Candidate rows show user-facing photo counts,
destination previews, visibility, title-duplicate warnings, and the exact effect
of the selected action. Rows that look like existing sibling gallery titles are
highlighted and left unchecked by default. Metadata-only folders without
supported photos are reported as ignored instead of being offered for import,
which prevents empty duplicate rows from stale `gallery.json` files. Import
expansion reuses the same service helper so selected folders are expanded from
the selected subtree instead of rescanning the entire gallery root, filters
already-known exact, case-folded, realpath, and same-title sibling matches, and
refuses paths whose branch contains no supported images. Move actions only
accept unmanaged discovered folders, move supported photo files into the
selected existing gallery folder with unique destination names, scan the
destination gallery, and remove source directories only when they become empty.
Delete actions refuse known database gallery folders and remove only selected
unmanaged directory trees. Thumbnail follow-up jobs are skipped when the import
or move scans zero images, and Ajax failures show the concrete server error
instead of a generic thumbnail failure.

## EXIF/GPS Public Display Policy

EXIF/GPS display is default-enabled globally through
`app_settings.exif_gps_maps_default_enabled`. The nullable
`galleries.gps_map_enabled` column stores only branch-level overrides: `NULL`
inherits, `1` forces display on, and `0` forces display off. The effective state
is resolved by `gallery_effective_gps_map_enabled()` in `app/services/exif.php`,
which walks from the current gallery to its parents and falls back to the global
default when no explicit override exists.

The Admin dashboard renders a shared EXIF/GPS defaults card through
`view_render_admin_exif_gps_defaults_card()`. That card posts to
`cms_admin_exif_gps_settings()`, where the admin can change the global default
and reset all gallery overrides to inherited behavior. The gallery editor uses
the same storage rules with a tri-state select, so the full editor and
side-panel editor do not need separate GPS-display logic. Bulk gallery actions
use the same nullable model for force on, force off and inherit-default
operations. Public map endpoints and GPS-coordinate renderers must call
`gallery_allows_gps_maps()` or `gallery_effective_gps_map_enabled()` instead of
reading `gps_map_enabled` directly.

## Admin Side-Panel Interaction Contract

[PHP scope](app/AGENTS.md#admin-side-panel-interaction-priority) and
[panel lifecycle](docs/ADMIN_PANEL_LIFECYCLE.md) own in-place operation,
delegated rebinding, stable URL, authorized one-click semantics and native
direct-page/no-JS fallback. The existing `data-gallery-side-panel-link` launch
uses the shared right-side panel; update the versioned import when its module
changes. Tests cover enhanced success and absence of reload or navigation.
Retain existing Admin auth, CSRF, scope, path safety and mutation owners.

Verify rendered postconditions before public replacement. A directly observed
physical target card is authoritative when on-page; use aggregated counts only
when legitimate pagination keeps it off-page. Neither auxiliary count drift
nor stale off-page create/delete responses may masquerade as observed state.

Post rendered path/query on the current browser origin, preserving active
sessions on valid aliases/schemes. Return JSON for expired auth or failed CSRF
on JSON routes. Gallery-card deletion diverts accidental PHP display output
to PHP logs, plus Admin log when available; secondary log failure cannot
corrupt the JSON response.

## Gallery Date Ranges and EXIF Suggestions

Manual gallery dates use `galleries.gallery_date` as the start date and
`galleries.gallery_date_end` as the optional end date. The public renderer keeps
single-date galleries compact and only renders a range when both endpoints
differ; visible ranges use an en dash (`–`) between endpoints. Gallery sidecars
persist both values when present, so filesystem imports and migration transfer
preserve the date range.

The Admin gallery dates tool builds suggestions from `images.exif_taken_at`. For
each gallery, it aggregates the minimum and maximum EXIF capture date from
images directly inside that gallery and all descendant galleries. Suggestions
are only advisory: the admin can apply, edit, or ignore each row. Existing
manual date ranges are shown and are not selected by default, which prevents
accidental overwrite of curated dates.

The gallery editor surfaces the same recursive branch suggestion directly beside
the date range fields. The **Apply to this gallery** action persists the
suggested range for the current gallery only, using all images in that gallery
and descendants. Both the full admin editor and side-panel editor use the same
rendered suggestion component and the same `admin_gallery_date_suggestion` POST
endpoint. JavaScript enhances this action through
`public/assets/gallery-modules/admin-gallery-date-suggestion.js`, reads gallery
id, CSRF token and endpoint URL from component data attributes, and keeps
ownership of the From/To inputs plus the compact refreshed suggestion fragment.
A successful enhanced save now returns the canonical Admin mutation envelope
with `gallery.date_range_update`, `panel.workflow=gallery-edit`, and affected
public contexts for both the edited gallery and its owning parent/root. Those
contexts use the persisted gallery `updated_at` value as the observable
postcondition, so the shared side-panel completion coordinator refreshes the
current hero or gallery card from server-rendered HTML instead of treating the
local input update as proof of public synchronization. Enhanced authentication
and CSRF failures remain canonical JSON; normal POST/redirect and classic CSRF
behavior remain available for direct-page or JavaScript-disabled use. The
**Review branch suggestions** link opens `admin_gallery_dates` with
`gallery_id`, limiting the review table to that gallery branch so a parent trip
gallery and its daily subgalleries can be approved from one focused screen.


## Duplicate Photo Detector

The Admin Duplicate Photo Detector follows the same controller, service, view,
and side-panel model used by other gallery maintenance workflows. The gallery
editor exposes **Find duplicate photos** from the Images section with
`data-gallery-side-panel-link` and the `duplicate-detector` workflow name.
`public/assets/gallery-modules/admin-side-panel.js` keeps ownership of the
reusable right-side panel shell, while
`public/assets/gallery-modules/admin-duplicate-photo-detector.js` enhances the
detector's normal POST forms with bounded AJAX continuation and in-panel
mutation actions.

`app/controllers/admin_duplicate_photos.php` requires administrator
authentication before resolving any detector scope. A selected gallery must
exist even for global searches. The **Search all galleries** checkbox is
unchecked in fresh detector forms. When it is off, the server resolves the
selected gallery plus every descendant subgallery from the stored gallery
hierarchy and snapshots those gallery IDs into the immutable session job scope.
When it is explicitly checked, the scope expands to all galleries available to
the authenticated administrator. Continuation requests do not resend or
re-resolve `gallery_id`, descendant scope, or the global flag; they send only
CSRF data, a bounded batch size, and an opaque session job token whose stored
scope controls every later query.

`app/services/duplicate_photo_detector.php` reads metadata already stored in
`images` by the existing scanner and does not reopen every image to extract EXIF
data. A detector job snapshots the highest eligible image id and total row
count, then reads rows in ascending primary-key batches. The default browser
batch is 200 rows and the service caps one batch at 300 rows. Match accumulators
and the image-to-gallery snapshot live in the administrator session for one
hour; cleanup retains at most the three most recently updated detector jobs.
After matching, efficient internal groups are expanded into deterministic
left/right pair comparisons, because persistent review decisions apply to one
exact image relationship rather than every member of a larger group. Pair
expansion considers at most 10,000 candidate relationships per render before
ledger filtering and result pages show 10 surviving pairs at once, preventing
pathological duplicate groups or heavily ledgered groups from causing unbounded
pair-combination work.

Matching rules are deterministic:

- **Exact duplicate**: every member has the same valid non-empty
  `images.checksum_sha256`. SHA-256 equality is treated as byte-for-byte
  identity.
- **Strong candidate signals**: an exact checksum group is additionally marked
  when file size and pixel dimensions also match and meaningful non-empty
  normalized EXIF metadata is compatible. Because checksum equality is already
  exact, this is corroboration rather than a weaker confidence class.
- **Possible duplicate**: the images share a sufficiently complete normalized
  EXIF fingerprint. File size is retained as corroborating evidence but is not
  required to match, because equivalent photos can have different byte sizes
  after upload-path, metadata, or encoding differences. File size alone never
  creates a pair.
- Missing or empty EXIF values are omitted from the fingerprint. Two absent
  values do not become evidence simply because both are absent.
- The EXIF fingerprint normalizes capture time, camera make/model, lens, focal
  length, aperture, exposure time, ISO, and paired GPS coordinates in a fixed
  order. A possible-match fingerprint requires capture time, camera or lens
  identity evidence, and sufficient additional meaningful values.

The result view uses existing translation, escaping, CSRF, public URL,
thumbnail, and database helpers. Each pair shows matching signals and two
labelled image cards. Gallery title and gallery path are links generated through
`gallery_public_url()`. Filename, preview, and gallery-relative file path are
links generated through `image_public_url()`. Context links open in a new tab so
the administrator can inspect the public gallery/photo context without replacing
the Admin page or closing the detector side panel.

### Duplicate review ledger

Migration `database/migrations/202608080001_duplicate_photo_ledger.php` adds two
administrator-owned tables. `duplicate_photo_ledger_pairs` stores canonical
image-id pairs `(image_id_low, image_id_high)` per administrator.
`duplicate_photo_ledger_galleries` stores exact gallery IDs per administrator.
Foreign keys cascade when users, images, or galleries are deleted, so stale
review rows do not survive deleted parents. Generic database maintenance
classifies both tables as protected administrator workflow state; their normal
lifecycle is owned by the Duplicate Photo Detector.

`app/services/duplicate_photo_ledger.php` is the only persistence layer for
these review decisions. An **Ignore this pair from now on** action stores only
the displayed image relationship. Future result generation removes that pair
while leaving other pair combinations from the same internal duplicate group
eligible. Each left/right card also exposes **Ignore all from this gallery**.
The controller accepts the result image ID, reloads the image server-side,
revalidates it against the immutable detector scope, derives its current
`gallery_id`, and only then stores the gallery rule. The browser does not choose
the persisted gallery ID. Gallery rules are exact by design and do not cascade
to descendants, so a parent gallery and any child gallery can be reviewed
independently. **Clear ledger** removes only the authenticated administrator's
pair and gallery rules.

Ledger filtering is applied to completed results and to later searches for the
same administrator. A pair is omitted when its canonical image relationship is
ledgered, or when either image belongs to an exact gallery ID in the gallery
ledger. The ledger is per administrator, so one administrator's review decisions
do not affect another account.

### Side-panel mutations

**Delete this**, **Ignore this pair from now on**, both independent **Ignore all
from this gallery** controls, and **Clear ledger** are normal POST forms for
non-JavaScript/direct-route fallback, but the primary browser pipeline is AJAX.
`admin-duplicate-photo-detector.js` intercepts dynamically injected forms in the
capture phase before generic Admin form handlers, adds the existing AJAX
markers, consumes the controller's JSON response, replaces only the detector
fragment, and leaves the reusable right-side panel open. Durable delete and
ledger writes return the canonical Admin mutation envelope. The detector remains
responsible for its own result fragment, while canonical durable results are
also forwarded to the shared mutation completion coordinator. Ledger mutations
intentionally declare no public gallery contexts because they alter only
administrator review state, not gallery/image presentation. Every AJAX POST
validates Admin authentication and CSRF before any classic login redirect or
plain-text CSRF abort can run, so expired-authentication and invalid-CSRF
failures remain JSON. The controller also requires a completed server-owned job
for pair, gallery, and delete mutations, verifies submitted images or pairs
belong to its result groups, reloads current image ownership, and checks gallery
membership against the immutable job scope. These actions must not call
`window.location`, assign `location.href`, reload the page, or introduce a
browser confirmation dialog unless explicitly required by a future feature. The
module import is cache-busted whenever this interaction contract changes so
deployed browsers do not fall through to stale POST behavior.

Per-image deletion still delegates to `delete_gallery_images()` so original-file
deletion, image-row deletion, thumbnail/DNG derivative cleanup, title-picture
cleanup, path boundaries, and existing mutation semantics are reused. Successful
deletion also prunes the image from the persisted detector job before the panel
fragment is rendered again. Ledger actions never delete or modify gallery/image
content.

Older rows with missing checksum/EXIF scanner metadata should be refreshed
through the existing **Scan/import images** workflow, which reuses
`app/services/image_scanning.php` and the existing EXIF extraction pipeline.


## Gallery Migration and API Transfer

Gallery migration is implemented by:

```text
app/controllers/gallery_migration.php
app/services/gallery_migration.php
app/views/admin_gallery_migration.php
public/assets/gallery-modules/admin-gallery-migration.js
public/assets/gallery-modules/admin-side-panel.js
```

The migration feature exchanges manifests and assets between two gallery
installs. It supports receive status and completion endpoints so a transfer can
compare already-present files and avoid re-sending successful assets after
reconnects.

The gallery editor exposes target-pull directly under **Media → Import
gallery**. `tab_documents.php` prepares the import fragment only when the
existing `gallery_migration` capability is effective, and the shared migration
view renders only the pull form there. The full bidirectional tools remain in
the API area's advanced disclosure. Source API-key controls expose a separate
canonical absolute `gallery_migration_manifest` URL using the current mount;
the API key selects the source gallery, so credentials never belong in that URL.
This adds no schema, route, runtime module or transfer protocol.

The Admin migration endpoint is a JSON-only enhanced workflow. Authentication,
CSRF, missing-gallery, expected step failures, and success responses therefore
remain JSON and do not redirect the injected editor to a standalone Admin page.
`target_pull` is a local persistent mutation as soon as the source manifest is
accepted because `gallery_migration_prepare_target_job()` creates a child tree
below the receiving gallery before asset transfer finishes. The receiving
parent's settings remain unchanged. Pull-manifest and pull-complete responses
carry canonical mutation metadata and public contexts for the receiving parent
and imported root, using their current canonical URLs.

`admin-gallery-migration.js` owns transfer progress, reconnect/status handling,
cancellation, and log markup while transfer is active. When it runs inside the
gallery side panel, it forwards canonical local pull results through
`php-gallery:auxiliary-mutation-success`. Completion and partial failure after
manifest acceptance request public synchronization with `refreshPanel: false`.
The current editor and its import form remain mounted, retaining progress,
credentials, the selected Media subsection and independent gallery drafts.
The shared coordinator owns public invalidation; the workflow keeps local
progress and error feedback. Source-push
completion emits a typed remote mutation result but declares no local public
contexts.

The import uses Theme glass surfaces and compact transparent actions. Native
help disclosures opt into `gallery-media-panels.js` for trigger anchoring,
viewport bounds, outside/Escape dismissal and focus restoration, including
dynamically inserted forms. Native forms use POST even without enhancement to
avoid putting API keys into query strings; transfer orchestration itself remains
JavaScript-only, with an explicit no-script explanation.

## Flight recording and protected report delivery

Route via [WinApp owners](CODEMAP.md#winapp-source-ownership),
[recording and reports](winapp/README.md#flight-recording-and-reports),
[saved PDFs](winapp/README.md#manual-completion-and-saved-pdfs) and
[plan analysis](winapp/README.md#plan-versus-actual-analysis-and-completed-flightplan).
Keep simulator, native UI, installed upgrade and source/fixture evidence
distinct. [Report qualification](TESTING.md#flight-recording-and-report-delivery)
and [legacy recovery](docs/COMPATIBILITY_LIFECYCLE.md#windows-flight-recorder-report-delivery-and-revocation-lifecycle)
define their evidence boundaries.

Flight telemetry is local-first and read-only. `flight_telemetry.py` uses
`simconnect_flight.py` for MSFS 2020/2024. Separate the recorder's ordered
observations and [OBS live read](docs/WINAPP_OVERLAY.md#desktop-flight-acquisition)
from per-photo location and UTC writes. `flight_simbrief.py` imports the exact
latest or archived plan without replacing telemetry. `flight_navdata.py`
keeps bounded private AIRAC/SQLite evidence. Cached OSM tiles and vector
recorded/planned routes retain attribution and an offline fallback. Report
map raster size derives from physical placement at 300 dpi.

`flight_data.py` normalizes recorded evidence. `flight_comparison.py` makes a
second bounded streaming pass, retaining phase totals, metric-specific covered
simulator time, signed/absolute/squared errors, bounded histograms, graph-only
points and ordered OFP passages. Analysis does not access the network or
persist. Airport anchoring, continuous timing, fuel mass and compatible
pressure gate claims independently. Older sessions and absent simulator
channels stay readable without fabricated fields. Timed OFP altitude/fuel uses
corroborated takeoff and simulator clocks on the host-elapsed plots. Without the
time anchor, labelled positional comparison needs at least two ordered fixes
within 10 NM of captured legs. Keep discontinuities and explained missing
inputs. Render a completed flightplan last in every edition. Optional planning
pages preserve dispatch/loading/fuel/weight/schedule as planned evidence.
Regeneration binds the loaded OFP to the selected saved flight before admission,
separately from future-flight readiness. New reservations may add flight
number/ICAO without changing saved filename or receipt identities.

`flight_jobs.py` owns workspace leases, preferences and plan persistence.
Passive saved-PDF browsing tolerates absent pypdf with unknown page count.
`flight_render.py` spawns at most four language workers from one immutable
analysis. Parent prepares the shared map PNGs once, owns progress and journals
actual completion order. Children receive only normalized data, map bytes and
reserved paths. ReportLab fonts and rendering state remain isolated. Cancel
queued work, join running atomic writers and retain recoverable outputs before
returning. `flight_workflow.py` admits delivery only after the joined
complete-set barrier. Credentials and receipts stay in the parent and frozen
startup uses the launcher's existing freeze support.

The Qt catalog sorts typed UTC/count/name keys without rebuilding the tree.
Restore expanded and selected identities after refresh. One revision lists
files directly, multiple revisions group by descending numeric revision
independent of heading direction. Aggregates use cached descendants. Grouping
does not change file IDs, paths or receipts. Historical OFP details follow the
selected flight rather than current/next-flight readiness. Keep explicit
invoking-window parenting for dialogs.

Use [durable Stop, Finish and Revoke](winapp/README.md#flight-recording-and-reports)
and [saved-file delivery](winapp/README.md#manual-completion-and-saved-pdfs).
Stop owns Watcher, UTC, recorder, accepted photo drain and required report
delivery. Leave unrelated AI/Import/preflight and configured key intact.
Confirmed Revoke also stops other authenticated producers and finishes
accepted work before scoped server revocation. Never restore irreversible
consent silently. Keep local artifacts, retry or explicit local-only recovery,
phase and elapsed time, and ETA only for measured work. One-click Finish
authorizes its exact final barrier and four editions, applies the loaded OFP
only to its current/sole pending flight and keeps incomplete telemetry intact.
Automatic completion hides progress only after its owning worker completes,
including local credential cleanup. Separate saved-PDF upload/direct key
management keep their confirmations. Fixture revoke uses mocks, never live
revocation during source verification. Defaults remain recording/report ON,
EN/CS/DE/SV, explicit per-flight opt-out and no invalid-session empty report.

For gallery-scoped key use the [status](docs/API.MD#flight-report-status) and
[upload](docs/API.MD#flight-report) wire contracts. Inventory negotiates
`flight_reports_v1`; authentication captures the exact gallery without Admin
cookies. [Delegated delivery](docs/COMPATIBILITY_LIFECYCLE.md#linked-flight-report-delivery-and-document-titles)
instead needs same-gallery approved upload authority, reauthorized under the
gallery lock. Read-only links and saved legacy keys confer no delegated scope.
Check exact identity, language, checksum and bytes through status before
retry. Unknown receipt or unsupported server retains the original locally.
Reports are protected PDF documents inheriting gallery access and visibility.
They add no schema, contain no raw telemetry and remain distinct from OFP.

## Upload Automation and Windows Watcher

Use [API wire operations](docs/API.MD), the
[durable queue](docs/UPLOADER_QUEUE.md), [Watcher boundaries](docs/WATCHER_LIVENESS.md),
and [WinApp ownership and tests](CODEMAP.md#winapp-source-ownership).
Browser account linking uses [readiness and exact issuer](#public-native-client-discovery);
eligible installations may advertise linking. Optional/unsupported discovery
does not disable or rewrite existing gallery-key configuration. Preserve
[mixed-version manual upload](docs/COMPATIBILITY_LIFECYCLE.md#winapp--optional-discovery-and-mixed-version-upload-compatibility)
and [query-first fallback](docs/COMPATIBILITY_LIFECYCLE.md#winapp-1--query-first-upload-api-and-narrow-clean-route-fallback).
Offline access requires explicit consent and a supported user vault. Local
binding keeps issuer, account and scope only. One exact reconnect holds the
cross-process lock and fence through refresh, identity verification and
credential readback. Unknown or failed replacement fences prior reuse.
Local forget removes saved access without server revocation or necessarily
closing the active session. Use [browser account recovery](winapp/README.md#browser-approved-gallery-account).
Retain platform and power-loss qualification limits.

The classic automation entry points are:

```text
app/controllers/upload_automation.php
app/services/upload_automation.php
public/assets/gallery-modules/admin-side-panel.js
winapp/gallery_watch_upload.pyw
winapp/requirements.txt
```

The controller, service/model and gallery-key API own admission. The hashed token fixes gallery authority without
Admin cookie dependence. Verify [ingestion schema](docs/AGENT_SCHEMA_POLICY.md#destructive-and-ingestion-workflows)
before source/derivative writes. Keep wider issue/authentication readiness and
narrow verified revoke distinct. [Client thumbnail modes](winapp/README.md#thumbnail-modes)
and the [multipart contract](docs/API.MD#upload) retain per-size JPG/WebP in one
request where supported. Modern WebP policy skips otherwise valid JPG extras;
legacy keeps both. Never refuse the original or force server derivatives solely
because a valid extra differs from policy. Decoder/unsupported-format fallback
remains per item. The Watcher keeps exact FIFO, source preservation and target
ownership through physical completion and receipt, not mere request return.

The default-OFF [UTC configuration](winapp/README.md#sync-utc-time-while-watching)
uses one isolated native writer, independent of recorder/location and without
Gallery API changes. OFF withdraws later admission and leaves admitted work
owned through real release. Verified state, fresh correlated samples, timing
and readback govern correction; no production claim of 2020/2024 ordinal
setter or Weather-mode behavior follows from fixtures. Capture and tray start/
stop share the same actions. Hide-to-tray keeps admitted work. The
[metadata contract](winapp/README.md#simconnect-metadata) owns OPEN
KittyHawk/11 and SunRise/12 strategies, bounded unknown detection, camera to
aircraft fallback, request IDs, packet limits, optional caller deadline and
the retained physical slot. Safe local diagnostics and historical
`sim_camera_*` multipart names remain. Optional acquisition failure cannot
block photo upload. Build verifies the native DLL exports and exact bundled
x64 payload. See [runtime and installer](winapp/README.md#windows-installer).

Installed updates use the independent numeric WinApp asset version, not CMS
tags or repository markers. Bounded stable-release discovery verifies the
highest newer candidate; duplicates require matching size and digest. Trust
the asset digest or exact same-release `winapp-update.json.assets[]` match by
name/version/size/SHA-256. Refuse an unverifiable highest candidate without
downgrading. Restrict HTTPS repository/CDN origins, exclude Gallery credentials,
and publish only verified bytes from a unique owned partial. The [update owner](#winapp-updater-and-installed-verification)
keeps the hourly persisted automatic versus manual check, actual byte progress,
cancellation and 120-second capture drain with verified continuation.
Ordinary helper wait observes exact native process release. **Explicit Force
Quit**, offered after 30 seconds, requires verified registered process, original
handle/object and same Windows account/session. Setup independently verifies
occupancy and replacement access. Native UAC, failure and 3010 reboot retain
their typed durable outcomes; restart only after verified installed PE version,
as the original user. No automatic force or rollback. Source mode offers
verified manual launch. Build checks actual bundled x64 CPython 3.14 patch,
implementation and pointer width through the pre-GUI exact native report before
Inno Setup. Source/build/performance share constraints and retain measured
dependency identity. Keep actual installed verification separate from mocks.

Admin token forms remain in the Gallery editor. The authenticated Admin/CSRF
owner emits the canonical mutation envelope with `panel.workflow=gallery-edit`,
empty public contexts and the server-provided refresh URL. The shared
completion coordinator refreshes only the credential fragment while the panel
stays mounted. Token changes never refresh public gallery content. Retain the
ordinary direct/no-JavaScript POST/redirect and one-time credential display.
See the [panel lifecycle](docs/ADMIN_PANEL_LIFECYCLE.md).

## Telemetry Model

The existing public request-maintenance bridge registers a telemetry-only
handoff
for successful home/gallery/smart-gallery HTML GETs. The shared socket transport
posts to the configured installation origin with its token in a private header,
without waiting for worker output. The visitor keeps the lightweight existing
`site-request-trigger` closure; the separate `domain-site-maintenance` route
owns
central-claim checks, schema validation, throttling, locking and retention SQL.
No new runtime module is introduced. The expected public route/file counts were
an implementation estimate; exact plan comparison reports structural changes
for review.
Cache continuation retains its ticket and runtime-availability gates while
sharing
the same transport. Preview, asset, unsuccessful and non-GET requests do not
admit
telemetry work. External cron is optional; traffic supplies execution
opportunities.


SQL diagnostic retention is independent of usage retention (default seven days).
The telemetry model owns atomic normalized daily replacement and historical
compaction. The existing locked maintenance service advances a separate daily
compaction cursor only after successful commit. Composite UNIQUE keys preserve
logical aggregate identity while short physical primary keys reduce secondary
index replication. See DATABASE.md for upgrade and storage-reclamation limits.


Telemetry is opt-in/configurable and anonymized. It is implemented by:

```text
app/services/telemetry.php
app/services/telemetry_privacy.php
app/services/telemetry_settings.php
app/services/telemetry_rollup.php
app/services/database_observer.php
app/controllers/telemetry.php
app/controllers/admin_telemetry.php
public/assets/telemetry.js
public/assets/usage.js
```

Telemetry tables store sessions, events, hourly rollups, daily rollups, database
query metrics and maintenance job runs. Privacy helpers bucket or hash sensitive
values.

## Maintenance Center Orchestration

The Admin Maintenance Center is the central browser-driven orchestrator above
the existing specialized maintenance owners. Native Installation, System tools
and Gallery consistency tabs separate installation jobs, the former Overview
tool groups and report-first media analysis. Their controllers prepare only the
selected tab. Existing specialized owners still execute thumbnail/cache work,
Trash, Telemetry, Logs and Database Maintenance. The main
module is split to keep policy and workflow readable:

```text
app/models/maintenance_center.php
app/services/maintenance_center.php
app/services/maintenance_center/registry.php
app/services/maintenance_center/analysis.php
app/services/maintenance_center/execution.php
app/services/maintenance_center/status.php
app/controllers/admin_maintenance_center.php
app/views/admin_maintenance_center.php
public/assets/gallery-modules/admin-maintenance-center.js
public/assets/styles/admin-maintenance-center.css
database/migrations/202609200004_maintenance_center.php
```

Each analysis/execution HTTP step injects the request-local Core kernel loader
from the controller. `maintenance_center_task_runtime_modules()` maps the task
and phase to reviewed existing `site-maintenance-work`,
`archive-maintenance-work`, `domain-admin-thumbnails`,
`domain-admin-database-maintenance` or `gallery-pdf-documents` modules, loaded
before the dynamic task callback. The optional null loader supports
full-bootstrap CLI/test consumers with dependencies already present. Migration
inspection is read-only: a missing ledger or inspection failure is pending work,
and only explicit migration runners create the ledger.

The lifecycle is persisted as `analyzing -> ready -> running <-> paused -> completed|failed|cancelled`. Analysis writes only its own job checkpoint while inspecting the installation read-only. A finalized plan binds the application version, applied migration revision, and Maintenance Center registry revision. The browser may review and change selectable plan options, but execution authorization and dependency expansion are recalculated from the server registry.

`maintenance_jobs.lock_key` is a nullable unique durable mutation claim. Only a
running or paused central job owns `lock_key=central`; analyzed plans do not
block ordinary maintenance. A short-lived MySQL advisory lock serializes
individual browser steps for the same job, which prevents two tabs from
advancing one checkpoint concurrently. Automatic `site_maintenance` checks the
durable claim before its first mutation slice and yields while the central job
owns it. Existing subsystem locks remain authoritative inside their own owners.

Execution is bounded and checkpointed. Telemetry follows its existing `has_more`
contract, Trash uses bounded purge/reconciliation, thumbnail orphan metadata is
deleted in bounded batches, logical database cleanup delegates to its resumable
owner, and physical database maintenance executes at most one server-selected
table per HTTP request. Before an indivisible `ANALYZE TABLE` or
`OPTIMIZE TABLE`, the table cursor and an `atomic_inflight` marker are
persisted. If the browser response is lost after the statement commits, the same
table is not blindly replayed on retry. Large or currently ineligible tables are
skipped after an immediate server-side inventory/policy recheck.

The execution step records activity for an unfinished slice. For a terminal
slice, task advancement records its activity with the completion checkpoint.
An executor activity keeps its task context and warning severity. A completion
without an executor message uses the task completion fallback. The job-level
completion entry represents a separate transition.

Download/cache cleanup is also split into one owner per browser checkpoint:
manifest metadata, legacy download artifacts, then generated ZIP cache. These
owners are independent optional optimizations. A hosting-specific failure in one
owner records only a bounded operation name, exception class, stable error code,
and duration, marks that owner skipped, preserves already completed cleanup, and
continues with unrelated maintenance. Raw exception messages, SQL, credentials,
private paths, and traces never enter the job state or lifecycle log.

The central cache lifecycle opportunity admits at most 32 persisted browser
slices. It respects due/retry dates and carries admitted unfinished region keys
or a legacy cycle ID across requests. Completed discovery is a regional result,
not whole-cache completion; completed healthy regions are not forced to restart.
When no work is admitted, an owner is unavailable, or the central bound is
reached, later tasks continue and outstanding cache journals remain intact.
One bounded lifecycle event records completion or deferral with the reason,
slice count, coverage and pending bytes. Status reads share the optional-owner
failure boundary. The browser queues pause/cancel behind an active request;
cancellation consumes its durable flag through one guarded final step before
presenting the terminal status and releasing the central claim.

Cancellation is cooperative and takes effect between bounded operations. It does
not roll back already committed cleanup and cannot interrupt a currently
executing MySQL table operation. Completion requires the registry `verify` task
to finish and stores a bounded before/after report in the job state. Terminal
job history is retained for operator diagnostics and removed in bounded batches
after the configured central retention period.

## Logging and Diagnostics

Admin logs are stored in `admin_logs` and handled by:

```text
app/services/logs.php
app/controllers/admin_logs.php
```

Logs support category, severity, status, subject, request id, route, method,
AJAX flag and fingerprint fields. This gives enough structure for an admin
diagnostics UI without requiring an external log server.

The export jobs panel reads the installation-wide quota again when an active
job reaches a terminal state or the operator cancels or deletes a job. Newer
quota reads supersede earlier requests from the same panel.

Completed multipart ZIP jobs can stream a ZIP32 bundle with the verified
manifest followed by the numbered parts. The outer archive uses STORE so each
inner file matches the SHA-256 in the manifest. The same job lease protects
verification and output from deletion. Preflight reads one file at a time,
computes its SHA-256 and CRC-32 together, and stops at the verification budget.
Output reads the same retained files and writes no temporary archive or DB
export. A transfer uses the hosting server's normal download limits. On slower
storage or connections the individual parts stay available for retry.

Admin Logs resolves time ranges against the PHP application timezone used by
the log table's local DATETIME column. Date-only end values include the entire
selected day by using the next calendar midnight as the exclusive boundary.
Explicit times have minute precision and the end time is exclusive. Elapsed-time
presets project onto local wall time across clock changes, omitting skipped
times. A local DATETIME matches when either occurrence of an ambiguous time
falls inside the requested interval.
The same timestamp predicates apply before grouping, pagination and export.
Resumable jobs persist the resolved bounds at admission, including relative
presets, so later slices use the same interval.

Browser telemetry groups contributions with identical normalized hourly keys
within one write transaction. Plain decimal samples are rounded individually to
the storage scale and summed as integer ten-thousandths. Other numeric forms
retain their original SQL conversion path. Raw rows and session accounting
keep their existing semantics.

Telemetry collection failures use independent bounded incident slots for
browser and server producers. A confirmed successful write can recover the
corresponding slot. Warmup refusals record bounded expected observations for
disabled, busy and empty requests. Their existing response values and successful
work and error diagnostics remain available. Automatic update completion
records a recovery reference only when a previous failure belongs to the same
job, and writes the operator log message in English.

The targeted public photo-tag mutation reports persistence failures as
`image.public_quick_tag_failed`. Its constant-message Admin event records only
the validated physical gallery/image IDs, add/remove operation, exception
class, and bounded PDO SQLSTATE/driver code when applicable; its subject and
route identify the physical image and `admin_public_update_image` endpoint.
It omits tag names, request tokens, raw SQL/PDO text, and credentials. The
controller checks the `admin_log_event_result()` receipt and writes a fixed
failure prefix plus the validated receipt code to PHP's configured error log
only when Admin-log persistence fails. This preserves an operator-visible
signal without changing the mutation response or exposing request secrets.

## Generated HTML

The shared document layout, page views and component renderers emit readable
UTF-8 HTML with LF line breaks. Use four-space indentation for nested blocks
and blank lines between major sections. Shared fragments keep the indentation
of their own view. Put complex opening tags on multiple lines at attribute
boundaries. Aim for 100 columns where markup divides naturally and treat 120
columns as guidance. Keep URLs, srcset values, tokens, SVG paths and other
indivisible values intact. Use short uppercase English comments for major
regions and sentence case for the component groups inside them. Give each
anchor one preceding blank line and align it with the block it describes.
Emit an anchor only for a block present in the response.

Counts describe the rendered group, such as the number of photo cards on
the current page. Take them from the already authorized render collection
or stylesheet plan. Language hints use the fixed built-in language codes.
Leave authored text, private identifiers and unreleased content out of
comments. AJAX media panels use the same comments as their full-page
counterparts.

Add line breaks at the PHP emitter, where the view knows which whitespace is
structural. Keep text and inline element boundaries together, including
Markdown fragments and the contents of preformatted elements, SVG text, styles
and executable scripts. Format standalone JSON and JSON-LD with their existing
script-safe escaping. Keep decoded configuration, attributes and ordered
assets consistent between full documents and refreshed fragments.

The registered workflow and rendering tests check document structure, native
photo markup and decoded configuration. The authored-source advisory policy
in [Code readability](docs/CODE_READABILITY.md) covers PHP source. See the
[generated HTML fixture comparison](TESTING.md#generated-html-source-522-p2-e)
for the response checks.

### Crawler metadata

The public controllers normalize authorized descriptions with the shared
description owner's plain-text projection. Location, language and access
remain the responsibility of the existing request and media URL owners. A
direct photo can use its visible caption for the document description while
its native link opens the gallery on that photo. The gallery document keeps
its canonical URL. Smart Gallery and tag landing pages offer their authored
descriptions to search engines. Home uses the site title and canonical URL.

Open Graph and X receive their own social text and image properties. Each
Open Graph image describes the reachable rendition and its recorded size,
MIME type and alt text. JSON-LD reports the gallery and authorized photo page
URLs as well as the media URLs. It obtains content dimensions from the same
source or thumbnail metadata used to select the rendition. When the legacy
path has only a URL, omit the dimensions. See the [SEO compatibility
contract](docs/COMPATIBILITY_LIFECYCLE.md#public-crawler-metadata).

## Public Assets

The layout controller prepares the ordered visitor and Admin stylesheet plans.
Both authorized Admin documents and public pages with Admin overlays include
the table and list primitives from `ui-table.css`. Visitor PDF and music lists
use their existing feature styles in `lightbox.css`. Anonymous preview uses
the visitor plan. Feature styles that also support injected Admin fragments
stay available when the Admin shell can mount those fragments.

The generated Theme stylesheet applies the saved language selector preset
within the public header. The normalized declarations contribute to its
immutable URL so a saved design change invalidates that CSS. Installed Custom
CSS and Live Visual CSS preview contexts retain the same inline precedence as
before. The Admin language designer keeps its local, unsaved preview values.
The shared tag styles own the scrollbar height formula. Each scrollable tag
list supplies its normalized row count to CSS and its existing JS data hook.

PDF actions use `currentColor` and the presentation rules in `lightbox.css`.
Multi-document panels render the View and Download geometries once as SVG
symbols scoped to the gallery and panel surface. Their references resolve
within the document, including when a panel arrives in an AJAX fragment. The
external description-link brand sheet stays under its existing asset owner.

The visitor entrypoint selects optional modules by prepared feature markup.
The deferred Lightbox bootstrap can load without the music player. Its
failure cleanup uses the same revisioned player as the playlist when one is
present. Full Lightbox activation keeps its music dependency for synchronous
playback and presentation controls. Visit Progress, map, PDF and thumbnail
initialization retain their existing entrypoints and revision contracts.

| File | Purpose |
| --- | --- |
| `public/assets/styles.css` | Main public and admin styling. |
| `public/assets/gallery.js` | Gallery UI behavior, search, maps, inline admin behavior and related browser interactions. |
| `public/assets/gallery-modules/admin-gallery-date-suggestion.js` | In-place apply workflow for the reusable per-gallery EXIF date suggestion component in full editor and side-panel contexts. |
| `public/assets/gallery-modules/admin-duplicate-photo-detector.js` | Bounded scan continuation plus delete, pair-ledger, exact-gallery-ledger, and clear-ledger AJAX actions. All refresh only the detector fragment and preserve the existing side-panel shell; POST/redirect remains fallback-only. |
| `public/assets/styles/admin-duplicate-photo-detector.css` | Responsive Admin and side-panel presentation for pair comparisons, linked context, ledger controls, previews, metadata, confidence badges, and progress. |
| `public/assets/gallery-modules/admin-refresh-progress.js` | Ajax progress workflow for Admin filesystem gallery discovery. |
| `public/assets/telemetry.js` | Telemetry event capture. |
| `public/assets/usage.js` | Usage collection helper. |
| `public/assets/custom.css` | Public custom CSS entry. |

Keep JavaScript vanilla unless the project explicitly adopts a front-end
dependency system.

## Centralized Operational Configuration

`app/configuration_defaults.php` is the canonical source for deployment-tunable
numeric runtime policy used by public downloads, browser uploads/rebuilds and
shared raster decoding. `app/bootstrap/configuration.php` merges those defaults
underneath local `config.php`; modules use
`cms_runtime_limit(<stable dotted key>)`. Existing installations need no
configuration rewrite.

`app/policy_constants.php` is the dependency-free immutable PHP policy owner in
the `Gallery\Core` namespace. Protocol/schema vocabulary, security invariants
and
non-tuning hard bounds must not become writable settings. Consumers explicitly
load/import the required definitions; module entry points retain compatibility
imports, shared types and ordered part loading. This supersedes the older
recommendation to scatter immutable runtime policy beside individual features.
Historical standalone migrations retain frozen protocol literals where replay
must not depend on later application definitions; document that relationship.
Do not invent constants for syntax, loop initialization or arbitrary fixture
data.

Browser code receives only its reviewed public policy subset, through prepared
view-model data or focused immutable asset policy modules. Never serialize
server
configuration wholesale. Independent CLI/early-runtime tools must not acquire an
application-bootstrap or database dependency just to read an invariant.
Each definition explains type, units, scope, consumers, rationale and relevant
compatibility/security limits. Equal numbers with unrelated meanings remain
separate policies. The source-contract inventory records remaining migrations;
its successful scan is not a claim that the whole legacy tree is normalized.

The same merged configuration exposes an optional
`download_security.capability_secret`. It is blank by default. Stage 2
capability signing therefore derives a purpose-separated HMAC key from the
existing stable `visitor_vote_secret` (falling back to `setup_key` only for
legacy/manual configurations), which keeps existing installations
update-compatible and avoids a repository-shared secret.

## Gallery mutation and editor integrity

Ordinary creation preserves existing catalog ownership when storage is missing
or
unobservable; reconciliation is explicit. See
[catalog reconciliation](docs/GALLERY_CATALOG_RECONCILIATION.md).
Image moves persist intent and an ownership-transaction commit marker before
recovery decides whether to finish or compensate. Original files are physically
renamed and checked against their journaled identity before ownership changes.
Uncertain identities are preserved, never overwritten. Safe failure categories
appear in Admin health; private diagnostic context stays in trusted Admin logs.
See [image move recovery](docs/IMAGE_MOVE_RECOVERY.md).

Base-gallery edits use a dedicated decimal revision, a short atomic reservation
and connection-owned operation lock spanning subsequent side effects. Database
model writers advance revisions explicitly for all supported gallery updates;
filesystem-first writers must acquire the same outer lock before touching
targets. The migration
and deployment prerequisite are documented in
[edit concurrency](docs/GALLERY_EDIT_CONCURRENCY.md), including the current
writer inventory and still-inactive filesystem-fence rollout. This does not version
every
independent tag, translation or Smart Gallery entity.

WinApp keeps the once-only revision snapshot primitive separate from its bounded
field-intent coordinator. Each save obtains a fresh complete baseline. Authorized
readback can confirm a lost reply; a definite conflict can retry only the selected
field. An uncertain response permits another conditional write only while the
complete baseline and revision remain unchanged. Changed unknown state preserves
an editable draft and cannot authorize replay. Editors yield to the native event
loop while their network worker runs. Capture destination restoration performs
the standard upload-history admission and mode publication off the GUI thread, followed by
an exact mode/account/scope readback before updating native controls.

Media-renamer filename fitting shortens descriptive placeholder expansions before
numeric identity tokens. Candidate pages carry bounded ID/sequence-position pairs;
the browser forwards those original positions with each physical batch. Replanning
still checks current ownership, disk collisions and derivatives immediately before
execution, but earlier filename changes cannot reorder later sequence numbers.
Analysis remains database-only and detail/report filenames stay lazy.

The layout compatibility callback runs during standalone installation as well
as configured upgrades. It acquires/releases the canonical writer lock on its
explicit migration PDO, so it needs neither `db()` nor a full application
bootstrap. Before `config.php` exists it resolves the installer-owned gallery
directory; afterward it uses the configured gallery root. A busy or unverified
lock leaves the callback pending before layout mutations.

The Admin panel composes open-generation ownership with the existing mutation
completion coordinator. Drafts are bounded in memory and exclude private fields;
the submitting form receives its acknowledged revision before delayed refresh.
See [panel lifecycle](docs/ADMIN_PANEL_LIFECYCLE.md) and the bounded
[gallery picker](docs/GALLERY_PICKER.md). The responsive and progressive public
thumbnail pipelines remain supported.

### Gallery title-picture selection

The Images editor's star mutations use the existing authenticated bulk-image
route and the gallery editor service/model ownership chain. A writer lease
serializes validated direct-image selection updates; `cover_image_id` remains
the first selected ID for existing consumers, while nullable ordered
`cover_image_ids` distinguishes legacy behavior, Automatic (`[]`), and a manual
multi-selection. Automatic mode selects up to two eligible direct photos and
fills remaining slots from accessible descendants through the existing
`gallery_cover_collage_images()` and thumbnail pipeline. Public resolution
rechecks image visibility and gallery access without Admin bypass.

The star response reports authoritative selected IDs and mode. The browser
updates star controls in the current panel and uses the canonical mutation
coordinator to refresh affected public fragments against a fingerprint of the
primary ID, ordered selection, and uploaded-cover path. It preserves the open
editor state while that public refresh runs. On failed or ambiguous responses,
read the current editor state before retrying because persistence and response
construction are separate failure points. The selection migration is an
explicit write prerequisite; unknown schema readiness fails closed. See
[the title-picture contract](docs/TITLE_PICTURE_SELECTION.md).

## Public Download Capabilities

This section remains the server download contract. [Viewer download boundary](docs/VIEWER_SECURITY_FOUNDATIONS.md#public-download-capability-boundary)
owns identity separation, [Smart downloads](docs/SMART_GALLERIES.md#downloads)
own query membership and [public SEO URLs](docs/SEO_PUBLIC_URL_CONTRACTS.md)
own route-query admission. Keep action bearers separate from Viewer identity,
and reauthorize the current resource/source even on reusable hits.

**Authority.** `download_capabilities.php` issues bounded versioned
`v1.<base64url-json>.<base64url-hmac>` HMAC-SHA-256 tokens over resource type/ID,
scope, issued/expiry and nonce. Default six hours. Bound before decoding;
`hash_equals()` and validation deny tampering, expiry, out-of-skew future issue
and wrong resource/ID/scope. No database state.

**Request boundary.** Hero forms POST resource ID and short-lived `legacy`
scope for explicit bounded builder fallback. Browser enhancement instead
starts `download_gallery_start` or `download_smart_gallery_start`, obtaining
`progressive` only. Progressive manifest/source requests use
`X-PHP-Gallery-Download-Capability`; bounded query transport is compatibility
only. Private/no-store and no-referrer. Validate method and bounded decimal
parameters, signature/expiry/scope, resource lookup and current authorization,
then revision, cache, bounded work and transfer. Progressive routes GET only
(HEAD 405). Legacy GET/HEAD remains authorized confirmation-only, never manifest/
ZIP work. Actual builder POST checks `legacy` scope and authorization, hard
file/byte cap and live source sizes against snapshot and
`download.legacy_max_source_bytes`. A stale manifest cannot undercount bytes.
Progressive scope cannot build legacy and start returns no legacy bearer URL.

**Canonical build.** Physical combines subtree structure signature and authorized
legacy manifest fingerprint. Smart result identity includes ordered source
image ID, stable version, entry path and size; rederive before publication to
reject result drift. No source body hashing for identity; exclude tokens, client/
request IDs, host and unrelated parameters. Under private `.legacy-build-state`,
nonblocking exclusive per-key `flock()` and shared global slots permit bounded
ZIP preparation. Completed hit before or after lock skips global slot. Process
exit releases kernel leases; inert files do not hold them. Busy returns 503
with bounded Retry-After (defaults: 2 slots, 5 seconds). Release admission
before transfer, no transfer throttle. Use unique partial and atomic rename.
No daemon/schema/external queue.

**Immutable artifacts.** `download_artifact_cache.php` owns private
`legacy-artifacts`. Key uses resource type/ID, revision/result fingerprint and
canonical build key. Store bounded identity, creation, archive bytes and expected
entries only, without bearer, visitor/client identity, URLs or source paths.
Finish/close ZIP, validate expected count, persist metadata and atomically
publish complete directory. Check current POST authority first; a hit skips
construction and slots. Protect live build/serve with `flock()`.
Cleanup only managed partials, old revisions, expired Smart results and stale
coordination. Retention physical 7 days, Smart 24h, partial 6h, inactive
coordination 24h. Reserve completed+active managed bytes under
`download.legacy_artifact_cache_max_bytes` and
`download.legacy_artifact_free_space_margin_bytes`. Capacity refusal is 507
and `download.legacy_cache_capacity_refused`.

**Manifest cache.** `download_manifest_cache.php` stores capability-free
normalization under private `.download-manifests`. Key = resource type/ID and
current authorized content revision, never nonce, request/visitor/client,
User-Agent, Host or query extras. Physical revision binds authorized ordered
set and stable DB source identities; Smart uses bounded current canonical
result. Validate capability/lookup/authorization/dynamic membership before
cache. Miss checks file/realpath containment/size, then writes atomically.
Hit reuses entry path/ID/version/size and injects current URLs only. Both
physical/Smart source routes admit non-secret `mr` and `s` guard hints:
mismatch invalidates exact cache revision and returns 409 only after normal
authorization and verified cached image/version/expected-size tuple. Arbitrary
size hints cannot evict other entries. Header and compatibility query bearers
never enter cache; security logs record path and `?[query-redacted]`, separating
unexpected parameter names from any bearer values. Cache error returns the
authorized in-memory manifest, never extra/public filesystem fallback.
`site_maintenance_process_cleanup_step()` bounds manifest and legacy/ZIP cleanup.

Manifest diagnostics report candidate gallery/image rows, explicit file/size/
realpath counters, time and memory; active Admin test adds exact SQL delta in
`download_manifest_profile`. Headers are `X-PHP-Gallery-Manifest-Cache: hit|miss|bypass`
and bounded Server-Timing. Keep credentials and raw client IDs out.

**Transfer and recovery.** `cms_stream_progressive_download_source()` rechecks
capability, membership, visibility, containment, size and optional version,
releases public session lock, sends exact Content-Length and streams
`readfile()`. Shared hosting requires no internal redirect extension and
no predictable static original URL. Any deployment-specific handoff must
retain identical authorization. Threat model includes repeated URLs, live
bearer replay, irrelevant parameter variation and concurrent work. No CAPTCHA,
email or speed requirement. Keep independent rollback levels: cache OFF means
authorized miss path, no immutable artifacts retains single-flight/slots,
no single-flight still requires explicit POST-only legacy boundary. For
corruption remove only managed cache roots, never gallery or unrelated files.

Defaults are in `app/configuration_defaults.php`. Merge centrally without
changing existing config. Override stable `runtime_limits` keys only:
`download.legacy_max_concurrent_builds = 2`,
`download.legacy_busy_retry_after_seconds = 5`,
`download.manifest_cache_physical_retention_seconds = 86400`,
`download.manifest_cache_smart_retention_seconds = 900`,
`download.manifest_cache_max_entry_bytes = 16777216`,
`download.manifest_cache_cleanup_max_entries = 10000`.

## Testing

Follow [TESTING.md](TESTING.md) for the canonical audit, exact candidate
qualification and distinct PASS/FAIL/SKIP/BLOCKED evidence. The central
registries own quick/full/release selection and serial reasons. Use direct CLI
PHP tests, not PHPUnit. `tests/run.php` is the full PHP-regression compatibility
wrapper. Tests are source-review material; only opt-in local folders/ZIPs may
include them, never FTP deployments. See [production policy](docs/PRODUCTION_FILES.md).

[PHP scheduling](TESTING.md#php-worker-scheduling) owns the bounded ordered
worker pool, exclusive barriers and evidence. [Source contracts](TESTING.md#whole-tree-source-contracts)
own equivalent analyzer inventory, zero reliable findings including unchanged
code, advisory review and exact-base failure evidence. `scripts/audit_source_evidence.php`
reuses analyzer reports without rescanning. [Generated HTML](#generated-html)
owns the separate public response contract.

[Clean include probes](TESTING.md#clean-php-include-phase-probes) run before
`cms_run()` (early: 1 file/16 MiB; bootstrap: 24-file baseline, 40 files/16 MiB
ceilings). [Runtime plan qualification](TESTING.md#runtime-plan-qualification)
uses an owned disposable database/HTTP fixture or reports SKIP. Route ceilings
(files/MiB): robots 160/32, home 230/40, gallery 300/48, thumbnail and media
200/40, Admin 270/48 and Admin Telemetry 200/40. Anonymous denials use their
corresponding Admin ceilings. Wall time remains evidence.

Examples:

```text
tests/gallery_branding_model_test.php
tests/gallery_dates_model_test.php
tests/gallery_migration_model_test.php
tests/gallery_visibility_model_test.php
tests/openai_text_assist_model_test.php
tests/simbrief_description_model_test.php
tests/url_rewrite_settings_test.php
```

Prefer direct scripts for pure service/model logic; use a browser for browser contracts.

## Coding Rules for Future Changes

Follow [scoped PHP instructions](app/AGENTS.md). Prefer complete, overwrite-ready
files when providing patches. Use migrations for schema changes, `db()` for DB
connections and established schema services for partial upgrades. Require Admin
mutation CSRF and escape output. Keep original images immutable except for
explicit image edits. Use existing URL helpers. Add dependencies only when the
feature cannot reasonably work without them.

### Comment and Docstring Rules

Follow [root authoring rules](AGENTS.md#declaration-documentation-and-types) and
the [checked examples](docs/AGENT_AUTHORING.md#declaration-contracts). Preserve
existing headers/docstrings. Variables, constants and properties need no
declaration docstring. Use ordinary comments near local reasoning. Avoid
decorative separator lines. Mention callers/dependencies or downstream services
when they help maintenance.

## Recommended AI Maintenance Workflow

Start from [CODEMAP](CODEMAP.md) and open only relevant sections. For schema
changes use [DATABASE.md](DATABASE.md) and add a migration; leave historical
migrations intact. Update affected current contracts in the same patch. For a
requested ZIP handoff, include the applicable references:

```text
ARCHITECTURE.md
CODEMAP.md
DATABASE.md
```

## Smart Gallery Architecture

`app/services/smart_galleries.php` owns versioned rule validation, bounded
parameterized queries, persistence and presentation normalization. The controller
passes an authorized definition and requested source/page into
`smart_gallery_read_public_page()`; its model shares the compiled predicate
between grouped unfiltered projection and filtered ordered page. Consume the
count proof in that same call and reuse request-local source/access results.
See [count semantics](docs/performance/smart-count-scope.md). No materialized
membership or sync job. `images.editorial_rating` stays private and separate
from visitor votes.

[Stable result ordering](docs/SMART_GALLERIES.md#stable-result-ordering)
owns `smart_gallery_result_query()`, authorized membership, 200-row pages and
same-direction image-ID ties. Source requires public listing, visitor access,
visible images and existing NSFW rules. Counts/returned rows share that
decision. Retain physical gallery IDs and independent media/lightbox/map/
download authorization, including authorized on-demand originals. The
[sparse Lightbox contract](docs/SMART_GALLERIES.md#complete-lightbox-navigation)
retains canonical ordering, global card indices, 80-row metadata windows and
normal viewer lifecycle.

[Presentation and editor contracts](docs/SMART_GALLERIES.md#presentation-overrides)
own the separate version-1 JSON, safe fallback and current-write readiness.
Apply master capabilities only to effective public/preview presentation,
never to local editor persistence. Use the existing browser-origin-aware drawer
and `data-smart-gallery-editor-workspace`; native forms retain no-JS support.
[Cycle and placement contracts](docs/SMART_GALLERIES.md#cycle-safety) own mixed
edges, exact vs descendant references, pre-mutation validation, repair,
request cache and bounds. Root joins homepage pagination; unlisted stays
URL-only. Physical placements stay independent top/bottom groups with their
existing deterministic order, not physical child pagination.

[Downloads](docs/SMART_GALLERIES.md#downloads) use `cms_download_smart_gallery()`
and bounded legacy coordinator around `build_smart_gallery_zip()`. Reapply
canonical membership and final per-file authorization. Normal streams expose
no paths. Keep independent image/byte caps and the historical
`smart_gallery_zip_max_source_bytes` override. Fingerprint, per-build lease and
global filesystem slots guard admission. Revalidate exact current fingerprint,
write one owned partial and rename only after ZIP finalization. Retain bounded
diagnostic reason/class without raw exception text.

## Release Documentation

Use the [installed release lifecycle](docs/RELEASE_LIFECYCLE.md) for source
identity, assembly, review, protected publication and recovery. Preserve the
separate approvals, exact merge-parent/tree proof, create-only tag and develop
reconciliation. Unreadable protection or stale qualification blocks writes.
Parallel develop work remains untouched. Follow [release and artifact instructions](RELEASE.md).

Earlier Stage A/B, manual publication, workflow ownership and readiness evidence
remain available in the [immutable pre-consolidation release section](https://github.com/klusik/PHP_gallery/blob/5cba6f71b21b66b62e0508002e09c2ff7f3dea6a/ARCHITECTURE.md#release-documentation).
Those records do not authorize a new release. Runtime routes remain independent
of release orchestration.

## Phase 1.0 Viewer Account HTTP Boundary

[Viewer security contract](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-10-reachable-http-boundary).

The master Viewer Accounts gate defaults OFF and covers both `viewer_*` and historical `admin_viewer_invitations`. Keep Viewer and Admin identity, remember cookies and session namespaces separate. Restore Viewer state before cache selection and keep Viewer state, CSRF and bearer responses private and non-storable. Invitation and emailed-token GETs inspect only. Viewer-CSRF POST owns consumption; build mail URLs from trusted configuration and keep bearer material out of generic SEO caching/rate-limit paths and Admin return targets. Registration mode governs public availability independently of the master gate.

## Phase 1.1 Viewer Favourites

[Viewer security contract](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-11-reachable-favourites-boundary).

Viewer-CSRF POST uses the active Viewer version and current canonical source authorization. The account lock enforces quota. Resolve visibility now, omit denied metadata, and keep lazy favourites decoration private and out of anonymous requests. Optional storage uncertainty leaves ordinary browsing usable. Use a clean return target without the originating bearer.

## Phase 1.2 Viewer Account Lifecycle HTTP Wiring

[Viewer security contract](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-12-reachable-account-lifecycle-boundary).

The Viewer lifecycle HTTP boundary uses bounded reauthentication actions and current password authority, including for remembered sessions. Pending email GET inspects only; final confirmation uses a token-free Viewer-CSRF POST. Password/email changes sign out the Viewer only. Deletion requires explicit confirmation and preserves unrelated session authority and canonical content. Keep lifecycle responses private, non-storable, noindex and no-referrer.

## Phase 2.0 Private Viewer Collections

[Viewer security contract](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-20-reachable-private-collection-boundary).

Scope reads and mutations by the current Viewer owner with no Admin bypass. Use the account/collection locks, canonical authorized image references and idempotent membership. Preserve hidden slots when reordering visible rows. Omit inaccessible metadata and keep private responses out of shared caches. This boundary owns private collections independently of sharing.

## Pre-Phase 3 Administrator Viewer Account Provisioning

[Viewer security contract](docs/VIEWER_SECURITY_FOUNDATIONS.md#pre-phase-3-administrator-provisioned-viewer-accounts).

Admin role and CSRF gate provisioning. Reuse verified Viewer account capacity independently of the public registration mode. Display the temporary password once after redirect; never email it. Forced replacement binds the durable version and original temporary-password hash and precedes normal Viewer identity and remember authority. Reset may clear the obligation; existing accounts default to no obligation.

## Phase 2.5 Administrator Viewer Account Security Controls

[Viewer security contract](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-25-administrator-viewer-account-security-controls).

Require the master gate, Admin role and CSRF for Admin POST security controls even when the Viewer frontend is disabled. Keep Viewer security actions out of Admin identity. Suspend/restore revokes broader Viewer authorities without clearing the temporary-password obligation. Sign out everywhere revokes authentication/reset authority and preserves collection shares and content.

## Phase 3.0 Unlisted Read-only Collection Sharing

[Viewer security contract](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-30-unlisted-read-only-collection-sharing).

Keep recipient grants distinct from Admin, Viewer and gallery authority. Exchange reusable bearers through scanner-safe GET and redirect to the token-free, privately served collection. Every shared read rechecks the durable grant and recipient-context source access without Admin bypass. Protected details stay hidden and direct media routes retain their own authorization. Share-schema failure affects sharing only. Active sharing requires normal Viewer content authority, so a temporary-password obligation blocks create/replace.

## Phase 4.0 Open Registration Policy and Lifecycle Foundations

[Viewer security contract](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-40-open-registration-policy-and-lifecycle-foundations).

The default-off master gate bounds the independent `disabled`, `invite_only` and `open` policy. A null invitation reference marks open staging. Serialize open transitions and request creation against the capacity lock, cancel only affected open staging and revalidate current mode through verification and activation.

## Phase 4.1 Public Verified-email Open Registration HTTP Flow

[Viewer security contract](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-41-public-verified-email-open-registration-http-flow).

Keep open registration anonymous and capability-gated. Accept email and Viewer/pre-auth CSRF, enforce the existing first-party mail authorization, and return a generic notice. Preserve an eligible, already-sent verification authority on duplicate signup. Verification GET inspects; explicit POST and final activation preserve the existing mode checks. Activation returns to Viewer login without establishing identity. Invitation-backed registration remains available under invite-only and open modes.

## Phase 4.2 First-party Verification Resend and Recovery Hardening

[Viewer security contract](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-42-first-party-verification-resend-and-recovery-hardening).

Resend is a separate first-party anonymous action. Preserve prior verification authority when preparing or failing to send a new child, and accept a child only after successful handoff. The first valid confirmation consumes request-level authority and removes siblings. Recheck mode and invitation eligibility before handoff, preserve the generic public result, and keep rate-limit failure fail-closed.

## Phase 4.3 First-party Adaptive Anti-automation Gate

[Viewer security contract](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-43-first-party-adaptive-anti-automation-gate).

Apply the local gate to registration and resend after Viewer/pre-auth CSRF and local syntax checks. Success permits the current POST only and leaves invitation/verification routes and downstream authority unchanged. Enforce action-bound, session-bound, short-lived, single-use tickets and existing limiter decisions. Preserve the native Web Crypto enhancement and the timed no-JavaScript fallback under the same authorization boundary.

## Explicit Viewer anti-automation ticket context

[Viewer security contract](docs/VIEWER_SECURITY_FOUNDATIONS.md#anti-automation-context-ownership).

Only the controller selects and publishes the private ticket compartment, in `finally` before rendering, refusal or downstream registration/resend. Disabled and unchanged checks leave absent state absent. Preserve one-use consumption across signing failures and business exceptions. Centralize immutable enums and input/retention limits in `app/policy_constants.php`.

## Phase 4.4 Viewer Registration Security Operations and Phase 4 Closure

[Viewer security contract](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-44-viewer-registration-security-operations-and-phase-4-closure).

Admin Viewer accounts renders existing bounded, privacy-safe aggregates through the read-only operations service. Preserve storage uncertainty, existing scope and stable metric definitions. Rendering must never mutate account, staging, ticket, mail or limiter authority, run security maintenance, or emit Viewer security data into generic telemetry. The Phase 4 boundary stays first-party.

### Cooperative galleries foundations

[Cooperative galleries](docs/COOPERATIVE_GALLERIES.md) owns opt-in
[friendship/credentials](docs/COOPERATIVE_GALLERIES.md#bilateral-pairing-backend),
[proposal consent](docs/COOPERATIVE_GALLERIES.md#proposals-and-unanimous-approval),
[local verification and activation](docs/COOPERATIVE_GALLERIES.md#fresh-verification-activation-and-metadata-authorization),
[bounded renewal](docs/COOPERATIVE_GALLERIES.md#automatic-verification-progress-and-scheduled-renewal)
and [derivative delivery](docs/COOPERATIVE_GALLERIES.md#content-and-renewal-contract).

The service umbrella registers only `cooperative_galleries.php`; model owns
isolated peer credentials and optimistic JSON persistence. Include triggers no
routes, schema/network work or activation. `cooperative_pairing.php` owns
opt-in bilateral orchestration; controllers enforce Admin/CSRF and bounded
peer credentials. Shared `outbound_http.php` pins public HTTPS and owns
favicon DNS validation. OFF by default and non-destructive. Keep encrypted
recovery and monotonic generations; no network during local transactions.

`cooperative_proposals.php` loads after pairing and alone owns proposal
transport and observations. No received snapshot or forwarded approval
supplies authority. Nonce/CAS reserves local verification before outbound work,
bounds stale/crashed claims and protects changes. Verify exact source,
revision and credential generations; 120-second technical lease starts at
collection, separate from consent and never extended by retry. Active-only
`scripts/cooperative_renew.php` handles one explicit group with finite work on
each installation. Admin advance does one CAS-protected step; browsing
cannot approve.

`admin_cooperative_proposals.php` and `review.php` keep read-only Admin
projection separate from explicit actions, JSON and current authority. The
`composition.php` adapter takes bounded non-authorizing `pga1.` references,
verifies direct friendships and delegates source and immutable proposal.
Neither reference nor proposal implies consent/delivery/export.
`controllers/cooperative_metadata.php` is POST-only system bearer with
exact grant/lease/source checks. Project only opaque album ID/bounded title
over private no-store JSON; no raw rows, photos, media URLs, renewal or network.
Public content uses paired-origin catalog reads, source-issued encrypted
derivative capabilities and per-read source/image authorization. Keep
no-JS pagination and at most one verification step per approved request.
Catalog admission uses a separate group-wide reservation, one second after
success and 30 seconds after failure; no lease extension. Expansion creates
a new unanimous group. Account transport belongs to `configured_mail.php`
with Admin auth compatibility wrappers.

Existing bounded derivatives strip JPEG APP/comment and WebP EXIF/XMP/ICC
before output; GET generates none. New names hash the full normalized source
path including extension with per-image naming marker. Preserve original
legacy bytes/version and admit stems only after unique ownership across all
siblings (including private/NSFW). Ambiguity refuses without mass regeneration
or automatic replacement. Use bounded gallery/filename/relative-path candidate
indexes and batch selected preload sources; copy/clone existing bytes without
re-encoding. Rename/delete removes proven shared cache artifacts before owner
mutation; unknown membership refuses. Retained public siblings never inherit
private pixels. Recheck bounded byte fingerprint after authority.

## Admin Settings and dashboard workspace

The central Settings workspace groups website identity/address, Admin/public
languages and navigation under General. Historical `section=site` links resolve
to General. `admin_settings` prepares compact view models, lazy section
fragments and canonical mutation envelopes; persistence remains with the
registry's domain owners. An unchanged base URL is skipped, changed addresses
are written last, and saved address/language changes offer explicit navigation
links. Browser code owns dirty-setting counts and draft revert and passes
successful mutations to the shared completion coordinator. Ordinary URLs and
POST forms remain the no-JavaScript path.

The dashboard uses separately prepared `shell`, `overview` and `galleries`
surfaces. Overview totals come from indexed metadata through the model, with
effective gallery visibility counted in the service; they do not resolve covers
or inventory files. The authenticated GET-only `admin_dashboard_fragment`
endpoint releases the PHP session before reading its model, returns
private/no-store JSON and bounds failed reads to a retryable 503. Dashboard
workspace JavaScript loads the selected surface and handles retry; maintenance
remains independently deferred.

The frozen updater loads `version.dll`, `kernel32.dll` and `shell32.dll`
explicitly with `LOAD_LIBRARY_SEARCH_SYSTEM32`, preventing bundled `VERSION`
data from shadowing the native version library. Before Inno Setup, the build
runs a copied executable's read-only `--self-update-smoke` path and requires its
PE version to match bundled metadata. This path runs before
configuration/logging/GUI initialization and performs no elevation or
installation. Upgrading from 0.3.1 requires manual installer launch to avoid
reusing that running version's copied old helper; subsequent updates launched by
0.3.2 use the corrected code.


## Reviewed gallery workspace mutations

Dashboard models supply one ordered inventory. Services aggregate
direct/descendant images, subgallery counts and on/off/mixed features in reverse
order; GPS inheritance reuses fetched ancestors. `admin-gallery-list.js` owns
the tree. `admin-gallery-features.js` stages at most 256 chronological subtree
intentions before authenticated/CSRF-protected plan/apply calls.

`gallery_feature_plans.php` owns normalization, effective capability/schema
preflight, dependency coupling and exact preview; its model owns SQL snapshots
and transactions. Application acquires existing writer ownership, locks/rereads
authoritative state and revalidates the fingerprint before changes. Picture Game
ON couples voting ON; voting OFF couples game OFF. Stale or unavailable plans
refuse persistence. Post-commit sidecar/refresh problems produce warnings rather
than false persistence failures.

`admin_gallery_password` delegates to `gallery_editor_quick_access.php` and
existing editor revision/mutation/sidecar owners. Only own-password hash/access
mode change; token, ancestor and unrelated state remain. HTTP returns bounded
acknowledged row state. Dynamic fragments retain the shared canonical mutation
envelope and coordinator.

## Gallery photo-card formats and Display preferences

Gallery Display reuses `gallery_grid.php` for the physical-gallery photo-card
format allowlist and `app_settings` for `gallery_photo_card_ratio.<id>`. Default
emits no override; explicit ratios reach only that gallery's photo grid through
the controller/view model and a CSS variable shared by both thumbnail
structures.
Public normalization/CSS lookup reads the closed ratio map directly; localized
editor option models are built only by the Admin presentation boundary.
No schema migration, new runtime module or thumbnail regeneration is required.
The format survives gallery.json import/export and Trash recovery; subtree
deletion removes its setting. Display groups use the shared glass treatment.
Isolated switch POSTs retain the existing authenticated editor route, CSRF,
edit-revision lease and mutation envelope. Only the selected switch is
submitted;
canonical state and revision are acknowledged without clearing text drafts.
Writes serialize per mounted form; uncertainty prevents replay. Grid settings
remain a coupled staged object, and recursive bounds copying remains explicit.

## Integrated upload and appearance workspaces

Settings Uploads edits format/rename, worker/batch limits and thumbnail chunks
through original setters. Coupled browser fields enter one canonical normalizer;
MB controls map to bytes. The legacy-navigation preference affects menu links
only. Embedded mobile fragments skip disabled inventory and preserve successful
one-time credential display if the following list read fails.

Theme consumes prepared Appearance/Media/Layout/Language/Custom CSS models.
Appearance pane resizing is local and bounded. Language
Settings/Design/Editor/Diagnostics retain separate language scopes and
form-local preview ownership. Vertical cards place media above text; horizontal
cards beside it. The replay-safe compatibility migration preserves
explicit/inherited data and legacy imports/Trash. All tags remain in server
markup and use shared browser disclosure. Search defaults on without rewriting
saved preferences.

Custom CSS verifies settings storage before file mutation, stages beside the
target, verifies copies, preserves permissions and retains prior bytes until
marker persistence succeeds. Failed persistence restores prior CSS; failed
rollback retains recovery evidence and bounded guidance. Deployment excludes the
installation-owned active file.

Theme owns the stable `theme_gallery_grid_gap` (0–64 px),
`theme_gallery_card_padding` (0–48 px), `theme_card_shadow` (`default`, `none`,
`soft`, `raised`), `theme_public_type_scale` (80–140%) and
`theme_header_transparent` (`0`/`1`) keys. Unset/invalid values retain historic
appearance; default gap/padding, shadow and scale emit no component override.
Advanced settings apply scoped public rules and variables. Transparent header
rules remove only its container backdrop and pseudo-elements, retaining geometry
and navigation; hero, Admin and special viewers are unaffected. Independent
reset deletes exactly one preference. The current miniature Theme preview
mirrors staged values.

The protected Custom CSS editor owns an independent form and
`public/assets/custom-overrides.css`, loaded after all ordinary public styles,
including generated Theme and mobile CSS. Installed preset/upload CSS keeps its
existing earlier position. `app/controllers/shared_layout.php` admits this
public cascade only to public documents. The standalone Admin head receives
versioned built-in assets, and `ui-tokens.css` supplies its palette and type on
the `admin-document` root. Shared component roles resolve in the owning
document. The header carries the independently configured Admin motion value
without consulting the public stylesheet. Reads/saves/clear/reload pass Admin and CSRF
boundaries. UTF-8 transport is bounded to 256 KiB with binary controls rejected;
CSS grammar is deliberately browser-owned, so syntax mistakes remain editable.
Same-directory staging verifies complete bytes and permissions, then activates
by atomic rename as the final fallible filesystem operation. A fixed nonblocking
writer lock and SHA-256 precondition prevent lost updates; errors keep prior
bytes and drafts. Public URLs use the content digest, and empty overrides omit
the link. Dedicated clear confirmation affects only overrides. The draft preview
links Blob CSS into a sandbox with scripts, external resources, forms and parent
access denied. The override asset and writer lock are excluded from Git,
packages, updater replacement/rollback, integrity and source/fingerprint
inventories. No schema migration is required.

For an authorized visual-preview home/gallery request,
`app/bootstrap/dispatch.php` loads the single `visual-preview-document` module,
which contains the CSS inspector and background-context declarations. Dispatch
inspects the installed CSS and saved override first; a refusal returns before
shared layout calls the background-context resolver. On success, the route
prepares its shared header and resolves the rendered background context. The
deferred edge in `scripts/runtime_module_roots.php` keeps the gallery-background
resolver closure out of ordinary routes that reuse `shared_layout.php`,
including media, thumbnails, and Admin telemetry.

Clean-rewrite image detail, original-media, and thumbnail URLs are composed from
the undecorated mounted route path: append `/media` or `/thumb-N.ext` first,
then add visual-preview and audience query markers, and finally add the image
cache-version query value. The manifest and both responsive/progressive
thumbnail renderers use the same ordering. Query-string installations continue
to use their dedicated public media/thumbnail routes. The preview-marker
decorator preserves an input URL's existing query values and fragment.
Application-generated asset routes are fragment-free, and their cache-version
value is appended as a query parameter; this contract does not extend to
arbitrary fragment-bearing input passed to the generic version helper.

Invalid or refused preview markers still use the standard shared-layout 404. An
authenticated visual-preview request for a gallery that the Anonymous audience
cannot access is handled by the gallery controller: it resolves the complete
parent chain first, fails closed to Home for missing/cyclic ancestry, and
otherwise redirects to the nearest ancestor allowed by ordinary visitor policy
or Home. The redirect retains `preview=visual` and `view_as=anonymous`, carries
only the fixed `visual_notice=anonymous_fallback` token, and never renders or
names the denied gallery. This behavior is limited to the marked visual-preview
request; ordinary visitor gates remain unchanged. The shared-layout controller
reuses dispatch's canonical decision and prepares background editor metadata
only for active, allowed Home/Gallery documents, preventing denied asset error
pages from invoking the deferred resolver or exposing editor attributes.

The visual CSS editor uses closed, context-specific profiles: links and buttons
expose only their supported color/alpha, typography, border, radius, padding and
shadow properties; heading and paragraph profiles add text decoration; Header
and Hero expose separately managed standard and WebKit backdrop filters. The
global Theme image layer alone receives managed `background-size` (`cover` or
`contain`) and two integer `background-position` percentages from 0 to 100, and
only when that image is the server-authorized visible target. Gallery-specific
and Theme-fallback hero backgrounds remain separate. An unsaved managed
page-width draft takes precedence over saved Theme Appearance width in the
preview; explicitly saving the CSS publishes that rule on public pages as well,
without changing the stored Theme setting. Reset removes only the managed
declaration and reveals the underlying Theme or manual CSS draft value.

## Bounded updater metadata and navigation imports

Updates summary, selected/installed notes and API diagnostics refresh together.
Ordinary notes merge cache/local history with installed notes authoritative.
Explicit discovery alone fetches missing pending notes within its deadline, uses
preferred-branch fallback, nonblocking cross-tab locking and the configurable
5/15/30/60-minute due check. Async discovery releases the session; activation
reconciles locally without a second HTTP check. Disabled auto updates prevent
stale background resumption.

The internal `flight_maps/navdata_update.php` part owns weekly OurAirports
freshness, hourly failure backoff and nonblocking import ownership. The model
batches at most 200 rows per statement in its transaction. Dashboard/panel/page
share prepared state and AJAX handling. Presentation health contributes to
action-required status through the existing lazy named registry.

Gallery editors also request due OurAirports refreshes when entering a route,
importing SimBrief or saving route-bearing input. `admin-route-navdata.js` uses
a separate authenticated/CSRF-protected `admin_route_navdata_refresh` POST with
session release and keepalive; saves never await the import. Requests carry only
the saved gallery identity, not draft route text or pilot identifiers. The
canonical route registry requires both Flight Maps and Navigation Data.
Per-editor checks coalesce, a successful save queues a final pass after active
imports, and bounded busy retries cover imports owned by other tabs. The service
fills unresolved saved manual routes from local providers; the model compares
captured route text, point JSON and timestamp before updating so newer
edits/deletions survive. Existing coordinates and SimBrief OFP geometry remain
intact. A changed route returns gallery/parent contexts through the canonical
mutation envelope and shared public refresh coordinator without replacing the
editor draft.

Windows build publishes paired EXE/JSON under `winapp/dist/<version>/`, hashes
completed output and restores prior EXE on metadata publication failure. Older
versions remain untouched; SimConnect and copied-helper verification precede
Inno Setup.
