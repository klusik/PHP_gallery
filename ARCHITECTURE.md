# PHP Gallery Architecture

## Administrator release email

`admin_release_email.php` renders one fixed localized version template and reuses
`configured_mail.php`. The updater calls it only after files, migrations and
cleanup have produced a durably completed upgrade. Account saves attempt the same
message for a newly entered or changed address after the profile write succeeds.
Delivery failure cannot undo either operation. There is no mail queue, retry
subsystem, confirmation link or viewer-account integration.

The authentication model selects nonempty `users.email` values with role `admin`
only, after verified email-column readiness. One default-enabled canonical
`release_email_notifications` capability owns both Features and Account controls;
the Account switch saves in place through the shared mutation envelope. Existing
addresses need no re-entry. `translations.php` remembers the administrator
interface language in `admin_interface_language.<user-id>` when the interface is
used or its language changes, allowing a background updater to localize without
a browser session. Missing history uses the installation language; missing
catalog entries use English. Public language overrides do not replace this value.

Runtime-plan review distinguishes hard graph and request-resource contracts
from structural observations. The persisted plan records its historical
post-composition inventory (96 modules, 4,066 direct file entries, 413 unique
files and 3,653 repeated direct ownership entries) and the pre-refactor
inventory (93, 6,565, 410 and 6,155). These dated counts explain the earlier
composition work; they are not current architectural targets or growth caps.
The legacy allowance of max(4, 5%) more direct entries and two additional
modules, and the zero-growth duplicate ceiling, are retired as hard ratchets.
Current reports retain counts, closure overlap and actual includes for
comparison and review. Route ownership, valid references, acyclic dependencies,
deterministic generation and equivalent composed/legacy loading remain hard
contracts. Shared files across routes are legitimate; duplicate route keys are
invalid.

Ten real HTTP probes cover robots, anonymous home/gallery/thumbnail/media,
authenticated Admin, telemetry and Maintenance Center, and denied
Admin/telemetry requests.
Per-route absolute PHP allocation ceilings remain hard limits. Actual loaded
paths, structural closure sizes, database query execution counts and repeated
latency samples are evidence; latency summaries are informational because
wall-time noise is not a stable gate. Probe reports identify exact base and
candidate revisions, runtime and database versions, cache state and fixture
conditions. The test server records application bootstrap duration and block
I/O where the process exposes those counters.
Historical baselines and subsequent reviewed reports remain auditable; a
candidate cannot approve its own changed policy or bless its own baseline.
See [runtime qualification](TESTING.md#runtime-plan-qualification) for the
measurement and review procedure.

Mail stays in account/updater consumers; passive maintenance readers do not
acquire it. Setup reuses the existing `http-not-found` owner: its response
closure is contained in Setup, removing 42 repeated entries without adding
loaded files. Setup gains one logical dependency and sits outside the probe
matrix. The historical review recorded 98 modules, 4,125 direct entries and
3,653 repeated entries before preparation. The prepared result recorded 98
modules, 4,090 direct entries, 473 unique files and 3,617 repeated entries.
Hosted preparation produces the generated plan, inventory and manifest.

The dispatcher applies the dashboard's existing `require_admin()` boundary
before loading its presentation module, retaining the controller guard too.
Anonymous dashboard denials therefore preserve their redirect/JSON contract
without compiling views that the response will never render. This keeps the
denied-route memory allowance intact; route identities, roots and limits remain
unchanged.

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

WinApp is Qt-only. The stable `gallery_watch_upload.pyw` bootstrap handles
early flags before desktop imports. `uploader/launcher.py` assembles CLI
and desktop startup. `uploader/qt_startup.py` supervises the same executable's
Qt child with a bounded nonce-bound readiness handshake. The PyInstaller
onedir package has one executable, interpreter, updater and profile. There is
no GUI selector or Tcl/Tk fallback. A failed Qt launch reports a repair error;
headless commands remain independent of desktop initialization.

Watcher runtime and durable state live under `uploader/watcher/`; its
`workers/` package owns background execution. Configuration policy remains in
`watcher/configuration.py`; `qt_application.py`, `qt_capture.py`,
`qt_import.py` and `qt_settings.py` own current presentation. Manual
import and AI use the existing `uploader/imports/` and `uploader/ai/`
owners. Approved active capture restart uses durable continuation records.
Qt Widgets presents the shell, forms and tables; Qt Quick virtualizes the
photo grid and retains the Lightbox frame across layout changes. Scene-graph
acceleration depends on the host device and driver.

Linked-gallery transport, request attempts, media and session lifecycle are
owned by `uploader/linking/`; `app_linking.py` remains a narrow import
facade. Current linking and gallery presentation lives under
`uploader/photos/qt/` and the Qt Photos modules. Report labels live in
`uploader/translation_catalog/`, with `flight_report_translations.py`
retaining the lookup API. Report rendering lives under
`uploader/flight/reports/`; `flight_report.py` remains a compatibility
import facade. `qt_operator_views.py` and `qt_flight_reports.py` own
the Flight presentation.

Shared services and saved profile formats survive upgrades without the retired
UI. Remove any discovered Tk remnants in the same change; preserve required
behavior, regression coverage and historical proof. See the binding
[Qt-only runtime policy](docs/WINAPP_GUI_BACKENDS.md#development-and-support-policy).

## WinApp updater and installed verification

`self_update.py` owns release discovery and verified downloads,
`qt_update.py` owns Qt update presentation, and `update_helper.py` owns
the external installer handoff and helper UI. `qt_settings.py` owns Settings
presentation. `winapp/qualify_installer_updates.py` runs the installed update
audit. Use the supported hosted verification in `TESTING.md`.

## Native gallery presentation and single-field editing

WinApp keeps per-gallery order and aspect choices in its existing verified
site/account `.view.json` file. `gallery_view_order.py` reverses a complete
bounded read-only catalogue and pages it locally; fresh snapshots reapply the
rule to new uploads. The server receives no presentation preference.

`app_linking_gallery_edit.php` extends the existing fixed media POST with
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

The following implementation history includes descriptions of the pre-2.2.0
desktop. Tk-specific owners, rendering paths, measurements and defaults in
that history are retired, not current interfaces. For present GUI ownership
and mandatory removal of discovered remnants, use
[WinApp desktop composition](#winapp-desktop-composition) and the
[Qt-only runtime policy](docs/WINAPP_GUI_BACKENDS.md). Shared protocol and
authorization contracts remain applicable at their current owners.

The public `app_linking_discovery` page uses the standard route table and
runtime loader at `index.php?page=app_linking_discovery`. Version-1 discovery
checks the canonical issuer, independent linking secret, core schema and
ready optional capability owners. The saved website address supplies the
issuer, including its exact mount. Installation and update provision the
secret in `app_link_installation_key`. Nonempty legacy issuer and secret
overrides retain precedence. Discovery reads the key and readiness without
writing them. It returns `available: false` unless all
required linking storage is ready; an unknown optional capability hides only
that operation. GET and HEAD have matching headers, HEAD has no body, and other
methods return 405. Responses omit identities, credentials, galleries,
database settings and internal capability details. The route bypasses visitor
maintenance scheduling; legacy gallery-scoped `pgu_` uploads remain separate.

The route reuses the existing `public-robots` module and its public HTTP
controller closure. The existing public robots discovery call lazily loads
the app-linking domain owner through its recorded deferred call; other public,
media and robots routes do not load linking eagerly. Native presentation and
track requests load the existing `gallery-pdf-documents` attachment owner only
after live bearer scope and public gallery policy pass. The linking plan adds
no music catalog dependency; older ZIP code can load playlist helpers
independently of the native music stream controller.
Admin authentication composes the existing public-access policy closure
already present in its plan. Native typeahead reuses the public query parser
and matches literal gallery metadata inside its existing authorized SQL model.
Hosted preparation regenerates the plan and manifest; the runtime checks that
the prepared plan covers every registered route before processing requests.
This includes optional routes whose capability is disabled. Preparation in a
temporary CI checkout does not update the developer's checkout: the complete
canonical plan, production inventory and integrity manifest must be persisted
on the feature branch and reproduced by final-SHA hosted preparation. When a
local smoke check is requested, it follows that persistence; a visible error
reference is correlated with the PHP emergency log before claiming recovery.

The optional `galleries:tree-v1` capability extends the existing
`app_linking_galleries` GET route with exclusive `tree=1` and an optional
64-character `revision`. It uses the existing controller, listing service and
authorized gallery model, without a new runtime owner, consent scope or schema.
A single bounded SELECT reads a consistent ordered catalogue; a final live
grant/account/scope check precedes revision comparison. Complete trees are
limited to 10,000 rows and 4 MiB of encoded JSON. Larger or unavailable trees
return a generic refusal and leave ordinary pagination available. A matching
revision produces a small no-store unchanged envelope; it saves transfer and
client updates, not the server's current authorization/catalogue read.

WinApp's main **Connect website** action accepts the PHP Gallery installation's
address and can suggest it from the saved API endpoint. The chooser keeps
its selection independent of the upload destination. Remote addresses use
verified HTTPS. The literal
public request path confirms the configured issuer and exact mount; internal
`SCRIPT_NAME` rewrites do not define that public address. The linking controller
generates its start/login/consent routes from the verified public issuer and
keeps owner-only grant inspection independent of issuance readiness. The literal
`http://localhost` issuer permits temporary and rolling access when both endpoints of
the PHP request are loopback and the configured authority and mount match.
WinApp connects only to loopback for that issuer and refuses redirects. The
scheme is part of the binding. Legacy offline consent requires HTTPS. On Apache
with `mod_fastcgi`, the gallery's `.htaccess` passes linking bearer headers
through the CGI environment. The linking controller reads the existing
`REDIRECT_HTTP_AUTHORIZATION` value when Apache redirects to PHP.
Confirming the address requests gallery listing, plus upload when the local
Windows or macOS profile and server support it. Compatible servers offer
explicit rolling consent with the exact `rolling_access offline_access`
suffix. Older servers use the temporary link. After exchange, WinApp shows the verified installation
address and loads the first gallery page. The gallery picker opens next to
that address. Watcher and Import show the selected upload destination. On
macOS, the source app keeps the second mode record in a private, locked
profile file. The mode record identifies the destination. The temporary
token stays in memory.
Settings owns advanced permission requests and link management.

The native client starts linking by POSTing to the exact discovered issuer and
receives a version-1 handoff with a random short-lived, non-authorizing request
handle and the exact issuer start URL. The handle reuses the existing hashed
claim and PKCE request; no schema migration is required. The browser stores it
in the session, removes it from the visible URL before ordinary Admin login,
then binds it after login with CSRF protection. The current session displays
the exact permissions and expiry policy for explicit consent. Access tokens
last up to 15 minutes. Only Approve or Cancel starts the existing one-use PKCE
loopback exchange. Duplicate, mismatched, expired and replayed handles fail.
The handle alone grants neither authorization nor credentials. The original
gallery-scoped `pgu_` workflow remains independent.

Claim, consent and grant revocation send the installation's origin with
same-origin cookies and refuse redirects. Each POST uses only the site's
root as its referrer. Firefox interprets an empty Fetch referrer as
`no-referrer` and can send `Origin: null`. The root URL preserves exact
origin validation without exposing the current page path or query.
The document's `no-referrer` policy applies to the loopback navigation.

Browser linking records request, browser, claim, consent and initial exchange
outcomes through the existing Security category in Admin Logs. An independent
diagnostic budget bounds log growth and never admits or refuses linking.
Controllers classify the response and provide the resolved Admin ID when
available. The linking service filters fixed reasons, registered scopes and
loopback IP families before using the existing log service. Short references
correlate the handle through consent and the PKCE proof through initial
exchange. The server can report that it prepared the callback URL. Receipt
of that callback happens in WinApp.

The experimental native-linking owner also accepts the explicitly consented
`link:identity galleries:list` bundle. The bounded gallery endpoint returns
only server-owned ID, parent ID and title; it includes private and unpublished
galleries because ordinary Admins have catalog access. Grant, exact issuer,
token, expiry and current Admin role are rechecked in the same query that
reads each page. An invalidated grant is refused rather than represented as an
empty page. The original `link:identity` grant cannot list galleries.
The distinct `gallery:upload` bundle requires explicit consent for upload to
all ordinary Admin galleries, including private and unpublished galleries.
Listing or selecting a gallery alone grants no upload rights. Rolling access
renews both refresh-family deadlines for seven days on authenticated bearer
use or rotation. The refresh token inherits those deadlines. The transaction
locks the user, grant, family and token in order. Legacy offline consent
retains its 30-day absolute limit and seven-day idle limit. The server stores
hashes and revokes the family on detected replay. Rolling rotation can prune
consumed hashes after seven days and retains the 4,096-hash family cap.
All linking and delegated-upload increments remain experimental and unqualified.

The separately consented `gallery:read` scope, combined with identity and
listing and optionally with upload and offline access, permits a selected
gallery detail read. It returns only ID, title, revision and stored visibility,
access mode and listing mode; these are not effective inherited permissions.
The query rechecks the live grant and Admin role. A read already past that
check can still complete after a concurrent revocation; revocation does not
cancel an in-flight response. Old grants do not acquire the new scope, and an
older server may not support it; the client does not silently downgrade.
Real Windows, HTTPS deployment and database behavior remain unqualified.

Photos uses the current verified `galleries:list` link for media already
eligible for anonymous public export. The server rechecks the exact issuer,
live grant, administrator role, readiness and public policy on each request.
The policy requires direct non-NSFW photos and a public, listed, normal-access,
non-NSFW gallery ancestor chain. An explicitly approved `media:admin` link
adds access to administrator media, including hidden and NSFW galleries and
photos. The server still checks the live administrator and the photo's direct
gallery ownership. Media eligible only through the administrator lane is
transient and served with `no-store`. The legacy `media:read` suffix is
accepted and presentation settings and tracks require `presentation:read`.
Browser approval offers the supported rolling permissions for this installation.
Photo metadata uses bounded eight-item legacy or 64-item opt-in pages.
Binary responses retain the 16 MiB limit and validator checks. Photos and
thumbnails have a separate limit of 600 requests
per IP and 3,600 globally per five minutes. Photos displays a limit on HTTP
429 and pauses speculative work until Retry. The thumbnail route prefers an
existing configured rendition and can fall back to the existing public display file within those
limits. Presentation reads expose up to 32 visible MP3/WAV tracks for local
WinMM or macOS playback. Both paths reuse the current schema.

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

WinApp capture admission belongs to `discovery.py` and the version-two journal
in `watcher/queue.py`, using `state_store.py` durable atomic publication. The
producer continues independently while one shared consumer resolves only the
FIFO head. Watcher, import, recovery and one-shot mode share a native profile
pipeline lease; target leases and server gallery mutation locking remain
independent. Explicit Finish owns its cutoff and a new final-scan generation,
never the last error checkpoint. See the queue contract for chronological,
legacy-migration and uncertain-operation evidence boundaries.

`watcher/recovery.py` owns explicit head-only receipt confirmation and user skip.
It validates immutable review tokens under the consumer's current upload leases
and persists a decision intent before linked-history review and queue publication.
Interrupted decisions are repaired idempotently before advancing FIFO.
`watcher/recovery_ui.py` owns the shared Resume preview; `flight_ui.py` exposes
blocked Finish, explicit stop/retention and always available Hide. Folder
inspection reads filesystem observations independently from the capture journal.
Neither remote preview nor hash inventory is an upload acknowledgement.

Force finish separates logical finalization from physical request ownership.
The app captures the exact operation and queue generation, fences new dispatch,
and publishes the queue's terminal decision and capture-plan abandonment off Tk.
FlightUI clears only that operation after verified persistence. The original
request retains its native leases until actual termination; late callbacks
cannot restart finalization or claim another capture. Normal Exit is bounded
after the durable decision and preserves unknown outcomes. Ordinary Finish
waits for its captured plans and required final scans, rather than every live
Watcher thread. Refresh cannot create a new empty Finish or resume a terminal
session. See the queue contract for retained-file and late-receipt semantics.

The desktop launcher creates only the supervised Qt frontend, using Qt Widgets
for forms and models and Qt Quick for Photos and Lightbox. It ignores old
desktop preferences. The app-local Qt runtime is configured in the child;
failure does not launch a different toolkit. The macOS Lightbox can present
bounded native EDR output without changing image or metadata ownership.
Shared layout, locale, gallery transport, saved credentials and mode-admitted
upload and AI workers retain their independent owners. A restart settles AI
and defers to active Import or Flight PDF writers. Capture and installed
update continuation require the original verified profile, target, queue and
matching checkpoint. Verified unfinished Import remains available for review
on the same saved binding.
[WinApp Qt-only ownership](docs/WINAPP_GUI_BACKENDS.md).

The normal WinApp launch selects Photos in the main window. Its workspace
mounts optional last-complete metadata through `gallery_catalogue_cache.py`
before refreshing the live link's hierarchy. That persistence owner validates
bounded IDs/parent IDs/titles/revision, isolates verified issuer/account/scope,
uses user-scoped Windows DPAPI or private POSIX files, and publishes complete
snapshots atomically. Photos performs file reads and serialized writes on
workers. An immediate cache-status probe cancels its coalesced delayed callback
before releasing the timer reference, so widget teardown retains no orphaned
Tcl command. Cached rows confer no authorization: media always uses its current
server owner, while new upload/create actions require fresh gallery rows.
The current session's confirmed create and recovered-status receipts also
admit their exact gallery rows before rendering and selection. The Watcher
action checks that same current descriptor, session and upload permission;
an equal immutable replacement row remains eligible during catalogue renewal.
A refusal stays visible in its anchored Photos context. Stale-session receipts
cannot populate the current catalogue. Receipt acknowledgement alone does not
select an upload target; the existing host still verifies it independently.
An advertised `galleries:tree-v1` enables a complete JSON/revision read;
unsupported or invalid optional data retains the snapshot and falls back to
existing paged reads. Authentication/cancellation/throttling stop instead.
Only a complete current result prunes old rows and replaces the saved snapshot.
Short Tk batches apply changed rows without rebuilding unchanged widgets.
The account's last explicitly selected gallery opens in the adjacent grid,
falling back to the initial-gallery policy. The left tree selects a photo
gallery independently of the upload target chosen in Watcher or Import.
WinApp restores an approved rolling link from macOS Keychain or Windows
Credential Manager by rotating the refresh credential and verifying the same
issuer, scope and Admin identity. macOS can also restore a legacy temporary
listing grant before its original expiry.
An explicitly approved Admin Photos upgrade for the same installation and
account replaces the matching saved rolling binding and activates its new
session. The Photos workspace reloads permissions and gallery data from that
session.
When disconnected, the Photos pane offers the existing address and browser
link flow. The `--startup` path stays in the system tray until restored.

The embedded reader binds work to the exact live session and gallery and
cancels it when that selection is replaced. The default-on Subgalleries switch
adds direct child folder cards above the photo grid. Each cover is the first
authorized direct thumbnail, with a neutral folder fallback. Photos keeps
listings in memory and uses the current link grant. Internal cursor pages
append to a continuously scrolling grid. Scroll and layout signals share one
scheduled viewport update. Visible thumbnails lead a bounded adjacent-row
render band, so small scroll reversals can reuse existing Tk images. Image
decode stays in the worker; Tk image creation stays on the GUI thread.
One thumbnail worker publishes each ready result within a bounded serial
batch, avoiding a GUI polling round trip between its items. Bounded GUI slices
apply ready rasters and decoded-memory hits independently of in-flight I/O.
Foreground requests and viewport changes interrupt remaining thumbnail work;
generation, descriptor and gallery identity fence stale results and teardown.
The session request gate retains credential renewal and transport ownership.
One persistent disk-only lane independently verifies and decodes current public
cache hits. It never takes the transport gate or returns private Admin bytes;
misses go back to the original serialized worker. Its four-result queue and
one in-flight decode are bounded independently of network waiting. Identity
reservations survive an in-flight scroll reversal and metadata generations fence
replacement/close. The decoded LRU accounts four bytes per pixel within 16 MiB
and at most 256 entries. Eviction prefers non-visible entries; full-cache
overscan admission cannot evict recent history. Tk retains only the admitted
viewport/adjacent-row band.
`LinkingSession` owns one idle media HTTP/1.1 connection and one lazy verified
SSLContext. A completed validated response transfers its socket out of that
request's cancellation control before reuse. Old stop/finish calls cannot close
the next owner's socket. Both serialization gates remain unchanged. Pool leases
are revoked on uncertainty, renewal or closure; server close and incomplete
responses cannot be pooled. Only a stale borrowed GET failing before response
headers can reconnect once within its original deadline. Uploads and mutations
retain their original transport. Connection reuse does not authorize cache data.
Caller-owned `MediaReadTimings` records observe cache lookup/publication,
session admission, renewal and media transport without influencing policy.
Copied Photos diagnostics aggregate those phases with decode, queue wait and
Tk application, numeric render counters and callback duration, without photo
titles or paths. Manual navigation and the slideshow use the same
looping album order and prepare adjacent details in bounded memory. A per-user
cache stores server-opted-in bytes with content digests: ordinary thumbnails have
their own 262,144-entry pool with a shared configurable 4-GiB default,
independent of the 4,096-entry/1-GiB
detail/audio pool. The same lock and explicit gallery retention span both pools.
An authorized matching ETag revalidates the stored
photo bytes after their 60-second fresh interval. Authorized playlist
descriptors bind reused track bytes by SHA-256, size and MIME type. The
native player consumes local files and prepares the next track for handoff.
The initial authorized photo page reaches Tk before optional presentation
settings. That later request retains the same worker and transport gates;
foreground detail/page/audio precede it and thumbnails get a bounded first
turn. JPEG/MPO details request decoder reduction above the display target,
including sources below the allocation ceiling, before RGB conversion.
The post-draft pixel, transfer and display limits are unchanged. Disk preload
does not retain every gallery's decoded images or remove private revalidation.
`gallery_preload.py` prepares direct-photo renditions off the Tk thread.
Its explicit thumbnail-only mode covers only the selected direct gallery,
uses current authorized disk proofs to resume, yields to GUI-published foreground
demand and retains server throttling. Thumbnail completion cannot publish full
gallery cache counts/state; the existing two-rendition mode remains the owner
of full preload completeness. Private cache display still requires live checks.
Saved-key Finish owns a captured `legacy_revoke` lifetime through server
confirmation and operation-bound GUI acknowledgement. ModeAdmission atomically
exchanges its sole current ticket for the existing ConfigStore save reservation;
operation/config-generation checks reject stale callbacks. Ordinary Stop uses
legacy work, retains the credential and cannot be upgraded while running.
`thumbnail_cache_index.py` owns SQLite accounting under the canonical media
lock: O(1) totals, indexed eviction, dirty-before-mutation recovery and bounded
off-Tk reconciliation. It never authorizes media or substitutes for a body
hash. Same-operation receipts avoid repeated hashes only for the exact safe,
unchanged file. Shared quota settings use `config.py`; Photos publishes physical
ordinary count/bytes separately from coverage, pins and decoded/Tk memory.
`process_memory.py` measures current-process Windows working set or macOS RSS;
unsupported RAM/VRAM remains unknown. FIFO request gates retain existing
serial transport ownership. Cancelled session-gate tickets withdraw while the
active request still owns its slot. Superseded detail/prefetch reads cancel their
own operation event; current detail/page dispatch precedes refresh, and adjacent
lightbox preparation precedes grid thumbnails. No transport lane is added.
Speculative disk/warm queues do not indefinitely
yield explicit preload. Right inspector width is a separate desired width in
the existing version-1 UI-layout owner, preserved through temporary clamps.
Keep preloaded uses hashed retained-gallery directories outside ordinary LRU
limits. Explicit Admin preload adds an issuer/account-bound private namespace
and saved intent. Fresh, session-generation-bound Admin catalogue proofs admit
same-account thumbnail disk/decoded reuse for at most 60 seconds with an exact
strong ETag. Full bodies require their own digest and fresh response age for
ordinary HTTP/cache reads and explicit preload. Full viewer reads may
separately request an explicitly downloaded saved snapshot: a
hash-verified file is reusable when a fresh live catalogue proof matches its
issuer, verified account, gallery and photo, regardless of that file's original
response age. Expired catalogue proof refreshes the metadata page for its photo
group, not the full binary. Missing/corrupt files use the normal server path;
account/authentication changes, cancellation, known refusal and saved-intent
opt-out still block reuse. This viewer-only mode is off by default and changes
neither HTTP freshness metadata nor `stored_at`. It uses the existing linking
grant and API, without offline access or a new capability. Stale/unknown proof
requires fresh catalogue authorization before any saved-version display.
An actual newer ledger observation for the same account/photo/validator may
supersede a mounted descriptor's age. Caller timestamps never refresh authority.
Eligible interactive Admin reads negotiate the existing verified binary lane;
full private persistence remains conditional on explicit saved intent. Viewed
eligible thumbnails persist automatically under issuer/account keys in the
ordinary thumbnail pool; absent that account's opt-in, gallery pins are ignored
for these reads/writes so the shared thumbnail quota still applies. Full
preload skips only current authorized bytes, revalidating existing stale bodies.
Both full and thumbnail-only preload yield to current GUI-published demand
before catalogue pages and image reads.
Full preload publishes confirmed complete-photo counts during transfer and
reconciles them at final verification. Cache events refresh authoritative
storage observations through the existing worker, publishing indexed totals
before slower retained/RAM observations. A selected photo adopts its matching
active prefetch; it does not cancel and download that same image again.
The server retains ordinary no-store browsing and
verifies the photo and complete gallery ancestry as non-NSFW for this separate
opt-in.
Bounded server retry delays publish cancelable progress without raising quotas.
The workspace retains a bounded decoded thumbnail cache across album
selections under the current authorized session. The live session additionally retains up to
16 first-page metadata snapshots for at most the existing 60-second freshness
interval, without filtering rows or changing proof timestamps. A return can
render that page immediately while the same worker fetches fresh metadata.
Equal refreshed rows update proof ages while keeping their existing Tk tiles.
Larger JPEG preview variants use decoder reduction before RGB preparation.
The shared header control sits immediately left of Watcher status and exposes
all typed thumbnail count/bytes. Its anchored detail separates ordinary quota
and retained Keep preloaded storage. The latter uses bounded generation-keyed
metadata totals without body reads or holding the image lock during inventory.
RAM describes the current Windows working set or macOS resident set only.
Viewport changes share one in-flight request per thumbnail. Contextual album and photo
panels show indexed server metadata and local cache coverage. Detailed Admin
metadata is fetched on demand for the exact gallery or direct photo. Album
creation and visibility changes go through the same server-owned mutations as
the corresponding linked management actions. Native photo deletion uses the
saved Admin Photos `media:admin` grant, including existing links with the
historical `media:delete` bundle. It rechecks the live bearer and every direct
image under the gallery writer lease, then delegates to the web Admin
deletion owner. The bulk runtime
loads only for the authorized POST. A visible Admin album can check a small
indexed revision and reconcile loaded photo descriptors with its thumbnail
cache. Tree expansion is a local preference scoped to site and Admin account.
The launcher stores bounded window geometry and the Photos divider width in
separate atomic view state; hidden or restoring panes cannot replace a saved
width with their temporary default. The shared theme selects an installed UI
font and supersamples generated icons. The Windows display bootstrap respects
existing DPI awareness and runs before Tk. Activity persistence batches history
events on its own worker rather than blocking the Tk event drain.
The contextual Watcher action
verifies the gallery through the existing upload mode owner, then gives the
capture a temporary key bound to its live link and physical gallery. The
existing finish workflow drains uploads and flight reports before revoking
that key. Photos retains the site session independently.
The grid, lightbox, fullscreen and contextual controls
share the main WinApp window. The lightbox temporarily unmaps the main content
frame and restores its geometry and focus on dismissal, including after an
image load error. F and F11 toggle fullscreen. Pointer motion reveals the
controls briefly, including music transport for an authorized playlist.
Explicit slideshow launch enters fullscreen, advances through the album and
starts the configured soundtrack when permitted. The wheel or trackpad zooms
in either view. Both windowed and fullscreen geometry contain the current
frame. The default content fit removes detected black bands for display and
the toggle restores the original frame. Grid tile
placement changes at column breakpoints. The lightbox coalesces resize work
into lightweight previews followed by a full-quality render. A photo's location
action is available when the server supplies authorized coordinates. Installed
Windows acceptance and audible playback require separate evidence. Native
photo display uses 8-bit RGB on the Pillow/Tk path. On macOS, an available
AppKit bridge can decode compatible detail source bytes through Core Image
and present a 10-bit PQ raster in the same window. Admission checks the
current display's EDR capability. Core Animation tone maps the raster in a
floating-point layer using the available display headroom. The bounded
Pillow/Tk fallback covers Windows, SDR
displays, older Tk builds and images without usable HDR data.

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

Scope-capacity migration widens the four request, code, grant and refresh-family
scope columns from exact 64-byte to 255-byte binary storage without rewriting
grants. Existing short-scope readiness accepts either verified width per table;
unknown or incompatible metadata fails closed. The separate wide-capacity
status requires all four expanded columns and does not grant new permissions.
Each DDL statement can commit independently, so interruption is handled by
replay rather than rollback. Older code requiring exactly 64 bytes may refuse
the widened schema; narrowing it is not an automatic recovery path.
The migration limits each metadata-lock wait to at most five seconds, preserves
stricter existing settings and verifies restoration when it reduces the value;
this is not a total DDL
deadline. Its advisory lease ends before the runner's version checkpoint and
does not alone serialize concurrent checkpoint writers.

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
const CMS_VERSION = '1.15.5';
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

Attachment accounting uses the SQL-only model
`app/models/admin_storage_statistics.php`. The existing PDF settings service
publishes counts/bytes from committed original metadata. PDF/music editor
writers
invoke it under their existing file-operation lock; SimBrief download
publication
records the original after writing its manifest. The Admin storage
job imports missing categories once through the deferred attachment reader, then
aggregates database rows on repeat updates. Import never overwrites a concurrent
mutation row. The existing storage-statistics SQL owner also owns the derived
ledger; no extra model file or public filesystem scan is introduced.
Hosted preparation establishes the generated plan. Original sidecars remain
authoritative for delivery/integrity. Reporting failure never rolls back
committed media. Pre-edit generated-plan text contained 98 module-shaped
entries and 4,505 PHP file references (436 unique); those raw counts were not
compiled route metrics. The former allowance of two transitive modules,
max(4, 5%) more direct files, and no duplicate growth is historical policy.
Current comparison reports exact structural changes for review.

Explicit Update all diagnostics use the passive numeric Core observer
`app/runtime/storage_observer.php` and the private part
`app/services/admin_storage_refresh/diagnostics.php`. The workflow activates a
fresh observation window only around its existing phase callback, persists
merged
counters between requests and emits a sanitized terminal summary after saving
the terminal state. Media/index readers and the accounting Model can observe
their existing operations without importing the workflow service. Typed callback
sites are registered individually in the runtime dependency contract. The
historical estimate for this logging batch was two source files and no new
logical root. Hosted preparation establishes the generated plan; current
structural deltas are compared with the immutable trusted base for review.
Phase/operation timings overlap, and native file-call counts are not OS I/O
proof.

Storage refresh checkpoint events use diagnostic version 2. They share the
terminal run ID and report the current stage, phase work, and the duration of
the step that emitted the checkpoint. The final complete or partial event
retains the full version 1 diagnostic snapshot. In site maintenance completion
events, the before/after thumbnail metadata snapshots are in the public state.
Historical events may also contain copies at the top level.

The existing database-maintenance Service owns inspection timing and source-word
indexing. Its per-source accumulator retains broad lexical references separately
from production/test SQL evidence and requires table/column co-occurrence inside
one complete SQL-like literal. Vocabulary is prepared once per inspection;
non-ASCII/punctuation identifiers keep the legacy regex semantics. All schema,
source and rule-count inputs stay fresh on every explicit run. No persistent
source-analysis cache, extra runtime file or logical module is added; inspection
reuses the already loaded passive Core observer under unchanged closure limits.

The gallery editor prepares one Media management main tab containing the
independent
image manager and existing music/PDF/presentation/artwork forms. The image
preloader replaces only its original Images container; it does not own sibling
media sections. One shared file chooser uses the existing image, PDF and audio
upload coordinators. The gallery view associates the sticky navigation's Save
button with the existing guarded settings form through native form ownership.
No new persistence, schema or upload transport is introduced.

The Music workspace distinguishes its catalog player scopes from the outer
`data-music-editor="1"` mutation owner. Every add/remove/preference refresh
replaces that outer owner, never an inner catalog table. The existing music
Controller handles authenticated read-only preview, album pages and assignment
availability through the gallery editor route. Its shared streamer retains the
public music protocol after authorization; repository lookup never promotes a
previewed legacy file. The Model resolves membership only for bounded candidate
IDs. Serial browser batches reuse canonical mutation completion and fresh CAS
tokens. Playback reads only the activated player's own playlist, and detaching
its source disposes audio. These responsibilities reuse existing files and
logical owners; hosted preparation/FULL still owns closure-budget qualification.

Music failure reporting stays in the existing Controller owner and uses the
shared Admin-log receipt API. The Model distinguishes dirty legacy source
metadata from absence only after verified source resolution fails; no dirty
snapshot is promoted or silently reconciled. Diagnostics preserve failure stage,
selected identity, committed-write state and a response/log reference without
raw exceptions, SQL or absolute storage paths. PHP error logging is the
permanent
fallback when the Admin writer cannot persist. Expected runtime delta is no new
source file or logical root; actual dependency closure remains hosted evidence.

The public gallery controller prepares canonical presentation links only when
authorized photos and lightbox capability are available. Views render
translucent
PDF/music summary cards that wrap with the gallery's available width. The shared
PDF metadata queue and serialized audio metadata reader complete their totals.
Deferred presentation activation hands off to the existing lightbox scheduler,
including sparse photo-one loading and temporary soundtrack enablement.
Clipboard
copy and its selectable-URL fallback belong to the existing media-panel module.
The SEO guard allows `presentation` on gallery pages while the controller keeps
ordinary visitor authorization. Desktop native-fullscreen refusal retains the
desktop CSS shell and image stage; mobile presentation keeps its existing shell.
Physical-gallery defaults live in nullable versioned
`galleries.presentation_json`
and use the ordinary gallery revision/CSRF writer. The media tab associates its
controls with that same native form, including in the mounted drawer and without
JavaScript. Autoplay defaults ON and can be disabled per gallery. A retained
native
share disclosure configures a URL snapshot (autoplay, music, fullscreen,
exclusive
controls and both speed presets). Opening the share disclosure registers the
snapshot through a CSRF-protected POST to the already authorized gallery
controller. `gallery_lightbox_mode.php` owns canonical versioned options,
SHA-256 deduplication and bounded collision retries; `models/galleries.php`
owns insert-only `presentation_links` persistence. Shared HTTP adapters live in
`controllers/http_helpers.php`, already loaded by physical and Smart routes.
The full fingerprint includes
gallery kind, stable gallery ID, playback options, language and Smart source
filter. Unique indexes protect both the fingerprint and the globally unique
eight-character lowercase hexadecimal code. Identical requests reuse one row;
a short-code collision never overwrites it. Clean URLs use the application-root
`/presentation=<code>`; non-rewrite installations use
`index.php?presentation=<code>`. Root lookup reads only gallery kind/ID;
ordinary
gallery authorization then precedes settings/media reads. Smart destinations
re-enter the normal dispatcher and preserve its capability and source guards.
Resolved options reach the existing browser owner through escaped metadata;
playback retains the compact root address. Gallery slug normalization reserves
eight-character hexadecimal names and presentation prefixes while leaving
display titles unrestricted.
Password/age forms retain the code and validate its scope before returning to
the root presentation. A storage failure at that final return preserves the
valid grant and opens the ordinary gallery.
Missing/unknown link storage refuses creation/resolution with a safe error;
ordinary galleries and existing long links still work. Lazy System Health
exposes this storage dependency. No new runtime file or logical module is
introduced; existing owners contain the new declarations. The implementation-era
installed plan recorded 98 modules, 450 unique files, 4,103 direct entries and
3,653 duplicates, then described as exactly at the duplicate ceiling. Those
figures are historical. Hosted preparation establishes current closure metrics
and reports structural changes for review.
Public URLs snapshot these options; explicit link values override later gallery
edits. Missing/unknown gallery-default settings retain prior
enabled/music/medium behavior. Media delivery and visitor authorization are
unchanged.
The single slideshow timer also gates a launch-only one-second black hold on
decoded photo one, then hands off after its reveal. It never adds a synthetic
gallery item. Exclusive links hide controls by default only when explicitly
requested and retain Escape exit. Native fullscreen/sound remain browser-owned.
When either requested capability refuses automatic activation, the same launch
holds black on photo one and shows a compact confirmation outside the idle HUD.
Its click calls shared audio first and fullscreen second, before any await.
Exclusive links allow this initial confirmation, then hide controls normally.
Only settled launch/reveal work may start the existing advance scheduler;
close/stop invalidate pending results. No additional viewer or audio is created.

Smart Galleries reuse that hero description/applets view and the same launcher,
configurable share panel and activation lifecycle. Their URLs retain language
and
an active source filter, omit pagination/preview, and start at matching photo
one.
The existing canonical complete result determines attachment source membership;
the shared Smart attachment service rechecks public listing and visitor access.
PDF applets combine visible source documents/OFPs read-only, with
source-qualified
DOM IDs and unchanged protected physical-source delivery URLs. This excludes
hidden PDFs even for administrators viewing the public Smart collection. Music
keeps its existing exact-byte union. Global media masters remain independent;
explicit launch defaults do not alter the ordinary Smart slideshow preference.
The common prepared-HTML row and launcher live in the existing lightbox/media
view owner. Physical Markdown/link formatting stays in its original wrapper;
Smart descriptions retain escaped plain text. This keeps sharing the layout
from pulling physical-description dependencies into Smart/attached-gallery
routes.

Global PDF and music availability uses independent default-ON capabilities
`gallery_pdf_documents` and `gallery_music` in the canonical feature registry.
Missing preferences preserve enabled behavior on upgrades; explicit OFF survives
fresh-default replay. Shared editor/upload actions gate their individual media
operation. Dedicated routes and the historical OFP alias enforce OFF as well.
Public controllers omit discovery/presentation before loading attachment data;
the existing compact row therefore has no empty media column. SimBrief can
refresh descriptions/routes with PDF OFF while retaining an old original.

Admin storage uses the existing statistics model/service/view and manual Update
all coordinator. Photo derivative keysets are followed by physical-gallery
keysets, at most two galleries per step. The existing attachment owner measures
bounded indexes and expected original file sizes without payload hashing or a
recursive filesystem scan. Galleries without images and hidden/locked/disabled
originals count; Smart unions create no additional storage. Separate PDF/music
counts and bytes join the existing photograph total in `total_media_bytes`.
Unreadable indexes/originals produce explicit partial-accounting warnings.
Passive pages only read cached totals. See the accounting scope in
[gallery PDF documents](docs/GALLERY_PDF.md#admin-storage-accounting).

Gallery music selections and ordered preferences use a confined hidden sidecar.
`app/services/gallery_music.php` and its private projection/repository parts own
source selection, revisioned updates and one-original migration checkpoints.
`app/models/gallery_music.php` owns v1/v2 atomic index persistence. Immutable
new
audio originals use the protected `data/music/` repository through
`app/services/music_repository.php`; existing gallery-local files remain valid.
The separate SQL catalog owns logical identities, asset metadata, stable
gallery/track links, albums and song tags. It stores no audio bytes. Direct song
references and live album groups are expanded under the destination gallery's
access/download policy. Public projection batches metadata for requested sources
and never promotes or hashes the whole library. The protected gallery endpoint
validates the selected original before streaming. See
[music storage and limits](docs/GALLERY_MUSIC.md).

The editor's Media panel uses scoped nested Music, PDF and Presentation tabs;
the outer gallery tab and its independent form ownership remain unchanged.
The local music manager chooses standalone songs or live album references.
Global album edits update each referencing gallery's effective playlist and
public revision. Source-group order and download flags remain gallery-local.
Gallery assignment and future album additions preserve existing admission
limits; unexpected oversized live state is reported with bounded projection.

Maintenance Center registers `music.repository` as optional and selected by
default. Administrators can deselect it before approval. Analysis observes
readiness without moving files. Execution loads
the complete existing attachment owner only for this task, verifies at most one
original, switches its index reference and resumes verified local cleanup
through
a persisted journal. Central originals survive gallery deletion and Trash.
Storage reporting adds their SQL byte totals once and accounts remaining local
copies separately; ordinary gallery links never duplicate physical totals.
Removing a catalogued legacy selection preserves and verifies its central copy
before publishing the shortened gallery index. The gallery lock and source
revision remain held, and the canonical song identity is retained. Confirmed
pre-catalog schemas keep the documented original-only delete contract; partial
or unknown schema never permits deletion through that compatibility path.
After the music migration completes, Maintenance Center prunes at most 20
unbacked logical songs per step through the catalog transaction owner. The model
locks eligible identities and rechecks absence of central asset rows, active
gallery references and dirty-snapshot references before deletion. Existing FKs
remove dependent metadata; audio files and registered assets are never pruned.
This revised task requires a newly analyzed plan and records removed counts.

Public PDF/music card counts use a separate optional derived projection under
the existing `gallery-pdf-documents` runtime owner. The ready snapshot covers
unique source digests and live album references across accessible descendants;
current access, visibility, hidden-state and capability rules still apply.
Unknown or dirty rows omit the optional badge. Cards place nonzero PDF/music
badges in a compact right-aligned stack below the photo-count badge; when that
badge is enabled, the opened gallery's action bar places the same counts inline
immediately to its left. Public rendering reads projection rows only and never
reads or hashes original media; source originals and indexes remain
authoritative.
Supported mutations invalidate projection
state before source changes, while manual filesystem edits require the explicit
bounded Maintenance Center reconciliation. The first successful public HTML
GET for home, gallery, or Smart Gallery checks the durable
`gallery_attachment_usage.background_state` app-setting receipt and, when no
completion exists, queues a media-only initial pass through the authenticated
configured-origin `site_maintenance_cron` transport after the response. Each
worker request runs one existing batch of at most 25 galleries and queues
continuation while work remains. A later public request can recover interrupted
or busy work after the bounded lease/retry delay. This is one-time bootstrap,
not periodic scanning or broad maintenance, and completion is recorded only
when a full pass has no failed galleries. Supported mutations keep snapshots
current; later manual filesystem edits still require Maintenance Center
reconciliation. Its default-selected task processes up to 25 galleries per
step and hashes at most one legacy OFP candidate up to 25 MiB per step. If
required, it writes the resulting digest to the existing OFP manifest by
atomic replacement under the persistent shared source lock; original PDF/audio
bytes remain unchanged. Music reads also acquire a private
`.gallery-music/.lock`, creating that sidecar directory when needed. A new empty
gallery may receive insert-only ready-zero states only when no source metadata
exists. Analysis remains read-only. Automatic admission reuses the existing
`site-maintenance-work` runtime owner, and its private worker explicitly loads
`gallery-pdf-documents` before the bounded source scan. The public request
trigger remains lightweight and introduces no logical runtime root. The
historical plan had 98 logical modules; the expected delta was one existing
source file in the private-worker closure. Current generated-plan comparison
reports the actual structural delta for review.
The reviewed dynamic-site registry records the fixed module loader and lexical
media-ticket transport callbacks; request input cannot choose their targets.
The prior attachment migration recorded 98 logical modules, 4,085 direct file
entries, 441 unique PHP files and 3,644 duplicate entries in its tracked plan.
That work reused the attachment owner for one central storage service and two
private playlist parts. These figures are historical observations, not current
limits. Hosted preparation and exact plan comparison establish current
ownership and report structural changes for review.

PDF and audio routes share the existing attachment runtime owner under its
historical `gallery-pdf-documents` machine name. Public presentation loads it
only when attachments exist. This retains the complete routing/access closure
without adding a logical module beyond the consumed global allowance.
Authenticated flight-report actions load this same owner immediately before
status or attachment work; ordinary photo uploads do not acquire the PDF module.

Shared view helpers render native attachment disclosures;
`gallery-media-panels.js` owns bounded top-layer presentation without moving
forms out of their gallery. It retains native inline capability fallback and
reopens same-identity cards after canonical replacement. PDF/music launchers
share one description column; the existing miniplayer stays outside the list.

Smart music resolves complete canonical source-summary IDs before optional
attachment loading. The existing music service merges visible indexed tracks
by stored content digest and explicit logical identity, without audio decoding.
Catalog metadata is projected in batches over the authorized track list;
public requests never reconcile the whole filesystem. Source authorization
and track visibility remain enforced by protected physical delivery. Smart
presentation owns its independent default-off autoplay flag; no Smart music
filesystem is created. See `docs/SMART_GALLERIES.md` for union semantics.

One exclusive page-wide Audio owner synchronously applies the saved slideshow
preference before fullscreen awaits. Tables, editor cards and viewer HUD share
icon controls; only one source can play. Duration uses one separate silent,
bounded metadata reader. Upload photos partitions audio before image decoding
and retains acknowledged stages across exact retries. Download permission is
per track, defaults false and is checked in the protected controller as well as
presentation. See the music contract for lifecycle and byte-capture limitations.
The independent editor card uses canonical mutation completion and delegated
fragment replacement.

The compact `admin_music` controller delegates catalog operations to
`app/services/music_catalog.php`; its model owns SQL and revision-locked
transactions. The album detail retains its existing catalog-song selector and
adds a native multiple-file upload. Its Controller validates PHP upload provenance; the
catalog Service reuses the existing audio validator, repository, quota and
revision owners. The Model resolves exact original digests without merging
existing logical identities. Asset registration and append-only album
membership share one catalog transaction. The browser serializes originals,
carries fresh revisions and retains canonical acknowledgments through its
single owned fragment refresh. Unknown outcomes stop replay until passive
reload. There is no new PHP file, route, schema or logical runtime owner; the
implementation estimate expected no closure delta. See [album upload
semantics](docs/GALLERY_MUSIC.md) for user-facing behavior.

The manager also exposes authenticated, read-only original previews and bounded
album playback pages through its existing route. Controller-prepared URLs and
inert JSON bind the catalog and album to distinct player scopes. The existing
exclusive Audio owner adds pause/resume, native seeking, in-memory mute and
three-state repeat controls without changing public control markup. The Admin
scope retains its All/One/Off choice in its rendered control when the exclusive
owner changes; public players without that control retain repeat-all. One
restarts the current original without paging, and explicit navigation remains
independent. The existing plan owns repeat-one. A complete album uses
revision-pinned pages rather than copying all membership into the document;
source replacement and Stop cancel pending reads. The gallery and Admin preview
controllers share the HTTP helper's verified-audio responder, preserving the
existing public GET/HEAD/range protocol. The implementation estimate was one
existing HTTP-helper file in the Admin closure and no new source file or
logical module; current plan comparison reports the actual delta.

The music capability gates the route and navigation together.
The model batches existing gallery path fields for song usages and repository
origins. The controller prepares canonical, localized public URLs for both
rendered links and mutation contexts; a missing gallery contributes no URL.
The manager shares the existing taxonomy administration runtime root, avoiding
an unnecessary new logical owner. `tags.media_type` isolates
image/gallery assignments from music assignments, with PDF reserved. Existing
image slugs retain their globally unique namespace.

`admin-bulk-actions.js` owns Shift-click selection ranges for Admin item lists.
Ranges share the exact checkbox name, native form owner and visible list,
exclude hidden or disabled items, and emit ordinary change events. Detached
anchors cannot extend into replacement fragments. The Images module retains
selection presentation while using this shared range owner.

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

The
[public content widget architecture and operating contract](docs/PUBLIC_CONTENT_WIDGETS.md)
describes the currently implemented Admin lifecycle, seven public flow regions,
floating enhancement, mobile/no-JavaScript fallback, security boundaries,
maintenance and test ownership.

The public widget browser module owns coalesced floating geometry invalidation
for viewport changes, loaded fonts, widget content and protected control sizes,
including the picture-manager's separately positioned action panel. The existing
Admin fragment-refresh lifecycle calls its refresh hook after rebinding public
controls, so replaced controls join the same observer and solver without
creating a second refresh pipeline or reinstalling dismissal handlers.

The append-only widget schema is owned by
`database/migrations/202610100001_public_content_widgets.php`;
`app/models/public_content_widgets.php` remains the only widget SQL owner.
`app/services/public_content_widgets.php` owns closed enum normalization, safe
authored Markdown/URL policy, published page-scope selection and deterministic
region planning. Public controllers prepare a widget region plan **after**
existing gallery access decisions, and `app/views/public_content_widgets.php` is
the shared escaped SSR presentation owner. No view queries persistence, and no
visitor input publishes widget content.

The seven in-flow zones and the bounded floating fallback share exactly one
widget identity and one server-rendered HTML instance. The browser may
progressively fix at most two already-published panels to suitable desktop
viewports; narrow/zoomed/colliding layouts retain the normal-flow content. The
Admin pointer/keyboard map edits an unsaved draft and never invokes publication
until explicit authorized Save. EN/CS/DE/SV UI translations are maintained
independently of the single stored authored source language.

An empty upgraded installation shows no widget markup. Disabled and draft rows
are filtered before HTML creation; inaccessible gallery routes continue using
their existing access gate rather than becoming a widget display surface. The
sandboxed Admin preview projects unsaved drafts into the real Home/Gallery Theme
layout, with a narrow browser journey against a disposable source-copy
application. Broader Theme, device and accessibility coverage, database race and
upgrade/backup acceptance, and green exact-candidate CI remain outstanding
before the parent issue may close.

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

The registry is declarative. Each capability may declare its group, user-facing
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

The compact Features tables put native switches before their feature names.
Tinted group headers apply explicit patches to editable members. Autosave sends
only the requested keys through `save_feature_flags_from_post()`; absent keys
remain untouched. The direct/no-JavaScript complete form retains its historical
absence-as-disabled semantics and explicit Save action. Both paths require the
registry revision, Admin authentication and CSRF. The revision includes group
membership and factory values as well as editability, sources and dependencies.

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

The bundled Czech, English, German and Swedish JSON files are the authored
catalogs. `scripts/generate_translation_fallbacks.php` reproduces the older
PHP arrays using their recorded key membership. The PHP files are shipped for
installations that temporarily lack a JSON file and for older readers that
include the PHP path directly. Custom PHP packs still use the translation
service. Candidate preparation verifies the checked-in arrays before deriving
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

| Page | Handler | Responsibility |
| --- | --- | --- |
| `home` | `cms_home` | Public landing page with top-level galleries. |
| `gallery` | `cms_gallery` | Public gallery page with images, subgalleries, tags, maps, search, voting, and inline admin controls. |
| `tag` | `cms_tag` | Public tag page and tag-filtered gallery listing. |
| `public_search` | `cms_public_search` | JSON search endpoint for public gallery search bars. |
| `gallery_lightbox_data` | `cms_gallery_lightbox_data` | JSON payload for lightbox navigation and metadata. |
| `gallery_map_data` | `cms_gallery_map_data` | JSON map data from EXIF GPS and flight paths. EXIF GPS output follows the global default-enabled display setting plus nullable per-gallery overrides. |
| `picture_game` | `cms_picture_game` | Side-by-side image comparison game. |
| `vote` | `cms_vote` | Image voting endpoint. |

### Media and asset routes

| Page | Handler | Responsibility |
| --- | --- | --- |
| `media` | `cms_media` | Streams original media with access checks. |
| `thumb` | `cms_thumb` | Streams generated thumbnails. |
| `public_media` | `cms_public_media` | Legacy public media endpoint. |
| `public_thumb` | `cms_public_thumb` | Legacy public thumbnail endpoint. |
| `gallery_cover_asset` | `cms_gallery_cover_asset` | Streams gallery cover images. |
| `gallery_branding_asset` | `cms_gallery_branding_asset` | Streams gallery-specific branding images. |
| `theme_background_asset` | `cms_theme_background_asset` | Streams site/theme background assets. |
| `theme_branding_asset` | `cms_theme_branding_asset` | Streams site-wide branding assets. |
| `favicon_asset` | `cms_favicon_asset` | Streams configured favicon asset. |
| `theme_css` | `cms_theme_css` | Dynamic CSS endpoint generated from theme settings. |
| `robots` | `cms_robots_txt` | Robots file for crawlers. |
| `sitemap` | `cms_sitemap_xml` | XML sitemap with gallery and image URLs. |

### Access and download routes

| Page | Handler | Responsibility |
| --- | --- | --- |
| `gallery_access` | `cms_gallery_access` | Password form and validation for protected galleries. |
| `share` | `cms_share` | Share-token based access. |
| `download_gallery` | `cms_download_gallery` | Generates or serves gallery ZIP archive. |
| `picture_manager_download_selection` | `cms_picture_manager_download_selection` | Generates a transient ZIP archive for selected public-view Picture manager photos when native sharing is unavailable. |
| `download_all` | `cms_download_all` | Generates or serves full accessible archive. |

### Admin routes

| Page | Handler | Responsibility |
| --- | --- | --- |
| `admin` | `cms_admin` | Admin dashboard. |
| `admin_settings` | `cms_admin_settings` | Central global Settings overview and safe delegated edits. |
| `admin_login` | `cms_admin_login` | Admin login. |
| `admin_logout` | `cms_admin_logout` | Logout and token cleanup. |
| `admin_forgot_password` | `cms_admin_forgot_password` | Password reset request. |
| `admin_reset_password` | `cms_admin_reset_password` | Password reset completion. |
| `admin_google_start` | `cms_admin_google_start` | Google OAuth start. |
| `admin_google_callback` | `cms_admin_google_callback` | Google OAuth callback. |
| `admin_account` | `cms_admin_account` | Admin profile, email, password, Google linking, OpenAI settings. |
| `admin_theme` | `cms_admin_theme` | Theme, branding, layout, language and public UI settings. |
| `admin_discover` | `cms_admin_discover` | Filesystem gallery discovery. |
| `admin_import` | `cms_admin_import` | Imports discovered galleries into DB. |
| `admin_new_gallery` | `cms_admin_new_gallery` | Creates a new gallery folder and record. |
| `admin_edit_gallery` | `cms_admin_edit_gallery` | Edits gallery metadata and advanced settings, including manual date ranges and the embedded per-gallery EXIF date suggestion component. |
| `admin_gallery_dates` | `cms_admin_gallery_dates` | Reviews and applies editable EXIF-derived date-range suggestions globally or scoped to one gallery branch. |
| `admin_gallery_date_suggestion` | `cms_admin_gallery_date_suggestion` | Focused POST endpoint used by the reusable per-gallery EXIF suggestion component for AJAX and no-JavaScript fallback apply actions. |
| `admin_bulk_galleries` | `cms_admin_bulk_galleries` | Bulk gallery actions. |
| `admin_reorder_galleries` | `cms_admin_reorder_galleries` | Admin hierarchy/order changes. |
| `admin_reorder_public_galleries` | `cms_admin_reorder_public_galleries` | Public ordering changes. |
| `admin_upload` | `cms_admin_upload` | Upload images into existing or new galleries. |
| `admin_upload_settings` | `cms_admin_upload_settings` | Dedicated upload settings page for normal upload preferences and browser-pipeline limits. |
| `admin_upload_browser_batch` | `cms_admin_upload_browser_batch` | Browser admin-only endpoint that accepts browser-prepared store-only ZIP upload batches and places originals/thumbnails into the normal gallery structure. |
| `admin_thumbnail_browser_source_chunk` | `cms_admin_thumbnail_browser_source_chunk` | Browser admin-only endpoint that streams store-only ZIP source chunks containing original images for browser-side thumbnail rebuilds. |
| `admin_thumbnail_browser_upload_batch` | `cms_admin_thumbnail_browser_upload_batch` | Browser admin-only endpoint that accepts browser-prepared thumbnail ZIP batches and stores derivatives in canonical thumbnail locations. |
| `admin_bulk_images` | `cms_admin_bulk_images` | Bulk image operations. |
| `admin_reorder_images` | `cms_admin_reorder_images` | Image sort order changes. |
| `admin_edit_image` | `cms_admin_edit_image` | Image metadata, tags, AI metadata panel. |
| `admin_tags` | `cms_admin_tags` | Tag CRUD and tag metadata. |
| `admin_thumbnails` related routes | Multiple handlers | Thumbnail generation, deletion and notices. |
| `admin_integrity` | `cms_admin_integrity` | Filesystem and DB consistency check. |
| `admin_logs` related routes | Multiple handlers | Audit log view, update and export. |
| `admin_telemetry` related routes | Multiple handlers | Usage metrics, privacy settings and exports. |
| `admin_update` | `cms_admin_update` | Update checks and patch notes. |
| `admin_run_migrations` | `cms_admin_run_migrations` | Browser-triggered migration runner. |
| `admin_devmode` | `cms_admin_devmode` | Development diagnostics. |
| `admin_exif_gps_settings` | `cms_admin_exif_gps_settings` | Saves the global EXIF/GPS display default and can reset all per-gallery overrides. |

### Centralized Admin Settings ownership

`app/services/admin_settings_registry.php` is the ownership and discovery
registry for the central Settings hub. Stable section IDs are `general`,
`appearance`, `content`, `media`, `uploads`, `privacy`, and `advanced`. Registry
entries describe canonical keys, current/default resolvers, validation metadata,
sensitivity, migration readiness and specialized destinations. Discovery-only
entries index every global specialist control and registered feature flag
without rendering hundreds of duplicate cards. The registry does not replace the
domain services that own normalization or persistence.

`app/controllers/admin_settings.php` accepts only registry-whitelisted centrally
editable IDs. POST requests require Admin authentication and CSRF validation,
retain field-level errors, and save through
`admin_settings_save_editable_value()`. That function delegates to the same
focused setters used elsewhere, including `set_site_name()`,
`translation_set_public_language()`,
`translation_save_public_language_selector_settings()`,
`set_url_rewrite_enabled()`, `set_public_home_search_enabled()`,
`public_thumbnail_rendering_mode_save()`, `set_exif_gps_default_enabled()`, and
`set_dev_mode_enabled()`. Unknown IDs and specialized-only entries are rejected.
No generic submitted key can be written directly to `app_settings`.

`admin_settings_registry_projection()` selects the normalized POST section from
those same declarations before resolving entry values. General includes the
Website address fields. The historical Website address POST accepts that group
alone. The editable projection evaluates availability for the selected group,
including the public search capability and EXIF/GPS schema checks. Current
values are read when comparing the website address, the Admin language or the
legacy uploads menu preference. The normalizers and setters retain their own
validation and persistence responsibilities.

Browser upload limits are validated together against the current tuning. The
browser upload owner supplies omitted preferences and persists the resulting
batch. Language persistence and cookie intents, sidebar refresh and the
last-write website address continuation keep their established order.

The saved JSON response resolves the visible section again after persistence.
That projection reads the values, defaults and inherited dependencies used by
the section. Related work such as mobile upload details and the legacy menu
refresh follows its existing owner. A validated direct POST redirects to the
edited section or the new address. JSON validation errors return field errors
without preparing a page. The Settings hub, its cross-section search, a
server-rendered validation response and the Setup Wizard use the full registry.

The central page starts from a read-only ownership model and enables editing
only for the narrow safe set above. Complex Theme persistence, upload pipeline
settings, telemetry retention, Account/Google/OpenAI credentials, raw CSS,
uploaded branding, language packs, API keys, database repair/migrations and
destructive maintenance stay at their existing mutation boundaries. Sensitive
values are resolved to status labels before rendering and are never placed into
central HTML or logs.

Tag-page presentation keeps its existing inheritance rules:
`tag_page_gallery_grid_columns` and `tag_page_gallery_grid_rows` fall back to
global pagination dimensions, while `tag_page_gallery_description_layout` falls
back to the global Theme card layout. Hero-tag controls are distinct settings.
Per-gallery description layout, lightbox and EXIF/GPS overrides remain
per-gallery.

The navigation contract is implemented by `admin_settings_url()` and
`admin_settings_section_id()`. Central links contain both `section=<stable-id>`
and `#settings-<stable-id>`. The existing Admin tab module has an opt-in
`data-admin-tabs-url-mode="href"` mode for this page so JavaScript activation
updates the complete href in browser history rather than changing only the hash.
Existing tabs retain their original hash-only behavior. Normal links remain the
JavaScript-disabled fallback.

The complete source audit and setting inventory is maintained in
`docs/ADMIN_SETTINGS_INVENTORY.md`. The central page itself requires no database
migration. Optional existing schemas, for example telemetry or per-gallery
EXIF/GPS overrides, continue to gate only the features that already depend on
them.

The `admin_setup_wizard` route adds a guided Settings workflow, launched or
resumed from the central hub. Its service derives steps from the same registry,
its controller keeps an administrator-bound session draft, and its view presents
explanations, examples, per-setting skips, and a final approval summary. Skipped
values remain unchanged. Steps never persist application settings; only the
approved final request invokes the canonical domain setters. Theme previews
share the existing Theme presentation and browser module.

The first wizard version stages centrally editable settings and explicitly
supported scalar Theme settings. Specialized credentials, asset uploads,
filesystem relocation, and maintenance operations are explained and deferred to
their existing owners; those editor operations are outside the wizard draft. The
public installation URL and the physical gallery storage directory remain
distinct configuration concepts. The temporary implementation roadmap is
`TEMP_SETUP_WIZARD_IMPLEMENTATION.md`.

### Integration and automation routes

| Page | Handler | Responsibility |
| --- | --- | --- |
| `upload_automation_upload` | `cms_upload_automation_upload` | External watcher upload API. |
| `admin_upload_automation_token` | `cms_admin_upload_automation_token` | Token management for upload automation. |
| `admin_api_manager` | `cms_admin_api_manager` | API/export/import manager entry. |
| `gallery_migration_*` | Multiple handlers | Recursive manifests, bounded ZIP-package transfer, receive status, resume, and completion for gallery migration. |
| `admin_gallery_migration` | `cms_admin_gallery_migration` | Admin UI for gallery migration. |
| `admin_openai_text_assist` | `cms_admin_openai_text_assist` | OpenAI text and image-description helper endpoint. |
| `admin_simbrief_description` | `cms_admin_simbrief_description` | SimBrief-derived gallery description generation. |
| `navdata_lookup` | `cms_navdata_lookup` | Navigation waypoint lookup. |
| `admin_navdata` | `cms_admin_navdata` | Navigation data admin UI. |
| `admin_update_navdata` | `cms_admin_update_navdata` | Local navigation data refresh. |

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

Services are loaded through `app/services.php` in a deliberate dependency order.

Key service families:

| Family | Files | Responsibility |
| --- | --- | --- |
| Settings | `app_settings.php`, `theme.php`, `favorite_galleries.php`, `custom_css.php`, `translations.php` | DB-backed settings, theme defaults, favorite gallery/main-page shortcuts, CSS variables, language packs. |
| Gallery model | `gallery_lookup.php`, `gallery_mutations.php`, `gallery_paths.php`, `gallery_display.php`, `gallery_grid.php`, `gallery_dates.php`, `gallery_count_badges.php`, `gallery_description_layout.php` | Gallery queries, edits, URLs, manual date ranges, EXIF-derived date suggestions, display inheritance and presentation options. |
| Gallery assets | `gallery_covers.php`, `gallery_backgrounds.php`, `gallery_branding.php`, `favicon.php` | Cover, background, banner, logo, separator and favicon handling. |
| Images | `image_scanning.php`, `uploads.php`, `browser_uploads.php`, `dng_derivatives.php`, `picture_manager.php` | Image discovery, metadata scan, standard upload, browser client-prepared ZIP ingestion, copy/move, public-view selection sharing and DNG helper logic. |
| Thumbnails | `thumbnails.php`, `thumbnail_sources.php`, `thumbnail_generation.php`, `thumbnail_bundles.php`, `thumbnail_formats.php`, `thumbnail_html.php`, `thumbnail_bounds.php`, `thumbnail_maintenance.php`, `public_thumbnail_rendering.php` | Thumbnail pathing, static serving, generation, quality bounds, responsive/progressive server markup, and selected-gallery renderer policy. |
| Access | `gallery_access.php`, `auth_persistence.php`, `auth_throttle.php`, `google_auth.php`, `download_signatures.php` | Protected gallery access, admin sessions, durable login, Google linking, download signatures. |
| Tags | `tags.php`, `tag_metadata.php` | Tag CRUD, slugs, entity linking and weighted suggestions. |
| Search | `public_search.php`, `public_search_progressive.php`, `public_search_progressive/deferred.php`, `public_search_diagnostics.php`, models under `app/models/public_search*` | Public search policy/orchestration, ranking, localization and result shaping; SQL/data access, request-local profiling, EXPLAIN, and index/table inspection live in the model layer. |
| Maps and aviation | `exif.php`, `flight_maps.php`, `navigation_data.php`, `simbrief_descriptions.php` | EXIF GPS, default-enabled EXIF/GPS display policy with per-gallery overrides, flight route maps, waypoint lookup and SimBrief OFP processing. |
| AI | `ai_image_analysis.php`, `openai_text_assist.php` | Local AI metadata queue, OpenAI text/image-description integration. |
| Telemetry | `telemetry.php`, `telemetry_privacy.php`, `telemetry_settings.php`, `telemetry_rollup.php`, `database_observer.php` | Anonymous usage events, media serving metrics, privacy bucketing and rollups. |
| Admin operations | `admin_dashboard.php`, `admin_render_profiler.php`, `logs.php`, `admin_log_archives.php`, `updates.php`, `github.php`, `gallery_migration.php`, `site_maintenance.php` | Dashboard model, diagnostics, grouped and exportable audit logs, protected day archives, GitHub update checks, API migration and resumable scheduled maintenance. |

The optional per-gallery `newest_uploads_first` preference is off by default.
While enabled, a changed image scan persists the complete direct-image order by
registration timestamp and descending ID, including private images. Browser
upload batches retain this order instead of applying their source order. The
Images editor can also request the same ordering once; its authenticated reorder
endpoint holds the gallery writer lease while reading and saving the full set.
Its runtime module reuses the already-contained `http-not-found` owner, keeping
the same route closure without duplicating that response's files.
Manual order remains possible until a later changed scan. Missing pre-migration
columns keep the historic order; a submitted preference requires the column.
The timestamp is the local image registration time, not EXIF capture time or
filesystem modification time. A re-import that creates new image rows gives
them new local registration timestamps.

### Split Modules

A service or controller that grows past comfortable reading length is split into
part files under a sibling directory named after the module. The original file
stays at its original path and becomes the module entry point: it keeps the
module docblock, the shared constants, any shared type declaration, and an
ordered `require_once` list of its parts. Nothing outside the module changes, so
`app/services.php` keeps its single registration line and the historical include
contract and load order are preserved.

| Module entry point | Part directory | Parts |
| --- | --- | --- |
| `app/services/admin_storage_statistics.php` | `app/services/admin_storage_statistics/` | `jobs.php` (bounded photo/gallery cursors and additive cached snapshots) |
| `app/services/admin_setup_wizard.php` | `app/services/admin_setup_wizard/` | `catalog.php`, `draft.php`, `preferences.php`, `apply.php` (registry discovery, staged choices, operational owner adapters, and approved transactional settings writes) |
| `app/services/cooperative_galleries.php` | `app/services/cooperative_galleries/` | `validation.php`, `credentials.php`, `proposals.php`, `storage.php`, `sources.php` (peer, unanimous collaboration and local source preparation) |
| `app/services/cooperative_proposals.php` | `app/services/cooperative_proposals/` | `state.php`, `decisions.php`, `protocol.php`, `transport.php`, `verification.php`, `activation.php`, `maintenance.php`, `review.php`, `composition.php`, `metadata.php`, `workflow.php` (proposal exchange, email, direct invalidation and bounded activation) |
| `app/services/cooperative_content.php` | `app/services/cooperative_content/` | policy.php, catalog.php, admission.php, client.php, derivative_bytes.php, media.php (authorized public catalogs, bounded network admission and revocable metadata-free derivatives) |
| `app/services/cooperative_pairing.php` | `app/services/cooperative_pairing/` | `protocol.php`, `transport.php`, `storage.php`, `lifecycle.php`, `inbound.php`, `admin.php` (opt-in bilateral friendship orchestration) |
| `app/services/admin_dashboard.php` | `app/services/admin_dashboard/` | `maintenance_health.php` (bounded gallery-edit and lazy pending-image-move health) |
| `app/services/admin_operation_keys.php` | `app/services/admin_operation_keys/` | `diagnostics.php`, `maintenance.php` (bounded replay outcome projection and explicit operator reconciliation) |
| `app/services/admin_gallery_report.php` | `app/services/admin_gallery_report/` | `job.php`, `image_summary.php`, `gps.php`, `system_summary.php`, `database_section.php`, `content_summary.php`, `query_helpers.php`, `format.php`, `render.php` |
| `app/services/admin_test_runs.php` | `app/services/admin_test_runs/` | `paths.php`, `storage.php`, `context.php`, `snapshot.php`, `lifecycle.php`, `recording.php`, `summary.php`, `panel.php` |
| `app/services/admin_test_run_analysis.php` | `app/services/admin_test_run_analysis/` | `sql_analysis.php`, `sanitization.php`, `browser.php`, `cache_analysis.php`, `maintenance_analysis.php`, `request_analysis.php`, `flags.php` |
| `app/services/browser_uploads.php` | `app/services/browser_uploads/` | `exception.php`, `settings.php`, `zip_parsing.php`, `batch_state.php`, `payload_validation.php`, `manifest.php`, `pipeline.php` |
| `app/services/gallery_migration.php` | `app/services/gallery_migration/` | `versions.php`, `temporary_files.php`, `jobs.php`, `metadata.php`, `assets.php`, `manifest.php`, `packages.php`, `target_setup.php`, `install.php`, `recovery.php`, `http.php` |
| `app/models/public_search_progressive.php` | `app/models/public_search_progressive/` | `deferred.php` |
| `app/services/public_search_progressive.php` | `app/services/public_search_progressive/` | `deferred.php` |
| `app/services/app_linking.php` | `app/services/app_linking/` | `search.php` (authorized gallery typeahead and hierarchy) |
| `app/services/feature_flags.php` | `app/services/feature_flags/` | `registry.php`, `adapters.php`, `policy.php`, `admin.php`, `routes.php` |
| `app/services/cache_lifecycle.php` | `app/services/cache_lifecycle/` | `policy.php`, `storage.php`, `inventory.php`, `reclamation.php`, `visitor.php`, `chain.php`, `observability.php`, `registry.php` |
| `app/services/updates_jobs.php` | `app/services/updates_jobs/` | `budget.php`, `errors.php`, `state.php`, `lifecycle.php`, `download.php`, `plan.php`, `activation.php`, `cleanup.php` |
| `app/services/custom_css.php` | `app/services/custom_css/` | `visual_background_save.php` (reviewed background attachment staged and committed through the existing CSS Save owner) |
| `app/services/gallery_backgrounds.php` | `app/services/gallery_backgrounds/` | `visual_css_save.php` (opaque background revision, shared writer lock and private upload staging for the existing CSS Save owner) |
| `app/controllers/admin_galleries_edit_page.php` | `app/controllers/admin_galleries_edit_page/` | `capabilities.php`, `post_actions.php`, `overview.php`, `tab_identity.php`, `tab_access.php`, `tab_display.php`, `tab_media.php`, `tab_images.php`, `tab_tools.php`, `controller.php` |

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

- **a part file sits one directory deeper than the module entry file, so every
  filesystem-relative expression must be re-based when a function moves into
  one.** From `app/<layer>/<module>/<part>.php`, the project root is
  `dirname(__DIR__, 3)`; the `dirname(__DIR__, 2)` that was correct in the entry
  file now resolves to `app/`. This is silent: the expression is still valid PHP
  and the code still runs, it just reads and writes the wrong location. Part
  files that resolve project-root paths carry a path note in their docblock, and
  `tests/module_split_path_resolution_test.php` enforces the depth for every
  part file in the repository;
- a function that filters or normalizes file paths by naming its own module —
  backtrace filtering, for example — must be widened to the whole part
  directory, not just the entry file it used to live in;

- every part file declares `strict_types`, the module namespace, and its own
  `use` imports, so it reads independently;
- shared constants and shared types stay in the entry point and are loaded
  before any part that uses them;
- a part file is never required directly from outside its own module;
- source-level contract checks must read the whole module, not the entry file.
  Tests use `module_source()` from `tests/support/module_source.php`;
  `scripts/check_admin_mutation_contracts.php` does the same inside
  `contract_file()`.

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

The legacy boolean helpers remain for narrow compatibility code, but they are
not
policy evidence at a boundary that must distinguish confirmed absence from an
inspection failure. The completed reliability architecture uses
`app/services/schema_inspection.php` for structured observation and three
separate policy layers according to risk: security/access policy,
`app/services/mutation_schema_policy.php` for destructive and ingestion work,
and
`app/services/presentation_schema_policy.php` for optional
presentation/reporting
features. The implementation keeps schema observation separate from feature
policy:

- confirmed missing objects may use a migration-required response or a proven
  compatibility path;
- unknown access, privacy, authentication, ingestion, and destructive-mutation
  state must stop safely;
- optional presentation may use a safe display fallback when omission cannot
  weaken authorization or authorize a write;
- Admin diagnostics should preserve partial results while reporting inspection
  failure separately from pending migrations;
- request-local caching retains structured state and must be reset after DDL
  when migration validation occurs in the same process.

The service validates identifiers and executes bound queries against
`information_schema.TABLES`, `COLUMNS`, and `STATISTICS`. It also exposes cached
column-definition token and nullability inspection for compatibility decisions
such
as historical visibility vocabulary and nullable per-gallery presentation
overrides. Query failures produce
bounded `unknown` results with a safe SQLSTATE or `inspection_failed` category;
raw exception messages never enter the result. Feature aggregation preserves
individual requirements and applies `unknown > missing > available` precedence.
The pure `schema_inspection_query_definition()` boundary owns the production SQL
and bound-parameter mapping, allowing focused tests to verify active-database
scoping without opening a live connection. The same tests protect registration
order, cache identity, cache reset, predicate exclusivity, and diagnostic
redaction.
The first caller conversion is the security-sensitive NSFW Guard. Its feature
status aggregates `galleries.nsfw_enabled` and `images.nsfw_enabled`. A complete
schema preserves the established inherited-gallery and image-level policy. A
confirmed pre-feature schema retains the historical compatibility path because
that schema could not store NSFW flags. An `unknown` inspection result raises a
dedicated policy exception before protected gallery, media, thumbnail,
lightbox, map, or metadata output can continue.

`app/bootstrap/dispatch.php` catches the shared
`PublicSchemaPolicyUnavailableException`
boundary and delegates to a focused response helper. Feature-specific exceptions
carry only bounded policy metadata: a validated capability key such as
`gallery_access`, `gallery_visibility`, or `nsfw_guard`, a normalized schema
state, and a stable error code. Human pages receive minimal translated HTML,
structured endpoints receive JSON, and media or crawler endpoints receive
plain text. Every representation uses HTTP 503, private no-store caching, a
retry hint, and an optional safe request identifier. Normal layouts are skipped
to avoid recursively requesting protected gallery metadata.

Before writing the response, the helper records a bounded security event through
the existing Admin log service. NSFW keeps its established
`security.nsfw_schema_inspection_unavailable` event key; the converted Phase 9
policies use `security.public_schema_inspection_unavailable`. A genuine metadata
inspection failure is logged as `unknown` / `inspection_failed`, while a
confirmed partially applied gallery-access migration is logged as
`missing` / `partial_schema`. Context is otherwise restricted to the validated
feature key, normalized route, response representation, and safe request
correlation. Raw SQL, database exception text, credentials, DSNs, session
values,
CSRF values, passwords, and access/reset/share tokens are excluded. Admin
logging
is best-effort and already isolates storage failures, so an unavailable or
partially migrated log table cannot replace or delay the public 503 response.

Admin System Health reports available, confirmed missing, and unknown states
separately. Gallery and image controls distinguish migration guidance from an
inspection outage, while explicit NSFW form and bulk mutations are refused
unless the complete schema is verified. The shared inspection service still
owns observation only; NSFW access and mutation decisions remain in the feature
service and controller layers.

`admin_schema_health_model()` is the shared Admin interpretation boundary.
`admin_nsfw_schema_health_model()` remains a focused compatibility wrapper. The
generic model contains state, validated affected table/column identities, safe
suggested-check keys, and a request identifier only for unknown state. It also
supports a configuration-disabled state for feature policies where a real
opt-out
exists. NSFW Guard is core access policy and currently has no feature flag.

`admin_security_schema_health_statuses()` registers all converted security and
authentication capabilities. The deferred System Health card and
`admin_diagnostics` consume this same model.
Missing or unknown state adds an Action badge to both the main Maintenance tab
and nested System Health tab. Available and intentionally disabled states are
non-warning health outcomes. Runtime Diagnostics includes the state in its
visible panel and copyable report; unknown state provides connection, selected-
database, and schema-permission guidance plus the request reference. Raw
exception diagnostics and unvalidated object names never enter the model.

### NSFW pilot validation before wider conversion

Phase 8 reviewed the complete NSFW pilot before allowing another feature to
adopt the three-state model. The result contract is intentionally retained
without renaming. Object inspections expose `state`, `object_type`, `table`,
`object`, `error_code`, and `diagnostic`; feature aggregates expose `state`,
`feature`, and `requirements`. Policy callers normally use
`schema_inspection_is_available()`, `schema_inspection_is_missing()`, and
`schema_inspection_is_unknown()` rather than indexing `state` repeatedly. The
Admin health normalizer is the deliberate exception because it transforms
individual requirements into a bounded diagnostic model.

The request-local cache also defines the query budget. NSFW Guard requires two
columns, so the first capability check performs at most two
`information_schema.COLUMNS` queries in one PHP request. Repeated calls through
gallery inheritance checks, image policy checks, readiness predicates, and
other NSFW helpers reuse those two structured results. A later HTTP request gets
a fresh cache by design.

Migration execution is a cache invalidation boundary. `run_migrations()` clears
request-local schema inspection state after bootstrapping `schema_migrations`,
after successful or safely duplicate-replayed schema DDL (`CREATE`, `ALTER`,
`DROP`, `RENAME`), and after successful migration `after` repair callbacks.
This ensures a migration callback or same-process post-migration validator
cannot reuse a capability answer observed before the schema change. Data-only
migration statements do not clear the schema cache because they cannot change a
table, column, or index capability.

The Phase 8 review accepted the public and Admin presentation split unchanged.
Public human routes use translated minimal HTML, structured routes use JSON, and
media/crawler routes use plain text, all with HTTP 503 and the same redaction
boundary. Admin health continues to distinguish `missing` from `unknown`.
Logging remains best-effort and bounded to the stable security event and safe
context. No repository-wide caller conversion begins until these pilot
contracts and the full regression suite remain green.

### Phase 9 security and authentication capability conversion

Phase 9 extends the validated pilot contract across the security boundary while
keeping schema observation separate from authorization policy. The conversion is
intentionally capability-based rather than a repository-wide replacement of
every
legacy boolean helper.

The converted capability map is:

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

`gallery_access_schema_is_confirmed_legacy()` is deliberately stricter than a
feature-level `missing` result. Every required access column must be confirmed
absent before the old unprotected/listed compatibility model may be used. If one
column exists and another does not, the installation is considered partially
migrated. Public policy fails closed because existing rows may already carry a
password mode, unlisted flag, or token hash that would be lost by substituting
legacy defaults.

Visibility compatibility is based on the column definition rather than a broad
query failure catch. `schema_inspection_column_definition_contains()` first
verifies the column and then checks whether its trusted definition contains the
canonical `unpublished` token. A successful negative answer proves the
historical
`draft` vocabulary. An inspection failure is `unknown` and may not choose either
vocabulary on the application's behalf.

Sensitive public routes run the three access/privacy preflights in the
dispatcher
before calling the route controller: visibility, gallery access, and NSFW Guard.
The protected set includes gallery/home/tag/share flows, media and thumbnail
routes, lightbox/map/search metadata, sitemap output, branding/cover assets,
voting/game flows that can reveal gallery state, and gallery downloads. This
prevents partial HTML, JSON, archive data, or image bytes from being emitted
before
the policy decision is known. Service-layer callers such as sitemap/listing,
favorite galleries, and gallery sidecars also assert the capability where they
choose between current and historical schema shapes.

`cms_public_schema_unavailable()` is the generic public boundary. It keeps the
Phase 8 route representations, HTTP 503 status, no-store/retry/noindex behavior,
translation, and request correlation. `public_schema_log_unavailable()` emits
the
stable generic event `security.public_schema_inspection_unavailable` for
converted
capabilities, while the established NSFW event name is preserved for NSFW Guard.
No raw exception message crosses this boundary.

#### Authentication rules

Authentication preserves the distinction between the primary PHP session and
optional database-backed conveniences. A confirmed missing
`admin_remember_tokens` table disables only persistent browser login. Password
or
Google authentication can still establish the ordinary session. Unknown metadata
state does not authorize token issuance or use. Restore/revoke paths remove or
ignore the cookie safely, and login/account flows catch the bounded schema
exception so the successfully established session is not discarded merely
because
remember-login persistence is temporarily unavailable.

`users.email` has its own capability because older installations can still
support
username/password authentication without recovery email. Password reset is a
separate aggregate capability requiring both `users.email` and
`password_reset_tokens`. Identity lookup may use email only after the column is
verified. Unknown email metadata is never reported as an invalid
username/password
attempt, and password-reset request/consume flows report an operational schema
problem instead of pretending the token/account is invalid.

Google OAuth configuration readiness and identity-link schema readiness are
separate. Client configuration can be complete while `user_google_accounts` is
missing or unknown. Linked-account operations therefore use
`google_auth_schema_operation_available()` rather than a single boolean
readiness
check. Password login remains independent. Callback logs record bounded
operation
and exception class/category information only, not OAuth errors, client secrets,
tokens, DSNs, or raw database exception text.

#### Share-token revocation exception

Token generation and use are authorization-producing operations and require
verified
storage. Revocation is security-tightening and follows a narrower rule. Once the
core access columns containing `access_token_hash` and expiry are verified, the
application always permits clearing that validating hash. If the optional
encrypted
`access_share_token` display column is available it is cleared too. If that
optional
column is missing or unknown, clearing the hash still invalidates every external
copy. This asymmetry prevents an inspection problem from making an existing
share
link impossible to revoke.

#### System Health and diagnostics

`admin_security_schema_health_statuses()` normalizes all Phase 9 capability
states
through `admin_schema_health_model()`. Missing and unknown states raise the
Admin
Maintenance/System Health action signal. A configuration-disabled
persistent-login
or Google integration may be shown as `disabled` where the capability is
genuinely
not in use. Runtime Diagnostics uses the same complete capability set and places
only bounded object names, safe suggested-check identifiers, and optional
request
references in its visible and copyable report.

The Phase 9 tests exercise current, confirmed legacy, partial migration, and
unknown
states; real dispatcher refusal before protected handlers; route-specific
response
formats; bounded log redaction; authentication compatibility; request-cache
reuse;
and the full System Health registry. Phase 10 destructive/ingestion conversion
is
not part of this architecture change.

### Phase 10 destructive and ingestion mutation policy

Phase 10 applies the same three-state inspection vocabulary to operations that
can
delete, move, import, generate, repair, revoke, or replace persistent state. The
policy layer is `app/services/mutation_schema_policy.php`. It does not discover
schema independently. It composes results from `schema_inspection.php`, applies
mutation-specific compatibility rules, emits bounded refusal diagnostics, and
raises `MutationSchemaUnavailableException` before an unsafe mutation begins.

The default decision is intentionally stricter than read-only presentation:

| State | Mutation decision |
|---|---|
| `available` | Preserve the existing mutation behavior. |
| `missing` | Require the migration, or enter only an explicitly proven compatibility/bootstrap path. |
| `unknown` | Refuse or pause before irreversible target state is changed. |

The converted capability map is:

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

The important Phase 10 boundary is not merely whether a schema check exists, but
**where it runs**. Each converted workflow performs its required inspection
before
the first target-side irreversible change:

- classic upload and prepared browser ZIP upload verify image registration plus
  thumbnail-write compatibility before moving/writing originals into the
  gallery;
- WebDAV verifies credential storage and ingestion schema before consuming a PUT
  into the gallery target;
- gallery migration verifies target schema before job preparation, metadata
  writes,
  original registration, thumbnail installation, and completion. The resumable
  job
  record remains available when a schema check refuses progress;
- thumbnail generation preflights the core metadata table **and optional
  write-shape
  columns** before creating derivative directories or files. This prevents a
  later
  optional-column inspection failure from occurring only after a derivative was
  already replaced;
- gallery deletion and move/copy inspect core ownership/path schema before
  database
  or filesystem mutation, then inspect optional cleanup dependencies explicitly;
- database maintenance requires conclusive inspection before live cleanup or
  repair;
- updater installers may download and extract staging content first, but call
  `application_update_assert_activation_schema_known()` immediately before
  `application_update_copy_files()` touches the active installation.

This ordering is what makes a refusal recoverable. Uploaded files can remain in
PHP
temporary storage or the prepared ZIP, resumable migration job state remains on
disk, source gallery files remain untouched, credentials remain unchanged, and
an
update archive can remain staged without partially replacing the running
program.

#### Optional compatibility dependencies

`mutation_schema_optional_table_column_available()`,
`mutation_schema_optional_table_columns_available()`, and
`mutation_schema_optional_column_available()` encode the only acceptable legacy
skip rule: a successful metadata query must prove the dependency is absent. An
inspection exception is never converted to `false`. It is normalized to
`unknown`
and aborts the mutation. This removes the destructive ambiguity of the legacy
`db_table_exists()` and `db_column_exists()` wrappers, which still return
boolean
`false` for both absence and inspection failure and therefore remain unsuitable
for
new mutation policy.

Thumbnail metadata has an additional compatibility preflight in
`thumbnail_metadata_preflight_write_schema()`. If the complete metadata table is
confirmed absent, file-only derivative behavior remains available. If the table
is
present, optional variant columns (`derivative_version`, `gallery_id`,
`thumbnail_rel_path`) and optional source-geometry fields on `images` are
inspected
before file mutation. Confirmed missing fields are omitted from the write shape;
unknown fields stop the write.

#### Credential revocation uses a narrower capability

Issuing or trusting an upload credential requires the complete authentication
schema. Revocation is security-tightening, so it uses the smallest verified
column
set needed to disable/delete the credential:

- `upload_automation_revocation_schema_status()` needs token identity, gallery
  ownership, `active`, and `revoked_at`, not `token_hash` or descriptive fields;
- `mobile_webdav_revocation_schema_status()` needs the row `id` required for the
  existing delete operation.

This deliberately allows an administrator to shut off a credential even if an
unrelated column is missing. An inspection failure of the revocation columns
still
refuses the mutation.

#### Mutation diagnostics and System Health

`database.mutation_schema_refused` is the shared bounded refusal event. Context
is
limited to the validated feature identifier, normalized `missing`/`unknown`
state,
stable operation identifier, and validated affected table/column names. Raw PDO
messages, SQL, credentials, API keys, WebDAV passwords, filesystem paths,
migration
source paths, and updater staging paths never belong in this event.

`admin_mutation_schema_health_statuses()` registers the ten Phase 10
capabilities
through the same `admin_schema_health_model()` used by Phase 9. Dashboard
Maintenance
and Runtime Diagnostics therefore report the exact shared state. Missing or
unknown
capabilities raise the System Health Action signal. Unknown state may expose a
safe
request reference and bounded checks for database connectivity, selected
database,
and metadata-inspection permission.

`tests/mutation_schema_policy_test.php` protects state precedence, optional
compatibility, narrow revocation, query-cache budgets, removal of legacy boolean
helpers from the converted mutation paths, health/diagnostics registration,
preflight ordering, and updater source-package requirements. Optional
presentation/reporting policy remains separate because safe read omission and
destructive mutation refusal are different decisions.

### Phase 11 optional presentation and reporting policy

`app/services/presentation_schema_policy.php` completes the three-state
conversion
for optional UI, reporting, maps, AI assistance, navigation integrations, and
telemetry. It composes the same structured inspection results as the security
and
mutation layers but applies a different read policy:

| State | Optional read/render | Dependent write |
|---|---|---|
| `available` | Render or query normally. | Preserve the existing write. |
| `missing` | Omit the optional feature or show migration guidance. | Refuse when the write requires the feature; an audited legacy path may intentionally omit optional persistence. |
| `unknown` | The core page may continue only when omission cannot expose protected data or weaken authorization. Log bounded degraded state and surface it in System Health. | Never treat as absence. Refuse the write, or skip only an incidental optional side effect while leaving the primary non-database operation independent. |
| `disabled` | System Health reports the configured feature as disabled without probing its schema. | The disabled feature does not initiate its write workflow. |

The named Phase 11 capability registry covers:

- GPS/EXIF metadata and nullable per-gallery GPS override storage;
- flight-route persistence and local flight-map navigation data;
- image voting and Picture Game storage;
- lightbox browsing-mode overrides, including definition-token validation for
  the
  supported mode vocabulary;
- OpenAI text-assistance settings and the optional image-input setting column;
- local AI image-analysis metadata and queue tables;
- SimBrief route-map persistence independently of remote OFP/draft generation;
- navigation-data cache and persistent navigation account/token storage, plus a
  narrow account-deletion capability for disconnect/revocation;
- telemetry settings and the complete telemetry reporting/rollup table set;
- the Complete Admin Gallery Report dependency set.

Metadata-organizer capture-date grouping uses a narrow internal structured
capability
for `images.exif_taken_at`. It intentionally does not add a sixteenth System
Health
card because it is a derivative EXIF consumer rather than an independently
configured
feature.

#### Read degradation versus write authorization

Read-only helpers such as `exif_gps_schema_ready()`,
`flight_map_schema_ready()`,
`gallery_lightbox_browsing_mode_schema_ready()`, navigation-cache readers, and
AI
presentation checks now delegate to `presentation_schema_render_available()`. A
confirmed absent optional feature is omitted. An inspection failure is also
omitted
from the base page only when that omission is safe, and
`database.presentation_schema_degraded` records a bounded
feature/state/operation
entry. The log contains validated database-object names only and never raw PDO
messages, SQL, DSNs, credentials, OAuth/API tokens, cookies, reset/share tokens,
CSRF values, or filesystem paths.

State-changing entry points do not rely on those boolean presentation wrappers.
Voting and Picture Game writes, voting-enabled gallery creation/import, explicit
or
inherited lightbox override persistence during gallery creation/import/metadata
organization, per-gallery presentation setting changes, OpenAI profile settings,
AI
queue state transitions, navigation account persistence, telemetry
settings/maintenance, flight-map persistence, and related mutations use
`presentation_schema_assert_write_available()` or the narrower
`presentation_schema_assert_known()` compatibility boundary. Picture Game pair
selection is treated as a write because rendering a new pair records the
displayed
images before the visitor votes.

Two intentional split-workflow cases preserve useful primary behavior without
claiming a database write succeeded. Navigraph/OAuth can keep session-only state
on
a schema positively confirmed to predate persistent account storage, but an
`unknown` account schema cannot be treated as legacy. SimBrief may still fetch
and
render a description draft when route-map persistence is missing or temporarily
uninspectable; only the optional route-map database write is omitted.

#### Reporting and telemetry

The Complete Admin Gallery Report now uses structured inspection for every known
optional table/column dependency and emits generic unavailable text instead of
raw
database exception messages. Its direct query of `information_schema.TABLES` is
intentional: the report must enumerate the current database's complete set of
base
tables dynamically, so a named-object existence helper cannot replace that
query.
The Picture Game report groups `winner_image_id` into completed selections
versus
displayed-without-selection rows instead of referencing a nonexistent `vote`
column.

Telemetry distinguishes the settings table from the complete report/maintenance
shape. Dashboard/export reads require the reporting capability. Setting saves
require verified settings storage. Daily rollup and retention purge may no-op
for a
confirmed pre-telemetry schema, but an `unknown` reporting schema raises the
Phase
11 policy boundary instead of silently reporting successful maintenance.

The audit-remediation telemetry contract additionally makes the semantic owners
explicit. `telemetry_sessions` is the canonical unique-session source, while
`public.page_views` is an explicit aggregate event rather than a side effect of
session start. Semantics version `2` records the transition boundary so
historical
session-row counters are not silently presented as corrected data. Photo
activation
is owned by one browser state machine shared byte-for-byte by `usage.js` and the
compatibility `telemetry.js`; preloading does not create photo-open events and
activation origin is restricted to a bounded technical vocabulary. Traffic
reports
may be segmented as all, bot-classified, or non-bot-classified without treating
the
classification as a human identity signal.

Performance/media/cache/database observability is deliberately scoped.
Page-load,
visible-image decode/display, PHP-observed media bytes, decoded-lightbox
in-memory
cache events, and bounded PDO execution aggregates each identify their
measurement
layer in the Admin export. Query text and bound values are never telemetry
payloads.
The database observer buffers request-local aggregates and suppresses re-entrant
telemetry writes. Hourly aggregate writes normalize irrelevant dimensions per
metric
family to reduce row/index cardinality without changing report meaning.

Stage 6 storage tuning is evidence-driven. The authenticated telemetry export
can
report exact rows, data/index bytes, oldest/newest rows, approximate recent row
growth, configured retention, and bounded per-metric dimension cardinality. The
same
export also records request-local SQL execution timings for fixed report-query
families and sanitized `EXPLAIN` metadata for a fixed source-owned subset of
representative telemetry report queries. SQL text, bound values, result
payloads,
and raw database errors never enter this evidence layer, and EXPLAIN probes run
only
after the runtime timing snapshot has been captured. The export also compares
recent
completed-day hourly totals with persisted daily rollups by metric, excluding
the
current partial day, and reports exact match, mismatch, missing daily data, or
no
samples. These diagnostics do not change indexes or retention. The current
30-day
export remains inside the default hourly-retention horizon; any future report
window
beyond hourly retention must use daily rollups only after this consistency
evidence
shows that their corrected semantics match the hourly source.

#### Lazy System Health and cache budget

`presentation_schema_health_definitions()` stores callable resolvers, not eager
status arrays. `admin_presentation_schema_health_statuses()` evaluates the
relevant
feature flag first. A disabled optional feature therefore reports `disabled`
with
zero metadata queries. Enabled features invoke only their resolver and reuse the
request-local object cache shared by all other policies. The voting capability,
for
example, requires exactly ten first-use metadata probes and no additional probes
when checked repeatedly in the same request. Shared flight-map requirements are
likewise cached when both flight maps and SimBrief health are displayed.

System Health and Runtime Diagnostics consume the same fifteen capability
entries.
`available`, `missing`, `unknown`, and configuration `disabled` are preserved as
distinct operator states. Unknown entries expose only bounded affected object
names,
safe suggested checks, and request correlation.

`tests/presentation_schema_policy_test.php` protects state precedence, safe read
degradation, write refusal, bounded logging, the voting query budget, zero-query
lazy registry construction, exact capability registration, converted-source
audits,
Admin report dynamic-inventory justification, AI worker exception redaction, and
Runtime Diagnostics integration. With this conversion, the schema-inspection
reliability roadmap is complete and durable behavior is owned by the permanent
architecture/database/testing documentation rather than a temporary phase plan.

## Migration System

`app/migrations.php` implements the migration runner.

Migration rules:

1. Files are read from `database/migrations/*.php`.
2. Files are sorted lexically, so timestamp prefixes define execution order.
3. Each migration returns a validated definition containing `statements` and may
   provide an `after` repair callback. Legacy files may still return a plain SQL
   statement list.
4. The complete pending definition set is loaded and validated before execution
   starts.
5. Each SQL statement is executed by `apply_migration_statement()`.
6. The optional `after` callback runs before the migration is recorded.
7. The migration is recorded in `schema_migrations` only after all statements
   and repair callbacks complete.
8. Duplicate DDL errors are treated as safe replays for common MySQL/MariaDB
   object-exists cases.

The migration table is created automatically:

```sql
CREATE TABLE IF NOT EXISTS schema_migrations (
    version VARCHAR(64) NOT NULL PRIMARY KEY,
    applied_at DATETIME NOT NULL
)
```

Use migrations for all schema changes. Do not alter tables from controller code.

## Database Maintenance Architecture

Database maintenance is an explicit Admin workflow, not a background dashboard
query. The implementation is split across:

- `app/services/database_maintenance.php` for information_schema normalization,
  migration and code audits, table policies, candidate classification, resumable
  cleanup, schema-repair readiness, and selected physical operations.
- `app/controllers/admin_database_maintenance.php` for Admin authentication,
  POST-only routing, CSRF validation, confirmation phrases, flash messages,
  logging, and redirects.
- `app/views/admin_database_maintenance.php` for the cached audit, candidate
  reasons and confidence, table-specific policies, thumbnail distribution, and
  selected-table forms.
- `database/migrations/202607250001_database_maintenance_schema_repair.php` plus
  `app/migration_repairs.php` for conditional legacy schema repair.

The inspection pipeline reads `information_schema.TABLES`, `COLUMNS`,
`STATISTICS`, `KEY_COLUMN_USAGE`, and `REFERENTIAL_CONSTRAINTS`, then correlates
active objects with every migration source and code reference. Broad lexical
matches are retained for investigation, while schema-removal evidence is
restricted to production SQL literals that contain the table and column in the
same statement fragment. Test references are tracked separately. The result is
stored as structured JSON under `cache/` and is never regenerated during
ordinary dashboard rendering.

Logical cleanup is allow-listed. Each rule has an explicit table, category,
confidence, reason, count query, deterministic identifier query, bounded delete
query, survivor policy when applicable, and `filesystem_effects = false`.
Cleanup state is persisted in `app_settings` so one web request executes at most
one bounded rule batch and retries remain idempotent. Unknown tables and tables
without proven ownership semantics are disabled by default. Logical cleanup,
schema repair, and `OPTIMIZE TABLE` each expose a first-class dry-run path that
executes no deletion, DDL, or table operation.

For live cleanup, the selected row identities and deletion execute in one
transaction. Before commit, the service writes an immutable row to
`database_maintenance_audit_log` containing the operation, rule, reason,
identity columns, every removed identifier, and affected count. Identifier-count
mismatch or audit insertion failure raises an error and rolls back the deletion.
The ordinary Admin log receives only a secondary summary.

Schema repair and data cleanup are independent. DDL uses a new timestamped
migration and checks each object before alteration. The Admin repair action
refuses to invoke the general migration runner while unrelated migrations are
pending. MySQL and MariaDB DDL auto-commit is treated explicitly, so
irreversible DDL is not wrapped into the same opaque request as row deletion.

`ANALYZE TABLE` and `OPTIMIZE TABLE` are selected-table actions. `ANALYZE`
refreshes optimizer metadata. `OPTIMIZE` is separately confirmed, may rebuild or
lock a table, and is never run by inspection, cleanup, normal page loads, or
migrations.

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

The upload page and dynamically mounted side-panel forms share clipboard
selection in `public/assets/gallery-modules/admin-upload-selection.js`. A
document-delegated `paste` handler appends supported image `DataTransfer` items
to the ordinary `images[]` FileList, then emits native input/change events. Both
classic multipart and browser-prepared uploads read that same queue; clipboard
paste does not persist or submit anything. The open panel owns target selection;
otherwise the focused/recent visible upload form is used, defaulting to the
first visible form. Text editors, hidden/disabled inputs, in-flight uploads, and
unsupported clipboard content are left alone. JPEG/PNG/GIF/WebP are accepted
within the picker policy; HEIC/HEIF/DNG additionally need its explicit
server-capability extension hint. Browser filenames are preserved, while
unnamed/blob images receive a timestamp/sequence filename with a MIME-matched
extension. Browsers without clipboard image exposure or writable FileList
support retain the chooser/drop path. Existing authentication, CSRF, target
ownership, file validation, limits, metadata/previews, progress and canonical
mutation completion remain with their current owners.

For the right-hand Admin upload drawer, `admin-upload-preview.js` composes the
existing delegated clipboard owner with the small per-form selection model in
`admin-upload-queue.js`. Existing-gallery and create-gallery drawer forms emit
localized `data-gallery-upload-preview` markup; standalone upload pages
deliberately do not. Repeated paste, a new native picker choice, and drop append
into the same browser-local `FileList`. Per-occurrence client IDs preserve
preview identity and deliberate duplicate selections. Remove, clear and
accessible move actions synchronize the actual file input before normal upload,
with visible count, byte size and advisory format/size feedback. The
browser-assisted ZIP path honors explicit drawer order while standalone/folder
uploads retain natural filename ordering. The selected original `File` always
remains the transport source; local previews do not replace it.

`admin-upload-thumbnail.js` owns the local preview decoder. Before calling
`createImageBitmap`, it reads at most 256 KiB of raster headers and admits only
bounded static PNG/JPEG/WebP geometry: encoded source at most 24 MiB, either
dimension at most 8192 pixels, and at most 16 * 1024 * 1024 source pixels.
Animated, unknown, malformed, metadata-heavy and unsupported sources retain a
format tile and their original upload eligibility. One document-wide decoder
remains occupied until a cancelled native decode actually returns; waiting work
is abortable. Each successful preview is a new PNG with its longest edge at most
256 pixels. The original bitmap is closed and its temporary canvas zeroed. The
renderer retains at most 12 miniature URLs or pending requests, not twelve
decoded original photographs. This bounds miniature RGBA surfaces to 3 MiB and
one admitted source surface to 64 MiB, excluding browser codec overhead and the
original selected File storage. These are allocation budgets, not a claimed
whole-process RSS ceiling.

URL revocation covers removal, clear, viewport eviction, acknowledged
submission, native form reset, page hide and detached drawer fragments. A
persisted page-show rebuilds only the miniatures from the retained bfcache
FileList; no promise is made that unsent files survive an ordinary reload.
Generation checks and AbortControllers prevent obsolete render callbacks from
reviving removed previews. File assignment failure retains the browser-native
chooser path. Empty, unsupported, oversized and unreadable candidates receive
advisory per-item feedback, with server MIME/size validation authoritative.

Exact repeated filenames receive per-occurrence warnings without deduplicating
selected Files or treating names as upload identities. Warnings are recomputed
after removal. A directly disabled input or disabled parent fieldset blocks drop
as well as clipboard additions. Selection totals remain local metrics: classic
AJAX sends one image per request and browser preparation retains its existing
batch/item limits. The confined operation-key fixture verifies an explicitly
reordered drawer queue across a lost second classic acknowledgment,
locked/reset-protected originals, exact replay and canonical clear.

Unsent local selections are guarded before drawer close or gallery switch. The
canonical `admin-operation-keys.js` owner takes precedence over a local discard
prompt: active or retained retry inputs cannot be removed, reset, replaced by
paste/picker/drop, or discarded while their result is unresolved. All consumers
import the same cache revision so there is only one operation-intent WeakMap.
`data-upload-selection-locked` is only a UI projection of that owner, not
independent retry authority. Partial classic/prepared failure keeps the original
File sequence and existing operation/session keys; canonical success releases it
and delegates no-reload refresh to the existing completion coordinator. This
presentation enhancement adds no durable draft batch, endpoint, visibility
change or in-gallery paste routing. See
[upload selection safety](docs/UPLOAD_SELECTION.md) for the capability and
privacy review.

The default upload form uses browser-side preparation when the browser pipeline
is enabled and selected for the request. Selected files are prepared in the
browser, including originals, responsive thumbnails, and client-read metadata,
then batched into store-only ZIP archives using the admin ZIP size as a soft
packing target and the admin maximum-images-per-batch cap. If one atomic image
package (original plus its prepared thumbnails) is larger than the normal ZIP
target, it is emitted as a singleton batch; the detected PHP upload limit
remains the hard ceiling. Each batch posts to `admin_upload_browser_batch`. The
server remains authoritative for CSRF validation, gallery ownership, ZIP
validation, final filename selection, unpacking and thumbnail metadata
registration. The per-upload checkbox is checked by default. Unchecking it
before submission explicitly selects the normal server-side `admin_upload` path.
When browser preparation remains selected and files are present, a browser
capability or preparation failure stops before persistence instead of silently
changing the selected execution path. The browser JSON endpoint also detects
PHP-discarded multipart bodies and returns a JSON 413 response when PHP receives
an empty request after upload limits are exceeded.

The browser implementation lives in
`public/assets/gallery-modules/admin-browser-upload.js` and
`public/assets/gallery-modules/browser-image-worker.js`. The server
orchestration and guard logic live in `app/services/browser_uploads.php`; the
dedicated settings view lives in `app/views/admin_upload_settings.php`.
Controllers only handle HTTP validation, persistence orchestration, and response
formatting.

The browser upload summary projects the existing preparation and transport
counters onto the shared native `thumbnail-progress-bar` compact variant.
Preparation tracks source originals and package bytes separately. EXIF and GPS
count detected metadata. Transfer tracks acknowledged ZIP bytes plus the current
attempt's bytes, restarting the current contribution on retry. The browser
reports the wait for server confirmation once the request body has been sent.
Only a successful acknowledgment advances completed batches and the server's
stored picture count. A streaming source can report counts and bytes before
its final totals are known.

When browser-assisted upload is selected, the file input also accepts user ZIP
archives such as iCloud Photos exports. Archives are inspected and expanded
through bounded metadata inspection in a browser worker before any server
write. The manual selection then pulls one verified image at a time through
`browser-upload-archive-stream.js` and the existing File-stream uploader;
the original user ZIP is never posted to PHP. Mixed selections preserve drawer
order or the standalone form's natural image order across archive boundaries.
The source descriptors, cursor, upload session and exact pending batch survive
an uncertain acknowledgment. Extracted originals are never collected into an
all-images File array, so a large archive does not consume a 64 MiB aggregate
retention budget. Per-image limits, bounded directory/expanded data, CRC checks,
server request ceilings and prepared-thumbnail checks remain authoritative.
Manual new-gallery visibility still follows the explicit form and server; the
automatic iCloud source retains its Private/Unpublished requirement.
The preview does not compare a locally expanded ZIP with the PHP request limit;
ordinary originals retain their per-file size warnings. The parser reads the
central directory, supports stored and Deflate entries, skips directories,
hidden metadata, encrypted entries, unsupported compression and unsupported
media, and verifies image signatures. It refuses traversal paths,
multi-disk/ZIP64 structures, excessive entry counts, oversized entries,
suspicious compression ratios, invalid boundaries, and excessive total
expansion. Extracted supported images then follow exactly the same thumbnail,
manifest, bounded-batch, server validation, access, and mutation-schema path as
individually selected images. A ZIP selection cannot fall back to classic PHP
upload.

The same browser settings also control browser-assisted thumbnail rebuilds in
the Admin maintenance thumbnail card and the gallery editor. Browser generation
is selected by default when available; the administrator can choose server
generation. The gallery-editor action targets the current gallery and optionally
its descendants, never unrelated galleries. The server streams originals as
deterministic store-only source ZIP chunks; browser workers create thumbnails
and upload prepared derivative batches. The server remains authoritative for
image identity, source selection, thumbnail paths, payload validation, final
writes, and metadata refresh. Bounded repair passes can revisit
missing-thumbnail inventory after the main pass.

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

The gallery-layout migration owner uses its own bounded Windows sidecar commit
policy: ten attempts, nine 50 ms pauses, a byte-for-byte original-document
recheck before every retry, no prior-target deletion and cleanup of only its
owned staging file. This preserves per-document replay markers and concurrent
edits. Other platforms retain one commit attempt.

Windows updater checkpoint persistence retries the same complete staging file
for at most ten atomic rename attempts, with nine 50 ms pauses. The prior
checkpoint is never unlinked to obtain permission; persistent refusal deletes
only the staging file and reports failure. Other platforms retain one commit
attempt. Retry limits belong to `app/services/updates_jobs.php`, and
`app/services/updates_jobs/state.php` owns the filesystem workflow.

Production membership is the exact checked-in `app/production-files.json`
policy, read by `app/release_file_policy.php`. Canonical PHP packaging,
integrity ownership and updater activation derive from that owner. Schema-1
packaging combines the base production list with reviewed WinApp companion
membership. The optional `companion_resource_files` holds the font and license,
`companion_locale_files` holds the Czech, German and Swedish gettext catalogs,
and `companion_backend_files` holds the split WinApp dependencies, Qt scene,
notices and shared onedir build inputs. These fields let installed readers
validate their published field shapes before their own validator is replaced.
Current readers enforce the exact allowlists and preserve previously published
companion-list shapes.
The updater list is a validated base subset retaining
installation-owned custom CSS and distribution-only artifacts; a GitHub source
archive may contain development or companion files without activating them.
Obsolete removal uses prior owned inventory/manifest evidence. See [production
file policy](docs/PRODUCTION_FILES.md).

`app/services/updates_jobs.php` is the canonical installer engine for stable
updates, beta installs, stable restores, clean reinstalls, rollback, Admin
button requests, pure-PHP entry points, and automatic background updates. Legacy
functions in `updates_install.php` now start a durable job instead of
downloading, extracting, copying, migrating, and cleaning in one request.

Automatic stable eligibility is sourced from GitHub's published latest stable
release, independently of mutable `main`/`master` version markers. The release
must be published, non-draft and non-prerelease, use the canonical
`v_<version>` tag, and expose one uploaded `production.zip` with release/asset
ids, canonical URL, positive size and provider SHA-256. The exact Git tag ref is
resolved and annotated tags are peeled to a commit before stable availability
is offered. The updater persists that identity before transfer and verifies the
downloaded length, raw digest, archive structure and target version. Explicit
Advanced commit installs retain their separate beta/develop/feature source
semantics; newly created Advanced commit jobs use only their selected source
archive, while stable jobs download the exact production asset directly. This
discovery change does not alter production membership,
updater-owned paths, cleanup of already deployed files, or identities in
already persisted jobs. Automatic installation requires a strictly newer
version; same or older stable releases remain explicit return choices.

### Durable state machine and checkpoints

Release jobs use the ordered stages
`download -> archive_validate -> extract -> package_validate -> plan -> stage_files -> backup -> ready -> activate -> migrate -> finalize -> cleanup -> completed`.
Job JSON, progress, attempts, timestamps, error reference, operation parameters,
and checkpoint cursors are written atomically below
`cache/updates/jobs/<job-id>/`. The `cache/` access rules deny direct web
access. A small `active-job.json` pointer prevents a second update from starting
while a resumable job exists, and `last-job.json` retains the last completed
update for rollback controls.

Normal worker invocations use a wall-clock budget of at most 12 seconds and
normally 7 to 8 seconds in Admin or CLI, with smaller request-triggered
background slices. If PHP has a finite `max_execution_time`, the requested
budget leaves a five-second reserve. Enabled request-time automatic discovery
uses the saved 5/15/30/60-minute interval, default five minutes; GitHub headers
and
server-provided backoff windows remain authoritative. Remote release-metadata
discovery is separately bounded to approximately eight seconds and shares its
remaining budget across published release, exact tag-ref and asset metadata
reads; a discovery invocation that creates a background update does not also
download package bytes. A missing or incomplete publication remains nonterminal
and starts no job; absence is not retained as a durable eligibility decision,
so later discovery can observe publication. Remote
patch-note refresh uses a five-second transport timeout and falls back to
bundled notes. These are scheduling limits, not promises: reverse-proxy,
FastCGI, web-server, browser, and hosting control-plane limits cannot be
discovered reliably from PHP. The updater records whether `set_time_limit()` and
`ignore_user_abort()` exist but never calls them for correctness.

Patch-note services own release metadata, offline history and raw Markdown;
`app/views/admin_updates.php` owns its HTML presentation. The view renders
Markdown references, autolinks and plain HTTP(S) URLs with `target="_blank"` and
`rel="noopener noreferrer"`, protecting code spans and URL bytes before
emphasis. Earlier cached history already contains raw Markdown: obsolete cached
HTML is discarded during passive reads, so the current renderer applies without
a network refresh or cache deletion. Headings, lists, emphasis and fenced code
retain their existing presentation.

The `download` stage streams the ZIP to disk and resumes with HTTP Range when
supported. The first trusted archive URL is persisted for the job. Response
`ETag` or `Last-Modified` validators are retained and resumed requests send
`If-Range`; if an explicit source-archive response changes and the origin
returns a fresh `200`, the local partial archive is truncated before new bytes
are accepted. Stable jobs begin directly from their selected production asset.
Completion is checked against the known response size when available.
Archive-size reads explicitly invalidate PHP's stat cache, including when an
existing empty or partial file is overwritten. Stream writes must consume the
whole chunk, and only successful 200/206 responses may supply package data.
The legacy source-to-production-asset fallback remains available only to
already persisted jobs. Its bounded metadata slices bind the published asset
and exact tag ref to that job's original full commit before discarding a source
prefix; they pin provider SHA-256 and byte count. The canonical URL is derived
from the repository and verified version, never accepted as an arbitrary
provider URL. New Advanced commit jobs do not use this fallback. The raw asset
digest is mandatory before extraction even when publisher per-file sweeps are disabled. Flat
production archives and historical GitHub wrapper directories share subsequent validation,
planning and activation. Failed retries preserve the selected immutable
identity and completed checkpoints without changing the original commit;
incomplete transfer bytes can be restarted independently. Missing/unpublished
assets and
unsupported older installed clients remain documented operational boundaries.
`archive_validate` rejects unsafe absolute/traversal paths, symbolic links, more
than 20,000 entries, files above 32 MiB, and more than 512 MiB total
uncompressed data. Its central-directory scan checkpoints every 500 entries.
`extract` writes one entry through a `.part` file and checkpoints the entry
index. `package_validate` requires the complete PHP Gallery source-root
contract and the selected stable target floor. Persisted legacy jobs retain
their
compatibility reader. The publisher verifier is retained behind
`APPLICATION_UPDATE_PACKAGE_INTEGRITY_ENABLED`, currently `false` until
explicitly
enabled. Package and ready sweeps are skipped; staging and activation pin/check
the actual selected source bytes. Archive ownership, required files and
DB/backup
recovery evidence remain separate enforced contracts.
Canonical non-core assets use private exact-byte SHA-256 identities; snapshots
also use raw hashes rather than text normalization.
New package jobs pin a full trusted GitHub commit;
retry never changes that identity to a moving branch's newer contents.

The Admin renders synchronized durable job cards in both the Status and Advanced
tools tabs. Browser updates fan each checkpoint result out to both copies, so
beta, restore, and reinstall operations retain their progress surface in the tab
where they started. Reopening Updates resumes a running job from its persisted
checkpoint. The compact release summary refreshes through a separate
authenticated, private/no-store passive request after completion, comparing
cached discovery with the currently installed disk version without contacting
GitHub. The browser preserves the URL and panel, suppresses duplicate summary
requests, rejects superseded responses and offers delegated local-read retry on
failure.

`plan` computes the complete managed-file and obsolete-path set without
modifying the active installation. Normal planning enumerates updater-owned
application roots only and prunes protected gallery, cache, custom-data, and
hosting paths before recursion. It SHA-256 compares incoming files with active
files and excludes byte-identical files from activation, which minimizes the
later critical section. File-versus-directory conflicts and managed
symbolic-link destinations are rejected before backup. `stage_files` copies and
hashes only new or changed release files into the job's private `ready/` tree.
`backup` snapshots file-level paths that can actually change into
`rollback/original/`, records activation files that did not previously exist,
and persists pre-update update-channel settings. An individual managed active
file above 128 MiB is rejected instead of beginning an unbounded snapshot copy.
Obsolete directories are not recursively copied as one potentially unbounded
backup unit because their child files are already represented individually. Only
after all three stages finish can `ready` pass.

### Live activation and forward recovery

The updater publishes prepared files into the existing directory. Each file is
copied to a sibling temporary file, verified and replaced with `rename()`.
Dependencies precede the generated module map, bootstrap and public entry
points. The durable write intent precedes replacement. Replay skips destinations
that already match the prepared bytes. Obsolete paths are cleaned after
replacement according to ownership. Releases must keep old and new code and
schema compatible while their files coexist.

Public bootstrap has no updater admission gate or reader lock. It retires the
old root marker after a successful response when the host allows removal.
The active pointer, global start lock and per-job worker lock serialize writes.
Kernel locks release when their owner dies. Authentication, CSRF and
single-use maintenance tickets still guard installer entry points.

Download and activation verify package, backup and migration evidence. The
installed migration ledger retains timestamps, actual schema and exact
applied-file identities. A retired file absent from the installed manifest has
an explicit missing-file witness. A declared missing or corrupt file stops
activation. The SQL model reads the ledger. The updater owns file proof.

The bounded migration runner attempts one migration file per checkpoint. It
persists intent first and records the ledger only when SQL and callbacks succeed.
Migration definitions must support replay after interruption. Finalization and
migrations complete before the job records `runtime_committed` and begins
resumable physical cleanup.

An open-slice receipt detects worker death. Transient failures retry the same
pinned package up to three times with 60/120/240-second backoffs, always
honoring provider waits; the historical retry budget remains intact. Once those
retries stop, the 30-minute hard-reset window starts at the last failure. An
eligible visit or cron can then release a stopped pre-activation job's active
pointer automatically, without an Admin click, only when original-byte evidence
proves that installation is untouched and no live-write intent began. The job,
backups, trusted package bytes and completed checkpoints remain. A valid same
transient candidate can resume from them immediately after the window, subject
to provider waits; deterministically invalid artifacts remain excluded and
enabled discovery can then select a newer release. An old job already
at `activate` requires verified original and backup bytes and proof that new
paths are still absent. Later discovery excludes deterministic invalid
identities; a valid transient candidate retains its same-package resume path.
Once live-write intent exists, automatic release is forbidden and recovery
remains forward-only. The ten-minute inspection deadline for an abandoned
manual slice is separate and unchanged. Manual FTP/repair policies are unchanged.

After a file write, recovery finishes forward with the same package or a
compatible replacement. The live installer retains original snapshots and
historical rollback records for coordinated repair. FTP completion and Install
stable serialize with the predecessor worker, preserve old evidence and can
retire captured legacy markers. A newer on-disk overlay stops older package work.
Public routes keep serving throughout these installer states.

### Browser and background execution

`app/controllers/updates.php` uses the same engine for the normal Admin update
button and recovery controls.
`public/assets/gallery-modules/admin-update-jobs.js` uses delegated submit
handling so dynamically inserted side-panel forms are intercepted too. It sends
one authenticated CSRF-protected continuation request at a time, updates the job
card in place, and automatically resumes a running job when the update UI is
opened again. Ordinary POST/redirect forms remain the JavaScript-disabled
fallback.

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
See [automatic update operation](docs/AUTOUPDATE.md) for forward recovery,
configured-origin TLS requirements and retained request/CLI fallbacks.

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

Migration `202608180001_viewer_security_foundations.php` and the `viewer_*`
services prepare a separate future viewer identity domain without exposing any
viewer route or changing existing administrator behavior. The boundary is
explicit: `users`, `$_SESSION['user_id']`, `current_user()`, administrator
persistent login, and `require_admin()` remain administrator-only; future viewer
state uses `viewer_accounts`, `$_SESSION['viewer_auth']`, `viewer_sessions`, and
`current_viewer()`. Viewer services fail closed while `viewer_accounts.enabled`
is not explicitly `true`.

This separation is security-critical because `visitor_can_access_gallery()`
intentionally treats a valid historical `current_user()` as a trusted
administrator and grants broad gallery access. That rule is unchanged.
`current_user()` never consults viewer tables/session state, and existing
gallery/media authorization does not call `current_viewer()`. **Viewer
authentication must never satisfy administrator authorization.**

Future favourites and collections store canonical `images.id` references only.
They do not store gallery visibility, passwords, share capabilities, or
permission snapshots. **A collection reference is not an authorization grant.**
Every future read of a referenced image must still pass the canonical
gallery/media authorization layer at request time. A future collection share
token can grant access only to the collection container, never to the underlying
image or gallery.

The foundation includes native password helpers, hashed opaque-token helpers,
server-side revocable viewer sessions, selector/verifier remember-token storage,
account security-version invalidation, structured viewer security events,
explicit trusted-proxy client-IP handling, bounded viewer abuse-control storage,
indexed cleanup, future quotas, collection-reference tables, collection
share-token storage, and passkey public-credential schema. Existing
administrator throttling, administrator reset tokens, CSRF behavior, share
links, session naming/cookies, security headers, controllers, routes,
JavaScript, and CSS are intentionally unchanged.

Phase 0.5 extends this dormant boundary with migration
`202608180002_viewer_registration_foundations.php`,
`app/services/viewer_registration.php`, and `app/services/viewer_mail.php`.
Anonymous registration intent is staged in `viewer_registration_requests`, never
directly in `viewer_accounts`. One binary-unique normalized email maps to one
expiring staged row, and a separately locked `viewer_registration_state` counter
imposes a hard configurable row cap under concurrency. `viewer_invitations`
stores a high-entropy token hash, optional administrator-visible intended email,
its HMAC authorization binding, and administrator creator id. Invitation
claiming and verification confirmation use database row locks; link validation
is deliberately non-consuming so mail scanners cannot complete verification by
issuing a GET-like request.

Phase 0.5 still creates no viewer account, route, controller, page, JavaScript,
CSS, or email. Verification inspection is scanner-safe/non-consuming, and
explicit confirmation reaches only the ephemeral `email_verified` staging state.
Future email delivery must first pass `viewer_mail_authorize_send()`, which
reserves independent recipient/client/global budgets through the existing
bounded viewer rate limiter. The viewer mail module intentionally contains no
`mail()`, SMTP, provider API, queue, or worker integration, and the existing
administrator password-reset mail path is unchanged.

Phase 0.6 adds only route-free authentication transitions. Explicit verification
confirmation now also creates a short-lived HMAC-bound
`viewer_registration_activation` PHP-session grant after rotating the PHP
session id. `viewer_registration_activate_verified()` accepts no client request
id, re-locks staging/invitation authority, serializes a hard durable-account cap
through `viewer_account_state`, applies the 15-character native password policy,
inserts exactly one active verified viewer account, and retires staging data
without auto-login. `viewer_authenticate_password()` applies
IP/subnet/identifier/global throttles before account lookup/password
verification, uses generic public failures, optionally rehashes a successful
password, and establishes only `viewer_auth`.

Viewer mutation authority has its own `viewer_csrf_token` namespace. Active
viewer sessions and remember credentials are capped per account under
account-row locking; successful remember restoration atomically rotates
selector/verifier authority before establishing a normal viewer session and
emits no cookie. Password-reset inspection is read-only, explicit reset
authorization uses separate `viewer_password_reset` pre-auth state, and final
reset locks account/token state, changes the password, increments
`security_version`, consumes/invalidates reset tokens, and revokes
sessions/remember credentials without automatic login. Suspend/disable/restore
transitions revoke existing viewer authentication/reset/share authority and
never resurrect old credentials.

Admin cookie Secure flags, request-aware/public URL schemes and Viewer
authentication share `request_transport_is_https()` in
`app/services/client_ip.php`. Core `request_is_https()` lazily loads that owner
for session startup before route loading; `viewer_request_is_https()` remains a
supported wrapper. Direct HTTPS or server port 443 is accepted; `HTTPS=off` or
`0` is not a positive signal. Forwarded protocol requires a direct peer in
`security.trusted_proxies` and explicitly enabled
`security.trusted_proxy_protocol_headers`. Multiple, malformed or conflicting
enabled protocol values fail closed. Client-IP header trust remains separate.
TLS-terminating installations must configure their exact proxy IP/CIDR and
protocol headers before upgrading; the proxy must overwrite incoming enabled
headers. The previous generic acceptance of any peer's protocol assertion is
removed; configured proxy hosting remains supported.
`viewer_accounts.require_https` defaults true. Future viewer security links
derive authority only from validated configured `base_url`, never request
`HTTP_HOST`. Viewer/pre-auth session-state presence forces the existing no-store
cache path without a viewer database lookup. Scheduled viewer expiry/retention
cleanup continues while viewer capability is disabled, provided the viewer
schema is confirmed available.

Phase 0.7 completes the remaining route-free account lifecycle boundary.
`app/services/viewer_lifecycle.php` separates a short-lived
`viewer_reauthentication` authority from ordinary `viewer_auth`, binds it to
account, `security_version`, and the current server-side viewer-session row, and
deliberately does not establish it during remember-token restoration. Internal
password change rotates `security_version`, invalidates reset authority, revokes
sessions/remember credentials, and requires normal login again. Verified email
change is staged in `viewer_email_change_requests`: inspection is non-consuming,
explicit token verification establishes separate short-lived server-side
confirmation authority, and the final transaction re-locks both account and
request before switching the binary-unique normalized email. Physical account
deletion revokes cross-owned collection-share capabilities, relies on the
existing ownership cascades for account data, preserves security events only
through `ON DELETE SET NULL`, and reconciles the durable account counter inside
the same transaction.

Phase 0.7 also adds a narrow content-security boundary in
`app/services/viewer_content_foundations.php`. Future favourite/collection code
must resolve source images from authoritative storage and call the existing
gallery/share/password/NSFW rules through the explicit no-administrator-bypass
path. Viewer identity is never media permission, and stored references never
preserve a prior access decision. The same service defines plain-text validation
for future viewer labels and a centralized, strictly bounded future
content-quota contract. `tests/viewer_phase07_mysql_concurrency_test.php` is an
optional real MySQL/MariaDB race harness; it uses independent
processes/connections when configured and reports an explicit skip when
`pdo_mysql` or the test DSN is absent.

Detailed invariants, threat mapping, password/session/reset/lifecycle state
machines, trusted proxy/origin rules, personal-data inventory, registration
staging, mail-abuse budgets, content-authorization rules, and deferred visible
phases are documented in `docs/VIEWER_SECURITY_FOUNDATIONS.md`.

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

The same model detects conservative content bounds from an opaque RGBA sample.
The viewer samples only the active already-decoded authorized source, with a
maximum 256-pixel edge, and caches at most 64 normalized rectangles per setup.
Contiguous low-variance near-black bands require a sustained transition.
Matching opposite bands can support two darker content edges without either
passing the strict bright-content test: each needs sustained dim pixels and
spatial variation. A uniform dark fade remains unchanged. Up to two retained
blended boundary lines may precede the transition evidence. Uncertain edges,
subtitle/logo pixels and
natural dark gradients stay visible while independently proven edges can fit.
Excessive bands retain their extent; pixel-read refusal keeps the original
frame.
No learning model, source rewrite, gallery scan or
additional image request is involved. The sample canvas is released immediately.

Content fit is initially enabled. The compact frame icon in both zoom groups
switches between content fit and the original frame for this viewer session;
switching resets zoom to 100%. The clipped zoom surface represents the visible
content rectangle, while its image child retains full-source proportions and
offsets. Normal stage fit, fullscreen/map panes, pan anchors and fade covers use
that same rectangle. Quality demand accounts for the full-source pixels behind
the crop. Existing synchronous explicit-zoom original promotion is preserved.
Canvas decisions commit synchronously inside the current navigation guard, so
no detached detection callback can overwrite a later target. Cache identities
include detector version, image ID, authorized URLs and indexed dimensions;
differently framed derivatives retain their complete frame.

Decoded geometry is prepared without changing the displayed photograph: normal
stage variables are measured temporarily and restored before paint. Navigation
resets logical zoom but retains outgoing crop/size until the replacement commit.
Incoming covers use viewport-positioned, proportional full-source boxes with
inline unconstrained maxima, so fullscreen image CSS cannot shrink their crop
geometry. Both the incoming cover and outgoing surface change opacity over the
same duration; exposed portions of a differently shaped old image fade away.
Commit installs the source, crop and stage in one task, and cancellation removes
only the owning cover/fade styles. Resize and map/fullscreen changes refit the
cover; commit remeasures after decode. Captions remain above the media cover.

`app/controllers/public_gallery_lightbox.php` renders one semantic zoom-control
group in the normal toolbar and a mirror
for the existing fullscreen HUD. Both control the same server-rendered
`data-lightbox-stage`; there is no parallel viewer.
The stage contains one `.lightbox-zoom-surface`, which is the fitted photograph
frame, and the active
`data-lightbox-img`. At 100% the surface is explicitly centered on the fitted
photograph. Above 100% its real CSS width and
height grow from those fitted dimensions, while a translation-only transform
moves the enlarged frame for pan. The image
fills the surface instead of being independently compositor-scaled.

`public/assets/gallery-modules/lightbox-zoom-model.js` owns browser-independent
constants and geometry. Scale is clamped to
`1..4`, discrete controls use `0.25`, and translation is bounded from the fitted
100% image dimensions, current scale,
viewport size, and current pan. `zoomLightboxStateAtPhotoAnchor()` preserves the
exact fractional photograph point under a
pointer or pinch midpoint. It derives the current rendered rectangle from
canonical model state, not from
`getBoundingClientRect()` during the 120 ms CSS transition, so rapid repeated
zoom cannot mix an intermediate visual frame
with already-committed JavaScript state and drift toward a corner.
`tests/lightbox_zoom_model_test.mjs` exercises bounds,
pan clamping, centered/fractional anchors, repeated off-center zoom through
400%, and quality-candidate math without a DOM.

`public/assets/gallery-modules/lightbox.js` owns DOM state, status
synchronization, wheel input, pointer pan, pinch capture,
fullscreen remeasurement, and teardown. Ordinary wheel/trackpad deltas pan an
enlarged stage in X/Y without zooming;
Ctrl+wheel or trackpad pinch zooms at the stage pointer, with stage-only Safari
GestureEvent fallback and browser-owned
Command-wheel. Keyboard/discrete controls use the remembered in-stage pointer
only when one is valid and otherwise fall
back to the image center. `openAt()` is the reset boundary for direct opens,
previous/next, picture-strip, 3D-carousel,
lazy hydration, mobile swipe, and slideshow advance. `close()` clears
zoom/pointer state. Pure fullscreen entry/exit
preserves scale and reclamps translation. At 100%, the established one-finger
horizontal swipe remains the navigation
owner; above 100%, one pointer pans and two touch pointers own pinch. Switching
from pinch to a remaining finger
hands off to pan and clears the swipe candidate.

Normal lightbox and fullscreen intentionally clip differently. The ordinary
lightbox allows the enlarged zoom surface to
extend beyond the original fitted stage so the photograph frame grows with zoom
instead of behaving like a fixed window.
Fullscreen keeps the stage as the clipping viewport and computes both horizontal
and vertical pan bounds from the fitted
100% photograph, which allows vertical inspection of wide images as soon as
scale creates additional photograph area.
Fullscreen HUD and close controls have an explicit stacking order above the
transformed zoom surface so hit testing does
not disappear while zoomed. Map, strip, carousel, voting, help, and navigation
controls remain outside the photo zoom
target.

Progressive zoom quality reuses the authorized preview and browser-displayable
media URLs already owned by the public
renderer. `lightbox_zoom_quality_candidates()` in
`app/services/thumbnail_bundles.php` attaches bounded source dimensions
to those URLs, preserving aspect ratio and collapsing duplicate fallback URLs.
Visible physical and Smart Gallery cards
emit the list in `data-lightbox-quality-sources`;
`app/controllers/gallery_lightbox.php` emits the same `quality_sources`
model for lazy pagination. Neither path exposes a filesystem path or constructs
a new original-file route, and the lazy
endpoint still performs gallery and per-image NSFW checks before returning media
metadata.

At exactly 100%, passive quality evaluation computes demand from fitted CSS
image width, bounded device density, and a 1.5
rendering-detail factor. This can promote a large ordinary desktop stage or
high-DPI display while allowing smaller stages
to retain the generated preview. Deliberate zoom is stricter: the first button,
keyboard, wheel, trackpad, or pinch action
that raises scale above 100% synchronously assigns the already-authorized
`data-full-src` to the live
`data-lightbox-img` in that same input task. Pending preview transitions and
passive quality work are invalidated first;
`srcset`/`sizes` cannot override the explicit source. The request does not wait
for resize, fullscreen, a quality debounce,
a detached image decode, or an animation frame.

The live image keeps its existing DOM identity while the original transfers.
Loading/error listeners are scoped to the
active image ID, navigation token, and quality token. Success keeps the current
zoom surface geometry and clears the
loading state; failure restores the protected preview and leaves controls
usable. Full originals are never eagerly queued
for neighboring photos. While a larger source is pending,
`setLightboxQualityLoading()` applies `aria-busy`, translated
loading text, and the shared pointer-transparent byte-progress indicator;
navigation, close, teardown, success, and
failure all clear it.

`public/assets/styles/lightbox.css` owns the centered/growing zoom surface,
normal-lightbox overflow, fullscreen clipping,
cursor states, HUD stacking, focus, and reduced-motion behavior.
`public/assets/styles/mobile-gallery.css` keeps controls
inside the existing safe-area toolbar. Zoom has no database, URL, cookie,
storage, or telemetry state. Existing
gallery/media, share, NSFW, and lazy-lightbox authorization remains
authoritative, and the unenhanced server-rendered path
is unchanged.

The shared browser entrypoint revision is content-sensitive across its
dependency graph. `asset_dependency_revision()`
hashes dependency bytes instead of taking only the greatest modification time,
so a changed `lightbox.js` always produces
a new module URL even when another asset has a newer or future timestamp.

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

`cache_lifecycle_registry.php` in the model layer owns the region SQL. The
lightweight registry storage service exposes passive findings and bridges region
state into one authoritative DB checkpoint. `cache_lifecycle/registry.php`
rotates due regions and root discovery, retains completed measurements and
removal receipts, backs off failures and prunes drained tombstones. Catalog/plan
payload journals remain filesystem-owned. See
[cache rotation](docs/CACHE_MAINTENANCE.md#persistent-rotating-regions) for
migration and recovery boundaries.

Admin authentication reuses the complete pre-existing four-file
`request-maintenance` dependency instead of directly duplicating its files. The
passive dashboard keeps registry persistence with the passive owner; public
trigger registration does not load the worker or registry storage. Its
structural footprint is reported for review under the current plan comparison.

`cache_lifecycle.php` and its sibling parts retain sole ownership of producer
proof, inventory, detachment and reclamation. `visitor.php` admits ordinary
successful home/gallery/Smart Gallery GET opportunities registered by the
existing site request trigger. The reviewed `site-maintenance-work` module loads
only after rendering. Thumbnail settings/windows do not gate these
opportunities.
Installation/upgrade seeds one canonical Admin Features preference only if
absent;
explicit OFF remains durable and preserves manual controls and checkpoints.

Work opportunities occur every thirty seconds. The DB registry rotates due
regions without replacing unfinished cursors; healthy completed regions become
due hourly. Policy-owned
committed candidates can be reclaimed before scan completion, alternating
fairly.
At <= 128 MiB measured pending debt, response-finishing hosts admit <= 600 ms / 8
slices; larger
debt <= 120 ms / 2 slices; unsupported finishing <= 40 ms / 2 slices.
Each visitor slice
is <= 60 ms admission with <= 5000 scan observations and <= 180
payload deletion operations, plus a bounded retired-journal sub-slice.
Incremental
memory and known PHP headroom admission are eight MiB. Blocking OS/DB/loader
calls
can exceed deadlines. Finish-response functions retain the PHP worker. Shared
foreground leases, new-arrival signals, 30-second throttling and nonblocking
scheduler/site/lifecycle locks limit interference; queued worker-pool requests
are not observable. Visitors never wait for these locks. Strict central-claim
observation fails closed on unknown storage. One public visit can start the
autonomous `chain.php` owner: private single-use tickets authenticate
independent
HTTP timer hops and five-second workers without another browser request. A
dedicated kernel lock prevents parallel chains; twenty-second maximum waits are
reduced by the declared runtime limit. Configured-origin POST/header dispatch
cannot use a visitor's Host header to redirect the token. A complete socket
write
does not prove worker arrival. Process termination or transport loss can
interrupt
the chain; later suitable visits recover an expired ticket, while optional
external
scheduling supplies independent recovery. No generic PHP mechanism guarantees
restart after all hosting processes stop. `observability.php` coalesces actual
removal counters through the existing Admin log owner at most once per five
minutes, without per-file paths or idle messages. See
`docs/CACHE_MAINTENANCE.md` for safety, metrics,
space limits and compatibility.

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

The existing Admin right-side panel is the primary UI surface for workflows
launched through `data-gallery-side-panel-link`. With JavaScript enabled,
actions inside that panel must stay inside it: submit through the existing
AJAX/fetch workflow, keep the panel shell open, and update only the panel
fragment plus any directly affected background UI. Side-panel actions must not
redirect to their normal full-page controller route, change the browser
location, or reload the page as their normal success path. Traditional
POST/redirect handling is retained only for JavaScript-disabled browsers and
intentional direct-page use.

Panel content is dynamically replaced, so feature modules must use delegated or
otherwise rebind-safe event handling. Panel-owned form submissions must be
intercepted before generic Admin handlers can fall through to full-page
navigation. When changing a side-panel JavaScript module, its versioned import
in the application entrypoint must also be updated so deployed clients do not
reuse a stale module that lacks the current in-panel behavior. Focused tests
should assert both the AJAX implementation and the absence of unintended
reload/navigation paths.

A one-click/in-place workflow must not gain an unsolicited browser confirmation
dialog or intermediate page. Destructive actions still require the normal
server-side Admin authentication, CSRF validation, scope/authorization checks,
path safety, and existing mutation services.

The shared mutation completion coordinator verifies server-rendered
postconditions before replacing public fragments. For physical gallery
membership, direct observation of the target card is authoritative when the
target is on the fetched page. Aggregate context counts are only a fallback for
paginated contexts where the target may legitimately be off-page. This prevents
a freshly created child card from being rejected merely because auxiliary count
metadata differs while still detecting stale off-page create/delete responses.

Server-rendered mutation forms are posted back to the browser's current origin
using their rendered path and query, rather than blindly fetching an absolute
configured base URL. This preserves the active Admin session when the same
installation is reached through a valid host alias or scheme. JSON mutation
security boundaries must return JSON for expired Admin authentication and
invalid CSRF instead of redirecting to HTML or emitting plain text. Public
gallery-card deletion additionally isolates accidental displayed PHP output
before its JSON response; discarded output is sent to the PHP error log and,
when available, the Admin log without allowing a secondary logging warning to
corrupt the response again.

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

The WinApp flight subsystem is local-first and read-only. The desktop profile's
`flight_telemetry.py` subscribes through `simconnect_flight.py` for both MSFS
2020 and MSFS 2024. OBS reads the live session while `flight_recorder.py`
persists the admitted recording's ordered observations. Aircraft telemetry has
separate ownership from the per-photo camera/location client and UTC writes.
Optional `flight_simbrief.py` normalizes
explicit latest-OFP fetches and archived JSON/XML imports; session-local
snapshots carry planned evidence into analysis identity without replacing
measured telemetry. `flight_navdata.py` retains bounded AIRAC-scoped coordinate
evidence in private SQLite. `flight_maps.py` projects captured/planned routes
over cached OSM tiles in the report worker, with attribution and an offline
route fallback. The `FlightUI` composition/import entry remains
`flight_ui.py`; dispatch, report actions, lifecycle, progress and adapter ports
are implemented in `flight/ui/{dispatch,reports,lifecycle,progress,ports}.py`.
`flight_report.py` remains a legacy navigation/import facade for report code in
`flight/reports/`. `flight_data.py` normalizes available
samples into one analysis model; unavailable generation/build/aircraft fields
remain unavailable rather than being fabricated. The implementation under
`flight/reports/` renders the same immutable analysis into one PDF per selected
language using the bundled ReportLab/DejaVu assets and shared translations.
Map raster dimensions derive from physical PDF placement at 300 dpi; native OSM
tiles sit beneath vector recorded/purple-planned routes, endpoints and
attribution.
The overview fades its background. Timed OFP altitude/fuel points use detected
takeoff and captured simulator clocks for unit-aware comparison on the existing
host-elapsed charts. If that time anchor is unavailable, a labelled positional
comparison matches at least two ordered OFP fixes within 10 NM of captured legs;
declared gaps and position jumps still split lines. Missing comparison inputs
remain visible in chart explanations. Regeneration applies an already loaded
OFP to the selected saved flight before worker admission; its next-flight
indicator and each historical flight's attachment status are separate.
Two optional planning pages retain dispatch identity, loading, fuel components,
weights and schedule as planned evidence. New PDF reservations may add flight
number/ICAO pair; existing catalog filenames and receipts remain stable.

`flight_comparison.py` owns a second bounded streaming pass over original saved
samples, separate from chart reduction. Its language-neutral dataclasses retain
phase totals, metric-specific simulator-time coverage, signed/absolute/squared
error sums, bounded weighted histograms, graph-only deviation points and ordered
OFP passages. No persistence or remote access occurs in that service. The
analysis schema includes this immutable comparison; rendering adds vector
deviation/distribution pages and ends with the completed flightplan in every
edition. Airport anchoring, continuous timing, measured fuel mass and compatible
pressure references gate each claim independently. New optional pressure,
parking-brake and Zulu-calendar channels remain isolated from core acquisition.
Historic sessions remain readable without synthesizing absent measurements.

`flight_jobs.py` owns persisted preferences, session plans and workspace leases.
Its saved-PDF metadata reader tolerates missing pypdf with an unknown page
count,
so browsing/opening existing files does not depend on the rendering environment.
`flight_render.py` coordinates one spawned renderer per selected language,
bounded
by the four supported languages. The parent prepares both shared map PNGs once,
avoiding concurrent tile-cache writes; children isolate ReportLab/font state and
receive only normalized analysis, map bytes and reserved output paths. Parent
callbacks journal each completion in its actual finish order. All children join
before success, error or cancellation returns; queued renders can be cancelled,
running atomic renders finish and remain recoverable. `flight_workflow.py`
starts
gallery delivery only after this complete-set barrier; credentials/receipts stay
in the parent. The launcher's existing freeze_support handles frozen startup.

`flight_ui.py` sorts cached rows by typed UTC/count/name keys without rebuilding
native tree items on a heading click; refresh restores expanded groups and all
selected identities. A single revision lists files directly below its flight;
multiple revisions use expandable version groups in descending numeric catalog
order regardless of heading direction. Groups do not change disk layout or
receipt identities. Cached descendant files supply flight/group aggregates, and
file IDs remain stable when a second version introduces the grouping level.
SimBrief indicators derive from staged/current accepted
plans, while historical plans appear only in the selected flight's details.
`ui_theme.place_dialog` positions flight and update notices over their invoking
window, with explicit parents for native confirmations and failures.
`flight_workflow.py` owns durable finalization tasks and progress. Standalone
Stop ends the watcher, its owned UTC synchronizer and flight recorder, then
drains accepted photographs and completes required report delivery; unrelated
AI, manual-import and preflight workers keep running. It leaves the key
configured. Confirmed Revoke uses the same Stop flow, also stops other
authenticated producers and finishes accepted work before requesting scoped
server revocation. Restart recovery never silently resumes irreversible revoke
consent. Failures remain durable, retain local telemetry/reports and expose
retry
or an explicit local-only resolution. Unknown waits have indeterminate progress;
elapsed time is shown and ETA appears only when measured work supports it.
One-click Finish authorizes this same final barrier without a modal prompt,
enables four PDF editions and applies loaded OFP only to its current/sole
pending
flight. Incomplete recordings render with unchanged evidence. The exact worker
identity owns automatic completion UI: its progress hides only after completion,
including local credential cleanup; local PDF creation uses the same UI mode.
Separate saved-PDF upload and direct key-management workflows retain their
existing destination/revoke confirmation. Functional fixtures use mocked revoke
callbacks rather than sending live revocation during source verification.

Recording defaults on and can be disabled independently of screenshot watching
and Sync UTC time. Automatic report creation defaults on with EN, CS, DE and SV
selected; both settings and language selection are persisted. A per-flight
opt-out is explicit. No empty report is generated without a valid session.

The gallery-scoped WinApp token negotiates `flight_reports_v1` through the
existing inventory response. `flight_report_status` accepts JSON
`report_id`, `language` and `sha256`; `flight_report` accepts those fields
plus `session_id` and a multipart field named `report`. Both actions derive
gallery identity from the authenticated token, never require Admin access, and
reuse the general PDF validation, protected storage and viewer delivery path.
The stable report identity plus language and checksum makes retries
idempotent. After an ambiguous upload result the client checks status before
retrying. These documents remain separate from OFP attachments, inherit the
gallery's existing visibility/access policy, and contain no raw telemetry.
The capability adds no database schema.

## Upload Automation and Windows Watcher

The experimental browser-approved WinApp link can separately request offline
access in the browser consent. With explicit selection and an available Windows
Credential Manager, `offline_linking.py` and `credential_store.py` retain the
refresh credential for the current Windows account; a separate local binding
contains only issuer, account ID and approved scope. Explicit reconnect holds a
cross-process lock and pending fence across one refresh, live identity check and
verified credential replacement. An uncertain response or failed storage blocks
reuse of the previous refresh. Local forget removes the binding and credential
without revoking the server grant or necessarily closing an active session.
The existing gallery-scoped `pgu_` configuration remains independent. Discovery
still reports `available: false`; real Windows and power-loss recovery have not
been qualified.

The optional Watch folder **Sync UTC time** control persists `sync_utc_time`,
defaulting to false. `winapp/uploader/simconnect_time.py` owns the manager,
cancellable worker and independent native handle. It reuses the location
client's DLL discovery, ctypes setup, safe callback wrapper, OPEN identity and
exception attribution; it never invokes coordinate acquisition or shares the
photo client's handle. Both 2020/2024 use one UTC strategy. No new Gallery API
requests are introduced.

The Qt capture owner uses the manager; status/activity uses the existing queue. Cancelled workers
remain visible to shutdown/update drain. Cancellation and each native time send
share a lock, preventing later writes after admission is revoked. Admission
captures the exact active watcher. Tray start/stop uses the same window actions;
hiding to tray preserves active work.

Sim, SimStart/Stop, FlightLoaded and Pause_EX1 notifications track state. An
initial FlightLoaded query supports attaching during a flight. Fresh ABSOLUTE
TIME, SIMULATION RATE and CAMERA STATE replies correlate request IDs and state
revisions. Queued transitions drain before writes; uncertain, paused,
menu/loading/replay and non-1x states fail closed. Five settled seconds precede
correction. Ten-second checks compare aware Windows UTC with the explicit year-1
epoch. Deltas above 60 seconds set year, one-based ordinal day, hour and minute,
then require fresh readback. Three failures with 30-second backoff suspend the
connection; reconnecting resets capability. Generation-specific fallbacks await
actual runtime evidence. Live 2020/2024 day-setter and Weather-mode acceptance
remain unknown; `winapp/README.md` describes the live matrix.

Installer workflows select x64 CPython 3.14.x explicitly. The builder/frozen EXE
share `uploader/runtime_check.py`; a fresh pre-GUI report must confirm the
actual bundled Python patch, implementation and pointer width before Inno
Setup. Build mocks prove refusal and ordering. The hosted installer build
qualifies the real onedir layout.
The source, builder and performance jobs resolve shared application versions
from `winapp/constraints.txt`. Installation paths are the complete source,
core-only, or build manifest, with the benchmark observer added separately.
Hosted source and performance reports retain observed package versions and
check the Windows build and its measured workload use matching dependencies.

Upload automation is implemented by:

```text
app/controllers/upload_automation.php
app/services/upload_automation.php
public/assets/gallery-modules/admin-side-panel.js
winapp/gallery_watch_upload.pyw
winapp/requirements.txt
```

`gallery_upload_tokens` stores hashed tokens scoped to galleries. External tools
should authenticate with those tokens and should not require admin session
cookies.

The Windows uploader intentionally uses one compatibility multipart contract
across thumbnail policies. When local thumbnail generation is enabled it can
submit both JPG and WebP variants for every supported size. The API validates
the submitted files, then the server-side install phase applies the active
thumbnail compatibility policy: modern WebP-only installations silently skip
valid JPG extras, while legacy installations keep both formats. A
policy-mismatched but otherwise valid client thumbnail must never reject the
original API upload or force the watcher into server-side thumbnail generation.

`winapp/uploader/simconnect_location.py` owns one shared SimConnect transport
and
the optional simulator-location strategies. The OPEN handshake identifies MSFS
2020 (`KittyHawk`, application major 11) and MSFS 2024 (`SunRise`, major 12);
conflicting or unrecognized identities use bounded capability detection. MSFS
2020 reads user-aircraft latitude/longitude/altitude through classic SimVars.
MSFS 2024 preserves the WORLD Camera API and falls back to aircraft position.
The providers share a monotonic response budget and isolated connection per
acquisition, with send-ID exception attribution, aircraft request/definition
validation and serialized client use. Aircraft replies may carry a nonzero
object ID; the request USER selector does not constrain that returned ID.
The bounded decoder reads three FLOAT64 values after the 40-byte metadata
header. Receive metadata, dispatch sequence and specific mismatch/malformed
reasons explain ignored packets. Failure summaries place the primary reason
before DLL paths to preserve it through redaction, and activity display removes
duplicate SimConnect markers. Provider failures never block upload.
Actual source and last-acquisition diagnostics remain local; historical
`sim_camera_*` multipart fields preserve compatibility with existing galleries.
PyInstaller bundles one x64 DLL at `_internal/runtime/simconnect/SimConnect.dll`.
Build preflight validates the exports and bundled payload hash. Inno Setup
distributes the common application EXE and its runtime together. See
`winapp/README.md` for runtime discovery and the installed-dependency build mode.

The installed WinApp updater is independent of the CMS version.
`uploader/self_update.py` scans bounded paginated public GitHub releases for
`klusik/PHP_gallery`, skips drafts/prereleases, and compares numeric versions in
`PHPGalleryUploader-<major.minor.patch>-Setup.exe`. CMS tags and the repository
latest marker are ignored. Duplicate installers across releases are accepted
only
with identical SHA256 and size. The highest newer installer requires a GitHub
`sha256:` asset digest or a same-release `winapp-update.json` whose `assets`
array
contains a matching `name`, `version`, `size`, and hexadecimal `sha256`; missing
or
conflicting integrity data refuses the update instead of offering an older one.
HTTPS repository URLs and exact supported GitHub CDN hosts are validated. No
gallery
credentials are used. A unique owned partial file is finalized only after
streaming
size/hash verification; failed downloads never delete unrelated files.

`uploader/update_ui.py` schedules startup and subsequent checks at most hourly
in
independent per-user state, persisting the last automatic attempt across
restarts. Manual Check for updates bypasses the throttle. Its
nonmodal Update/Later window displays actual downloaded bytes and supports
download
cancellation. Update then blocks new work and waits up to 120 seconds for safe
worker
drain; failure refuses installation while keeping the uploader usable.
`uploader/update_helper.py` independently rechecks the ticket and installer,
waits
for exact installed-path processes to exit, and invokes Inno Setup through UAC.
Self-update never force-terminates these processes; normal directly launched
installers retain their existing shutdown policy. Actual installer progress uses
a
session-scoped local named pipe. The helper restarts the application as the
original
user after successful installation and matching installed PE version, preserving
saved settings and jobs. UAC cancellation reopens the existing application;
installer exit 3010 requests a Windows restart instead of an application
restart. There is no automatic
rollback. Native Python/source mode offers a verified installer for manual
launch.
The helper publishes a typed verified/reboot outcome only after writing its
durable completion marker. The Qt helper closes automatically after verified
installation and restart; failures and reboot instructions remain readable.


Gallery-scoped API-key create/revoke forms are also embedded in the gallery
editor. Their enhanced path uses the canonical Admin mutation success/error
envelope and `panel.workflow=gallery-edit`; the token mutation itself has no
public gallery context because changing an API credential does not change public
rendering. `admin-side-panel.js` delegates the successful response to the shared
completion coordinator and refreshes the API-key fragment from the
server-provided panel URL while keeping the drawer mounted. The ordinary
POST/redirect route remains the non-JavaScript/direct-page fallback.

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

`app/services/download_capabilities.php` implements stateless public download
capabilities. Tokens use a versioned `v1.<base64url-json>.<base64url-hmac>`
envelope signed with HMAC-SHA-256 and carry only resource type, resource ID,
scope, issue/expiry times, and a random nonce. The default lifetime is six
hours, long enough for deliberate multi-gigabyte browser downloads without
creating permanent bearer authority, and token length is bounded before payload
decoding. Validation uses `hash_equals()` and rejects tampering, expiry,
future-issued tokens outside the configured clock-skew allowance, wrong gallery
IDs, wrong resource types, and wrong scopes without creating database state.

Two scopes remain intentionally separate. `progressive` authorizes the browser
manifest and the independently re-authorized source requests emitted by that
manifest. The normal Stage 3 browser flow POSTs to `download_gallery_start` or
`download_smart_gallery_start`, receives only a progressive capability, and
sends it in `X-PHP-Gallery-Download-Capability`; progressive manifest/source
routes require that capability before normal gallery membership and visibility
checks run. Query transport remains a bounded compatibility path for progressive
endpoints, but normal browser requests keep bearer material out of URLs and use
`Referrer-Policy: no-referrer` plus private/no-store responses.

Stage 4 removes crawler-triggerable legacy archive construction. Public gallery
and Smart Gallery hero download controls are explicit POST forms containing only
the resource ID and a short-lived resource-scoped `legacy` capability.
JavaScript progressively enhances the same submit button by preventing the form
submission and starting the progressive POST handshake; without working
JavaScript, the form naturally becomes the bounded legacy fallback. Historic
`GET download_gallery?id=...` and `GET download_smart_gallery?id=...` requests
remain cheap compatibility pages that authorize the resource and render a fresh
explicit POST form, but never enumerate a manifest or call a ZIP builder. The
actual bounded server ZIP fallback accepts POST only and requires a valid
`legacy` capability before resource authorization, manifest bounds checking,
archive construction, and download streaming. A progressive capability cannot
authorize the legacy builder, and the progressive start endpoints no longer
return legacy bearer URLs.

Stage 5 bounds the remaining deliberate server-side ZIP preparation. Physical
gallery build identity combines the existing gallery subtree signature with the
already-authorized legacy manifest fingerprint, so empty-directory structure and
visitor-specific file membership are both represented without hashing source
payloads. Smart Gallery build identity is an ordered bounded result fingerprint
derived from source image ID, stable public source version, ZIP entry path, and
source size; capability tokens, client identity, request IDs, hosts, and
unrelated query parameters are excluded. The Smart Gallery builder recomputes
the current result identity before publication and rejects a changed result
instead of publishing new content under an old fingerprint.

Single-flight and admission state lives under the private ZIP cache in
`.legacy-build-state`. Each canonical build key uses a non-blocking exclusive
`flock()`, and all expensive legacy builders share a configurable slot pool
whose default maximum is two concurrent builds. The lock files themselves are
inert and may persist: process termination releases the kernel lock
automatically, so stale files do not become stale leases. A completed cache hit
is checked before and after single-flight acquisition and never consumes a
global slot. When the same build is already running or global preparation
capacity is full, the legacy POST returns `503 Service Unavailable` with a
bounded `Retry-After` value instead of waiting indefinitely or starting
duplicate work. Build admission ends before `send_download()`, so any number of
clients may transfer an already completed archive at normal speed. Physical and
Smart Gallery publication both use unique partial files and atomic rename
semantics so failed preparation is never exposed as a completed artifact.

The deployment-tunable Stage 5 defaults are
`download.legacy_max_concurrent_builds = 2` and
`download.legacy_busy_retry_after_seconds = 5` in
`app/configuration_defaults.php`. No database schema, worker, daemon, Redis, or
external queue is required.

Stage 6 makes completed legacy fallback archives immutable reusable artifacts
rather than transient rebuild targets.
`app/services/download_artifact_cache.php` owns a private `legacy-artifacts`
subtree inside the configured ZIP cache. Artifact identity uses resource type,
resource ID, resource revision/result fingerprint, and the canonical Stage 5
build key. Metadata contains only bounded build identity, creation time, archive
size, and expected entry count. It never stores capability tokens, visitor
identity, client identity, public URLs, or source filesystem paths. Publication
occurs only after ZIP creation and close succeed, expected entry-count sanity
passes, metadata is persisted, and the complete partial directory can be
atomically renamed into its final immutable location.

Legacy artifact serving revalidates the current POST capability and resource
authorization before locating the artifact. A reusable hit bypasses ZIP
construction and global build admission, but transfer remains unthrottled. Build
and serve leases use `flock()` so maintenance skips artifacts in active use.
Maintenance also removes eligible partials, expired physical revisions,
short-lived Smart Gallery result artifacts, and stale coordination state only
inside managed download-cache roots. Capacity admission counts completed managed
bytes plus active reservations, enforces
`download.legacy_artifact_cache_max_bytes`, and preserves
`download.legacy_artifact_free_space_margin_bytes`; refusal is a controlled HTTP
507 and emits `download.legacy_cache_capacity_refused`. Default retention is
seven days for physical artifacts and 24 hours for Smart Gallery artifacts, with
six-hour partial retention and 24-hour inactive coordination retention.

Stage 7 hardens the normal progressive path against manifest amplification.
`app/services/download_manifest_cache.php` stores only normalized
capability-free manifest metadata under a private `.download-manifests` subtree.
The cache key is `(resource type, resource id, content revision)` and therefore
cannot be split by capability nonce, request ID, host, User-Agent, visitor
identity, or arbitrary query strings. Physical revisions are derived from the
currently authorized ordered image set and stable database-backed source
identity. Smart Gallery revisions are derived from the current bounded canonical
query result, so rule/result changes naturally create a different identity.
Current capability validation, gallery/Smart Gallery lookup, visitor
authorization, and dynamic result membership are performed before cache use on
every protected request.

A manifest cache miss performs the prior per-source `is_file()`, containment
`realpath()` checks, and `filesize()` reads before writing normalized metadata
atomically. A hit reuses ZIP path, image ID, stable source version, and byte
size, then injects only the current request's source URLs. Generated source URLs
also carry a non-secret manifest revision and expected byte-size snapshot. The
pre-dispatch SEO request guard explicitly accepts these `mr` and `s` parameters
on both physical and Smart Gallery source routes; otherwise valid Stage 7 source
URLs would be rejected before controller authorization. The source route
compares that snapshot only after current capability/resource/source
authorization; if the independently resolved filesystem size changed, it
verifies that the referenced cache entry really contains the same
image/version/expected-size tuple before deleting that exact stale revision and
returning 409. Forged size parameters therefore cannot be used as a general
cache-eviction primitive. The normal header capability transport never enters a
cache file; the bounded query-token compatibility transport is also added only
while serializing the current response. Generic SEO guard rejection logging
records only the request path plus a `?[query-redacted]` marker when a query
string existed, while unexpected parameter names remain separate diagnostic
fields. This prevents query-transport capabilities, share tokens, and other
bearer values from being copied into Admin security logs. Physical manifest
entries default to 24-hour retention and Smart Gallery entries to 15 minutes.
`site_maintenance_process_cleanup_step()` invokes bounded manifest-cache cleanup
alongside legacy-artifact and ordinary ZIP-cache cleanup. Cache failure is
non-fatal: the already-authorized manifest is returned from memory, and no
broader/public filesystem fallback is introduced.

Manifest profiling is deliberately credential-free. Every authorized physical or Smart Gallery manifest request records candidate gallery/image row counts, explicit filesystem check/size/realpath counters, elapsed time, and memory usage. When an Admin test run is active, the profile also records exact SQL-query delta and is attached as the `download_manifest_profile` component. Responses expose `X-PHP-Gallery-Manifest-Cache: hit|miss|bypass` and a bounded `Server-Timing` summary. This makes the first cache miss a production-representative cost baseline and repeated hits directly comparable without persisting bearer material or raw client identifiers.

The Stage 7 controller order is intentionally cheap-first: method and bounded
decimal parameter validation, capability signature/expiry/scope validation,
resource lookup, current visitor/resource authorization, content revision
resolution, cache lookup, bounded manifest work, then payload transfer.
Progressive manifest and source endpoints accept GET only; HEAD is rejected with
405 so automated metadata probes cannot initialize expensive manifest/source
work without receiving the payload. Legacy compatibility GET/HEAD routes remain
confirmation-only and never build ZIPs. Actual legacy archive preparation
remains POST-only with a resource-scoped `legacy` capability, hard file/byte
caps, single-flight deduplication, global admission, immutable artifact reuse,
and capacity policy. Before a new legacy artifact is built, physical and Smart
Gallery paths revalidate current file count and actual filesystem source bytes
against both the manifest snapshot and `download.legacy_max_source_bytes`; a
stale cached manifest can therefore cause a controlled retry/invalidation, but
cannot under-report bytes to bypass the server-ZIP hard limit.

Original-source delivery remains PHP-mediated by design. After capability,
membership, visibility, containment, size, and optional source-version checks,
`cms_stream_progressive_download_source()` releases the public-media session
lock, sends an exact `Content-Length`, and streams with `readfile()` at normal
speed. The supported shared-hosting contract does not guarantee a protected
`X-Sendfile`, `X-Accel-Redirect`, or equivalent internal redirect. The
application therefore does not expose originals through predictable static paths
or require a server extension merely to reduce PHP worker occupancy. A future
deployment-specific handoff may replace `readfile()` only if it preserves the
same authorization boundary.

The final public-download threat model assumes unauthenticated crawlers and
deliberate clients can repeat public URLs, vary irrelevant parameters, replay
non-expired capabilities, and initiate concurrent requests. The security goals
are not CAPTCHA, email confirmation, or transfer throttling. They are to make
GET safe from server ZIP creation, require short-lived scoped authority for
protected manifest/source/build operations, reject malformed work early, make
expensive server ZIP work bounded and reusable, prevent attacker-controlled
cache-key multiplication, and keep authorization current when reusable metadata
or artifacts exist. A capability is an action bearer, not a Viewer identity and
not a persistent access grant.

Operational rollback remains layered. Disabling/removing the Stage 7 manifest
cache returns progressive manifests to the cache-miss filesystem path without
changing the browser protocol. Removing immutable artifact reuse still leaves
Stage 5 single-flight and global build admission. Removing Stage 5 still leaves
the Stage 4 POST-only explicit legacy boundary. Existing cache directories
contain no schema state and may be left for later managed cleanup. If a cache
entry is suspected corrupt, deleting only `.download-manifests` or the managed
`legacy-artifacts` subtree is safe; subsequent authorized requests rebuild the
required metadata/artifact. Do not delete gallery media or unrelated cache roots
as part of download-cache recovery.

Stage 7 adds four deployment-tunable defaults in
`app/configuration_defaults.php`:
`download.manifest_cache_physical_retention_seconds = 86400`,
`download.manifest_cache_smart_retention_seconds = 900`,
`download.manifest_cache_max_entry_bytes = 16777216`, and
`download.manifest_cache_cleanup_max_entries = 10000`. Existing `config.php`
files need no change because runtime defaults are merged centrally;
installations may override only these stable dotted `runtime_limits` keys when
local workload/retention policy requires it.

## Testing

Tests live in `tests/`. Current tests are direct PHP scripts rather than a
PHPUnit suite.

`scripts/audit.php` is the canonical source-tree quality gate. The `quick`
profile uses the curated `php-fast` subset from
`scripts/audit_php_registry.php`; `full` and `release` retain the complete PHP
regression suite, whole-tree zero enforcement for reliable source contracts,
and WinApp coverage.
`release` adds release checks. `scripts/audit_registry.php` owns suite/profile
membership and exceptional invocations, while `scripts/audit_php_registry.php`
owns the fast list and serial-test reasons. PHP suites use a portable bounded
`proc_open` worker pool (default four, configurable from one through eight);
exclusive entries drain the pool before running alone, and results remain in
input order. Successful child stdout is collapsed into suite counts, while
Markdown/JSON summaries and drill-down logs are written under
`cache/test-audit/`. PASS/FAIL/SKIP/BLOCKED remain distinct so unavailable
MySQL/browser/GD coverage cannot be misreported as a passing assertion.
`tests/run.php` is a compatibility wrapper for the complete PHP-regression suite
only. Deployment filtering still treats `tests/` as source-review material: it
is excluded by default and may be included only in an explicitly opted-in local
folder or ZIP, never an FTP deployment.

Root `AGENTS.md` owns the authoring contract; `docs/AGENT_AUTHORING.md` provides
examples checked directly by the registered regression. Coding agents write
named declarations and their complete documentation/types/shapes together,
independently explaining runtime policy sites. The `authoring` profile checks
the agent's local source before hosted qualification. The inventory validates
both analyzers against the same admitted file set and rejects every reliable
finding across that set. The zero-only policy keeps historical measurements
as provenance and applies to unchanged source. Its three semantic advisory
families support review at the owning declaration or policy. Authored-source
readability advice and generated public response contracts have their own
owners. [Source contracts](TESTING.md#whole-tree-source-contracts) ·
[Generated HTML](#generated-html).
`scripts/audit_source_evidence.php` resolves the requested comparison base once,
records source HEAD/dirty state, and renders all failed source findings from
existing analyzer reports without rescanning source. Hosted candidate flows
retain this evidence and full value-free JSON inventories. Final qualification
still follows generated-artifact preparation for the exact candidate; see
`TESTING.md` for immutable merge-base selection and failure handling.

The quick/full/release profiles run fresh-child probes for the early-runtime and
application-bootstrap include phases. The early-runtime ceiling is one included
PHP file and 16 MiB peak memory. The small application-bootstrap phase has a
baseline of 24 files and ceilings of 40 files and 16 MiB. These include-only
probes stop before `cms_run()`. The registered runtime-performance suite also
measures nine representative route lifecycles when an owned disposable
database/HTTP fixture is available; without one, it reports an explicit SKIP.
Route ceilings are 160 files/32 MiB for robots, 230/40 MiB for home, 300/48 MiB
for gallery, 200/40 MiB for thumbnail and media, 270/48 MiB for Admin, and
200/40 MiB for Admin telemetry; anonymous Admin denials use their corresponding
Admin ceilings. Wall time is observational in both suites. See
[TESTING.md](TESTING.md) for fixture setup, schema, and measurement limits.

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

When adding logic-heavy services, prefer creating a direct test script that
exercises pure functions or model logic without requiring a browser.

## Coding Rules for Future Changes

1. Preserve existing file docstrings.
2. Prefer complete, overwrite-ready files when providing patches.
3. Keep new modules small and named after the feature responsibility.
4. Put DB changes in migrations only.
5. Use `db()` for database access.
6. Use service helpers for schema checks when supporting older partially
   migrated installs.
7. Validate admin mutations with CSRF.
8. Escape rendered output.
9. Keep source images immutable unless the feature is explicitly an
   image-editing operation.
10. Do not hardcode public paths when URL helper functions already exist.
11. Keep comments practical and close to the relevant code.
12. Avoid adding new dependencies unless the feature cannot be implemented
    reasonably without them.

### Comment and Docstring Rules

Docstrings are required only for named functions, methods, and classes or
class-like declarations (interfaces, traits, and enums). Place PHPDoc, JSDoc, or
the equivalent Python docstring directly at the declaration. Start with one
factual purpose sentence; functions and methods list every explicit parameter
with a concrete type and short description, plus a typed return contract
including `void`. Mention important caller context, dependencies, or downstream
service calls only when that context helps maintenance.

Anonymous functions, closures, arrow functions, and callbacks do not require
docstrings, including callbacks assigned to variables or object members.
Variables, constants, and class properties also have no declaration-docstring
requirement. Use ordinary comments for local reasoning instead of inserting
docblocks into argument lists or extracting helpers solely for the documentation
gate. Named declarations nested inside anonymous callbacks still require their
own documentation. File attribution, native signature types, and
operational-policy comments are separate contracts.

Keep descriptions brief and factual. Do not remove existing file headers or
function docstrings while editing unrelated logic. Prefer normal inline comments
for local reasoning, avoid decorative separator lines, and keep comments near
the code they explain.

## Recommended AI Maintenance Workflow

When asking an AI agent to modify this project, include these documents with the
ZIP:

```text
ARCHITECTURE.md
CODEMAP.md
DATABASE.md
```

For small changes, the agent should first inspect `CODEMAP.md` and only open the
relevant files. For database changes, the agent should inspect `DATABASE.md`,
then create a new migration instead of editing historical migrations.

After any structural change, update these docs in the same patch.

## Smart Gallery Architecture

The published Smart Gallery controller passes its authorized definition and
requested source and page to `smart_gallery_read_public_page()`. The service
resolves rule, audience and source semantics for one synchronous read. The
model shares the compiled rule predicate across the unfiltered grouped
projection and the ordered, optionally filtered photo page. The service
consumes the grouped count proof inside the same call and returns prepared
results. The request cache still owns source rows and access lookups. Media,
lazy lightbox, maps and downloads retain their own authorization boundaries.
[Smart Gallery scope and count proof](docs/performance/smart-count-scope.md)

`app/services/smart_galleries.php` owns the versioned rule format, allowlisted
catalog, limits, parameterized SQL compiler, persistence, presentation
normalization, access-aware result query, count, bounded page query, and bounded
lazy-lightbox query. Search conversion produces the same rule representation.
There is no membership table or synchronization job. `images.editorial_rating`
is private metadata and remains independent from `image_votes`.

`smart_gallery_result_query()` is the canonical membership boundary. Public mode
intersects compiled rules with source galleries accepted by both
`gallery_is_public_listed()` and `visitor_can_access_gallery()`, then requires
public image visibility and applies the existing NSFW policy. Counts and
returned rows therefore have the same authorization semantics. Returned rows
keep their physical `gallery_id`, so existing media, thumbnail, voting, and
source-gallery policy services remain authoritative. Every allowlisted sort
appends `images.id` in the same direction as a stable tie breaker.

`smart_gallery_query_images()` caps one database page at 200 records. Public
presentation may disable visible pagination for smaller collections, but results
above that cap force pagination. This prevents a presentation option from
turning a large virtual collection into an unbounded PHP/HTML response.

Complete Smart Gallery lightbox traversal reuses the normal-gallery sparse-cache
design. Public cards contain global result indexes and the Smart Gallery page
emits the full authorized result count plus `smart_gallery_lightbox_data`. That
endpoint caps one request at 80 metadata rows and queries the same canonical
membership/order definition. The browser can therefore cross page boundaries
while retaining existing lightbox pending-request and stale-response protection,
keyboard/touch navigation, fullscreen, zoom, and slideshow lifecycle behavior.
Original files are still requested only by the existing authorized media path
when needed.

Migration `202608170001_smart_gallery_presentation.php` adds nullable
`presentation_json`. Presentation version 1 normalizes optional Smart Gallery
overrides, then resolves `Smart Gallery override > Theme/site default`. Missing,
malformed, unknown-version, and invalid keys inherit defaults. Editable
preference resolution is deliberately separate from runtime capability
suppression: the Admin editor reads the stored/local Lightbox, download,
slideshow, and voting preferences, while effective public/preview presentation
applies the current site-wide capability masters afterward. This prevents a
temporarily disabled master capability from rewriting a Smart Gallery's local
preference during an unrelated save. Current-version mutations include
`presentation_json` in the Smart Gallery schema readiness contract and the model
writes it unconditionally, so a missing migration causes the whole mutation to
fail before persistence instead of permitting a partial save. The override model
also reuses the canonical Theme gallery-card layout normalization for placed
Smart Gallery cards. There is intentionally no physical-parent presentation
inheritance because one Smart Gallery can have multiple placements. Physical
gallery/image thumbnail bounds remain authoritative if Smart Gallery bounds
conflict.

The public renderer and Admin preview share
`smart_gallery_render_image_cards()`. The Admin controller remains the
non-JavaScript form owner. `admin-side-panel.js` enhances the same Smart Gallery
links and forms in the existing drawer, uses the current browser origin for
local-host aliases, submits through the normal POST route, follows redirects,
extracts `data-smart-gallery-editor-workspace`, and rebinds rules/presentation
behavior without changing the browser URL. Smart Gallery columns/rows reuse the
bounded Admin range-control pattern and expose live items-per-page feedback.
Rows remain stored while visible pagination is off. Thumbnail min/max settings
reuse the canonical dual-bound slider and POST normalizer.

Cycle safety is centralized in `app/services/smart_galleries.php`. The
request-local relationship snapshot contains
physical-parent-to-attached-Smart-Gallery edges plus
Smart-Gallery-to-physical-gallery edges for rule branches that can positively
include that gallery. The current or proposed physical hierarchy is used to
expand `under` rules to the referenced gallery plus its descendants; `equals`
remains an exact edge and does not accidentally inherit descendant semantics.
The current rule schema has no direct Smart-Gallery-reference field. Proposed
rule edits, attachment replacements, single gallery moves, complete Admin
drag-and-drop parent maps, filesystem parent synchronization, and public-path
hierarchy repair are validated before their first new hierarchy mutation.
Existing unrelated cycles do not block a repair elsewhere; the validator
compares current and proposed relationships and rejects newly introduced invalid
paths. Every committed physical hierarchy change invalidates the request-local
graph cache. A drag-and-drop request validates its complete final parent map
once and moves folders through an explicit prevalidated batch path, deferring
hierarchy synchronization until the final tree exists so temporary intermediate
states cannot invalidate an otherwise valid batch.

The graph walker deduplicates visited stable IDs and caps traversal at 64 edges
of depth, 4,096 expanded nodes, 1,024 expanded Smart Gallery nodes, 20,000
stored edges, and 50,000 source rows per entity class. One physical parent may
submit at most 100 Smart Gallery attachments. The graph snapshot is cached per
request and invalidated after relationship mutations. Public placement rendering
skips invalid legacy attachment relations with bounded safe diagnostics. Flat
direct/root Smart Gallery result evaluation does not follow attachment edges, so
an invalid attachment does not hide an otherwise valid direct/root Smart
Gallery; malformed rule definitions still fail closed. Smart Gallery result SQL
itself is not recursively expanded: normal page queries remain capped at 200
rows and lazy-lightbox windows at 80.

Placement uses `placement_mode` for listing intent and
`smart_gallery_placements` for many-to-many physical parents. `unlisted` retains
URL-only access and `root` joins homepage gallery pagination. For `gallery`
mode, migration `202608170002_smart_gallery_attachment_ordering.php` extends
each composite attachment with `placement` (`top`/`bottom`, default `bottom`)
and `placement_order` (default `0`). Physical gallery rendering loads attached
Smart Galleries separately from ordinary child pagination, renders ordered `top`
cards before normal subgallery/photo content, then ordered `bottom` cards
afterward. Equal order values use Smart Gallery ID as the deterministic tie
breaker. Editing one physical gallery replaces only that parent's junction rows
transactionally, so the same Smart Gallery can keep independent placement/order
values elsewhere.

Smart Gallery download uses `cms_download_smart_gallery()` plus the bounded
`build_legacy_smart_gallery_zip()` coordinator around
`build_smart_gallery_zip()`. It reconstructs authorized membership through the
same service query, performs a final per-image access check before adding source
files, streams through the normal download response, and never exposes
filesystem paths. Archive generation has independent image-count and aggregate
source-byte caps sourced from the centralized runtime-limit configuration; the
historical top-level `smart_gallery_zip_max_source_bytes` key is still honored
when an older installation already overrides it. Legacy preparation uses the
Stage 5 canonical result fingerprint, per-build single-flight lock, and global
filesystem admission slots described above. The builder revalidates the current
dynamic result against the expected fingerprint, writes to a unique partial
path, and publishes with `rename()` only after `ZipArchive` finalizes
successfully. Persistent failure diagnostics store only bounded reason/class
metadata and never the raw exception message.

Detailed behavior is documented in `docs/SMART_GALLERIES.md`.

## Release Documentation

The automatic reviewed release architecture is in
[docs/RELEASE_LIFECYCLE.md](docs/RELEASE_LIFECYCLE.md). A maintainer push
initializes
an immutable O directly after selected develop D0. Existing Stage A/B, AI notes,
locked TinyTeX/manuals and complete hosted matrix qualify exact prepared Q.
The bot opens one PR and dispatches completion at Q through the already
registered
workflow filename. Its observer waits for one owner approval before protected
standard merge
M=[P,Q], full-tree verification, create-only tag and independent safe develop
FF.
GitHub Release publication remains manual. Previous main M need not be an
ancestor
of later Q. A tagged predecessor remains usable before manual publication when
its exact hosted qualification and reviewed merge can be proved.

`release-promotion.mjs` now owns verification and literal bounded transports;
`release-completion.mjs` owns the automatic PR/merge/tag/FF orchestration.
`release-completion-handoff.mjs` owns automatic ref dispatch, bounded approval
observation/continuation and guarded completion retry. Safe standard Auto-merge
metadata is supported; no long-lived native Auto-merge is armed before approval.
`start-new-release.mjs` initializes an existing pushed release branch inside the
same preparation run. `release-assets.mjs` produces checked manual-publication
assets. `release-readiness.mjs` records actual token policy visibility
read-only.
Unreadable effective policy, red or stale CI and different merge parents/trees
fail
closed. Ruleset IDs/targets and all effective protections are checked. Omitted
bypass membership is reported explicitly and remains server enforced; visible
bypass and malformed policy are rejected for both protected branches. Parallel
develop work remains untouched and reports blocked reconciliation.
Historical origin and reconciliation readers remain for immutable prior
evidence;
manual initialization/reconciliation workflows and automatic publication are
retired.
Optional separately approved branch retirement keeps its historical gates.
No runtime application responsibilities or production routes change.

## Phase 1.0 Viewer Account HTTP Boundary

Phase 1.0 is the first reachable viewer-account slice.
`app/controllers/viewer_accounts.php` is the thin HTTP orchestrator for
administrator invitations, scanner-safe invitation acceptance, email
verification, viewer login/logout, remember-me, forgotten-password/reset, and
the minimal authenticated account page. It delegates durable state transitions
to the existing Phase 0 through 0.7 viewer services. No controller contains
account-creation, password-reset, remember-token, or gallery-authorization SQL.

The identity boundary remains strict: `current_user()` is the administrator
principal and `current_viewer()` is the viewer principal. Viewer login never
writes the administrator `user_id` session key, viewer logout revokes only
viewer session/remember/pre-auth authority, and a browser may hold both
principals at once. `visitor_can_access_gallery()` and all existing
protected-gallery/share/media paths remain viewer-unaware, so viewer
authentication does not unlock any gallery.

Invitation and email-token GET requests are scanner-safe. Invitation GET calls
only `viewer_invitation_inspect()`. Verification GET calls only
`viewer_registration_verification_validate()`. Reset GET calls only
`viewer_password_reset_inspect()`. Irreversible authority changes require
viewer/pre-auth CSRF-protected POSTs. Verification POST exchanges the bearer
into short-lived server-side activation authority and final activation delegates
to `viewer_registration_activate_verified()`, preserving invitation locking,
replay protection, durable account-cap locking, and single-account activation
semantics.

Viewer security mail reuses the existing configured PHP-mail/SMTP transport in
the administrator password-reset mail subsystem. Viewer verification transport
is reached only after `viewer_mail_authorize_send()` approves the
address/visitor/global budgets; password-reset mail uses the existing reset
request service, which performs the corresponding viewer mail authorization
before issuing a send-eligible token. Trusted absolute URLs continue to come
only from `viewer_security_url()` and configured `base_url`. Complete
secret-bearing links are never added to security-event context. Dedicated
`viewer_*` routes bypass the generic public SEO query-string guard because that
guard is not the bearer-token validator and historically sampled rejected
`REQUEST_URI` values into Admin security logs. Viewer pages keep their own
strict token validation, emit `Referrer-Policy: no-referrer`, and the shared
header does not copy a viewer bearer URL into the administrator-login `return`
parameter.

`app/services/viewer_http.php` is the browser-cookie adapter for the established
Phase 0 remember-token service. It emits only the dedicated
`php_gallery_viewer_remember` cookie, restores through selector/verifier
rotation, never touches administrator persistence, and explicitly leaves recent
reauthentication unsatisfied. Request bootstrap attempts this restore before
cache classification. A viewer session, viewer pre-auth authority, viewer CSRF
token, or even the presence of the viewer remember bearer forces the
private/no-store path. Anonymous public gallery pages remain viewer-independent
and keep their previous cache behavior.

The HTTP surface now has two deliberate gates. The outer gate is the
`viewer_accounts` entry in the canonical Admin feature registry. It defaults to
disabled through `feature_flag.viewer_accounts.enabled`, owns every current
`viewer_*` route plus the historical `admin_viewer_invitations` management
route, hides the Admin Viewer accounts navigation entry, and forces
`viewer_accounts_enabled()` plus `viewer_registration_mode()` closed regardless
of any historical viewer configuration. Public requests to a disabled viewer
route receive the normal not-found surface rather than a feature-advertising
error. This wrapper lets the whole subsystem remain shipped but dormant until an
administrator explicitly enables it from **Admin > Features**.

Inside that wrapper, `config.php` remains the fallback for viewer registration
policy, while `app_settings.viewer_accounts_admin_mode` is the single
administrator-controlled override exposed on **Account > Viewer accounts**.
Phase 4.1 exposes exactly `disabled`, `invite_only`, and `open` through that
selector. `disabled` keeps the viewer frontend unavailable under the existing
semantics; `invite_only` keeps viewer login plus Admin invitation registration;
`open` additionally exposes anonymous verified-email registration through
`viewer_register`/`/viewer/register`, while Admin invitation links remain valid.
Disabling the subordinate viewer frontend also clears local viewer-only session,
pre-auth, CSRF, and remember-cookie state during request bootstrap so anonymous
public requests return immediately to their historical cache behavior without
touching administrator authority. Phase 1.0 itself intentionally left the Phase
0.7 change-password, email-change, and account-deletion lifecycle services
unexposed and added no viewer-owned content. Later phases add the
lifecycle/content/share surfaces described below; public viewer profiles,
uploads, CAPTCHA/Turnstile, OIDC, TOTP, passkeys, and magic-link login remain
unavailable.

## Phase 1.1 Viewer Favourites

Phase 1.1 adds the first viewer-owned content feature without changing the Phase
1.0 identity boundary. `app/services/viewer_favourites.php` owns favourite
lookup and mutation, while `app/controllers/viewer_favourites.php` owns the
private favourites page and the POST-only mutation endpoint. The existing Phase
0 `viewer_favourites` table is reused; no new migration or parallel ownership
model is introduced.

A favourite row is only an `(viewer_account_id, image_id)` reference. Every
add/remove request requires an authenticated `current_viewer()` principal, the
established viewer CSRF token, an active/security-version-matching viewer
account, and a fresh `viewer_source_image_can_reference()` decision. Adds
serialize on the viewer account row before counting against
`max_viewer_favourites_per_account`, so concurrent requests cannot bypass the
per-account quota. The controller contains no favourite SQL and never writes
administrator session state.

Stored favourites never preserve gallery access. The private favourites page
calls `viewer_source_image_can_render_reference()` and the canonical authorized
source resolver before emitting image/gallery metadata. Normal gallery and Smart
Gallery cards are already source-authorized by their existing renderers; they
only receive a batched boolean favourite decoration for the current viewer. Lazy
lightbox JSON carries the same optional boolean state after its existing source
authorization. `visitor_can_access_gallery()` and media authorization remain
unaware of viewer favourites.

Authenticated viewers get a small favourite control on authorized gallery cards
and in the lightbox plus a private `/viewer/favourites` landing page. The
browser module submits the normal viewer-CSRF form asynchronously and
synchronizes duplicate card/lightbox representations. With JavaScript disabled,
the same POST form remains functional and falls back to the private favourites
page. Favourite forms deliberately do not carry the current gallery URL through
the mutation endpoint, so capability-bearing password/share URLs are not copied
into viewer POST state.

Favourite state is personalized and therefore inherits the Phase 1.0 viewer
no-store boundary. Anonymous public rendering remains unchanged: no favourite
query/control is emitted without a viewer principal, and favourite-state lookup
catches storage failures so a broken optional viewer schema cannot break
ordinary public gallery browsing. Collections, collection sharing, public
profiles, uploads, comments, open registration, and optional viewer
authentication mechanisms remain outside Phase 1.1.

## Phase 1.2 Viewer Account Lifecycle HTTP Wiring

Phase 1.2 exposes only the existing Phase 0.7 viewer lifecycle services through
`app/controllers/viewer_lifecycle.php`. The controller owns HTTP method checks,
viewer/pre-auth CSRF, recent-reauthentication redirects, bounded return
destinations, no-store rendering, generic user-facing failures, and configured
security-mail transport. Password, email, session, remember-token,
security-version, and account-deletion transitions remain authoritative in
`app/services/viewer_lifecycle.php`; no lifecycle SQL is duplicated in the
controller.

Sensitive operations require recent viewer password proof. The reauthentication
form accepts only the server-owned action identifiers `password`, `email`,
`email_confirm`, and `delete`; it never accepts an arbitrary return URL. An
interactive viewer password login satisfies the established
recent-authentication contract, while remember-me restoration deliberately does
not. Reauthentication uses the existing viewer login rate limits and viewer CSRF
namespace and never establishes or modifies administrator identity.

Password change is a viewer-CSRF POST after recent reauthentication. The
controller delegates the new password to the existing password policy and atomic
lifecycle service. A successful transition increments the viewer security
version exactly through that service, revokes viewer sessions and remember
credentials according to the Phase 0.7 contract, and signs the viewer out. The
shared PHP session and any simultaneous administrator principal survive.

Email change remains staged. The current verified email is not replaced when the
request form is submitted. The Phase 0.7 service normalizes/validates the
candidate address, applies uniqueness and viewer mail-abuse authorization,
supersedes prior pending requests, and returns one short-lived verification
secret only to the mail caller. The email link uses the trusted viewer security
origin. Its GET route only inspects the token and exchanges it into bounded
server-side confirmation authority. The final tokenless viewer-CSRF POST
rechecks recent authentication and performs the atomic email transition exactly
once. Successful change invalidates viewer authentication authority according to
the lifecycle service and signs the viewer out without affecting administrator
state.

Self-deletion is also a viewer-CSRF POST after recent reauthentication and an
explicit server-enforced destructive checkbox. `viewer_account_delete()` remains
the only deletion authority. Existing foreign keys and lifecycle cleanup remove
viewer-owned sessions, remember/reset/email-change authority, favourites,
dormant collection data, and viewer share capabilities as defined by Phase 0.7.
The operation does not delete gallery images, galleries, Smart Galleries, or
existing gallery share links and does not call `session_destroy()`.

Every Phase 1.2 account, reauthentication, password, email,
verification/confirmation, and deletion response uses the established viewer
`private, no-store` boundary plus no-referrer/noindex token-page policy.
Lifecycle routes fail closed when viewer accounts or required viewer lifecycle
schema are unavailable. Ordinary anonymous gallery routing and rendering remain
independent of viewer lifecycle schema inspection. No Phase 1.2 migration is
required; the existing `202608180004_viewer_account_lifecycle_foundations.php`
schema is reused. Collections, collection sharing, public profiles, uploads,
comments, open registration, and optional viewer authentication mechanisms
remain outside Phase 1.2.

## Phase 2.0 Private Viewer Collections

Phase 2.0 activates the dormant `viewer_collections` and
`viewer_collection_items` schema from
`202608180001_viewer_security_foundations.php`; no new migration is required.
`app/services/viewer_collections.php` owns viewer-scoped collection CRUD, item
reference mutations, quotas, and transactional ordering.
`app/controllers/viewer_collections.php` owns the private/no-store HTTP surface
and contains no collection SQL.

Collection ownership always comes from `current_viewer()`. Reads and writes use
both the collection identifier and the authenticated `viewer_account_id`; no
owner id is accepted from request state. Create/rename reuse the existing
120-code-point plain-text title validator and HTML output is escaped. Collection
creation is bounded by `max_viewer_collections_per_account` under a locked
viewer-account row plus a dedicated account rate limit. Item adds lock the owned
collection before enforcing `max_viewer_items_per_collection`, and the existing
`(viewer_collection_id, image_id)` primary key makes duplicate adds idempotent.

A collection item is only a canonical image reference plus position/timestamp.
Add operations call the canonical viewer source-image authorization before
insertion. Detail rendering loads owner-scoped image ids/order and then applies
the no-admin-bypass source resolver for the current request. Inaccessible/stale
references remain stored but are omitted without title, filename, path,
thumbnail, EXIF, gallery title, or denial reason. Password/share-session access
can disappear and later return without collection membership ever becoming an
access grant. Media serving and gallery authorization remain unaware of
collection membership.

The dual-principal case is explicit. A browser may hold both Admin and viewer
state, but collection ownership is always viewer ownership and source checks use
`visitor_can_access_gallery_without_admin_bypass()` plus the corresponding NSFW
decision. Public physical-gallery and Smart Gallery cards expose the compact
Add-to-collection chooser only for an authenticated viewer and recheck the
viewer source policy whenever Admin authority could have widened the rendered
card set. Anonymous public HTML performs no collection lookup and exposes no
collection metadata.

Rename, delete, add, remove, and reorder are POST-only and use viewer CSRF.
Reorder validates a bounded array, rejects malformed/duplicate/foreign ids,
locks the owned collection and item rows, and updates integer positions in one
transaction. The owner UI may submit only currently visible ids; inaccessible
rows keep their ordinal slots. Deleting a collection deletes only that
collection and its dependent viewer-collection rows through existing foreign
keys; images, galleries, Smart Galleries, favourites, gallery share links, and
Admin authentication are untouched.

All private collection routes fail closed when viewer accounts are disabled or
collection schema cannot be verified, while ordinary anonymous gallery browsing
remains independent. Collection sharing remains deliberately dormant: no share
route, bearer token exchange, anonymous collection view, public profile, or
Admin collection-management UI is introduced in Phase 2.0.

## Pre-Phase 3 Administrator Viewer Account Provisioning

The administrator can now provision and delete viewer accounts directly from
**Account > Viewer accounts** in addition to issuing invitation links.
`app/services/viewer_admin_accounts.php` owns these durable Admin-initiated
account transitions, while `app/controllers/viewer_accounts.php` remains the
HTTP/UI orchestrator. Direct provisioning does not reuse the administrator
identity table or `current_user()` as viewer ownership; every created row still
belongs exclusively to the separate `viewer_accounts` identity domain.

`202608180006_viewer_admin_account_management.php` adds only
`viewer_accounts.must_change_password`, defaulting to `0` so existing
invitation-created accounts retain their historical login behavior. A directly
provisioned account is created `active` with an administrator-authorized
verified email, a normal password hash, `security_version=1`, and
`must_change_password=1`. The administrator may supply a policy-compliant
temporary password or let the service generate a high-entropy value. The
plaintext temporary password is never stored separately and is exposed only
through the one-time Admin post-redirect result. Optional notification mail
contains the trusted viewer-login URL but deliberately omits the temporary
password, which must be delivered through a separate trusted channel. Direct
provisioning uses the same locked installation-cap counter as normal activation,
so it cannot bypass `max_viewer_accounts`. It remains available while the viewer
frontend is disabled so an operator may stage accounts, but those accounts
cannot sign in until the existing viewer-account feature switch is enabled.

A successful temporary-password check does **not** establish `current_viewer()`,
issue a remember credential, or grant favourite/collection mutation authority.
Instead, `viewer_authentication.php` creates a short-lived first-login
password-replacement state bound to the account id, current security version,
and temporary password hash, then redirects to `/viewer/first-login`.
`current_viewer()`, normal session establishment, viewer content mutation, and
remember-token issuance/restoration all reject `must_change_password=1`. The
replacement POST uses viewer CSRF, the normal viewer password policy, rejects
reuse of the temporary password, locks and revalidates the account, clears the
flag, increments `security_version`, revokes older viewer
session/remember/reset/email-change authority, and only then establishes the
normal viewer principal. Completing the normal forgotten-password reset also
clears the flag because the temporary credential has been replaced through an
independently verified recovery path. A simultaneous administrator principal
remains untouched throughout this flow.

Direct Admin deletion is an explicit CSRF-protected POST with confirmation. The
service locks the target viewer account, invalidates viewer authority, revokes
any still-active dormant collection-share capabilities created by that viewer,
deletes only the `viewer_accounts` row, and relies on existing account-owned
foreign keys for viewer sessions, tokens, favourites, collections, and lifecycle
state. It never deletes canonical photographs, galleries, Smart Galleries,
gallery share links, or administrator accounts/sessions. Knowledge of a viewer
id is not sufficient authority because the route itself remains
administrator-only. No public registration, collection sharing, public profile,
upload, TOTP, OIDC, or passkey feature is introduced by this inter-step.

## Phase 2.5 Administrator Viewer Account Security Controls

Phase 2.5 keeps the historical **Account > Viewer accounts** route and adds
three administrator-only POST actions to the existing account table: Suspend,
Restore, and Sign out everywhere. The controller remains SQL-free and delegates
to the existing `viewer_account_suspend()`, `viewer_account_restore()`, and
`viewer_session_revoke_all()` service boundaries. Every mutation requires the
established administrator principal and Admin CSRF token; viewer CSRF and viewer
identity never authorize these operations.

The pre-Phase-3 master wrapper does not replace those lifecycle controls. It
sits above the complete viewer subsystem. When the master `viewer_accounts`
feature is off, the Viewer accounts Admin entry and route are hidden/guarded
together with all viewer-facing routes. When the master feature is on but the
subordinate viewer frontend mode is disabled, the Admin management page remains
available and retains the Phase 2.5 emergency controls while public viewer
authentication stays unavailable. Existing viewer rows, favourites, and private
collections are not deleted by either switch.

Suspension and restoration use the existing transactional account-state
transition. They lock the viewer row, rotate `security_version`, revoke viewer
sessions and remember credentials, invalidate outstanding reset and durable
verification authority, cancel pending email changes, and revoke dormant
collection-share capabilities created by the viewer. A matching local
`viewer_auth` namespace is cleared without destroying the shared PHP session or
the administrator `user_id`. Restoration changes only the durable status back to
active and rotates the security version again, so no pre-suspension session,
remember cookie, reset token, email-change authority, recent reauthentication
state, or collection-share capability is revived.

Sign out everywhere is intentionally narrower: it leaves the account status
active and reuses central authentication invalidation to rotate
`security_version`, revoke all viewer session rows and remember tokens, and
invalidate outstanding reset authority. It does not delete favourites,
collections, collection items, images, galleries, gallery share links, or Admin
state, and it does not revoke collection-share capability merely because the
active owner was signed out. The controls remain available even when the viewer
frontend feature switch is disabled so an administrator can secure dormant
viewer data.

The `must_change_password` flag is untouched by all three controls. A
temporary-password first-login state created before suspension becomes unusable
because it is bound to both the live account status and the old security
version; after restoration the user must still complete the existing forced
replacement flow. No Phase 2.5 migration, public route, viewer role editor,
impersonation feature, collection sharing UI, or anonymous collection view is
added.

## Phase 3.0 Unlisted Read-only Collection Sharing

Phase 3.0 activates the already-prepared `viewer_collection_share_tokens` table
through a dedicated `app/services/viewer_collection_shares.php` authority
boundary and `app/controllers/viewer_collection_shares.php` HTTP boundary. No
migration is added. The product exposes exactly one active share per viewer
collection. Create/replace and revoke are owner-only Viewer-CSRF POST operations
integrated into the existing private collection detail page. Create/replace
reuses the existing `viewer_share_create_account` limiter and serializes on the
locked viewer account, owned collection, and unrevoked share rows. Previous
unrevoked rows are marked revoked before a new 32-byte opaque secret is
generated. Only `security_authority_token_hash($token)` is persisted and the
plaintext secret is returned only through one collection-scoped flash
immediately after creation/replacement. Shares expire 30 days after issuance.

The public bearer route is a reusable GET exchange, not an owner mutation. It
rejects malformed tokens before database access, revalidates the share, owner
account, collection, revocation state, and expiry, rotates the PHP session id
while preserving unrelated Admin/viewer/gallery session namespaces, stores only
a bounded narrow `viewer_collection_share_grants` reference, and responds with
`303 See Other` to a token-free shared-collection URL. Link-scanner GETs do not
consume or revoke the bearer token. The exchange and clean shared page use
strict no-store, no-referrer, and noindex/nofollow policy. The initial bearer
URL can still appear in web-server or reverse-proxy access logs; operators must
treat those logs as sensitive, while application/security-event logging must
never copy the raw token or complete share URL. Guessed clean collection ids are
inert because the matching session grant is required and its durable share row
is revalidated on every request.

Collection-share authority is a third authority domain. It never sets
`current_viewer()`, never changes `current_user()`, and never creates a gallery
password/share grant. The clean shared read loads only the collection container
and ordered image references, then resolves every reference with
`viewer_source_images_resolve_authorized()` in the recipient request context.
That resolver uses `visitor_can_access_gallery_without_admin_bypass()` and the
no-Admin-bypass NSFW policy, so a simultaneous administrator login cannot widen
the public shared collection. Source visibility/password/share-session changes
are effective on the next view; inaccessible items are omitted without hidden
filename/path/gallery metadata. Direct media and gallery routes remain
independently authoritative and do not consult collection-share grants.

Revocation, replacement, expiry, collection deletion, owner deletion, and owner
suspension invalidate existing clean grants because clean requests re-check
current durable state. Restoration never resurrects a share revoked during
suspension. `viewer_session_revoke_all()` remains authentication-only and
therefore does not revoke an active collection share for an otherwise active
owner. `must_change_password=1` cannot create/replace shares because the
transactional viewer mutation lock rechecks normal content authority.
Share-schema uncertainty disables only sharing; private collections and ordinary
anonymous gallery browsing remain independent. All four Phase 3 routes use the
existing `viewer_` prefix and are therefore gated by the global
`viewer_accounts` master feature, which remains disabled by default. No public
collection directory, profile, recipient account, collaboration, open
registration, comments, uploads, or optional viewer-auth mechanism is
introduced.

## Phase 4.0 Open Registration Policy and Lifecycle Foundations

Phase 4.0 extends the existing registration policy to the bounded `disabled`,
`invite_only`, and `open` states without adding schema. The single
`app_settings.viewer_accounts_admin_mode` override remains subordinate to the
global `viewer_accounts` feature flag, which defaults OFF. Registration origin
is not stored in a new discriminator:
`viewer_registration_requests.viewer_invitation_id IS NULL` is open-origin
staging and a non-null value is invitation-backed staging.
`viewer_registration_request_allowed_by_current_mode()` remains authoritative at
verification validation, verification confirmation, and final activation.
`disabled` permits no staged request to progress, `invite_only` permits only
invitation-backed staging, and `open` permits both origins.

Mode transitions involving `open` serialize against the existing
registration-capacity lock. Leaving open persists the restrictive policy before
cancelling only open-origin pending/email-verified rows; entering open cancels
stale open-origin authority before the permissive policy becomes effective.
Invitation-backed staging is never cancelled by that cleanup. Request creation
also re-reads policy after taking the same lock, closing the
create-versus-mode-change race. This prevents old open-origin verification or
activation authority from progressing after `open -> invite_only` or
`open -> disabled` and prevents stale authority from resurrecting if open is
later re-enabled.

## Phase 4.1 Public Verified-email Open Registration HTTP Flow

Phase 4.1 exposes the prepared lifecycle through one new anonymous route: page
`viewer_register`, controller `cms_viewer_register()`, and clean route
`/viewer/register` when URL rewriting is enabled. The route is reachable only
when the outer Viewer Accounts feature is ON, effective registration mode is
exactly `open`, viewer security transport is allowed, and both viewer
authentication and registration storage are available.
`app/services/viewer_http.php` owns this HTTP availability boundary through
`viewer_http_registration_lifecycle_available()`,
`viewer_http_open_registration_available()`,
`viewer_http_invite_registration_available()`, and
`viewer_http_registration_verification_available()`. General viewer login
availability remains on the existing `viewer_http_auth_available()` controller
boundary.

The public form accepts only email and the established Viewer/pre-auth CSRF
token. Its POST calls
`viewer_registration_request_begin($email, null, request_client_ip())`, so the
controller cannot choose or spoof registration origin. Ordinary internal
outcomes are collapsed to one generic public notice and no verification
capability is rendered. Verification delivery reuses the existing
`viewer_mail_authorize_send()` abuse budgets, `viewer_security_url()` trusted
absolute URL builder, and configured mail transport. Open-origin mail uses
neutral registration wording; the invitation route retains invitation wording. A
successful transport handoff is recorded with
`viewer_registration_mark_verification_sent()` only after the mail transport
reports success.

The existing scanner-safe verification sequence is unchanged. GET validates but
does not consume the verification token. Explicit Viewer-CSRF POST consumes the
verification authority and establishes only short-lived activation state.
Password POST delegates final creation to
`viewer_registration_activate_verified()`, which rechecks Phase 4.0 current-mode
authority before inserting the durable viewer row. Activation clears
registration authority and returns to viewer login; no viewer session or Admin
identity is created by registration submission, verification GET, verification
confirmation, or activation itself.

Invitation registration remains a distinct bearer flow and is now HTTP-available
under both `invite_only` and `open`. Its invitation token remains mandatory and
is validated by the existing invitation service. The shared verification route
is similarly available in both modes, but individual staged requests are still
accepted or rejected only by the Phase 4.0 service policy. Thus an open-origin
request cannot continue after a switch to `invite_only`, while invitation-backed
requests continue in both `invite_only` and `open`.

The Admin viewer page replaces the historical binary registration checkbox with
one selector containing exactly Disabled, Invite only, and Open registration. It
posts only the allowlisted values to
`viewer_accounts_set_admin_registration_mode()` and does not write settings SQL.
Mode-change auditing records bounded old/new mode plus the cancelled open-origin
staging count. The global Admin Features `viewer_accounts` switch remains
separate and OFF by default.

Phase 4.1 also fixes duplicate registration submission without adding a resend
feature. If an existing pending row has `verification_send_count > 0` and its
verification authority is unconsumed and still within both request and token
validity windows, `viewer_registration_request_begin()` returns mail-ineligible
without changing the stored token hash or token expiry. If no successful send
was recorded, or the prior token has expired, the normal retry path may mint
fresh authority. No resend route/UI, CAPTCHA/Turnstile, public profile, or Phase
5 authentication mechanism is introduced.


## Phase 4.2 First-party Verification Resend and Recovery Hardening

Phase 4.2 adds one explicit anonymous recovery surface: page
`viewer_resend_verification`, controller `cms_viewer_resend_verification()`, and
clean route `/viewer/resend`. `viewer_http_verification_resend_available()`
keeps that surface behind the existing Viewer Accounts master wrapper, effective
registration mode `invite_only` or `open`, secure viewer transport, viewer
authentication storage, and registration storage. The global Viewer Accounts
feature remains OFF by default. The browser submits only a syntactically valid
email lookup candidate plus the established Viewer/pre-auth CSRF token;
registration request id, viewer id, invitation id/secret, registration origin,
verification token, and password are not browser authority inputs.

Resend authorization remains first-party and layered.
`viewer_registration_verification_resend_prepare()` uses the existing
`viewer_resend_verification_identifier` limiter, locks authoritative
registration state, revalidates
`viewer_registration_request_allowed_by_current_mode()`, and validates
invitation-backed server state where applicable. Delivery still passes through
`viewer_mail_authorize_send(VIEWER_MAIL_ACTION_VERIFICATION, ...)`, so the
existing verification email/IP/subnet/global mail budgets remain authoritative
and limiter-storage failure remains fail-closed. All syntactically valid
CSRF-valid submissions converge on one public result regardless of lookup,
policy, limiter, storage, account, or mail outcome. Security events contain only
bounded action/reason classes and never email, token material, invitation
secrets, session ids, or complete verification URLs.

Migration `202608200001_viewer_registration_verification_tokens.php` adds
normalized child verification authorities for true resend while preserving the
Phase 4.1 primary authority columns on `viewer_registration_requests`. Each
child stores only a unique SHA-256 token hash, request foreign key, bounded
expiry, creation time, and nullable successful-handoff time. A prepared child is
not valid until `sent_at` is recorded. The original primary token and its expiry
are never rotated merely because resend was requested. Active child authority is
capped per request, expired children are removed by bounded maintenance, and
request deletion cascades child rows.

Verification lookup accepts either the historical primary token or a
successfully handed-off child token. Both resolve to the same staged
registration row and retain the scanner-safe sequence: GET validates only,
explicit Viewer-CSRF POST performs the one request-level `email_verified`
transition and establishes only the existing short-lived activation grant, then
password POST performs durable activation. Successful confirmation through
either authority consumes the request-level primary state and removes all child
siblings, so the first valid confirmation wins and no sibling can establish a
second activation path. Historical Phase 4.1 links therefore remain usable after
migration.

Resend delivery is serialized with registration-mode transitions through the
existing registration-capacity lock. An open-origin request may resend only
while the effective mode is `open`; after `open -> invite_only` or
`open -> disabled`, no new resend message is handed to transport.
Invitation-backed pending staging may resend in both `invite_only` and `open`
while its original invitation authority remains valid. Cancelled or
request-lifetime-expired staging is never resurrected. If transport for a newly
prepared token fails, only that unsent child authority is discarded; any prior
usable primary or sent child authority remains intact. Resend, verification GET,
and explicit verification confirmation establish neither Viewer nor Admin
identity, and activation still returns to the separate Viewer Login flow.

Phase 4.2 adds no CAPTCHA, Turnstile, reCAPTCHA, hCaptcha, external reputation
service, remote challenge JavaScript/API, Composer/npm dependency,
Redis/Memcached, queue, worker daemon, public profile, or Phase 5 authentication
mechanism. The boundary remains suitable for a later fully first-party Phase 4.3
adaptive challenge without coupling registration authority to a third-party
service.

## Phase 4.3 First-party Adaptive Anti-automation Gate

Phase 4.3 inserts one local pre-auth authorization boundary in front of the
expensive open-registration and verification-resend workflows.
`app/services/viewer_anti_automation.php` owns this boundary. `/viewer/register`
and `/viewer/resend` still verify the existing Viewer/pre-auth CSRF token first,
validate email syntax locally, then call the anti-automation service before
`viewer_registration_request_begin()` or
`viewer_registration_verification_resend_prepare()`. Challenge success means
only that the current anonymous POST may continue. Registration policy,
invitation authority, verification authority, mail authorization, current-mode
revalidation, capacity, token lifecycle, durable activation, Viewer login, and
Admin identity remain owned by their existing services. Invitation registration
and emailed verification GET/POST are deliberately unchanged.

Every protected GET issues a short-lived signed form ticket. The authenticated
payload is versioned and action-bound and contains only ticket kind, protected
action, a 24-byte random nonce, server issue/expiry timestamps, and a randomized
honeypot field identifier. Challenge tickets replace honeypot metadata with
server-selected proof difficulty. Tickets are HMAC-authenticated through the
existing installation-specific `viewer_security_fingerprint()` authority. The
browser never supplies authoritative action, timestamps, nonce, or proof
difficulty. The current PHP session stores only scoped HMAC nonce fingerprints
plus bounded kind/action/time/difficulty metadata under the isolated
`viewer_anti_automation` namespace. Entries are opportunistically pruned, capped
at 12 outstanding authorities, and consumed exactly once. No session identifier
is encoded in browser-carried state.

Default normalized form lifetime is 600 seconds with hard configuration bounds
of 120 to 1800 seconds. The default minimum form age is 2 seconds with hard
bounds of 1 to 10 seconds. A populated randomized honeypot suppresses the
request before rate-limit, registration, resend, or mail work. Otherwise the
service reuses `viewer_rate_limit_consume()` with the fixed
`viewer_automation_ip` and `viewer_automation_subnet` policies. Those buckets
permit 8 exact-IP attempts and 48 subnet attempts per 600-second window before a
900-second lock. Existing subject normalization/HMAC fingerprinting and bounded
database storage therefore remain authoritative, including fail-closed storage
behavior. The first two ordinary attempts remain challenge-free; form age below
the configured minimum, exact-IP attempt 3 or later, or subnet attempt 12 or
later requires a local challenge. A hard anti-automation limiter denial
suppresses downstream work. Existing `viewer_register_*`,
`viewer_resend_verification_identifier`, and `viewer_verify_mail_*` limits
remain unchanged and are still evaluated by their original services after
anti-automation authorization.

Each active challenge POST remains subject to the same local anti-automation
IP/subnet limiter before proof or fallback acceptance. The active challenge uses
only first-party `public/assets/viewer-anti-automation.js` and native Web
Crypto. Browser and PHP share the canonical proof input
`viewer-aa-pow-v1\n<action>\n<challenge>\n<counter>` and SHA-256; the target is
a server-signed number of leading zero bits. Default proof difficulty ranges
from 12 to 15 bits with hard configuration bounds of 10 to 16 bits. Difficulty
rises only within that range for repeated local requests. Challenge lifetime is
180 seconds and the submitted decimal counter is capped at 1,048,575. PHP
performs exactly one SHA-256 verification for a submitted proof and never trusts
a browser-side solved flag. Failed submitted proof authority is consumed before
verification and replaced with fresh bounded challenge state, preventing replay
as a server-side brute-force oracle.

JavaScript and Web Crypto are progressive enhancement rather than an identity
prerequisite. When Web Crypto is unavailable, JavaScript fails, or JavaScript is
disabled, the same signed challenge provides an explicit first-party fallback.
The fallback is Viewer-CSRF protected, session-bound, single-use, short-lived,
requires at least 3 seconds of server-measured challenge age, and consumes the
existing anti-automation IP/subnet limiter dimensions before allowing
continuation. No image/audio CAPTCHA, browser fingerprint, canvas/font/device
probe, remote script, remote reputation request, Composer/npm package,
Redis/Memcached dependency, queue, worker, or additional PHP extension is
introduced.

Public anti-enumeration semantics remain unchanged. A hard honeypot or
anti-automation limit suppression for a syntactically valid CSRF-valid request
returns the existing generic registration/resend completion wording without
entering registration/resend or mail authorization. Challenge pages reveal only
that this browser/request needs an additional local verification step and never
disclose account, registration, invitation, origin, limiter, or mail state.
Phase 4.2 primary token A and sibling verification authorities are untouched by
challenge handling; scanner-safe verification GET remains inspection-only;
first-confirmed-token-wins behavior and current-mode revalidation remain
authoritative. Phase 4.3 adds no migration or persistent schema.

## Explicit Viewer anti-automation ticket context

The anti-automation service receives only its caller-owned private ticket map.
The Viewer controller selects the session compartment and publishes changed
state
in `finally` before rendering, refusal or downstream registration/resend work.
Disabled and no-op checks do not manufacture a session compartment. Consumption
remains one-use across challenge replacement, signing failures and business
exceptions; the map contains scoped nonce fingerprints, not raw nonces or
identity.
Ticket/action enums and immutable retention/input limits belong to
`app/policy_constants.php`. No production session-close behavior changed.

## Phase 4.4 Viewer Registration Security Operations and Phase 4 Closure

Phase 4.4 adds read-only administrator observability to the existing **Admin ->
Viewer accounts** surface. No public or Viewer route is added.
`app/services/viewer_security_operations.php` owns the aggregate snapshot and
the existing `cms_admin_viewer_invitations()` controller only renders its
privacy-safe output after the established `require_admin()` and
administrator-role boundary. The existing registration selector remains the only
registration policy control and still exposes exactly `disabled`, `invite_only`,
and `open`; the global Viewer Accounts feature remains the outer master switch
and defaults OFF.

The current-state panel reuses existing capability helpers to report the Viewer
Accounts master state, effective registration mode, open-registration and resend
HTTP availability, normalized first-party anti-automation configuration, and
Viewer auth/registration/security-event/rate-limit storage status. Storage
status preserves `available`, `unavailable`, and `unknown` distinctions. A
failed operations query cannot enable registration, weaken a limiter, change
anti-automation behavior, alter mail authorization, or take down the rest of
Viewer account administration.

Capacity is read from the existing durable Viewer and staged-registration
storage. The panel shows current durable account count versus
`max_viewer_accounts`, current staged registration count versus
`max_pending_registration_requests`, and aggregate open-origin versus
invitation-backed staging counts. No email dimension is exposed. The singleton
capacity counters are read only for consistency diagnostics inside the service
and are never reconciled or mutated by rendering the page.

Recent activity is derived only from a fixed allowlist in
`viewer_security_events`: `viewer.registration_requested`,
`viewer.verification_sent`, `viewer.verification_resend_requested`,
`viewer.verification_resent`, `viewer.verification_resend_suppressed`,
`viewer.automation_challenge_required`, `viewer.automation_challenge_passed`,
`viewer.automation_challenge_failed`, and
`viewer.automation_request_suppressed`. The service uses bounded SQL aggregation
for rolling 24-hour and 7-day windows and a seven-calendar-day daily table. The
trend's **Anti-automation interventions** value is defined narrowly as
`viewer.automation_challenge_required + viewer.automation_request_suppressed`;
challenge pass/fail events remain separately visible in the rolling summaries
and are not added to that intervention number. Individual event rows, account
ids, IP/IP hashes, user-agent hashes, request ids, and context JSON are never
rendered.

Rate-limit visibility reads only the fixed Phase 4 policy subset returned by
`viewer_rate_limit_policies()`: registration IP/subnet/identifier/global-day,
verification-resend identifier, anti-automation IP/subnet, and the
verification-mail email/IP/subnet/global families. An **active subject** is a
limiter row whose `last_attempt_at` remains inside that bucket's configured
window or whose `locked_until` is still in the future. A **currently locked
subject** has `locked_until > now`. Stale records outside the policy window and
without a live lock are not counted as active. The registration and
verification-mail global-day buckets additionally show current attempts versus
configured limit, but only when the row's `first_attempt_at` is still inside the
current policy window. Operations queries never call
`viewer_rate_limit_consume()`, never reset or delete limiter rows, and never run
Viewer security maintenance.

Phase 4.4 creates no migration, metrics table, event table, limiter table,
filesystem counter, or telemetry rollup. It reuses `viewer_security_events`,
`viewer_rate_limit_buckets`, `viewer_rate_limits`, `viewer_accounts`,
`viewer_account_state`, `viewer_registration_requests`, and
`viewer_registration_state`. Viewer security operations remain independent of
the generic anonymous telemetry subsystem and its enablement, DNT, public
collection, rollup, and retention settings. No Viewer security/account data is
copied into telemetry storage.

The operations layer is intentionally non-authoritative. Viewing it does not
issue or consume anti-automation tickets/nonces, consume rate-limit budgets,
mutate registration staging, rotate or consume Phase 4.2 verification
authorities, alter invitation state, establish Viewer identity, or change
scanner-safe verification. Phase 4.0 current-mode revalidation, Phase 4.1
generic registration semantics, Phase 4.2 token-A/sibling authority behavior,
Phase 4.3 first-party anti-automation, Viewer/Admin identity separation, gallery
authorization, and Phase 3 sharing remain unchanged.

Phase 4 is complete after Phase 4.4: 4.0 owns registration policy/lifecycle
foundations, 4.1 exposes verified-email open registration, 4.2 hardens
verification resend/recovery, 4.3 provides fully first-party adaptive
anti-automation, and 4.4 provides aggregate administrator operations visibility.
No third-party CAPTCHA, reputation, monitoring, analytics,
browser-fingerprinting, Composer/npm security package, Redis/Memcached, queue,
daemon, or Phase 5 authentication mechanism is introduced.

### Cooperative galleries foundations

`app/services/cooperative_galleries.php` is a dormant domain entry point with
`validation.php`, `credentials.php`, `proposals.php`, `storage.php` and
`sources.php` parts in
`app/services/cooperative_galleries/`. Only the entry point is registered in the
service loader. Its model owns isolated peer credentials and optimistic
aggregate
persistence. No routes, probes or network activity occur on include. See
[the integration contract](docs/COOPERATIVE_GALLERIES.md) for authenticated
adapter
requirements, unanimous group approval and generation-bound friendship evidence.

The separate `cooperative_pairing.php` service now supplies opt-in bilateral
friendship
orchestration. Its model serializes peer/lifecycle transitions, its controller
owns
Admin/CSRF and bounded peer HTTP boundaries, and `outbound_http.php` owns pinned
public
HTTPS JSON transport plus shared favicon DNS validation. Capability
`cooperative_galleries`
is OFF by default and preserves state on disable. Network operations never run
inside
local transactions; encrypted recovery state supports retries, immediate local
revocation
and fresh pairing with monotonic generations. Album-group transport and UI
remain separate.

Initial album proposal exchange is owned by `cooperative_proposals.php` and its
sibling
parts, loaded after bilateral pairing. Its HTTP controller owns Admin/CSRF and
bearer
boundaries, while `cooperative_galleries.php` retains immutable proposal and
persistence
primitives. Stored JSON exchange state contains local decisions and direct
observations;
no received group snapshot or forwarded vote becomes authority. Separate
nonce-bound
verification rounds can activate initial membership locally with a 120-second
lease
measured from collection start. Every metadata authorization rechecks the
source,
local credential generations and exact revision. Membership expansion, media
transport
and UI orchestration remain separate. See `docs/COOPERATIVE_GALLERIES.md` for
renewal,
partial activation and bounded remote-revocation semantics.

Cooperative verification maintenance selects a single CAS-protected operation
per Admin
`advance` action. The active-only `scripts/cooperative_renew.php` CLI runs a
finite pass
for one explicit group, skips fresh leases, renews in the final minute, resumes
durable
rounds and stops on unavailable consent or transport. A scheduler must invoke it
on each
participating installation; browser visits never silently approve membership.

The cooperative proposal review is a separate capability-owned Admin HTML route
using
`admin_cooperative_proposals.php` controller/view and the domain `review.php`
part. It
reuses cooperative form delegation and the shared mutation coordinator; API-only
callers
retain JSON responses. The review is read-only until an explicit action and
separates
local consent, historical observations, membership and current authorization.

The metadata-only cooperative composer uses non-authorizing `pga1.` album
references.
`composition.php` validates bounded locator input and direct friendships, then
delegates
source preparation and immutable proposal creation to the existing owners. The
Admin
picker and form projections remain read-only until explicit POST; reference
creation and
proposal creation never imply consent, network delivery or public export.

Cooperative album metadata has a separate POST-only, system-bearer HTTP boundary
in
`controllers/cooperative_metadata.php`. The domain `metadata.php` part reuses
exact grant,
lease and anonymous public-source checks and projects only an opaque album ID
and bounded
title. It never serializes raw rows, returns media addresses, renews authority
or performs
outbound requests. Responses remain private/no-store through the shared JSON
adapter.

The public cooperative content layer uses source-issued encrypted derivative
capabilities with per-request source/image policy checks. Its controller and
view
own the shared page and no-JavaScript pagination; source fetching has a fixed
paired
origin. On-demand maintenance advances at most one verification operation.
Expansion
creates a new unanimous successor group; no approval is reused. The
configured_mail.php
service owns existing Account SMTP/PHP-mail delivery; admin_auth.php helpers
retain
compatibility wrappers. See docs/COOPERATIVE_GALLERIES.md for current behavior.

Verification reserves a nonce-bound operation in the persisted aggregate before
network
work. A worker failure leaves a finite ownership deadline and retry cooldown;
stale
replies cannot replace concurrent consent or a newer operation. Public remote
catalogs
have a separate group-wide admission reservation with one-second spacing after
success
and thirty-second backoff after failure. Neither mechanism extends the security
lease.
Cooperative media strips JPEG application/comment segments and WebP EXIF/XMP/ICC
chunks
from bounded existing derivatives before output, without generating files on
GET.

New photographs use thumbnail filenames containing a full SHA-256 digest of the
normalized source path including its extension. Existing photographs retain
their
stored derivatives and metadata versions. A per-image naming marker separates
these
schemes; legacy reads require verified unique ownership of the stem in the
gallery,
including private and NSFW siblings. An ambiguous historical derivative is
refused
without requiring whole-gallery regeneration or scheduling automatic
replacement.
Ownership observes bounded collision candidates through the gallery/filename and
relative-path indexes; page preloading batches selected sources instead of
loading
every photograph in the gallery. Copies and clones preserve existing derivative
bytes under the new destination names without decoding or re-encoding
photographs.
Explicit deletion or rename invalidates confirmed shared cache files before
changing
source ownership, so removal of a private sibling cannot authorize its old
pixels for
a remaining public image. Unknown membership blocks that mutation. Cooperative
reads
also verify the bounded source fingerprint after authority checks before
returning bytes.
Explicit deletion or rename invalidates confirmed shared cache files before
changing
source ownership, so removal of a private sibling cannot authorize its old
pixels for
a remaining public image. Unknown membership blocks that mutation. Cooperative
reads
also verify the bounded source fingerprint after authority checks before
returning bytes.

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
