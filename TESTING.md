# Testing Guide

Start with the [agent execution rule](#agent-execution-rule) for pre-integration
source feedback, focused tests and fixture setup.

## WinApp verification priorities

Apply the binding [Qt-only support policy](docs/WINAPP_GUI_BACKENDS.md#development-and-support-policy).
Qt/PySide6 is the sole supported desktop GUI. Run shared domain cases at their
owning layer and exercise affected native Qt entry points for the user goal,
intervention count, failure and recovery, preserved context and outcome.
Remove discovered Tk tests, adapters, fixtures, benchmarks and selectors in
the same change; preserve necessary behavioral assertions under Qt or shared
owners. Do not retain, restore or require a Tk fallback or backend switch.
Keep exact retired-test manifests, predecessor upgrade evidence and negative
checks. Historical dual-toolkit test descriptions and old suite names later
in this guide record earlier releases; they are not current execution
instructions.

Use the central audit in the agent workspace and hosted CI. Distinguish portable
core coverage from native Qt results, and do not treat dependency skips, missing
reports or historical success as qualification of a current native change.
Record exact candidate SHA, platform limits, and retained profile/queue
authority. Verify clean installation and in-place upgrades when affected.

Command Help uses `test_help_search.py` for offline ranking, current metadata,
context, shortcuts and locales. `test_command_help_gui.py` exercises real Qt
menus, navigation-only selection and search dismissal. Acquire native focus
before keystrokes and verify focus restoration. The Qt hover fixture delivers
pointer motion through the window handle. Use the **WinApp diagnostics**
profiles and centrally registered native Qt tests for affected workflows.
Record display mode and native menu behavior.
[WinApp command help](docs/WINAPP_COMMAND_HELP.md).

The Qt Manage link regressions use native controls and blocked provider reads to
check the event-loop heartbeat, the captured issuer and scope, and the original
credential owner. Close and changed-authority cases assert zero browser or vault
effects before admission. The Disconnect and Forget cases also keep the exact
physical owner while Exit or Restart waits once for release.
The Admin approval fixtures hold the original mode read and the actual vault
publication independently. They verify responsive close before browser consent
and one atomic publication for the unchanged account and gallery.
The saved-link reapproval fixtures exercise its direct Photos action and the
startup prompt. They hold the credential provider and browser result in turn,
check that the page remains usable, and verify that Exit withdraws preflight
or waits for the admitted write. Only the original account, gallery and scope
can be selected after approval.
The first Photos connection fixture uses the ordinary Connect dialog, holds the
native vault, and exits before the provider returns. No authorization request
or browser handoff follows the late result.
The Qt capture fixture verifies the saved Flight preferences when
startup has no snapshot, including closure, first use, a temporary read
refusal and disappearance during retry. The shared Import
Resume fixture injects temporary native read refusals in the job state, target
binding and FIFO and checks the exact paused bytes and lease release on retry.
The running Import fixtures interrupt the shared worker immediately after the
dispatch marker or after the exact receipt write. They reopen the job and FIFO
from disk, require no replay of the confirmed head, and verify that the next
proven unsent source keeps its order and that a confirmed Cancel survives.
Native Qt recovery tests hold late startup reads and measure one automatic
handoff with the same page and selection. Exit during preparation withdraws
the handoff.
The linked recovery port proves the original local FIFO before restoring the
saved consent. A changed mode or an ambiguous first item admits no reconnect.
A source replaced after preparation must still fail actual worker admission
with the accepted job and FIFO unchanged.
The saved-report receipt case interrupts local sync after remote acknowledgement
and verifies one status-only retry. Oversized, malformed, duplicate-key and
conflicting sidecars are preserved before any remote request. A previously
acknowledged edition allows only its original receipt to be reconciled.
The Qt Import restart fixture also holds two consecutive losses of the same
pre-send inventory read. It checks the real retry journal, one live Import
worker, Settings and Photos heartbeats, and exact FIFO and dispatch counts.
The fixture uses controlled transport faults in GitHub Actions.

## Flight completion overlays and PDF titles

The existing central owners cover this batch. `test_watch_recovery_ui.py`
renders real in-window progress/recovery widgets on hosted Windows with synthetic
flight data: all four report rows visible at 390×560, desktop/narrow action bounds
and the successful three-second countdown at a monotonic-clock rounding boundary.
The Watcher-recovery workflow retains its PNGs without
using a live profile or gallery. Portable WinApp tests cover same-target linked
report transport, durable receipts, retained failures and presentation-only close.

The PDF service regression covers physical filename changes, unchanged original
bytes/provenance, stale-title and collision/traversal refusal, and rollback after
an injected index publication failure. OFP fixtures verify manifest-backed rename
and real HTTP download filenames; the gallery workflow verifies actual OFP disk
names in Smart PDF summaries. The delegated-report controller fixture checks
same-gallery receipts, foreign inputs and revocation inside the gallery lock.
The Admin Gallery Music browser owner also exercises the actual PDF view/module
under production CSS: pencil/prefill, Enter+blur deduplication, Escape, blur save
and refused/lost replies, plus a usable full-row rename input on narrow screens.
Its evidence includes `pdf-title-desktop.png` and
`pdf-title-mobile.png`. Installed-client delivery, deployed-server attachment
and real-flight acceptance remain separate checks.

## Administrator release email

`admin_release_email_test.php` uses an in-memory SQLite account table and captured
mail/socket boundaries. It exercises real administrator-only recipient queries,
all four localized templates, background-language persistence, default PHP mail
without an application sender, explicit SMTP, opt-out, schema absence/uncertainty,
same-version/downgrade suppression, injection refusal and independent password
recovery. It sends no external email.
The existing `admin_features_browser_test.mjs` covers the Account switch with
production styles, scoped autosave, canonical persisted/refused values, uncertain
response locking, keyboard focus and narrow targets. It retains desktop/narrow
captures in `cache/test-audit/admin-release-email/` through the existing required
Chromium artifact. Actual host mail configuration, inbox receipt and a live
installed-version update remain deployment acceptance, separate from these tests.
The render fixture uses the layout controller's complete production stylesheet
list. Existing real-route probes retain strict anonymous dashboard response and
memory checks; dashboard authentication runs before its presentation load.

## Gallery consistency

`gallery_consistency_test.php` loads the real report/repair planners and path
policy against disposable filesystem data and model adapters. It covers missing
originals, absent metadata, variant completeness, unavailable content decoding,
exclusive-ownership refusal, byte/mtime preservation, selected-task deduplication,
disk-authoritative titles and stale-report refusal.
The same fixture checks identical-locale dictionary reuse and translated
overrides with retained default keys at the shared layout owner.

The existing disposable `gallery_workflow_integration_test.php` exercises the
authenticated consistency route, CSRF, a complete dry report and JSON export,
selected repairs, canonical title reconciliation, original/valid-thumbnail
preservation and duplicate receipt rejection. Its final import vector starts
with a conflicting sidecar title and a noncanonical physical folder, then checks
the actual canonical directory, catalog and sidecar after import.
The same HTTP journey downloads a ticket-scoped original ZIP despite a forged
client selection, publishes only requested variants, replays a cached upload
receipt and confirms the repair separately. Extra invalid unrequested variants
cannot replace valid files. The unit fixture covers source leases, forced
decoder repairs and acknowledgement requirements. The Node fixture
`gallery_consistency_browser_test.mjs` exercises production reconciliation and
worker pair selection, including lost replies, partial output and visible
failure without PHP fallback.
Sequential-subset coverage reuses one HTTP report to repair a child and then its
parent, confirms row removal and current proposals, preserves receipt history,
and rejects delayed earlier-batch admission. Unit vectors retain manual and
failed findings and adopt older completed checkpoints without photo reads. The
production Node receipt renderer covers re-enabled controls, cleared completed
selection, selection retained across pages and the empty remaining-list state.
The runtime-plan fixture also excludes updater workers from the public gallery
closure while requiring them in explicit Admin/background owners. The metadata
budget fixture uses the real shared error reducer and verifies redaction and
stable references without loading any worker. Disposable local memory captures
diagnose the observed hosted regression; hosted exact-SHA limits remain binding.

Manual appearance coverage uses desktop and narrow Codex browser views: compact
affected rows, long names/paths, native selection, pagination, help anchoring,
Escape/outside dismissal and real phase/count progress. A source check does not
establish appearance or live installation health. Large RAW files, all image
codecs, external filesystem races and real device accessibility remain separate
coverage; unavailable evidence must stay visible in reports.

## Visitor progress and notification bell

`gallery_visit_migration_upgrade_test.php` preloads an old gallery model,
replaces
its file in an owned application copy and executes the actual migration
callback.
The negative control must reproduce undefined function reference `F05D71A153A2`.
Populated physical, Smart, PDF and music branches must then seed through the
explicit PDO without using the poisoned runtime adapter. A previous seed symbol
also remains loaded without collisions. Replay, dirty attachment deferral and
SQL-error rollback stay covered. Source owners use in-memory SQLite with only
INSERT IGNORE spelling and CONCAT adapted; database owners execute the unchanged
SQL against private disposable MySQL/MariaDB databases. The existing FULL PHP
discovery includes this test without a parallel workflow registry.

`gallery_visit_progress_test.mjs` exercises the production browser policy:
first-observation/visit separation, physical/Smart identity separation, deep
bottom-up completion, independent New states, new child/root discovery,
parent/child acknowledgement, explicit read-all, source moves, NSFW grants,
corrupt records and concurrent reset epochs. Branch undo covers descendants,
shared Smart identity, source/unrelated-node isolation, retained New baselines,
stale writers in both merge directions and later genuine reopening.
Independent bulk vectors assert that notification acknowledgement never sets
visit flags or lowers newer watermarks, while the visit toggle preserves New
baselines and unrelated history, prioritizes completion and only reverses a
fully completed graph. Missing evidence and an empty real graph remain covered.
It does not use image snapshots.
The music catalog's disposable database fixture also verifies that committed
catalog edits notify dirty physical sources outside their transaction. Thin
gallery writer wrappers retain their existing delegation and lifetime tests.
Snapshot notifications retain their source after clearing a dirty marker;
cosmetic title edits do not invent changed sources.
`gallery_visit_content_model_test.php` exercises real isolated SQLite SQL for
identity retention, scoped updates, unrelated-source preservation, Smart source
moves, deletion-only publication and concurrent-generation refusal. Music
source selection covers direct tracks, live album consumers, explicit snapshots,
pending recovery, absent repository links and an overflow sentinel.
`gallery_visit_controller_test.php` runs the production payload controller and
request-mount resolver together: root/public front controllers share history,
distinct mounts remain isolated, and Admin identity suppresses the payload even
with anonymous preview requested.

`gallery_visit_progress_browser_test.mjs` uses real bell markup and production
CSS/JavaScript in disposable Chromium at desktop/narrow viewports. It retains
the Theme foreground stacking selector that previously overrode fixed panel
geometry. Assertions cover icon-only title statuses, simultaneous New, bounded
translucent positioning, nonmodal page access, 44px narrow actions, in-place
notification acknowledgement, clickable inline branch undo, outside/Escape
dismissal, focus return, both bulk visit directions and installation isolation.
Unavailable evidence omits warnings, empty claims and the notification action;
an empty overview also omits its heading and updates the dialog's accessible
name. Visits stay usable and blocked storage affects only the subordinate
lifetime note. Short lists must have no scrollbar; long synthetic lists must
reach the actual viewport bound before
scrolling, with bulk actions retained. Desktop, narrow and short CSS viewports
exercise these independent-of-count bounds. The central registry owns these
regressions.

Manual acceptance also includes anonymous versus actual Admin identity,
password/NSFW denial, direct unlisted navigation, hidden/prerender activation,
real cross-tab changes, blocked/quota-exceeded storage, two installations on
one origin, both thumbnail renderers, language labels and physical
touch/assistive
technology. Source BASIC alone does not execute these browser/database
contracts.

## Cron Overview and visitor scheduler coverage

`request_scheduler_test.php` owns visitor/media/status exclusions, fair bounded
selection, unknown evidence, missing storage, exclusive admission, ticket replay
and host-token read/rotate/revoke behavior. `admin_cron_browser_test.mjs` uses
production markup/styles/module in disposable Chromium for numeric sort,
compact desktop rows, 44 px mobile targets, contained table scrolling,
late Admin theme overrides, in-place polling, focus retention, stale bodies, a
single
in-flight read, hidden/unmounted pause, backoff and explicit manual submission.
It also covers inline Play, icon geometry and operator pause/resume while a
stale JSON body is pending, including a hidden/visible round trip. The PHP
fixture verifies independent hosting throttles and future-duration formatting.
Pause, hide and teardown cancel both the passive request and its owned read
deadline even when an already-received JSON body has not resolved. The single
in-flight promise remains authoritative until it settles.
An immediate reconciliation consumes any older sequential poll timer. Manual
completion cannot schedule another timer while a newer read is in flight;
the outage scenario verifies both sides of this completion-order boundary.
Absent-deadline cases distinguish disabled work, completed one-shot work,
empty updater cleanup and genuinely unknown evidence. Browser reads retain
existing task-settings anchors when patching names in place.
Existing cache-transport, media-session, updater-latency and HTTP-boundary
fixtures require the central registration seam instead of direct updater work.
Their source assertions retain fully qualified callable identities and the
strict media/transport guards. Archive coverage requires one scheduler hook
and delegation to the existing bounded archive owner; its legacy Admin-only
adapter remains covered separately. Private telemetry transport retains the
ordinary scheduled owner, while explicit force uses its timing override.
The integrated publication regression still owns same-response publication.
The real route include matrix retains its existing ceilings: only the small
visitor trigger loads before rendering, with planner/observation dependencies
deferred until successful shutdown or explicit authenticated status/actions.

These fixtures run under the central hosted audit. BASIC is source-only;
authorized FULL must execute runtime/database/browser coverage on the exact
prepared SHA. Real shared-hosting with no external cron, optional hosting calls,
subdirectory/non-rewrite routes and a no-JavaScript Play POST remain explicit
live-installation smoke coverage. Inspect actual row heights, keyboard focus,
mobile touch targets and dark/light Theme colors.

The authorized `localhost/Galerie` browser smoke on 2026-10-23 observed
33 px desktop rows, 28 px desktop Play, 44 by 44 px mobile Play at a 390 px
viewport, contained table scrolling, both directions of timestamp sorting
with unknown times last, live owner-state changes, keyboard help/Escape,
and one manual updater-cache admission completing without page navigation.
The follow-up smoke verified the preview pause freezes values and resumes
immediately, inline Play, absolute/relative deadlines, factual absent-deadline
labels and existing owner links. A generated local hosting URL had the correct
installation path and 64-hex token; its first call returned a due-only result
and its immediate repeat returned `throttled`. These calls do not qualify
no-JavaScript submission, real shared hosting or the complete hosted suites.


## Scheduled gallery publication

The owner-authorized localhost regression on Testovací A321 starts from
`unpublished + unlisted`, saves a genuinely future UTC deadline through the
existing editor owner and confirms the anonymous parent page omits the card.
The first real HTTP visit at the deadline must observe `public + listed`, a
consumed deadline and the visible card in that same response. Compare password,
token, NSFW and parent fields, then restore `unpublished + unlisted` with no
deadline so the owner can repeat the test independently. This specific local
regression passed; it is separate from disposable hosted FULL qualification.

Access layout keeps visibility status within its field and the scheduling
timezone/UTC preview below the date. Production styles were checked at desktop
width (all four inputs share the same top edge) and in a real 390px iframe
viewport (single-column controls, no horizontal overflow). Help remains a plain
glyph and native checkbox semantics remain under the compact switch styling.

`gallery_publication_local_time_test.mjs` executes the production picker
conversion functions under Prague summer/winter time, UTC, New York and a
fractional-hour offset. It covers the reported local 12:05 -> UTC 10:05 case,
invalid dates, cancellation, nonexistent spring hours and repeated autumn hours.
Browser acceptance also checks injected panel controls, UTC transport preview
and preservation of an unchanged stored second-occurrence autumn instant.

`gallery_publication_test.php` exercises the real SQL model against disposable
SQLite storage and controlled schema observations. It covers inclusive UTC
boundaries, invalid/past/new versus unchanged deadlines, DST-independent UTC
input, missing/unknown schema and index refusal, bounded GET/HEAD admission,
the empty fast path, stale rescheduling/cancellation and idempotent consumption.

The existing serial `gallery_edit_concurrency_mysql_test.php` owns real
editor/HTTP coverage in the disposable workflow database. Its publication
scenarios cover anonymous crawler GET and visitor HEAD, same-response public
listing, private and unpublished behavior before the deadline, held writer-lock
deferral, sidecar publication, revision changes, password/NSFW/token/listing
preservation, restored public listing, unchanged unrelated unlisted saves,
schedule validation before
filesystem effects, rescheduling, cancellation, manual publication, restricted
PDF children and deleted rows. It is discovered by the existing central FULL
registry; ordinary feature BASIC does not execute these runtime scenarios.

The writer inventory also covers classic image upload's optional authorization
and post-store callbacks. Its source fixture checks authorization after lease
acquisition and before the owned write, refusal without a write, callback
ordering and lease release on callback failures. The MySQL contention fixture
uses inert null callbacks while checking that all writers refuse a busy lease.

The HTTP fixture uses the supported `gallery_path` request vocabulary and
reads the actual parent gallery where the new child card belongs. Direct-link
status, persisted unpublished state and the pending timestamp are checked
separately. The visibility-eye contract preserves explicit listing changes and
unchanged unlisted saves; the model revision inventory includes the atomic
publication consumer. Hosting qualification also retains all existing relative
route-include budgets while reusing the gallery model/access owners.
Password and NSFW gates deliberately return HTTP 200: the fixture asserts the
actual age-confirmation form, submits its existing CSRF-protected action, then
asserts the password prompt. Both responses must omit protected descriptions;
the actual parent listing also verifies that the specific password-gated card
retains its lock presentation without the protected description or media. The
test removes its verified, test-owned scheduled row and sidecar after success
or failure so later serial fixtures do not inherit that card. It retains the
fixture's permanent lock inodes until the launcher stops the server and removes
the disposable root. Private pre-deadline access separately remains HTTP 404.

Manual qualification still includes the injected Admin side-panel form on
desktop/mobile, keyboard/touch datetime input, rescheduling/cancellation with
in-place completion and a real anonymous visit after the deadline. No local
installation, browser or runtime qualification follows from BASIC alone.

The localhost Server error diagnosis reproduced an undefined
`gallery_publication_request()` at the maintenance hook with the stale plan.
After registering its injected loader and regenerating the canonical plan,
actual anonymous Home and Admin login requests returned HTTP 200 instead of
500. The focused portable publication regression also passed. This confirms
that specific startup repair; it does not qualify authenticated scheduling,
schema migration, the complete HTTP fixture or deployment-wide behavior.

## Public search and root creation toolbar

`public_home_creation_browser_test.mjs` loads production public styles and the
existing root-creation drawer coordinator. Its toolbar fixture requires the
approved 32 px desktop search/create height, equal adjacent heights, no height
jump when the search clear action becomes visible, containment at a 320 px
toolbar width, and stable creation controls when search is disabled. It also
retains the existing canonical creation/mutation checks. Hosted required
Chromium owns this regression; mobile search controls retain at least 44 px
interaction targets under the public design contract.

The production Home journey in `public_theme_width_composition_browser_test.mjs`
also controls progressive search responses to cover automatic top selection,
immediate invalidation before debounce, a higher-ranked late result, keyboard
and pointer selection, stable manual selection across reordering, unique ARIA
option IDs, and Enter activation. Search remains focused in the combobox.
Manual review: type a changing query, use Up/Down and Enter, dismiss with Escape
or an outside click, and inspect compact rows in light/dark themes and at
320/390 px widths. Verify that IME confirmation never opens a suggestion.

## Central music and live gallery playlists

`music_repository_database_test.php` uses owned disposable SQL rows and tracked
filesystem identities to cover new central uploads, unchanged v1 playback,
two-source migration within one gallery, verified-copy refusal and interrupted
cleanup replay. It exercises live album membership/order against unchanged
gallery selection JSON, direct assignment independence, optimistic conflicts,
gallery deletion retention and per-gallery permissions. Its real attachment
usage tables verify digest-unique PDF/music branch counts, hidden descendants,
known-zero versus unknown/dirty snapshots, stale compare-and-swap refusal,
insert-only empty-seed races, and safe omission for missing/unknown schemas.
Cleanup must remove only fixture-owned asset identities; it never sweeps the
shared `data/music/` folder.

Its direct album-upload cases cover an original without gallery assignment,
renamed identical bytes in two albums, repeated membership, stale revision
refusal and retention after the last membership is removed. The global manager
browser fixture covers multiple original File objects sent serially, fresh
revision propagation, repeated-submit exclusion, acknowledged-file feedback,
retained album tab/URL and a lost later response with no automatic replay.
Live localhost acceptance uses only the web controls and never activates Play;
codec playback, mobile devices and hosting-specific transfer limits require
separate coverage.

`admin_gallery_music_browser_test.mjs` renders the real Media/music view and
uses production styles and mutation handlers on desktop and narrow screens.
It covers scoped nested tabs, direct/live source groups, chooser replacement
with readable titles and nonzero action icons under the production CSS cascade,
without rebasing unrelated revision tokens, canonical completion and retained
panel/URL state. Controlled audio/transport adapters do not qualify real codecs.
Its Media import cases render the production pull form, verify separate source
URL/key copy controls and omitted disabled-capability markup, then exercise
manifest/status/package/completion through the real delegated migration owner.
They cover scoped POST credentials/CSRF, a refused manifest, canonical mutation
handoff, retained panel/URL, recursive scope OFF and a dynamically replaced
import form. Desktop/narrow tab geometry includes Import. The transport adapter
does not qualify a real two-installation transfer: manually check equal-version
source/target, imported originals and thumbnail checksums, interrupted resume
and temporary-key revocation before production use. Native no-script output
explains that this staged transfer requires JavaScript.
It also covers lazy album rows, preview without assignment, the shared-header
preference, serial bulk writes with fresh CAS tokens, already-present skipping
and exactly one outer editor after replacement. The repository database fixture
checks read-only preview and direct-source chooser availability.
The service fixture also exercises the production Admin-log writer with a
capturing persistence adapter: response/log reference agreement, safe wrapped
PDO diagnostics, persisted-write status and the PHP-log fallback. The repository
database fixture distinguishes withheld dirty sources from missing originals
and verifies that both refusals preserve the authoritative source playlist.
The global manager fixture also covers repository-only file details, promoted
origin deduplication and direct/live gallery location links.
The repository fixture also reproduces removing a v1 track before migration:
failed preservation keeps the file/index, successful removal retains the same
song and verified central bytes, and subsequent re-add/remove remains usable.
Its orphan cleanup cases cover dependent album metadata, a lowered batch bound,
dirty/active local references and a registered asset with temporarily missing
bytes. The maintenance fixture covers multiple cleanup batches without replaying
the completed migration. These fixtures do not establish live Mac recovery of
bytes already deleted by the former removal path.

The isolated Images controller fixture loads the actual catalog response owner,
and the public media HTTP fixture loads Core request normalization before the
shared audio streamer. Synthetic music cards carry the same outer editor marker
as the production view. The orphan scenario seeds the installed track-instance
columns rather than assuming song timestamps also exist on instances.

The Maintenance Center contract keeps music relocation opt-in, delegates one
source slice per step and preserves the last successful checkpoint on refusal.
Attachment accounting proves that two references still count one central
original. Hosted FULL owns all executions. Real hosting migration throughput,
large-library timing, device codecs and installation-specific backup recovery
remain manual acceptance; localhost debugging does not qualify deployment.

## Global Music Manager

Administrator playback is covered through the production exclusive player and
silent Audio adapters. `gallery_music_browser_test.mjs` verifies pause/resume
without source reset, active seek while paused, finite metadata, all three
repeat modes, mode changes during Pause, explicit Next while repeating one,
local repeat-one at a page boundary, repeat OFF at the album end,
whole-album page boundaries, Previous wrap, pinned-revision refusal and a late
page response after Stop. `admin_music_browser_test.mjs` drives the real rendered
row actions and toolbar, source identity, Mute before activation, timeline input,
Previous/Next/Stop and unchanged catalog selection under production CSS.
It also verifies the repeat cycle's localized names, distinct visible icons,
pressed states and actual active/inactive backgrounds, without native sound.
Paged browser phases await their terminal source/error state after native JSON
body decoding. Responsive row assertions retain all three membership actions,
check the separate Play/drag controls and reserve readable title space; narrow
screens move the membership forms to a second row.
Album rows reuse the song title and tag editors and their mutation pipeline.
The controller also loads tags for members outside the displayed catalog page.
The render adapter resolves key-only icon names from the real English catalog;
unknown labels remain empty and fail the retained accessibility assertions.
`admin_music_gallery_url_test.php` retains canonical URL cases and checks that
unauthenticated, anonymous-preview, minor, disabled-capability and wrong-method
requests cannot reach original lookup; absent GET/HEAD previews remain opaque.
The public HTTP fixture now loads the real shared response owner and retains
its existing HEAD/range/If-Range assertions. Repository database coverage adds
one song beyond the existing page bound and refuses a stale continuation.
Live localhost QA must mute before any Play, retain the visible pressed Mute
state and avoid unmuting during playback. Adapter results do not qualify audible
codec output or physical devices.

`music_catalog_database_test.php` uses the serial, owned disposable database
fixture to exercise stable gallery/track identities, a real index bridge across
three playlist sources, revision conflicts, song merging and splitting, nested
album membership, typed-tag isolation and whole-result sorting before
pagination. Public image paths exclude music and
PDF tag names, slugs and descriptions. Hero usage counts promote PHP warnings to
failures and count image-category assignments only; cached single and plural
tag reads must refuse results when schema inspection becomes unknown. Trash
restore verifies local track-to-song remapping after gallery IDs change.
Migration assertions retain existing tag IDs and slugs. Cleanup restores
fixture settings and removes only records created by this test.

`music_catalog_title_policy_test.php` calls the production title and settings
owners with isolated SQLite storage. It covers the default-off extension
preference, recognized extensions, meaningful indexed titles, exact custom
Unicode titles and unknown extensions. `gallery_music_service_test.php` also
requires SQLite for its production schema observer's confirmed legacy path.
The central requirements registry marks missing SQLite as blocked coverage.

`admin_music_browser_test.mjs` renders the production manager view and runs its
production browser module at desktop and narrow mobile widths. It covers
live-search response races, native title-summary editing with independent merge
selection, title popover shortcuts, retained Songs/Albums tabs and return state,
disclosures, visible tag actions, focus, composite split identities, album
controls and pointer drag reorder through the existing mutation coordinator,
including busy, stale, click, no-op, and native-fallback duplicate-write guards;
the merge overlay's top-layer behavior and last-row visibility; and the shared
mutation completion protocol. Gallery usage links must resolve through the
canonical public URL with the current locale and configured rewrite style, and
an absent gallery must remain unlinked. Floating row disclosures must close on
outside click, repeated activation of the same trigger, Escape, and opening a
different row disclosure; interactions within the open disclosure must leave
it open.
The survivor chooser contains only checked songs, preserves a chosen survivor
only while it remains selected, and disables merging with fewer than two
selected songs or a busy/stale editor.
Refused writes preserve input; an unconfirmed fragment refresh locks further
writes. These fixtures do not qualify a deployed database migration, real
library reconciliation throughput, or live backup/Trash recovery. Review those
against representative hosting data separately.

`admin_music_gallery_url_test.php` exercises the canonical public URL owner in
clean and query modes together with the Music Manager language decoration.
`admin_dashboard_workspace_browser_test.mjs` exercises shared bulk-list Shift
selection through the production module: exact form/list ownership, forward and
reverse ranges using the clicked checkbox state, visible/enabled row exclusions,
filter controls and detached-anchor reset after result replacement. The range is
limited to the current rendered results page; paging or live filtering starts a
new range context.

`database_maintenance_test.php` checks indexed identifier membership against the
legacy case-insensitive PCRE word-boundary contract, including underscores,
numeric words, punctuation and non-ASCII names. It feeds the actual per-source
accumulator production PHP, test PHP and complete SQL text; lexical comments,
separate SQL literals and test-only references must never become production SQL
column evidence. Observer assertions cover real migration read counts/bytes,
SQL-literal/reference call counts, bounded metrics and analysis without extra
I/O.
Local before/after inspection reports also retained an identical complete
reference
map across 1,129 installed sources; hosted FULL remains the regression
authority.

Attachment accounting coverage lives in `admin_storage_statistics_test.php`
and `gallery_attachment_storage_database_test.php`. The former runs a second
refresh with every attachment directory temporarily offline and verifies that
durable PDF/music totals remain available. It retains the original missing-file,
symlink and corrupt-index import checks. The database fixture uses the actual
SQL model inside a rolled-back disposable transaction to verify insert-if-absent
import, additive PDF/OFP totals, last-track deletion and targeted invalidation.
The central database workflow requires it on each supported engine; source BASIC
alone does not execute these runtime/database regressions.
The database fixture belongs to FULL rather than the bounded quick feedback
subset. The CI selector fixture retains exact required lists for both browser
modes. Runtime route probes guard against loading refresh diagnostics merely to
render a cached Admin dashboard. The existing storage Model owns ledger SQL too,
so durable attachment accounting introduces no separate model include.

`gallery_count_badge_modes_test.php` exercises actual Admin/public controller
batching for PDF/music gallery-card counts. It covers known zeros and verifies
that hidden galleries, disabled `includeCounts` requests and password-protected
galleries do not trigger count reads.
The same fixture renders the opened-gallery hero and checks independent
nonzero PDF/music counts before the photo badge, disabled-count suppression,
and the unchanged photo badge when media counts are unavailable. The existing
gallery-tag browser fixture also checks compact card spacing and horizontal hero
placement with production styles on a narrow viewport.

`admin_storage_refresh_test.php` additionally captures lifecycle diagnostics to
verify stable non-authorizing run correlation, resume counts, per-phase request
counts, exception-path timing, terminal replay deduplication, safe field
selection
and optional log failure. It exercises passive behavior, callback
result/exception
preservation, read-byte counters and the observer's bounded metric cardinality.
The real-file storage fixture checks index/OFP read counts during first import
and zero instrumented attachment filesystem calls during a repeat database read.
No diagnostic check adds production file reads or a parallel audit registry.

The attachment database fixture also calls the real photo-keyset Model with both
native and emulated PDO prepares, checking a bounded first row and true
exhaustion.
The storage-job fixture injects source-query failure, batch-query failure and a
premature empty batch; each must refuse completion and retain the last
successful
snapshot. Native integer bindings preserve LIMIT semantics on supported engines.
The same job fixture verifies 40,000 ordinary photos finish in the initial
request
with zero derivative batch queries or instrumented filesystem calls when
thumbnail
metadata exists. A mixed collection retains one bounded DNG-only batch and
checks
real display-master bytes; missing thumbnail metadata retains the full-image
path.
An injected thumbnail aggregate failure must preserve the last successful
snapshot.
The real-engine fixture checks DNG-only integer-bound keysets in both PDO modes,
mixed-case extensions and relative-path precedence over a misleading filename.

`telemetry_visitor_http_test.php` runs a real single-worker disposable PHP
server
and the production registration/socket/controller flow. It proves
public-triggered
worker arrival, private token transport, five-minute fanout suppression,
later-visit
continuation, excluded methods/routes/preview/errors, opt-out and strict central
ownership without real telemetry deletion. Existing recovery/database
regressions
remain the authoritative evidence for retention and archival behavior. Real
hosting
loopback/TLS availability and production traffic cadence require deployment
observation.
The media-count extension covers eligible public GET kickoff, receipt-based
repeat suppression, excluded requests, media-only isolation, and the strict
authenticated ticket branch through media-service adapters; it does not use a
real database worker.


Telemetry recovery coverage also asserts round-robin visitation, per-table caps,
rotation after exhausted admission and fail-closed cursor reads. The
deterministic
fixture uses smaller batches to exercise the same production loop without
sleeps.

Telemetry storage regressions include independent SQL retention and strict
failed
reads (`telemetry_database_retention_test.php`), compaction cursor recovery in
`telemetry_maintenance_recovery_test.php`, and populated migration replay,
preserved
UNIQUE identity, normalized measurements, expired hourly source and transaction
rollback in `telemetry_storage_compaction_database_test.php`. The latter is a
required real-engine result in hosted database FULL owners; it uses private
temporary tables and validates the disposable fixture before connecting.
Production migration duration, physical storage savings and live Admin layout
remain separate deployment/manual observations.


WinApp 0.6.0 dispatch regressions cover pilot identity classification, invalid
provider responses, optional session snapshots, archived JSON/XML imports,
AIRAC-scoped ambiguous-fix retention and offline dateline map rendering.
Dispatch UI regressions also cover staged/current unloading, empty route/load
state, preservation of historical OFP/PDF bytes, blocked loading/finalization,
unlink failure and hiding a completed flight's route from the main control.
The renderer suite blocks public tile transport and exercises the real offline
fallback. Hosted central WinApp coverage owns execution. Manual acceptance must
also load a real SimBrief OFP, change the saved identity, verify session
isolation,
attach an archived OFP to a stopped flight and create new PDFs in all four
languages while preserving old revisions. Check online/offline maps,
attribution,
native compact-window layout and the live simulator separately.

Follow-up regressions cover missing PDF inspection dependencies without losing
saved documents, UTC-aware heading sorting, numeric counts, case-insensitive
names, session-specific SimBrief loaded status and owner-relative dialog
placement. Update-helper terminal tests distinguish verified/restarted success
from reboot-required and failed outcomes, and require the durable completion
marker before automatic dismissal. Source-environment diagnosis confirmed all
20 retained PDFs were readable after installing requirements into Python 3.14.4;
this is local recovery evidence, not hosted functional qualification.

Headless widget fixtures retain distinct constructor instances and model numeric
owner/child geometry. Watcher layout asserts the action row beneath the title
and Finish/SimBrief inside it; the offline update-notice fixture verifies owner
centering, its cached action and the absence of a modal grab together.

Print-map regressions require native pixel dimensions meeting 300 dpi at their
PDF placement, retained vector tracks and explicit density metadata. Dispatch
fixtures cover timed altitude/fuel, source kg/lb conversion,
simulator-rate-aware
takeoff alignment, declared gaps, unavailable anchors and older snapshots with
defaulted fields. Airborne-start fixtures also require ordered nearby positional
matches, explicit gap breaks and rejection of distant routes/unknown mass units.
GUI regressions require loaded OFP before worker admission without a
confirmation and four local editions from explicit Finish. Success hides the
exact operation's progress only after completion;
saving-key/errors/cancellation
stay visible. Partial-flight workflow coverage preserves incomplete evidence
through PDF generation/receipts before revocation, while a failed edition blocks
revocation and retains earlier receipts. Direct key management has a separate
admission check.
Linked Watcher regressions cover unchanged and changed source bytes, a
refused inventory check, a retained queue after restart and explicit local
closure without using or clearing the legacy key.
`winapp/tests/test_watch_queue.py`, `test_uploader_fifo.py` and
`test_upload_transport_recovery.py` extend that owner with durable order,
source generations, required fsync/readback, stale-writer refusal, explicit
Finish plus a newer final scan, typed transport completion and real local
single-consumer leases. Controlled traces require A,A,B,C after safe rejection,
zero B inventory/upload while A waits, independent durable B/C discovery during
a blocked A upload, and the synthetic 22-image outage interval. Refresh retains
backoff and unknown outcomes. Tests never use user screenshots or production.
The existing database fixture compares the historical shared 60/300 exhaustion
with two 45-image clients behind one IP, account/global ceilings, actual retry
delays, exact release times and weighted multipart originals at reset/refusal.
Update-helper regressions distinguish idle
restart from nonce-bound active continuation. Central discovery owns execution;
ordinary hosted BASIC validates source only. Installed Windows operation,
native notification behavior, compact layout and production hosting capacity
remain separate acceptance coverage.
Filename fixtures require flight-number leading zeroes and
ICAO tokens only for new reservations, preserving old paths and PDF bytes.
Focused layout diagnosis uses isolated, explicitly synthetic telemetry in all
four editions; it never modifies a real flight or qualifies live performance.
Review the first-page faded map, altitude/fuel overlays, both planning pages and
the final full-contrast map. The old coordinates-only OFP must be explicitly
reloaded/imported to exercise newly retained dispatch and navlog fields.

## Flight recording and report delivery

The SimConnect SDK refresh uses the unmodified native DLL from Microsoft's
MSFS 2024 SDK Core 1.7.3 archive. Focused binary inspection on 2026-10-23
confirmed ZIP CRC, MSI source mapping, 84,480 bytes, SHA256
`b10de7adf4c62e5f66c89dd6d01b64091bbbcec83411cfe191d6b85fbee61d15`,
PE32+/x64, required exports and the same complete 117-name export set as the
previous binary. No DLL was loaded or SDK installed. The central installer
fixture continues to validate the source binary and its embedded-copy hash;
BASIC does not execute that fixture. Real camera position, aircraft telemetry,
UTC synchronization and reconnects in both MSFS 2020 and 2024 remain manual
acceptance for the refreshed runtime.

Landscape formatting uses a frozen recorded flight in an ignored workspace
copy. Inspect every page in EN/CS/DE/SV for true 297 x 210 mm geometry, large
regular/bold glyphs, unclipped metric labels, chart axes, wind card and footer.
Check five pages for the supplied single-landing capture, including translated
notes and the two-page landing spread. The 2026-10-18 formatting batch used that
visual diagnosis and requested hosted BASIC. The maintainer reported successful
hosting PDF upload and repeat flight closure. Live native cadence remains a
separate acceptance check.

Current feedback acceptance adds creation time/page counts, version-first PDF
labels, compact phase/landing/configuration drawings and a true-heading wind
compass. Check 020/05 formatting, signed wind components, original
landing-window
frames before plot thinning and chart-only short/amber interpolation. Reloads,
pauses and long gaps must stay separate; fitted rates never use bridges. A
sparse historical touchdown must show its actual cadence and measured simulator
V/S separately from an unavailable fit, with partial rollout clearly marked.

On live MSFS, descend through 100 ft AGL, inspect final-approach/rollout mode,
retain every acquired frame at a 20 Hz target, and verify return to normal after
sustained on-ground taxi speed (15 kt for ten seconds), including a go-around
and unknown-speed case. An empty native dispatch queue ends its drain promptly.
This source/BASIC batch does not qualify actual native cadence. Upload diagnosis
on the reported host observed WEDOS HTML 401 without User-Agent and Gallery JSON
with the established client identification. Confirm real replacement-key upload
and gallery PDF visibility manually; no successful live upload is claimed from
that read-only invalid-key probe. Portable image/PDF CI also installs pypdf.

PDF/browser refinements cover readable flat filenames, private manifests,
restartable automatic/manual-folder migration and exact file selection across
versions. Fixtures retain bytes, IDs, receipts and original completion plans,
open selected files through the desktop owner, and keep missing-key Begin flight
available. Plot fixtures cover rounded altitude/fpm limits, decimal tick
precision, no duplicate units, missing-series breaks and private hash metadata.
Fuel tests separate measured mass from historical estimates and aircraft-aware
units. Landing analysis rejects false rejected-takeoff events during rollout.
Replay phases supply required V/S explicitly: fixed-altitude airborne and ground
rows use zero without relaxing the sample builder or lifecycle assertions.
Visual diagnosis uses the supplied closed flight in an ignored workspace copy,
without launching the GUI or touching live data; inspect all four languages for
clipping, axes, state cards and phase/configuration diagrams. Hosted BASIC/FULL
owns automated qualification. Windows tree expansion, Ctrl/Shift selection,
default PDF viewing, replacement-key upload, migration and live fuel mass remain
manual acceptance checks.

Recovery fixtures preserve confirmed Revoke through local retention and Retry,
but reject consent after cancellation or a credential change. Saved-PDF tests
catalog revision/language sets, confirm the exact server gallery, use
replacement
credentials without changing historical plans, persist partial receipts and
retry
the captured revision after catalog selection changes. Progress drops stale
edition rows. Retry avoids rendering, draining live workers or revoking.
Transport
fixtures retain HTTP/action/media-type context while redacting the key. Manual
Windows acceptance must check **Finish flight…** below Target gallery at narrow
widths, contextual local-completion confirmations and wrapped recovery buttons.
Offline abandonment regressions cover confirmed cancellation of active
producers, an already submitted revocation barrier, retained raw/PDF bytes and
receipts saved during shutdown, empty pending-flight lists, matching import
bindings, stale cleanup events, stop timeout and failed local key persistence.
The app adapter verifies the main Abandon action, event routing and persistence
before visible credential removal. These fixtures run in the hosted central
WinApp suite; ordinary feature BASIC does not execute them. Manual acceptance
must delete a disposable gallery/key, reproduce inventory HTTP 401, choose
**Abandon flight…**, retain local files, restart and save a new connection.
Repeat with no pending sessions and with active upload/recording workers.
After a local-only finish, test a replacement gallery key, select a saved
revision,
upload from the report browser and verify the actual gallery PDFs. Exercise a
lost response, wrong/stale target, unsupported capability and cancellation; an
ongoing different flight must continue. These live checks remain pending while
the maintainer forbids launching the local application.

Manual report regressions cover explicit Finish while automatic reports are
disabled, retained gallery credentials, and creation from stopped partial
sessions. Repeated local actions must use distinct numbered filenames and
preserve raw
bytes, old PDFs, completion plans and receipts. Assert no worker-drain,
capability,
upload or revoke call; reject active/empty sources, retain completed editions on
cancellation, and keep watcher status independent of local render completion.
Catalog fixtures retain historical-key sessions and corrupt-state error rows.
The compact instrument tests check IAS/feet/fpm conversion, missing readings,
pause/stop clearing and the three-second freshness boundary without Tk or native
connections. They do not establish visual fit or live sampling.

The WinApp support-report regressions cover allowlisted settings/runtime
snapshots (including finite interval floats while rejecting NaN/Infinity),
current diagnostic retention, bearer, JWT and quoted JSON credential redaction,
metadata secrets, URL credentials/query/fragment removal including percent-
encoded query values while retaining the useful URL path, local identity/path
and latitude/longitude/altitude filtering, absent and unreadable logs, bounded
64 KiB tail reading, and dropping a partial first line when the byte boundary
cuts through it. The report-size ceiling includes its visible truncation marker.

Additional deterministic WinApp cases exercise the actual `FlightUI.show_reports`
embedded Saved Reports footer mount and actions. Support-report privacy negatives
cover every component of bracketed, parenthesized and bare comma-separated
coordinates, including signed scientific notation, plus unfinished bracket and
parenthesis values at the end of the log tail; useful non-coordinate settings
remain visible. These hosted tests do not qualify installed menus or physical
native UI.
The new test module is discovered
by the existing WinApp test suite; source-only BASIC does not execute it.
test_application_shell.py covers actual menu navigation, guarded shortcut
suppression, and Copy/Save matching the displayed report snapshot.
test_ui_shell.py covers embedded prompt responses, panel stacking, focus/grab
restoration, and release of synchronous waits. Neither fixture proves that real
background workers continue during a modal prompt; keep that behavior in manual
acceptance.
The shell's header/close fixture also requires inherited `DialogSurface` and
`Button` components; the portable UI library guard continues to reject raw
toolkit controls throughout the shell and file picker. Capture progress keeps
the existing nonmodal overlay and its automatic-recovery coverage.

`test_localization.py` inventories literal gettext messages from the WinApp
runtime AST and compares them with each UTF-8 GNU catalog. Every entry must
compile, translate and preserve its formatting fields. The same suite uses
real Tk menus, selectors and embedded panels to exercise Settings at standard
and minimum widths, including every language choice and worker-count option,
and Watcher, AI and flight PDF preference controls in all four languages. It
also exercises the import options, Activity filters and Photos cache quotas.
The `ui-regression` profile of **WinApp diagnostics** requires a display for
these tests. Language profile fixtures verify deferred and refused restart,
reversion to the active language, and persistence independent of website and PDF
languages. The diagnostic fixtures verify the redacted Activity record, native
UTC status and stable connection output underneath the translated captions.

Use the `ui-regression` profile of **WinApp diagnostics** for runtime evidence
on report and shell changes. It runs the central `winapp-partitioned` suite
on Ubuntu 24.04 under Xvfb and Windows Server 2025, retaining exact-commit
artifacts. BASIC and integration qualification have their own hosted checks.
Manual Windows acceptance
must inspect
the report preview at normal and narrow widths, then exercise Refresh, Copy,
Save, missing/unreadable logs, and an oversized log. Review the artifact for
unexpected private data before sharing; redaction is not proof of complete
anonymization. Check every application panel and notice remains in the root,
the embedded file/folder picker at normal and narrow widths, including
background listing, navigation, filters, and cancellation. Check
F1/Ctrl+O/Ctrl+,/Ctrl+Shift+D dispatch as documented, active panels suppress
shortcuts, and owner revalidation is retained after synchronous waits.
Installed-source and packaged-app behavior remain separate acceptance checks.

For Windows acceptance after the flight, inspect the single-line IAS/ALT/V/S
strip at compact and resized widths, stopped/paused/disconnected states, and the
PDF shortcut. Exercise saved-flight selection, explicit Finish with automatic
reports off, local re-creation of a delivered and a stopped partial flight,
cancellation and log inspection. Verify previous PDFs/receipts survive, no extra
instance or SimConnect handle starts, and local generation leaves current
watching and credentials intact. Keep this manual check pending when instructed
to prepare source without launching the app.

The SimConnect flight fixture independently rejects the RPN-only
`E:ABSOLUTE TIME` name and invalid `G FORCE` units with asynchronous SDK
exception 7. Both simulator generations must record with `ABSOLUTE TIME` and
`GForce`; an optional rejection must leave core position available. Core errors
must identify the variable, units, send ID and SDK parameter index after
cleanup.
Recorder diagnostics must count flushed samples and distinguish paused capture.
Native failure fixtures retain hexadecimal HRESULTs and Windows names. Unknown
SDK codes must remain unknown with their original operation; a dependent request
failure cannot replace the first causal definition error.
These regressions cover the observed zero-sample recorder failure; successful
photo-camera acquisition alone does not establish usable flight telemetry.

The WinApp adapter regressions also cover watcher-owned automatic session
admission, an initially dormant recorder, live recording pause/resume without
stopping photo uploads, rejected switch changes during finalization, and invalid
report-language rollback. Configuration fixtures save through one store and
reload through a new store to preserve existing paths and local choices.
The primary Watcher/Import action fixtures cover localized Begin/Finish
game/flight wording for both saved-key states in all four interface languages.
Native presence fixtures cover simulator start/exit/restart, unavailable DLLs,
empty handles, handle cleanup and observer cancellation without telemetry
requests. SimConnect presence and watched-upload fixtures also verify that
absent MSFS skips DLL discovery/location without warnings; process fixtures
restrict admission to the two MSFS 2020/2024 executable names.
`test_game_presence.py` covers SimConnect priority, process-only MSFS,
context replacement on game exit, four-language phrases, original/Legendary
Mass Effect versus Andromeda, shared-name/multiple-game ambiguity, catalog
provenance counts and profile additions/malformed rows. Native adapter fixtures
retain exact limited-access masks, SID ownership, inaccessible-process rejection
and handle cleanup. The real current-process visibility check runs on Windows
and reports its platform skip elsewhere; it uses existing account privileges.
Live simulator/game detection, standard-account access on the target PC and
installed Windows layout remain manual acceptance coverage.
The same context fixtures exercise reversible SimBrief button/settings/status
visibility and game/flight Abandon control, confirmation, phase and completion
text in all four languages, preserving the saved-key admission and cancellation
behavior. SimBrief context changes hide controls without clearing a loaded plan.
Scrollable-page fixtures cover showing a scrollbar for overflow and reclaiming
its width when the whole page fits. During Windows visual acceptance, inspect
borderless contextual icons and readable tooltips, matching rounded-panel
corners, the flight settings sheet, compact and resized windows, keyboard focus,
and the hidden/visible scrollbar transition. These UI observations do not prove
live simulator sampling or an installed upgrade.

For gallery identity, connect to a deeply nested target in both Watcher and
Import. Confirm that the heading shows the leaf name, long leaf names wrap in
compact windows, and hover or keyboard focus reveals the root-to-leaf hierarchy
on separate indented lines. Verify Escape dismissal, connection changes and
reset to an unknown target. The full identity must remain available to flight
records and import history. Hosted BASIC checks syntax and declarations;
rendered layout and installed-Windows acceptance remain separate evidence.

The PHP flight-report service regression exercises gallery-token confinement,
separate report identity, checksum idempotency/conflicts, PDF MIME/size
rejection
and same-gallery status reconciliation. Missing or corrupt physical PDFs must
return no receipt, including same-size checksum corruption. A same-identity
retry after deletion must restore one visible,
physically verified report. A failure during the second read remains an error
rather than an acknowledged upload. The WinApp delivery fixture exercises
capability negotiation, status-before-upload deduplication, multipart field
contract, progress events and recovery after an ambiguous transport outcome.
These focused tests use controlled inputs/transports; they do not prove behavior
against a live Gallery installation.

The native Windows fixtures must separately drive both MSFS 2020 and MSFS 2024
provider identities through normalized analysis, selected-language PDF jobs,
delivery and shared Stop/Revoke progress/recovery. Verify that standalone Stop
ends only the watcher, owned UTC synchronization and flight recorder while
unrelated AI, manual-import and preflight workers remain active; confirmed
Revoke must additionally stop other authenticated producers and wait for
accepted work before the scoped server request. Renderer fixtures should check
all four languages, embedded DejaVu glyphs, pagination and chart gaps.
No live simulator/aircraft/build evidence is claimed here: record that matrix
during Windows acceptance. Central hosted audit owns test execution.


## Media-renamer staging and continued uploads

`media_renamer_staging_test.php` runs actual same-directory staging and rollback
over owned temporary originals with 171-, 172-, 240- and 255-byte filenames.
It covers the former overflow boundary, unique allocation without file changes,
physical staging/finalization and byte-preserving rollback at both stages.
The central full PHP suite discovers the test; feature BASIC checks syntax/docs.

`thumbnail_source_identity_test.php` also verifies that an admitted owned cache
survives pre-invalidation, remains unpublished while staged, refuses an
uncommitted destination and transfers unchanged bytes only to a persisted
exclusive owner. Existing unknown/shared ownership and swap invalidation
assertions remain strict. The mandatory Images preload browser fixture holds
35-photo gallery rename responses across 15/15/5 slices, checks zero progress
before confirmation and 43/86 percent afterward, rejects incomplete evidence
without false completion, and verifies one Images refresh without losing the
settings draft. Live Windows file-lock behavior remains manual coverage.
The same fixture rejects an unchecked review even for a synthetic submit;
production forms require that review without a duplicate blocking dialog.
It also checks that progress uses the injected Admin language scope. Narrow
manual review checks that the settings footer does not cover renamer controls.
The database preview fixture confirms that a settled physical batch counts
names already matching its pattern without emitting detail rows. It checks
that the completion notice reports matches, conflicts and other skips separately.
The same fixture creates a disk-only collision, persists the numbered result,
and verifies that the preview, candidate page and availability scan are settled.
It also checks a changed pattern and physical apply after the blocker is removed.

The database preview child compares the repeated-page planner and the persisted
candidate plan on identical 100-, 2,000-, 5,000- and 10,000-row SQLite fixtures.
The hosted `media-renamer-measurement-*.json` artifact records SQL planning
passes, returned rows and elapsed time. Initial overview and physical batches
have independent observations. Continuations return the original IDs and positions without
another full query. The child also verifies catalogue, pattern, gallery and
session binding, replay refusal, two physical batches and a disk collision
introduced after confirmation. The disposable HTTP fixture verifies a second
Admin session cannot apply the first session's plan, and covers the classic
form POST and an adjacent PDF. The existing focused gallery request workflow
runs these PHP owners on both engine/runtime pairs and can also run the central
Chromium suite. The renamer browser journey retains desktop and narrow frames
and checks stale plans, lost physical responses and confirmed progress.
The shared operation SQL fixture models catalogue revision updates under the
gallery writer lease. Upload ownership, image decode and WebDAV body children
reuse that fixture. The ownership child checks that candidate reads and denied
writers preserve the revision while an admitted writer invalidates it.

The MySQL gallery edit concurrency fixture also checks that an accepted title
save renames its sanitized folder and descendant path while preserving original
bytes; the existing stale-request refusal then protects the renamed tree.
Creation uses the sanitized title directly and refuses a destination collision.
The shared disposable workflow seeds use source titles `Seed` and `Protected`
to retain their canonical physical paths and public routes. Their display-name
assertions and route-probe markers follow those exact titles. A fresh create
intent uses a distinct title; replay/conflict and duplicate-count assertions
remain unchanged. The WinApp layout spy replaces the gallery identity widget
factory while retaining its source/title bindings and parent/child assertions.
Title-route contention queries use `See`, a strict prefix of `Seed`, because
completion intentionally omits an exact title match. Scheduled-gallery
fixtures derive their unique source title and folder from one nonce. A listed
locked child may expose its canonical public URL inside its allowed card;
preview fallback assertions forbid that path elsewhere while retaining exact
parent hero, access, no-image and private/no-store checks. Creation-collision
coverage retains the existing claimed-failure 503/reconciliation envelope and
asserts that it creates no extra gallery or suffixed alias.

`app_linking_gallery_detail_test.php` checks native typeahead with owned
private galleries. It verifies field priority, a title transposition or
deletion, exact quoted terms, display ancestry and live search-grant
revocation. The WinApp transport fixture checks the scoped form POST and
rejects malformed hierarchy data.

The WinApp linking transport fixture covers client identification on JSON and
native-media requests, rejected HTTP/HTML responses and safe DNS/TLS/network
failure categories. It preserves exact JSON/cache/encoding and redirect rules.
The linking UI fixture verifies that HTTP rejection and advertised server
unavailability remain distinct, and that the retained failure excludes response
bodies, credentials, callback handles and raw exception messages. These
regressions run through the hosted central WinApp owner; BASIC alone checks
source syntax and changed declarations, not runtime behavior.

The existing self-update and updater-UI fixtures additionally exercise safe
diagnostics at the real worker-to-Tk boundary. Deterministic HTTP 504, wrapped
DNS/TLS/timeout failures, interrupted reads, integrity rejection, cancellation
and cleanup errors preserve the failed stage and bounded exception causes.
Assertions check elapsed/byte context and exclude credential-bearing messages,
signed URLs, bodies and local paths. Cleanup failures must retain the primary
error. These fixtures use fake transports and owned temporary files; they do
not update the installed application or prove a live installer upgrade.

Native Photos fixtures check swallowed thumbnail transport and decoder errors,
catalogue failures, generation fencing, and their presence in copied support
text. A diagnostic callback failure cannot replace the original operation.
Preload fixtures exercise the actual worker's listing, cache, transfer and
verification failures, immediate safe callbacks and terminal counts. The pure
worker suite must not import Tk. Native fixtures verify the copied snapshot
and queued host-log path, including a later album switch in the same session
and rejection of an old session's callback. A distinct failure after a
transient throttle must remain observable. Header-policy fixtures retain the
original refusal and storage assertions while checking finite safe facts;
arbitrary header values, URLs, credentials and local paths must be absent.
Local card-format fixtures cover immediate display-before-save ordering,
independent gallery/account choices, natural Default previews, explicit crops,
stale-action rejection and visible persistence failures. The preference files
remain separate from tree expansion, upload configuration and website settings.
Watcher display fixtures cover staying on Photos, worker-owned accepted-photo
counts and the compact numeric/icon display with full hover descriptions.
The header Stop action uses the existing drain owner and becomes unavailable
while finalization proceeds. Native geometry fixtures compare selected tile
bounds against the actual PhotoImage plus the shared rim at two widths for all
formats; any spare row or column space stays outside the selection outline.
Image-bearing tiles must reserve no caption line. At two viewport widths,
adjacent 21:9 card rims have the same compact six-pixel horizontal and vertical
gap; stale column minimum widths must not survive format changes.
These tests belong to the central WinApp owner; ordinary feature BASIC
does not execute them. Manual acceptance must check the compact header and
visible shape choices at desktop/narrow widths, keyboard focus and all ratios.
Ordinary-restart fixtures keep their checkpoint file independent of updater
intent, preserve exact nonces/profile bindings and reject stopped or changed
sessions. A partial two-file consumption failure restores the exact claimed
records only while the worker gate remains closed. They cover accepted-queue
retention, old contextual-key closure,
exact saved-issuer startup and original-session admission. Manual qualification
must still verify a real Quit/relaunch with a securely saved gallery grant,
pending uploads, Stop/Finish, expired access and no unexpected browser prompt.
Watcher action fixtures verify idle Begin with saved or absent API credentials,
with no detected game and with a Photos browsing link. They retain linked-mode
reconnection and active, pending, draining and manual-import state precedence;
Begin opens the existing API connection editor without accepting capture work.
Contextual-card fixtures verify GDI handle ownership, resize deduplication and
safe fallback. Default ordinary cards additionally compare all four actual
screen corner pixels with their surrounding App/Card parent, before and after
resize; the production header checks Watcher and storage metrics at desktop
and narrow widths. Original detail captures are retained under
`rounded-corners/` (also inside `gallery-sections/`). The old contextual-only
opt-in cannot satisfy these default-construction assertions.
On Windows, a mapped Tk card's actual region excludes its corner
and includes its center and resized edge. Pagination retains its initial burst
cap and cursor, then queues a single paced continuation without a mandatory
Load more click. Controlled timer fixtures verify pacing, session/destruction
fences and error-to-manual-retry behavior; switching A to B and back
scopes each gallery's preload status. These assertions complement manual
rendering checks; they do not establish every DPI or desktop composition.
Manual acceptance for catalogue activity must check its placement above the
tree, smooth ring beside the localized text and animation during initial and
paced reads, stopping at a terminal result. Clear, restart, disconnect and
destroy during animation; stale timers must not update the replacement state.
The text must remain usable when icon rendering is unavailable. Verify the
saved upload title across refreshes, clearing after a
credential/mode change, generic capture wording, simulator controls and custom
game phrases without modifying recording/UTC preferences. Confirm this visible
behavior before expanding the corresponding widget regression expectations.
Media transport coverage must include equivalent repeated/split/reordered
cache headers on 200 and 304 responses, preserving exact marker and Vary
refusals. Additional longer ages must retain the local 60-second cap; shorter,
malformed, missing or conflicting directives must not authorize storage.
Retain legacy no-store display and private audio revalidation assertions.
Conditional-photo recovery fixtures exercise a rejected 304 with a missing
cache marker followed by a fresh authorized response. They must never return
the stale body, retry a failed unconditional request, exceed the shared
no-store retry budget, or retry encoding, authorization, throttling, unrelated
transport failures or cancellation. Retain the original strict 304 header
admission tests; recovery does not authorize the rejected cache response.
GUI performance acceptance must preserve mixed tuple/control event order across
bounded drain turns and confirm that each event completes before yielding.
Use controlled clocks for budget boundaries rather than machine-speed timing
assertions. Verify one scheduled dispatcher through reentrance, exit and a
deferred close, and one recent-activity redraw for an event burst. Filtering
must show current history without losing footer or writer submissions. Numeric
diagnostic counters are observations, not an installed latency benchmark.
For thumbnail-first browsing, record rendition requests: grid navigation must
request thumbnails without detail or adjacent-photo reads. Opening a photo
permits its detail and bounded neighbors; closing it must prevent further
speculative reads, including a delayed page-edge completion. An in-flight
bounded read may complete without reopening the lightbox. Explicit preload
must still fetch both rendition types. Direct RGB thumbnail preparation must
retain existing source byte/pixel limits, matte crop, aspect ratio and maximum
dimensions. Verify foreground detail/page requests and active music retain
priority, while a changing viewport cannot indefinitely defer revision checks.
These are acceptance requirements, not claims of installed performance results.

For grid scrolling, send a burst of viewport signals before Tk dispatch and
verify one scheduled update applies the final position. A small reversal must
reuse the same nearby Tk images without redundant reads; a large jump must
release images outside the bounded visible/adjacent band. Visible thumbnails
retain priority and scrolling must never request full photos. Exercise width
changes, appended pages, metadata refresh, closing and late worker replies.
Pending viewport timers must be cancelled or invalidated during teardown and
rebuild. Copy numeric render counters without replacing the last Photos error.
Compare operation counts and image identity; avoid machine-speed pass limits.
The existing Windows diagnostic owner additionally exercises a viewport with
more than 48 visible tiles, its overscan, a lower-band visit and a return with
no additional thumbnail reads. Independent public disk hits must fill available
tiles while unrelated transport work is blocked, with disk/decode off Tk and
image attachment on Tk. Exercise in-flight departure/re-admission, byte-bound
eviction, speculative overscan refusal, proof expiry, changed validators,
refresh/close and discarded-result I/O accounting. Deterministic observations
are retained as `photos-viewer-measurement.json` in the existing audit artifacts.
Its explicit 1800-by-1200 Tk window may exceed the runner's physical monitor;
recorded canvas geometry establishes the functional viewport, not display FPS.
Transport fixtures check sequential reuse, verifying context identity, server
closure, incomplete body refusal, one stale-socket reconnect and old-control
stop/finish after a new owner borrows the socket. Existing renewal, revocation,
private cache, rejected 304, HTTP 429 and strict cursor/read-count assertions
remain required. Simulated transport measurements are explicitly labelled in
`photos-transport-measurement.json`; they do not prove real hosting keep-alive,
TCP/TLS latency or installed performance.
The real loopback measurement uses one disposable IPv4 HTTP/1.1 listener and
native resolution constrained to that same numeric peer; it does not include
external DNS or TLS. Deadlines and operation-count assertions remain unchanged.
Thumbnail-only preload must issue no full-photo requests, yield to foreground
demand, resume only current public data and retain its distinct completion scope.
Actual Windows render coverage uses an isolated hosted Canvas/ttk grid and
screen pixels before/after scroll. Unavailable desktop/capture is an explicit
skip. A settled-pixel comparison cannot prove absence of transient strips during
motion, identify the video build or establish application FPS.
The isolated capture keeps pointer, hover, press and keyboard focus outside the
tile states being compared. A mismatch retains synthetic before/after/diff PNGs
and numeric geometry/state facts in the same audit artifact for inspection.
Agree a live test
before starting the user's app; verify process/runtime/source SHA and tray/mutex
handoff, use the unchanged web 1.0.3, record cold and warm sources separately.

Photos selection acceptance must distinguish single-click metadata selection
from double-click/Enter detail reads. Verify Control/Command toggling, anchored
Shift ranges including the unchanged selection limit, arrows, focus-only
Control/Command arrows, Space toggling and focus return after lightbox close.
Selection must not resize tiles or show an additional dotted focus rectangle.
Inspect one photo, then open its context information: groups, formatting and
GPS restrictions must match without duplicating the metadata implementation.
Change photos rapidly, close/switch galleries and expire the metadata cache;
stale replies must not repaint the current pane. Check f/F/F11 exactly once
with focus on image and toolbar, preserving text fields and command modifiers.
Check tooltip contrast, wrapping and viewport clamping at narrow widths.
Fullscreen regressions must also supply real Windows NumLock/ScrollLock state
bits, combinations with CapsLock/Shift and state zero for a keyboard without a
numeric keypad. Real and generated Alt/Control states remain unhandled, and
text entry retains the typed letter. Separate shortcut observations must be
bounded and copied without replacing the retained media failure; keys outside
F/F11 and text/widget paths must never appear.
The initial-page fixture holds optional presentation behind an event and
requires the authorized page and first thumbnail to render before release.
The presentation still uses the single worker; an already running bounded
optional request may delay a later click. Closing/session changes fence its
late result. This does not establish installed MacBook latency.
Decode fixtures exercise an oversized JPEG reduced before RGB conversion,
and a real 4096-by-3072 JPEG below the pixel ceiling whose decoder dimensions
must shrink before RGB allocation. Its safe raster/encoded-byte/timing facts
are retained in `photos-detail-decode-measurement.json` without a wall-time
pass threshold. The former path would convert the full source raster.
Other cases retain unchanged byte/pixel caps, an unsafe or ineffective draft,
and a non-JPEG that must not allocate its oversized raster. Typed facts expose numeric policy
reasons after revalidation, including corrupted diagnostic fields. Only a
pixel-budget refusal may request one authorized thumbnail preview; auth,
throttling, cancellation and corrupt bytes must not cause it. Apply the same
reader to selected and adjacent details and retain late-selection fencing.

`app_linking_gallery_tree_test.php` exercises the real complete-tree service
with controlled model/schema boundaries: complete/unchanged/empty results,
creation/rename/move/deletion revision changes, account/scope/issuer isolation,
post-read revocation, and independent row/encoded-byte refusal. It does not
prove HTTP or SQL behavior. The existing gallery-detail database fixture also
reads the complete private identity through the actual model and refuses a
foreign issuer and revoked grant. The central PHP audit discovers the new
fixture through its existing `*_test.php` glob. Manual protocol qualification
must check no-store headers, exclusive query modes, missing capability,
unsupported/invalid/oversized/unavailable optional replies and the original
paged fallback against an unchanged older web. Never report partial trees as
complete or remove missing cached rows before a successful final page.

The WinApp tree protocol fixtures reject invalid versions, duplicate/unordered
IDs, bad parents/titles/revisions and unsolicited unchanged replies. Missing
capability must send no tree request. Unsupported/invalid/oversized/unavailable
tree data must use the original pages; grant/authentication failure,
cancellation and HTTP 429 must stop without fallback. Workspace fixtures cover
cached-first display, saved selection versus explicit user choice, fresh-only
preference writes, unchanged difference-only updates, bounded mounting and
generation/session cancellation. Failed intermediate pages preserve the saved
complete tree; final-page success prunes only absent IDs.
`test_gallery_catalogue_cache.py` exercises real snapshot round trips,
issuer/account/scope isolation, corrupt and redirected storage refusal,
cancellation/size/shape bounds and failed atomic publication retaining the
previous snapshot. Windows runs exercise user-scoped DPAPI rather than a
mock encryption marker. These fixtures do not prove installed responsiveness.
Manual old-web acceptance uses the unchanged online 1.0.3 endpoint. Verify new
tree-v1 replies on localhost separately, without deploying this web source.

The media-cache fixtures separate thumbnail pressure from detail/audio
pressure and verify quota accounting, typed retention, current public/private
admission and exact-key legacy migration. The pinned-legacy case must preserve
the original validation time, produce a typed thumbnail entry and subsequently
unpin into the thumbnail pool. Unsafe child directories must reject reads,
presence checks and writes. Revalidation must stamp the actual file identity
read. Unpin fixtures must retain all originals when the whole target set cannot
fit at once and prevent one copied target from evicting an earlier target.
Physical symlink qualification can report a specific platform privilege skip;
that is not equivalent to passing a real redirected-path test.

The isolated linking security fixture keeps `SCRIPT_NAME` independent of
`REQUEST_URI` and verifies root and subdirectory public mounts through internal
rewrites. Missing, foreign, encoded, case-changed, path-info and ambiguous public
paths remain refused. It covers public start/login/consent route construction
and owner-inspection fallback separately from issuer authorization. Existing
host, scheme, port, proxy, loopback, PKCE and scope negative assertions remain.

Watcher update qualification uses the existing flight recorder/queue fixtures
and the continuation host fixture. It covers an ACK completing before pause,
no next dispatch, original initial/pending boundary, outage-created files,
append-only telemetry with the same session ID, strict metadata/profile/scope
validation, helper nonce propagation and cancellation. Resumed dispatch waits
for the GUI to durably consume the checkpoint. Failed consumption, wrong nonce,
stopped/completed work and changed linked scope do not upload. Legacy tickets
are strict, bounded and tied to the installed version and verified bytes; their
older ambiguous running intent produces an explicit Resume offer. Real Windows
qualification must additionally start the exact process, record Python/Tk and
source SHA, stop and resume in a disposable local gallery, and inspect the log
and delivered new photograph. A hosted fixture is not proof of a live installer
upgrade or power-loss recovery.

Ordinary-restart coverage writes both checkpoint records through their real
owner, releases the old workspace lease and constructs a fresh `FlightUI`
against temporary data before inspecting the saved plan and queue. Tk variables
and external transport remain isolated fixture boundaries. Retry regressions
cover delayed mode readiness, a temporary checkpoint read refusal followed by
strict revalidation, temporary gallery failure versus revoked authorization,
and cancellation of late startup results. Existing continuation tests retain
nonce/profile/account/gallery/scope rejection, one-use consumption, pending
photographs and recorder history. The checkpoint reader exposes fixed safe
reasons for invalid shape, scope, profile, filesystem identity and expiry.
The full registered WinApp owner also retains the thumbnail cache regressions;
BASIC alone executes none of these behavioral fixtures.
The durable queue fixtures also verify Windows slash-direction compatibility
for both journal versions, rejection of changed boundaries and bindings, and
the distinct POSIX backslash behavior on their native platforms.
The indexed thumbnail comparison flushes fixed seed, recovery, indexed-write,
legacy scan/write and cleanup phase timings to its child log, so a timeout
identifies the active phase without exposing paths or reducing fixture work.

The WinApp linking fixture switches two approvals for distinct mounts on one
host. It checks exact account selection, the existing upload guard, unlinking
one parked session, and address-only history round trips and removal in an
owned profile. Installed Windows dialog acceptance remains separate.

The address prompt fixture restarts an in-flight, expired or unlaunched
approval. It checks that the old listener closes, replacement waits for worker
exit, and only the latest handoff can open the browser. A late old identity is
discarded, Cancel prevents a queued restart and unrelated gallery work keeps
its owner. The rolling-credential fixture checks replacement after verified
fresh consent for the same issuer, Admin and scope, with another Admin as a
negative case. These fixtures do not establish deployed browser acceptance.

The focused `gallery-request` suite includes the isolated linking security
fixture, which exercises a real claim-origin refusal.
It checks the generic public response, the classified Admin log outcome,
redacted references, unknown fields, diagnostic rate exhaustion and a failing
log sink. The existing database and linking owners still cover proof and
session boundaries. Delivery of the browser callback on an installed client
is separate from a server log recording that the callback was prepared.

The `browser-map` linking fixture uses the real PHP views on an owned
loopback server. It records the Origin produced by the 1.5.3 Fetch options
and checks current claim, approval and revocation POSTs for exact Origin,
site-root Referer, same-origin fetch metadata, session cookie and CSRF
payload. It also checks approval layout at desktop and narrow widths and
the absence of Referer on the loopback navigation. Hosted Linux runs with
the runner's Firefox installation exercise the same markup through GeckoDriver.
The fixture starts Firefox at a blank document with home and welcome content
disabled. The driver has a separate startup deadline before the timed loopback
journey. Session deletion and driver exit have fresh teardown deadlines, and
the private profile root is removed after the driver exits. The central audit
runs this cross-browser fixture behind its serial barrier to give browser
startup exclusive resources on the runner.
The fixture endpoints stand in for storage and token exchange.
No TeX manual impact. This transport correction preserves the documented
approval and revocation procedures.

`app_linking_gallery_create_owner_test.php` exercises the disposable linked
owner's exclusive sidecar create, refusal of an existing file or final symlink,
and filesystem identity recheck after a substituted directory. Receipt status
refuses a missing or redirected sidecar and checks currently observed storage;
it does not establish the original inode's continued identity. These fixtures
do not establish exclusion of unrelated filesystem writers or power-loss safety.
Its reservation scenarios cover pending refusal, atomic completion/rollback,
path reuse after completion and the exact pre-mkdir target binding. Discovery
move and delete source scenarios reject a real unindexed orphan and partial or
unknown schema before effects; empty selections retain current and confirmed
legacy behavior. They do not prove lease survival after a lost DB connection.
The global
reservation query has no execution-time or scanned-history bound; a `LIMIT 1`
only bounds the returned rows. These source scenarios do not qualify real
cross-host locking, stale runtimes or inconsistent database/filesystem restores.
The owner fixture also uses a live fixture grant and temporary catalog drift to
exercise the real create catch before mkdir, followed by status, explicit
abandonment, and a refused same-key replay without new effects. The separate serialized
`app_linking_gallery_create_post_mkdir_test.php` verifies an actual permission
failure after mkdir only when the current POSIX account demonstrably cannot
write mode-000 directories; otherwise it explicitly skips. Neither scenario
proves database disconnection, process kill or cross-host behavior.
It also correlates private linked-create inputs with a retained tombstone,
rejects changed issuer or title, and verifies the ledger row remains unchanged.
Fresh CLI children verify actual bootstrap, reject duplicate and escaped keys
and interior whitespace, and accept outer whitespace without exposing the key.
The existing bootstrap can update its updater runtime bookkeeping.

`winapp/tests/test_linked_create.py` includes source fixtures for a failed
partial intent stage, exclusive no-replace publication, uncertain readback and
failed stage cleanup before dispatch. These fixtures do not qualify Windows
hardlink/reparse behavior, stale-lease recovery or power-loss durability.
Its identity fixtures also require fresh matching account identity before a
new intent is published or an existing creation status is requested.

`app_linking_security_test.php` also exercises bounded delegated inventory
verification against a regular original, a changed or missing original,
wrong size and hash, traversal, exhausted file count, and supported symlink
and hardlink cases. Positive indexed matches are subject to one shared limit of
8 files, 64 MiB per file, 128 MiB total and two seconds between system calls;
uncertainty returns HTTP 503. The deadline cannot interrupt a blocked system
call. Source fixtures do not establish concurrent external-writer exclusion,
deployed database leases, HTTPS behavior or Windows execution.
The established checksum lookup admits direct paths only; slash-nested image
rows are not evidence of absence. Selected anomalous backslash paths, symlinks
and hardlinks remain unknown instead of being confirmed. A stale representative
does not prove that every other row with the same checksum is missing.

The same disposable fixture covers linked-create abandonment: active pending
claims and competing operation locks refuse closure; stopped failed and absent
claims retain tombstones, repeated closure is idempotent, and delayed create
cannot reuse the key. Mismatched fingerprints, unavailable schema and malformed
tombstones fail closed; health retains malformed records as unknown. Source
fixtures do not establish deployed database or network behavior.

`app_linking_upload_scan_receipt_test.php` runs in the central PHP regression;
the bounded curated `php-fast` selection does not include it. Its isolated
scanner fixture distinguishes newly inserted image rows from unchanged existing
rows and skipped files; it does not qualify a deployed database, concurrent
writers or an HTTP upload.

`image_path_symlink_containment_test.php` also exercises a missing gallery
target below an aliased root or in-root parent, an escaping parent, a dangling
link, relative paths and mixed separators. It also checks tag sidecar repair
through an in-root link, refusal without modifying an outside target, an
injected target swap at write-open, a concurrent sidecar content change and a
hard link to an outside inode.
Symlink cases run when the fixture can create those links. The assertions check
observed containment; they do not simulate or exclude a concurrent change to
filesystem ancestors or the same inode after comparison. They do not establish
crash-safe writes or byte preservation of unrelated JSON values.

Delegated upload registration fixtures exercise the real upload facade with a
scanner seam, including missing insertion evidence after a file reached disk.
The upload call-chain fixture requires the versioned `fresh_insert_v1` marker
after the delegated owner and prevents it from appearing in the legacy owner.
The checksum fixture checks current gallery/path/ID and file identity, valid
same-file rename, missing or foreign evidence and a replaced file. These source
fixtures do not establish real multipart, database, external-writer or
power-loss behavior; the central hosted owners remain authoritative.

`upload_auto_rename_selection_test.php` also executes the production planner's
selection/order loop with explicit row/path/item adapters. It proves that a
gallery-title change preserves positions, unpublished images remain included,
and later upload or apply batches continue full-gallery numbering even when old
rows are hidden no-ops. Item adapters do not establish real database/upload or
filesystem collision behavior. Live-host rename/upload acceptance remains
manual.

## Gallery music

The existing music Chromium fixture also verifies explicit soundtrack launches
without changing default-off preferences, complete duration while collapsed,
clipboard success/refusal without navigation, and media cards wrapping when only
the gallery container is resized. The PDF workflow fixture executes the shared
production metadata queue for totals, exact-version reuse, version changes,
serial disposal and unreadable originals. The slideshow speed fixture exercises
the production presentation launcher for photo one, default timing and disabled
slideshow behavior. Hosted central integration owns execution.
The same Chromium fixture opens a fresh presentation iframe through the public
entrypoint with production desktop/mobile CSS and real decoded synthetic images.
It rejects native fullscreen, checks nonzero photo-stage geometry and photo-one
startup, waits for scheduled photo two, confirms controlled activation refusal
and
asserts close/audio cleanup. This covers desktop and narrow viewport dimensions.
The real anonymous HTTP gallery workflow accepts `presentation=1`; guard probes
retain unknown-parameter and non-gallery-route rejection.
`presentation_links_test.php` uses real isolated SQLite unique indexes and
production Model/Service owners for normalized deduplication, physical/Smart
identity separation, cross-gallery and invalid-code refusal, a forced short-code
collision, duplicate-fingerprint arbitration, missing/unknown schema and mounted
clean routing using the production request/URL helpers, plus escaped snapshot
metadata from the shared lightbox view. Browser sharing verifies session/CSRF
POST fields, disabled copy
while pending, short output, stale-result suppression and clipboard fallback.
The persistence fixture also verifies public security JSON classification before
and after loading the optional Admin adapter.
The slideshow fixture covers server-resolved compact snapshots and refuses
client-only guesses for unresolved codes. Root route vectors have no album path;
slug fixtures reserve bare codes and presentation prefixes without altering
titles. Existing hosted PHP/browser/Node
registries own these fixtures; source BASIC alone does not execute them.
Manual localhost acceptance also covers actual MySQL migration, physical/Smart
sharing, filter/language restoration, repeated generation, anonymous
password/NSFW
gates and the non-rewrite query form.
The music browser fixture runs denied, allowed, muted, paused and exclusive URL
launches,
asserts that link presets override saved defaults, and verifies that blocked
launches hold black on photo one until the focused confirmation, even exclusive.
Settled music controls hide with the HUD. It also checks that explicit silence
stops existing page
music and that Stop cancels pending activation. The production slideshow closure
covers independent link-selected timing presets and bounded invalid-value
fallback.
The database workflow persists versioned preferences, checks stale/anonymous
refusal, verifies sidecar export and tests public launcher visibility plus
complete
snapshot parameters. Native form association is asserted by the isolated gallery
edit fixture. Manual acceptance additionally covers saving from the mounted
drawer,
preview/copy after changing values, window resizing, and real sound activation.
For the slideshow music preference, confirm the switch saves in place and the
live status reports the actual server result. A failed request must not become a
success message; if completion cannot refresh the editor, another write stays
blocked until recovery. The separate `<noscript>` Save fallback remains usable.
The configurable share disclosure must open before copy, preserve the locale,
default autoplay ON/exclusive OFF, serialize every control, and retain
selectable
clipboard fallback. The production closure checks decode-gated black hold,
audio timing, synchronous audio-before-fullscreen confirmation, double-click
suppression, scheduler handoff and late-result cancellation. Browser coverage
checks initial
silence, fullscreen geometry, paused launch, hidden exclusive controls, Escape
cleanup and no repeated black hold on loop. Native browser-chrome fullscreen and
real audible autoplay permissions remain manual device checks. For a fresh
direct
URL, check that one trusted confirmation starts sound and requests native
fullscreen;
cancel with Esc/close, and repeat with autoplay OFF, music OFF and exclusive ON.

The real HTTP/database workflow also checks Smart hero applets, localized
snapshot
URLs and selected-source retention across pages. It follows the generated link
with a fresh anonymous client, opens protected source PDF/OFP originals, hides
and
restores a source PDF for anonymous/admin discovery, revokes its gallery access,
and checks independent PDF/music masters without losing the photo launcher.
The shared source-service fixture covers duplicate/private/denied/missing source
IDs; the anonymous guard covers all Smart playback flags while retaining unknown
query and metadata-endpoint refusal. Native viewer/permission behavior uses the
existing production browser owner; local Smart hero resizing/share acceptance
remains a separate UI check.
The confined workflow transport admits same-origin clean Smart document URLs
with a closed playback/locale/source vocabulary; unknown, repeated, bracketed,
invalid-source and cross-origin route vectors remain refused before transport.

Manual acceptance for physical galleries: compare authorized PDF
count/bytes/pages
and music count/duration against the opened lists, including unknown metadata;
resize the gallery/window so cards move beside/below each other; start from a
later
photo page and verify photo one/default speeds/music; copy/open the presentation
link with ordinary visitor access; close/stop and verify audio is released.
Real browser codec/autoplay, native fullscreen and mobile-device behavior remain
environment-dependent acceptance, separate from controlled fixture evidence.

`gallery_music_service_test.php` uses isolated real PCM WAV bytes to exercise
exact-byte storage, gallery-scoped lookup, content rejection, ordered mutations,
stale revisions, persistent preferences, deletion, damaged-index preservation,
symlink refusal, exact upload receipts, per-track/bulk download permissions
and conservative legacy-record defaults. The central PHP regression owner
discovers this test.
Synthetic bytes do not establish browser codec support or live-host acceptance.
See [the music contract](docs/GALLERY_MUSIC.md).

The same service owner exercises complete-source discovery with controlled
listing/visitor grants, renamed byte deduplication, distinct same-name/duration
WAV samples, hidden-copy exclusion, representative download permission, corrupt
index preservation and mounted anonymous-preview Smart URLs. The existing Smart
presentation test checks default-off music and normalized JSON persistence.

The existing isolated attachment HTTP fixture also exercises music originals
under root and subdirectory mounts, exact bytes, GET/HEAD, suffix/closed byte
ranges, invalid ranges, administrator and anonymous-preview authority, sharing,
private/password/NSFW denials, locked/allowed download responses, restricted
revision reads and read-only methods. It runs under the existing
exclusive PHP owner. Access state is deterministic fixture policy; deployment
schema, real session and inherited-access acceptance remain separate coverage.

The required `gallery_music_browser_test.mjs` Chromium fixture imports the
production player, anonymous public entrypoint and music manager. It verifies
conditional public initialization, no eager playback, default on/off,
repeat-all and both wrap directions, Stop/Play, restart, autoplay/unsupported
failures, stale promises and disposal. Table/editor/viewer handover asserts
exclusive playback; durations verify finite formatting and a silent reader.
Native DOM forms are submitted through
two successive fragment replacements using the production completion
coordinator, with unchanged URL/open panel and fresh revisions. Audio outcomes
and mutation responses are controlled adapters; this does not qualify real
codec decoding, production PHP multipart handling or every lightbox layout.
The same fixture uses desktop and narrow portrait CSS viewports for compact
attachment launchers, top-layer fitting, bounded PDF scrolling, exclusive
Play/Stop row icons, title ellipsis/active scrolling and persistent miniplayer.
It exercises Escape/outside/close dismissal, focus restoration, replacement
scroll retention and a missing-Popover inline fallback. The isolated PHP view
assertions retain protected PDF hooks and place the miniplayer outside details.
No-JavaScript, reduced motion, screen readers, Safari and physical mobile
devices
remain manual acceptance; emulated Chromium dimensions do not establish those.
The upload stream owner imports `gallery_music_upload_scenarios.mjs` to exercise
original file partition, exact acknowledged retries, uncertain-write refusal,
canonical response aggregation and audio-only admission with image preparation
disabled. These VM adapters do not replace real multipart acceptance.
The assisted-import VM explicitly supplies an empty music selection; its
image-only replay/cancellation assertions retain their original boundaries.

The existing speed fixture retains a narrow music-stop adapter so its real
scheduler/HUD assertions remain independent.

The existing real database/HTTP workflow creates a Smart definition through the
actual Admin save endpoint and verifies its persisted music preference. Its
canonical OR scope contains multiple visible sources plus a password-protected
source, renamed duplicate bytes, different equal-duration samples and hidden
audio. Actual paginated/filtered public pages must retain one complete merged
playlist, stream exact protected originals and deny an old URL after source
visibility is revoked. Owned test sidecars/definition are removed before the
remaining workflow stages. Chromium also exercises negative Smart presentation
and composite track identities through the existing exclusive player.

Manual acceptance must exercise real MP3/M4A/Ogg/WAV files on current desktop
and mobile browsers, gallery default on/off, keyboard and touch HUD controls,
speed/photo changes without audio restart, exit/close during a pending play,
real multipart/PHP size failures, password/share/NSFW sessions and denied static
originals. Include empty/one-track playlists and disabled slideshow. These
checks
remain unperformed unless separately reported with exact-candidate evidence.
## PDF/music masters and Admin storage accounting

The canonical feature core/inventory fixtures enumerate both new masters,
upgrade/fresh defaults, explicit-OFF preservation and independent route gating.
The existing real database/HTTP gallery workflow saves both switches through
the rendered Admin Features form. Each independent OFF combination must hide
the matching physical/Smart player or document table, remove disabled picker
formats and conversion controls, keep galleries working and leave no empty
attachment column. Both attachment masters OFF retain core presentation
settings.
With lightbox OFF as well, the empty media tab is omitted and an old tab URL
normalizes back to the available default.
Direct/legacy PDF and audio GET/HEAD requests are denied;
stale PDF/music upload forms, conversion actions and prepared page batches fail
at the server boundary without changing retained hashes. Re-enable restores
the same originals and Smart playlist. The real manual storage job measures
physical duplicates, hidden and globally disabled originals and proves the
additive total without counting the Smart union again.

`admin_storage_statistics_test.php` runs actual attachment readers and resumable
statistics logic over private temporary files with model/settings adapters. It
checks the gallery cap independently of image batch size, progress across
phases,
an installation with no photos, hidden/locked originals, manual/OFP separation,
exact known byte totals, no passive scan, stale revisions, optional invalidation
write failure, corrupt-index preservation and missing/symlink originals. The
usage projection path uses the real schema policy with its existing-state
adapter. It also
calls actual SimBrief persistence with PDF OFF to retain JSON import and an old
PDF manifest reference without permitting a direct PDF fetch/write. These tests
do not establish full-disk allocated blocks, arbitrary external-file discovery
or real-host performance. Manual acceptance includes a large media library,
permission failures, OFF/ON after reload, mounted upload panels and all four
languages. Hosted exact-candidate FULL remains the qualification owner.

## Optional readability report

**Code readability report** is a manual, read-only advisory workflow. Select
only
the branch in GitHub's workflow selector; its workflow, checker, rules and
analyzed
Git blobs all belong to the same event SHA. Central `--profile=readability` runs
the report contracts and complete PHP/JS/MJS/Python/CSS/TeX/Markdown scan.
Required
profiles are unchanged. Findings exit zero; operational failures remain visible.
Download the complete HTML/Markdown/JSON report, per-file diagnostics and child
logs from that run's artifact. See
[rules, scope and examples](docs/CODE_READABILITY.md)
for thresholds, Unicode measurement, exclusions, coverage limits and
calibration.
The workflow appears in the sidebar after reviewed default-branch installation.

## CI optimization contracts

Active workflows use PHP 8.1 and PHP 8.5 only; all three database
engines retain their complete scenarios on PHP 8.5. Ubuntu packaging also checks
the PHP 8.1 floor, while Windows and advisory macOS packaging use PHP 8.5.
Historical
qualification records retain their authenticated original matrix. The newest
representative advances only through an explicit reviewed update. Reports use
separate PHP/JS/MJS counts.

Contract 5 ordinary FULL has exactly 18 physical/native owners and 27 logical
result rows. The three database owners each run one complete shared-fixture
central report; twelve database rows are derived by the authenticated
four-way assignment, not separate Actions jobs. Keep both counts when reading
aggregates or comparing timing.

Ordinary feature BASIC checks complete PHP/JS/MJS files changed from the frozen
ancestor base. Reports include separate language counts and an explicit reason
for a whole-tree fallback when evaluator/parser/configuration inputs change.
Unavailable baseline evidence blocks; FULL retains whole-tree syntax and all
functional owners. The maintainer can select the feature workflow directly in
**Integrate into develop**, including its changed tests/registries/evaluators.
CI-only main installations use the reusable `install_ci` qualification and bot
PR.
`tests/feature_qualification_test.mjs` covers selected feature execution, sealed
publication recovery, adverse owners and release trust in protected develop.

The selected integration first adopts an authorized `candidate-preparation`
run for the exact prepared branch and SHA if it is queued, active or successful.
Terminal failure blocks. If a dispatch response is lost, the workflow
reconciles by run identity, workflow path, event, branch, candidate SHA, actor
and attempt using bounded provider reads; it never blindly repeats dispatch.
If preparation changes the candidate, fresh BASIC must bind the final SHA.
Before expensive reusable FULL owners start, read-only `candidate-preflight`
checks exact checkout, generated-state freshness, workflow integrity and cheap
immutable-base changed-source headers. The shared source-contract owner still
runs its whole-candidate contracts, so this early check is additional feedback
and does not reduce required coverage.

Advisory macOS packaging is dispatched independently on the exact prepared
SHA/base. The dispatcher normally reuses one exact authenticated active or
successful advisory run; failed/cancelled runs are not reused. Ambiguous
matching history produces a nonblocking refusal, and `fresh_advisory_macos`
explicitly requests a new diagnostic run. Unavailable dispatch does not block
integration, and no advisory failure is treated as package success.
The adverse-path integration diagnostics job reports S/P/A, run/attempt, phase,
owner outcomes, queue and elapsed times, and available artifact identity. It is
read-only and nonblocking; missing provider fields stay unknown and its report
cannot turn missing qualification into PASS.

`qualified_run` resumes publication from the original authenticated seal. It
verifies the same candidate/tree/base, BASIC, all FULL owners, run/attempt,
workflow identity and original artifacts, then skips generation and FULL.
Changed or incomplete provenance
blocks. If publication succeeded but source cleanup failed, `cleanup_run` is a
separate owner-dispatched cleanup-only mode. It authenticates the retained
successful publication, exact checks/status and `develop == candidate`, and
deletes only the source branch still at the candidate SHA. It cannot publish or
qualify again. See the [CI evidence and #476 observation protocol](docs/CI_COVERAGE_REUSE_CONTRACT.md#integration-diagnostics-and-timing-observations-476)
for lost-reply handling, event eligibility, timing fields and the 30-run
natural-observation procedure.

Admin import tests validate actual module targets, explicit revision values,
shared URL identity and payload/importer invalidation against the immutable
base.
The source recognizer refuses unsupported or ambiguous forms. Coordinated
revision changes are accepted; missing targets, divergent coordinator instances
and changed payloads behind unchanged revisions fail. Existing stage4,
smart-gallery and side-panel tests own positive and negative cases.

## Runtime plan qualification

The protected workflow evaluates the exact prepared candidate A under
immutable develop P. It retains `runtime-plan-admission.json` alongside the
original `runtime-plan-admission.json.report.json`. The record binds P, A,
policy inputs, the historical snapshot digest, and any authorized review
of the comparison. The first transition proves that the generated graph
and historical snapshot match P and runs P's legacy structural test.

See the [request measurements](#route-lifecycle-performance-probes) and
[baseline and review contract](#runtime-plan-qualification-and-review) for
the route matrix, budgets, and #487 regression fixture.

The runtime-plan test retains every composed/legacy isolated module child and
route comparison. Compiler analysis is shared with dynamic-site review rather
than parsing discarded tooling files or analyzing the application twice.
Compact Dashboard help and factory-value renderers are loaded from the shared
Admin UI owner, including isolated health fixtures. Theme's contained access
policy dependency is reviewed through the generated plan comparison; hosted
preparation establishes the exact candidate plan before its report is consumed.
Retained phase timings distinguish compilation from child process wall and
summed child execution. A bounded numeric `AUDIT_METRICS` record is retained in
each child's JSON metrics and compact log even after PASS; malformed emitted
records fail rather than silently losing evidence. Browser journeys use bounded
state waits and retain
specific failure/stack data. Historical missing diagnostics cannot establish
the old gallery-tag failure's root cause; deliberate hosted failure acceptance
and live default-branch TinyTeX reuse remain separate evidence requirements.

The lightbox race fixture snapshots Keyboard Lock acquisition/rejection counts
for each fullscreen quick-tag reopening and waits for that request's deferred
resolver. Previous successful locks cannot satisfy the new phase. The fixture
retains stale-owner rebinding, rejection recovery and actual unlock assertions.

`admin_telemetry_workspace_test.php` exercises the real scoped controller and
telemetry settings service against an isolated model store: auth/CSRF, unrelated
preference preservation, numeric validation, missing/unknown schema, failed
reads, and failures before/after persistence. It also renders production markup
for `admin_telemetry_workspace_browser_test.mjs`, which checks reload/history,
desktop/narrow group flow and help, independent writes, canonical refusal,
out-of-order status, timeout, lost/malformed completion and separate
maintenance.
The fixture loads the shared Features/Maintenance stylesheet and checks
full-width heading edges, separators, rounding and both dimensions of narrow
help targets. Failed readback is tested as an uncertain write that may already
have persisted. Real route probes use stable Telemetry workspace/status
attributes instead of retired presentation classes.
The render bridge now executes the actual overview controller, telemetry
service and public URL helpers against controlled aggregate models. It covers
renamed images in nested galleries, clean/query routing, missing/unknown route
metadata, persisted preview cache identity, absent daily data, retained session
gaps, all-zero series and image-byte totals excluding downloads. The browser
fixture loads the existing gallery Images preview owner and verifies on-demand
decode, hover exit, focus, pin, Escape, viewport bounds and single-overlay
initialization, alongside native daily-table access and date-axis gaps.
Preview geometry is asserted after the production image-load listener has
positioned the decoded image; complete/naturalWidth alone can precede that
event.
The shared harness admits a reload-invalidated passive read only after verifying
the same owned page target and loopback origin, including its port. It retries
through the existing readiness/result poll deadline, without replaying actions.
If Chromium omits the target URL during replacement, both the committed main
frame URL and its security origin must independently match the fixture origin.
Closed or moved targets, page assertions, other protocol errors and expired
deadlines still fail. Inert positive/negative ownership probes are retained in
`tests/admin_side_panel_created_gallery_refresh_test.mjs`.
For standalone report delivery, use the real local browser: open Reports,
activate Export all traffic, and confirm the new tab retains the rendered
report heading and summary. Repeat with a classified segment and keep the
original Reports tab available. Workspace fixtures cover native link targets;
this manual check covers the browser's inline-versus-download handling.

`tests/cache_lifecycle_registry_test.php` uses the actual registry model with a
disposable SQLite table derived from the migration. It covers oldest-due
selection, partial-region fairness/cursors, retained completed observations,
connection restart, stable row count, discovery/path reuse, legitimate size
decreases, persistent removal receipts, passive status, opt-out and
corrupt-checkpoint backoff. Regional catalog offsets must never move behind
their committed prefixes or restart an unfinished inventory identity. A global
scheduler burst may leave one region unchanged while serving another; the
large fixture must still finish within the original bounded opportunities and
report exact file/byte totals. Deterministic cursor vectors reject a reset and
admit unchanged/advanced offsets or completed frames independently of runner
timing. The existing required autonomous HTTP fixture shares
a real disposable registry across independent worker requests, retaining actual
token/header/controller transport and a single public kickoff. The existing
Chromium dashboard fixture additionally checks retained registry measurements,
identical PHP/AJAX regional rows in EN/CS/DE/SV, separate completed/service
dates in UTC, missing/empty evidence, failed attempts and retry timing, inert
hostile paths, preserved open details, mobile wrapping and dynamically replaced
controls with unchanged URL and open panel. Existing legacy
scheduler/detachment/crash fixtures remain compatibility coverage. No live cache
is used. Hosted central FULL remains the qualification authority; BASIC covers
source only. The dense-region case measures 4097 protected entries across
unchanged bounded worker opportunities and proves intra-burst continuation.
Visitor/chain fixtures cover one forty-millisecond starvation slice and
coalesced safe status events. The existing lifecycle retention fixture covers
genuine historical flat ZIPs, native abandoned outputs, seven-day expiry
unaffected by chmod, shared serving leases and contextual two-copy updater
archive retention. Dashboard fixtures additionally cover passive GET
parity/failure recovery, preserved help/forms/URL, mobile wrapping and a
server-timed waiting bar with a local four-Hz presentation timer. Current
manual-cycle counters must remain distinct from retained regional/lifetime
summaries.


The disposable cache-GC fixture also checks held/released worker-lock
observations
without changing metadata, unknown checkpoint timestamps and retained safe
failure
history after a retry. The dashboard fixture checks worker activity distinction
and server checkpoint-age metadata in the copied trace. These are central
functional fixtures; BASIC validates their source only.

`tests/cache_transport_maintenance_test.php` probes the actual startup hook with
isolated updater dispatch doubles: status reads and explicit cache actions run
no background updater, while ordinary settings retain dispatch. The dashboard
fixture also checks a failed 100% phase, visible safe error/reference and its
latest checkpoint in copied diagnostics.

The dashboard fixture additionally checks exact diagnostic copying before/after
dynamic replacement, real phase-counter progress, read-only status requests and
canonical updater cancellation without navigation or closing the panel. It does
not cancel any real installation job. The updater state-machine owner retains
the pre-activation cancellation and lock regressions.
The disposable cache-GC fixture additionally executes unknown-stage refusal,
busy worker preservation and successful extract-stage cancellation with a
retained
job record and untouched user content. This evidence requires central PHP
execution.

`tests/cache_cleanup_diagnostics_test.php` uses the real Admin log owners with
an isolated database double to verify the installed 26-character request-ID
limit, retained full correlation IDs, confirmed insertions, safe MySQL rejection
receipts, redaction and bounded traces. The dashboard fixture also verifies
immediate request feedback and one safe invalid-JSON diagnostic report without
retrying deletion. These regressions belong to central integration; BASIC does
not execute them. Manual localhost verification confirmed 16 real persisted
events for an empty queue; the MacBook installation has not been verified live.

The existing dashboard browser fixture additionally verifies manual
updater-cache
POST/CSRF transport, single-flight submits, canonical completion, explicit
continuation, busy refusal and delegation after its control is dynamically
replaced. URL and the fixture's open panel remain unchanged. The localhost
manual
check used an empty prune queue (0 files/0 B); it does not qualify production
reclamation or replace hosted FULL browser coverage.

`tests/updater_cache_gc_test.php` exercises 10,000 disposable files, exact byte
accounting, independent persisted continuations, short deep-tree slices,
throttle,
start-lock exclusion, corrupt active-pointer protection, path-escape refusal and
preservation of rollback/user/unknown data. Linux additionally covers internal
symlink targets and permission failures. This regression belongs to the central
PHP suite; BASIC validates source only. Production inventory, before/after
reclamation and provider acceptance remain separate incident evidence.

Gallery editor Images background preparation is covered by the central PHP
`admin_gallery_images_deferred_test.php` and the existing Node delegation owner,
which unconditionally awaits `admin_side_panel_delegation/images_preload.mjs`.
The protected BASIC registry remains unchanged. These fixtures separate source,
queue and synthetic orchestration evidence from live browser/hosting acceptance;
see `docs/ADMIN_IMAGES_PRELOAD.md` for the required measurement boundaries.
The existing lifecycle Chromium scenario also dispatches canonical cover
completion
through a fully prepared Images editor, asserting no new batch fetch,
row/thumbnail
replacement or lost checkbox/tab/scroll/draft state. A following visibility
completion
must still refresh the table. The cover-star fixture separately verifies public
revision refresh.

Automatic browser-local iCloud import uses the centrally registered
`browser_upload_zip_worker_test.mjs` owner, which unconditionally awaits the
synthetic `browser_upload_zip_worker/icloud_source.mjs` and
`browser_upload_zip_worker/icloud_upload.mjs`, `icloud_download.mjs` and
`icloud_stream.mjs` scenario modules. Every assertion
failure propagates to that owner; no scenario is optional or separately
selected.
The central BASIC evaluator/registry stays byte-identical to protected develop,
as required by the installed integration authority contract.
They cover strict source recognition, native form validation,
mounted/re-rendered
controls, one-click source/ordinary-form submission, Enter/footer validation,
label restoration, four locale catalogs/manual sources, injected Admin language
ownership,
anonymous CORS request policy,
bounded metadata/pagination, refreshed public tokens, streamed OPFS writes,
cancellation, quota, early EOF, owned orphan cleanup, transaction durability,
interleaved image preparation/upload and exact batch/create replay after
uncertain
ACKs. ZIP coverage includes classic Stored/Deflate, CRC/paths/duplicates, ZIP64
rejection, zero-only producer padding bounded to 4 KiB, metadata/retention
limits
and bounded reads on sparse 100 MiB/1 GiB/3 GiB sources.
Sparse sources are not real browser heap/storage measurements. A real internal
browser Shared Album download/verification is recorded separately; live gallery
mutation, Photos Links, metadata fidelity and desktop/mobile acceptance remain
in
`docs/ICLOUD_IMPORT.md`. Existing PDF/manual upload regressions remain required;
BASIC syntax/documentation alone does not execute these functional fixtures.

The project website has an isolated hosted suite:
`php scripts/audit.php --suite=website`.
It checks the explicit website-only artifact, all eight localized project
routes,
exact canonical, EN/CS/DE/SV alternate, English `x-default` and Open Graph URLs
under `https://phpgallery.site/`, release-bound references and required Chromium
at desktop, 390px and 320px
widths,
including native keyboard disclosure and focus, both presentation palettes,
composed 4.5:1 text contrast and unchanged screenshot bytes. A script-withheld
route checks native screenshot selection and static full-image links. Enhanced
routes check modal sources, arrows, Escape, focus restoration and viewport fit.
Missing Chromium is BLOCKED.
`.github/workflows/project-website.yml` owns this suite without duplicating CMS
regressions. Feature builds produce previews; reviewed main alone can deploy
Pages.
See [website maintenance and activation](website/README.md).

`installer_first_install_test.php` belongs to the central full/release PHP suite
and runs exclusively when the disposable MySQL workflow fixture is supplied.
It copies application/migration sources without configuration or runtime data,
starts an owned loopback server, and submits the actual `install.php` forms to
an
empty owned database. It verifies CSRF refusal, connection-only step one, a peer
holding the shared writer lock, pending-callback recovery on retry, the complete
migration ledger, administrator password verification, fresh layout defaults,
lock release, and HTTP 403 after completion. The disposable workflow wrapper
requires its PASS; an ordinary audit without that fixture reports explicit SKIP.

This guide applies to PHP Gallery Version 1.15.6. Release verification uses the
central audit runner's `release` profile as the single authoritative automated
qualification pass, plus any material environment-dependent/manual coverage
reported by that profile and the retained Version 0.97 coverage: recoverable
gallery-subtree deletion, restore, manual purge, bounded Empty Trash, crash
reconciliation, optional retention-based automatic purge, persistent protected
trash storage, and fail-closed schema readiness; recursive, resumable gallery
migration with bounded ZIP packages and imported child-tree reconstruction;
canonical map-marker photo-page fallbacks and in-viewer map navigation across
physical-gallery pagination, fullscreen split-map persistence, the canonical
Admin side-panel mutation envelope and completion coordinator, multi-context
postcondition verification, stale/out-of-order suppression, browser upload
pipeline safeguards, opened-gallery branch image counters and their
Theme/per-gallery visibility policy, progressive thumbnail dimension detection
and responsive compatibility, the Version 0.93 request-budget/TTFB behavior,
request-local database caching, resumable updater safety, updater server-policy
reconciliation, Admin test-run diagnostics, public media concurrency and cache
invalidation, clean-home URL handling, upload auto-renaming and inventory
behavior, the redesigned Windows uploader, the Windows HTTP monitor
schedules/protocol snapshots/report ZIPs, deployment exclusion rules, lightbox
detached-image cleanup, decoded-cache ownership, preload-generation
invalidation, navigation-transaction settlement, recoverable loading failures,
teardown/reopen cycles, public lightbox zoom and progressive quality promotion,
Shift+Left/Right ten-photo navigation, public Smart Gallery visibility,
presentation settings, cycle-safe placement/order evaluation, viewer account
privacy/access, collection sharing, bounded gallery benchmark diagnostics,
access intersection and pagination; multilingual gallery/photo content and
fallbacks; browser-local ZIP imports; progressive gallery and Smart Gallery ZIP
downloads; browser download symbol rendering; ordered migration upgrades;
complete deployment packaging; updater safety; the configurable public language
selector; configurable automatic-update discovery throttling; and the supported
English, Czech, German, and Swedish catalogs.

## Purpose

Retained Version 0.107 thumbnail acceptance: open a gallery editor, run **Create
all thumbnails** with and without **Include subgalleries**, and confirm only the
selected branch is processed. Confirm browser generation is initially selected
there and in the all-gallery Maintenance card, server generation remains
selectable, progress completes in place, and every gallery-editor tab still
responds after the Images tab is opened. For the Metadata Organizer, verify a
successful move changes the physical file location and an induced move failure
gives a safe reason while the pending journal remains available for
reconciliation. The central release audit owns automated verification; these are
manual browser and filesystem acceptance checks.
This project is a plain PHP gallery CMS without a formal browser automation
stack. Automated verification is centralized through `scripts/audit.php`;
focused commands documented later are diagnostic and manual-acceptance tools,
not a second test plan that agents should execute in addition to the audit.

## Public content widget foundation (#126)

`tests/public_content_widget_contract_test.php` is discovered by the
full/release PHP regression suite. The curated 48-case quick test list is
intentionally unchanged. Its no-database fixtures verify migration shape,
empty/draft defaults, known page scopes, seven normalized flow regions,
supported floating anchors and clamped input ranges, validated internal/HTTP(S)
links, rejection of executable schemes and unknown modes, and early denial of
non-public page types. Live database, Admin, markup and browser coverage belongs
to separate registered workflows: `public_content_widget_db_workflow_test.php`
verifies cross-field placement/width stale-revision refusal with independent
database connections, while `public_content_widget_admin_http_workflow_test.php`
exercises real Admin saves and preservation against the disposable database.
Hosted candidate preparation and the exact-candidate full matrix remain
authoritative.

## Issue #127 visual CSS editor contracts

`tests/public_visual_preview_workflow_test.php` exercises the disposable HTTP
boundary: same-origin marked stylesheet inheritance, invalid explicit marker
refusal, installed and saved `@import` refusal, no-write preview snapshots,
ordinary public-page behavior, image route privacy, and authenticated Anonymous
preview fallback to the nearest accessible gallery or Home. Its cyclic-parent
case uses normal access modes so structural validation must finish before
inherited visitor-policy walks. The real Admin workflow in
`tests/gallery_workflow_browser_test.php` switches a protected signed-in gallery
to Anonymous and verifies the accessible ancestor, preview/audience markers,
generic localized notice, unchanged CSS draft/Admin URL, zero mutation
requests, and Back restoration. `tests/theme_visual_editor_browser_test.mjs`
covers synthetic iframe lifecycle behavior, including pending-file/history
preservation and removal of the notice token from later navigation.
`tests/seo_request_guard_preview_test.php` verifies that only the exact
`visual_notice=anonymous_fallback` value with both preview markers survives a
canonical Home redirect; unknown values and mismatched markers remain subject
to canonical cleanup. The HTTP workflow follows the resulting destination and
checks its private no-store document response.
The strict no-write snapshot interval excludes the unchanged ordinary
password-gated gallery visit: a successful unmarked gallery response may
schedule attachment-usage reconciliation at shutdown, which intentionally
creates persistent per-gallery source lock files. That ordinary-access check
runs immediately after snapshot equality is confirmed.
`tests/theme_custom_css_rendering_test.php` covers server-rendered labels and
readiness hooks. These source tests do not substitute for the required
hosted candidate matrix or any separately requested manual browser
qualification.
`tests/theme_public_css_cascade_test.php` also covers public header icon actions
with screen-reader-only names and native localized hover tooltips, including
anonymous Admin login, anonymous preview/Exit preview, disabled Test run and
pending Updates. It preserves login return targets and the plain Admin page
fallback. Manually inspect signed-in and anonymous headers and the gallery-map
pin at desktop/narrow widths, including keyboard focus and 44px touch targets.
The public UX browser fixture uses the same icon-only preview markup while
retaining its strict no-horizontal-overflow check at 320px and landscape widths.

HTTP visual-preview failures retain their bounded stage/status context and
source location in `cache/test-audit/public-visual-preview-failure.json`,
without
HTTP/PDO response data or exception messages. Its semantic picture lookup
accepts DOMDocument's HTML4 nesting of HTML5 `source` elements while preserving
photo-card identity, media-URL and authorization assertions. Tag layout and
fullscreen fixtures report their measured geometry without weakening assertions.

## Database support evidence

The project-tested database/PHP representatives are MySQL 8.4/PHP 8.5,
MariaDB 10.11/PHP 8.5, and MariaDB 11.4/PHP 8.5. Their matrix jobs require the
disposable real-database workflow; a missing fixture is a failure in CI. The
separate PHP 8.1 job is source-only and does not qualify a database combination.
Other server series, including newer vendor-maintained or innovation releases,
remain unqualified until directly represented by required CI. See
[Database support](docs/DATABASE_SUPPORT.md) for status definitions, concrete
SQL assumptions, and upgrade guidance.

### Version 0.108 gallery creation and editor acceptance

Use a disposable, migrated installation with two administrator accounts and a
gallery containing a nested branch. The central **release** profile owns
automated regression; the following is the release-specific human
browser/upgrade matrix and must be recorded as actual evidence rather than
inferred from source tests.

1. Open the public gallery page as an administrator and use `+` on a root and on
   a child gallery. Confirm the right-side create panel contains only the name
   field, retains the intended parent, and offers bounded title completion.
   Accept a suggestion by keyboard and by pointer; dismiss one with Escape.
   Create a gallery and confirm the full editor replaces the create content in
   the same panel, the public page URL does not change, and the new gallery
   starts Unpublished.
2. On a narrow viewport and on a desktop viewport, switch through Identity, API,
   Access, Display and Media by physically clicking the visible tabs, including
   with a wrapped panel title and after scrolling. Confirm each tab reveals its
   own content, the panel remains open, and **Save gallery** stays reachable at
   the bottom while editing settings. Save, reopen the panel and confirm
   persisted values; the displayed public gallery/card refreshes without a page
   reload.
3. In Identity, verify that date/date range remains among ordinary fields, the
   description formatting `?` opens and closes with pointer and keyboard, the
   source language shows its flag, **Other languages** remains expandable, and
   AI gallery text is under Advanced. Save tags and a chosen language, reopen,
   and verify both. Check that a saved SimBrief identifier and language show a
   quiet pre-filled note in a later gallery editor.
4. With migration `202609250001_gallery_creation_preferences.php` applied, save
   a numeric SimBrief identifier and then a text pilot name as defaults; verify
   the obsolete alternate slot is cleared, each value is isolated to its
   administrator, and an unselected Remember option does not overwrite an
   existing default. Before applying the migration, confirm ordinary title-only
   creation remains available and an explicit request to remember defaults
   receives migration guidance without creating or editing the gallery. Treat an
   unknown schema-inspection result as unavailable for writes.
5. If SimBrief is enabled, import an OFP before creating a gallery. Check the
   editable description preview, private draft reference, 30-minute expiry and
   current-session ownership. Changing the identifier clears the reference;
   editing the description while a request is in flight preserves the user's
   text and refuses the stale import. After creation, verify the OFP and
   available route map attach to the new gallery. Simulate optional attachment
   failure and confirm the created gallery remains and shows a warning. Confirm
   an unavailable optional route-map schema does not claim a successful route
   write.
6. On the API tab, copy the upload endpoint and newly generated one-time API
   key, inspect clipboard feedback, and confirm the active-key list is omitted
   when empty and appears after generation. Revoke a key from the open panel and
   confirm the tab remains usable after its fragment refresh. In Access, verify
   compact visibility/password/share controls, the small NSFW checkbox and
   on-demand explanations. In Display, verify grid controls appear first,
   Picture Game is inside Advanced, and EXIF/GPS, card format, count badge,
   lightbox and responsive thumbnail bounds are available in that
   closed-by-default section. Save representative selections and reopen to check
   persistence.
7. Open the direct Admin create page with JavaScript disabled and confirm the
   normal POST path remains usable. Its More options disclosure contains folder,
   parent, visibility, date and less common toggles; the separate
   create-and-upload form still accepts files. On validation failure, confirm
   submitted non-secret values and parent context remain available for
   correction. Repeat a completed form submission with the same operation key
   and verify the replay ledger returns the first result rather than creating
   another gallery.

The relevant automated owners are `tests/gallery_creation_preferences_test.php`,
`tests/gallery_editor_creation_defaults_save_test.php`,
`tests/public_gallery_create_entrypoint_test.php`,
`tests/simbrief_create_draft_test.php`,
`tests/gallery_display_editor_layout_test.php`, the gallery edit concurrency
contract, and the registered panel lifecycle/browser fixtures. Their presence is
not a substitute for the migrated database and actual browser review above.


## Gallery photo-card formats and Display editor

`gallery_display_editor_layout_test.php` covers format round-trips, gallery
isolation, invalid explicit writes, legacy normalization, native radio choices
and the compact group layout. Its `--render` mode supplies presentation-only
markup to `gallery_display_browser_test.mjs`: production styles, wide/narrow
crop geometry for both picture structures, default crops, help dismissal,
isolated switch requests, retained text/revision and uncertain-save replay
refusal. Renderer source promotion remains covered by its existing tests.
The disposable database browser journey opens the navigation group's native
breadcrumb disclosure and verifies the real panel save, persisted radio choice
and unchanged document identity through the production handlers.
`breadcrumb_workflow_integration_test.php` additionally covers real format
persistence, sidecar/Trash recovery, invalid-format atomicity, isolated switch
authority and stale-revision refusal. These functional/browser cases run in
hosted FULL; feature BASIC alone does not execute them. Hosted qualification
remains authoritative; local visual review is separate evidence.

## Qualification lifecycle (#235)

Feature pushes and the final squash use BASIC: PHP and
JavaScript syntax plus complete documentation for named declarations only. BASIC
does not run regression suites, Node runtime tests, browser tests, database/HTTP
fixtures, WinApp, package qualification, debt inventories or functional checks.

After feature work is reduced to one authored commit S on top of develop P, the
maintainer selects main or the feature workflow ref and source branch with
Actions
**Integrate into develop**. The selected feature's actual tests execute without
prior main installation. The action rejects unsquashed history. It runs the
central
FULL profile once on final candidate A; only a passing exact-A matrix allows its
automatic fast-forward to develop. Agents do not write protected branches.

Release preparation starts from A and produces B with notes, all four
locked-toolchain manuals and PDFs, inventory and manifest. Protected develop is
the qualification boundary: release does not rerun source audits or reopen older
FULL/BASIC archives. Build integrity and a conditional WinApp installer remain
assembly responsibilities. Human release-PR
approval, protected main merge M, tag, draft and publication ownership remain
unchanged. A pure post-release fast-forward to Q adds no source and needs no
second FULL run because the release records its qualified develop source and
completed assembly; parallel develop work still blocks it.

Successful FULL is sealed before publication. Use `qualify_only` to retain it
without a develop write, then `qualified_run` to integrate identical inputs/base
without another FULL. Historical records keep their original readers.
Installation
and actual hosted acceptance remain separate from a green fixture. See the
[current contract](docs/CI_COVERAGE_REUSE_CONTRACT.md).

## Central Audit Runner

### WinApp diagnostics

Open **WinApp diagnostics** in GitHub Actions, select the branch and choose a
`profile`. The workflow runs on demand from
[`winapp-gallery-sections.yml`](.github/workflows/winapp-gallery-sections.yml)
with read-only repository permissions and binds evidence to the selected
commit. Each profile has a separate concurrency group per branch.

| Profile | Hosted coverage |
| --- | --- |
| `gallery` (default) | Complete Windows Qt gallery partitions. Set `visual_baseline` for Qt screenshots or `installed_updates` for upgrade tests. |
| `ui-regression` | Complete WinApp partitions on Linux/Xvfb and Windows with required Qt dependencies. Set `source_policy` to include the Python import policy and PHP regression fixtures on Linux. |
| `command-help` | The central `winapp-command-help` suite on native Windows and macOS. Reports require every selected search, locale and Qt case to pass. |
| `watcher-recovery` | Shared source contracts and complete WinApp partitions on Linux and Windows, with native recovery evidence on Windows. |
| `browser-diagnostics` | The central Chromium `browser-map` suite and its reports and screenshots. |
| `source-contracts` | Read-only shared whole-tree source-contract audit on Linux with optional candidate and comparison-base SHA inputs. |

Select `source-contracts` to run the shared inventory and source checks. To
measure an immutable source revision from the working branch, dispatch:

```text
gh workflow run winapp-gallery-sections.yml --ref <working-branch> -f profile=source-contracts -f source_contract_candidate=<sha> -f source_contract_base=<sha>
```

The candidate must be reachable from the selected workflow commit. The
comparison base must be a distinct ancestor of the candidate. Both inputs use
full commit SHAs. The defaults are the workflow commit and its merge base with
`origin/main`. An explicit candidate uses its own merge base when the base input
is empty. The job retains reports as `source-contracts-<audited SHA>` and binds
the audit to the checked-out candidate through `PHP_GALLERY_AUDIT_CANDIDATE`.

The `browser-diagnostics` profile retains the central `--suite=browser-map`
reports and screenshots for the selected feature SHA. Interactive fixtures
activate their browser tab with `Page.bringToFront` before trusted input.
Native fullscreen coverage requires the real `document.fullscreenElement`,
and refusal fails. Integration qualification uses the complete FULL matrix.

### WinApp flight overlay qualification

The WinApp unittest partition exercises the loopback transport, durable profiles,
canonical projection and native editor. Run the focused owners from the root.

```sh
PYTHONPATH=winapp python -m unittest discover -s winapp/tests -p 'test_overlay_*.py'
PYTHONPATH=winapp python -m unittest discover -s winapp/tests -p 'test_qt_overlay_*.py'
php scripts/audit.php --suite=browser-map
```

The required Chromium fixture opens composed, pinned, standalone and private
preview targets through the shipped HTTP transport. It compares geometry and
widget identity across telemetry, phase transitions and a listener restart,
and verifies offline map, landing and statistics output. Native tests check
the first OBS setup view in English, Czech, German and Swedish, the source
URL and keyboard copy, and recovery of displaced windows. Inspect the
Settings and flight entry points, the designer and its companion dialogs in
the WinApp theme. Use actual logical work areas for desktop and notebook
sizes. Repeat critical views with `QT_SCALE_FACTOR=1.5` and check resize,
splitter allocation, the visible actions and the reopened geometry.

Factory profile tests resolve inherited layout visibility for every supported
phase and verify that a new copy preserves existing publications and drafts.
Chromium exercises the factory default with simulated phase changes, verified
contact through taxi, missing plan values and stale telemetry. Projection
regressions cover contact identity across bounce, renewed flight and a new
session.

Record actual OBS Browser Source acceptance separately from Chromium coverage.
In OBS, verify true transparency over a simulator capture, configured
dimensions, a source reappearing after scene changes, WinApp restart and the
manual refresh recovery when OBS first loads while WinApp is offline. Verify
the test source with the simulator closed and separately with an active
recording. Real MSFS 2020 and 2024 sessions are needed to verify touchdown and
final post-flight parking across representative airliners and GA flights.
Use the existing gallery diagnostics frozen build to qualify package
collection and native Windows startup. [Overlay behavior](docs/WINAPP_OVERLAY.md)

### WinApp gallery controls

The native Qt gallery link cases check the ellipsis beside the address and
retain manager and header screenshots at desktop and minimum window sizes.
They cover checkmarks on live and saved pairings, verified switches, a failed
switch with the current site retained, and a Windows startup profile with a
different upload destination. The startup fixture checks the previous album
and the original upload mode. The fixtures use synthetic sites and grants.
The Qt picker regression checks the desktop and narrow action geometry,
rejects a different browser account and selects the original gallery after a
valid upload grant. The loopback authorization fixture checks the normal
Connect action's upload scope. The profile fixture admits an unstarted preview
and preserves refusal and unchanged bytes when a queue or start is present.
The contextual Watcher fixture checks that preload cancellation happens
before selection and that the action asks no desktop confirmation.
For installed Windows acceptance, pair two real sites, visit an album on the
second, close and reopen WinApp, then switch to the first with its saved approval.

The default `gallery` profile runs the complete canonical Qt WinApp partitions
on the selected candidate. With `visual_baseline`, provide a distinct full SHA
that is an ancestor of the candidate; the workflow runs the same complete Qt
suite on both exact source checkouts and retains each side's identity, audit
report, diagnostics and screenshots. A failed or invalid ordinary report fails
the corresponding job. The central audit owns canonical discovery and exact
partition coverage. These diagnostics use disposable runners.

The hosted Windows first/second diagnostic segments use the same complete
canonical plan, with the existing eight contiguous selected-ID chunks for
`QtBackendTests` distributed across distinct children. Each partial report is
marked `windows-qt-split-v1` and carries the full canonical ID list; the PHP
validator checks the exact segment size, canonical subset, disjoint Qt chunks
and whole-class ownership. Collection rediscovers the current suite, rebuilds
the weighted plan, and accepts only matching segment artifacts from the same
source SHA, comparison base and workflow attempt. The collected report must
prove the exact full ID union and all eight Qt chunks. Archived unmarked
schema-one reports retain their historical validation rules.

Candidate `3853fc14`'s latest Windows second-segment audit timed out one child
after `WatcherRestartNativeTests.test_qt_late_saved_finish_recovers_inside_responsive_shell`
completed in 18.728 seconds and the next native restart journey began. That
shard also held a Qt chunk and many transport cases. The restart class now has
a 600 equivalent-case weight in the unchanged greedy planner, reserving a
separate shard for its three long native journeys. This is a balancing change
only; the complete class, child deadline and report requirements remain.

The hosted Linux `ui-regression` and full `watcher-recovery` steps opt in to
`PHP_GALLERY_AUDIT_WINAPP_LINUX_QT_SPLIT=1`. The coordinator keeps the existing
fourteen outer partitions and assigns the complete `QtBackendTests` inventory
to the same eight canonical contiguous chunks used by the native validator.
Its `linux-qt-split-v1` report is full-only: PHP requires the exact complete ID
union, all eight Qt chunks and whole ownership for every other class. The
setting is scoped to those two Linux audit steps; portable/default, Windows and
immutable-baseline plans keep their existing behavior. No tests or cases are
excluded and child deadlines stay unchanged.

The manual `installed_updates` input is independent of `visual_baseline` and is
off by default. Windows builds the exact candidate with Python 3.14.10 and
`winapp/requirements-build.txt` and a test-only successor from the same
source with the next WinApp patch number. The second version exists only in
the disposable build copy and its Actions artifact. The central audit verifies
both installers against their own size and SHA-256 descriptors.
For a fixture-only repair, `installed_build_run` can adopt both installers
from a prior successful build job on the same branch. The diagnostics workflow
authenticates the original run and checks the build inputs against the current
revision, excluding only the live qualification driver and its fixture feed.
The report records the original build SHA and run alongside the current test SHA.

The installed updater lane authenticates the published WinApp 2.4.0 from
Gallery `v_1.14.0`, including its pinned release commit, installer asset and
metadata. It starts the real launcher in an isolated profile, opens Updates
through the visible native Qt control and uses the ordinary Check/Download/
Install flow. The installed binaries retain their regular HTTPS and digest
checks. A closed loopback fixture delivers the exact candidate installer
and metadata with certificate trust scoped to the test process environment.
Native UI Automation invokes Install and handles its confirmation from two
clients so the first invocation can wait inside the modal dialog. The report
retains milestones and the first failure through fixture cleanup.
The test observes the actual helper handoff, the original processes exiting,
automatic restart, the installed PE version, preserved durable profile and
normal Close. Setup and restart events and a redacted startup excerpt are
retained for each journey, including when the replacement window fails to
appear. The corrected journeys also run when the published first hop fails.
A proven refusal from the legacy shutdown probe is retained
as `LEGACY_SHUTDOWN_REFUSAL` with its safe native evidence and original
version.

Two additional installed journeys use the corrected candidate and the
test-only successor. One allows ordinary closure. The other holds a real
installed launcher image and a same-named unrelated image in separate
fixture-owned processes. The test uses the standalone Qt Force Quit button,
requires native exit of the held registered image, and checks that the
unrelated image remains live. The source and installer hashes and the actual
shutdown events are retained in the central report.

The historical WinApp 2.1.2 and 2.2.1 scenarios retain their installer
compatibility and stale runtime coverage. The 2.2.1 case stages its frozen
helper after closing the original application. These cases seed partial
Qt plugin residue and verify preserved profile and archive bytes. Portable
regressions exercise transient native faults, process-object identity,
duplicated clicks, safe Setup refusal and the Watcher continuation contract.
The native installed runs use only synthetic profiles on disposable Windows
runners. They do not establish the cause of the originally reported error.

With `visual_baseline` alone, the registered `winapp-frozen-installer` audit
still runs once on the exact candidate with `PHP_GALLERY_FROZEN_BUILD_ONLY=1`.
Its candidate setup and metadata artifact follows the same frozen startup smoke;
it does not install the candidate or qualify installed lifecycle behavior.

The current Issue 445 source jobs install `winapp/requirements.txt` into clean
Windows, Linux and advisory macOS Qt environments and run `pip check`. The
Windows job checks out the pinned WinApp 2.1.2 source alongside the exact
candidate, then requires canonical discovery, baseline inventory and complete
Qt partition evidence. Its final job gate consumes the audit step result after
the diagnostic artifact is retained. The suite also retains native Settings
captures and covers Qt Quick rendering, JPEG/WebP decoding, stale authorization,
cache reentry, slideshow, preference rollback and application readiness.
Startup crash, hang, invalid preferences and retained-work protection use
isolated profiles and subprocesses. The saved-browse restart fixtures use the
shared Qt profile drain so deferred close, window layout and Activity writers
finish before their temporary profile is removed. Linux software rendering
and advisory macOS source execution are reported separately. Issue 446
documented the historical Tk-to-Qt transition; its cross-backend switch and fallback checks
are retired with the removed Tk implementation. WinApp now has one supported
Qt interface.
Historical pre-2.2.0 benchmark and visual-parity record (not a current
test invocation; the dual-toolkit drivers are retired):
On the issue 445 feature branch, `[gui-compare]` at the start of the commit
message requests all six paired Photos cells. `[445-bench]` selects the
2,000-photo warm diagnostic. The paired driver verifies the stable Tk module
roots and records newly visible thumbnail publications during each measured
jump. The 2,000-photo warm cell also includes the paired durable synthetic
Import workload, with 50 ms minimum spacing between item admissions and
both durable transitions for each item. Native Import samples use the same
90-second process cap and fail after 20 seconds without confirmed progress.
A `[445-report]` run with the full comparison requires the six exact Photo
cells, Import measurements and the native soak heartbeat.
The native Settings case reads the effective accessibility names and checks
the complete focus chain and Tab traversal on the visible form. The real Tab
events follow the platform's keyboard-navigation policy, including the macOS
text/list mode. The icon case compares the Qt raster and the shared artwork at
twice the logical density.

The P6 visual lane starts native Tk and Qt windows in independent processes on
the same runner and restores the same synthetic profile inputs. It records
client geometry, display and DPI metadata, exact source identity, visible
action geometry and paired workspace images. The English and Czech scenarios
require the actual semantic state, displayed controls and valid profile seed.
The Lightbox captures check the opened photo's grid selection. The existing
native scene test opens with keypad Enter, preserves the
selection during navigation and verifies the grid after Escape. Photos
failure and Watcher recovery captures retain their sanitized activity context.
On Windows the fixture positions the normal Tk client clear of the taskbar
before capture so the complete footer remains available for comparison at the
same requested size. Native maximize is still exercised separately.
At standard Flight size, each backend also opens its real Saved Flights archive
over the same seeded completed local session. The supplemental evidence records
the visible session row and shared action-caption order alongside the unchanged
Flight progress image; the fixture does not generate a PDF or upload a report.
The pending Watcher pair uses its own identical durable seed on both frontends.
The browser approval fixture holds its synthetic callback until the native
Cancel action releases it. The Czech HTML includes paired images, individual
findings and raw evidence. For visual opt-ins, macOS runs these captures on a
fresh runner after downloading the exact ordinary audit artifact; the central
audit binds its source SHA, runtime and delegated test IDs before running the
visual children. The visual lane preserves macOS privacy settings and native
system prompts. If an ordinary macOS native Qt child is still alive two
seconds after its report appears, the harness samples its native stack within
the same deadline. An overdue child still fails the partition.
The shell benchmark also records CPU time and
Qt scene signals in settled idle, inactive workspace, minimized and supported
tray scenarios independently of the longer worker-event soak.

The installed update lane also verifies a native linked profile. A disposable
loopback owner grants the test account through the normal linking, credential
and upload-mode services. The qualification drives the installed app's native
controls to reconnect the exact upload target in the installed Qt workspace.
It checks that browsing-grant restoration and upload-target admission remain
separate and disposes only of the fixture's vault entries.
The installed test authenticates GitHub repository metadata with the runner's
read-only token, then removes it from the environment before launching Setup or
WinApp. Release assets still require their original checked size and digest.

A Qt lifecycle fixture holds an admitted synthetic AI worker during restart.
A native Import fixture uses the existing preflight, accepted job binding
and worker termination path in an isolated profile. It holds the upload at a
synthetic transport boundary while testing Pause, Resume, Cancel and restart,
then verifies that retry reopens the same job ID with a new generation.
The native local PDF fixture uses a stopped synthetic flight, the existing
workspace lease and report finalization worker. It holds the renderer while
attempting restart and verifies the earlier report and completion bytes.
Recovery admission verifies that a safely queued Import can change frontend
under the exact saved legacy binding. A foreign binding or unverified FIFO
head withholds recovery and preserves the complete journal bytes. Startup
fixtures open Qt on ordinary and unverified update restarts with an old
Watcher marker and verify the original bytes and absence of work writers.
The native source fixture starts real Qt through the saved backend choice
with the old marker in place and observes first-frame readiness.
Capture admission reads the original Watcher journal without publishing a
new cutoff or dispatching. Native Watcher widgets exercise Start, live
telemetry presentation, the restart barrier and explicit retained Interrupt.
The native Finish fixture runs the actual empty screenshot FIFO and
recorder lifecycle with a staged synthetic SimBrief plan. It verifies the
ordinary restart checkpoint, same recorder identity on resume, one-use
consumption and the original terminal journal, plan and attached OFP. Reset
then verifies the cleared Watcher target and retained original, OFP and API key.
The settings fixture checks that only edited fields reach the profile owner.
The Qt storage fixture uses both shared cache snapshots and verifies that a
failed quota save restores the observed value and reports the failure.
The upload selection fixture verifies the linked target carried to preflight
and refuses a missing linked grant even when a saved API key exists.
The rolling consent fixture verifies the exact non-secret restart hint, one
native vault publication and renewal, plus cancellation and account mismatch.
The native backend startup fixtures retain the bytes of an interrupted Import
whose saved source and digest match and preserve a stopped flight's partial
report. They also check refusal with unverified source or recording evidence.
The Photos Watcher fixture checks explicit selection, the temporary key
handoff, and retirement of an unused key after a refused start. The capture
owner fixture checks a report writer's barrier and retry of the exact key
after an unconfirmed closure.
The Qt creation fixture checks root and child creation after a stopped
Watcher's key closure fails. It also verifies that in-flight closure blocks
creation and the failed closure still blocks starting a replacement approval.
The Qt gallery-menu fixture checks native headings, icons and the first actions
in desktop and narrow windows. Clicking View online gallery uses the exact
context row and approved installation. The hosted Qt artifact records both
Czech menu sizes. The Gallery HTTP fixture covers browser Admin authorization,
the canonical redirect and the rendered child gallery.
The saved flight fixture checks exact active Watcher binding, stopped recording
evidence, and use of the shared worker for new PDFs sent to that destination.
The Qt Photos fixture restores an account's saved tree without a preference
write, then verifies explicit gallery selection and in-session photo focus
after returning to a recent gallery.
The Admin fixture opens the photo menu and its tile-anchored confirmation
for the exact selected batch. It checks Escape and Cancel, permission loss
before final confirmation, one-shot dispatch even after an ambiguous reply,
read-only catalogue reconciliation and the Admin-only metadata boundary.
The paired visual fixture compares the caption and action order in each actual
client window and checks the Qt confirmation initially focuses Cancel.
The Qt Import detail fixture checks the real disclosure, both thumbnail
choices, bounded review columns and current stable row identity under a
partial revision. The shared preflight summary test covers accepted bytes,
unsupported groups, bounded archive and warning previews, and absent local
thumbnail support. The native paired shell case checks the Import source and
primary actions against the visible scroll viewport.
The Qt presentation fixture verifies the authorized slideshow preset, an
exact track transfer, pause, and temporary file cleanup on lost permission.
Its native output boundary is doubled, so it does not establish physical
speaker output.
On macOS the same canonical Qt test IDs run in a child with its own Cocoa
application. The outer partition consumes the existing audit report for
those IDs, retaining complete identity coverage without mixing Tk's and Qt's
native application classes in one process.
The restart requests stop once and retains the current window until the
worker exits. The real worker's mode and request fences remain in the shared
WinApp regressions.

The same central frozen-installer suite builds the standard Windows setup
from one spec with `winapp/requirements-build.txt`. The package evidence
records the actual PyInstaller, Tcl/Tk and wheel versions. The suite installs
the candidate to a disposable directory and
verifies one executable and one Python runtime, a default visible Tk window,
actual Settings switches in both directions, and first Qt frame and normal
close. A byte-distinct ABI-compatible Qt Core DLL proves library replacement.
Missing Qt DLL and platform plugin fixtures verify Tk fallback and repair
through the same setup. The runtime lookup excludes externally installed
Python and Qt paths. The suite checks Qt licenses and corresponding sources
along with app-local VC runtime imports and provenance.
Portable release fixtures verify the shared asset and descriptor. The native
Qt updater fixture validates installer bytes, refuses installation during
active work and closes only after the existing helper boundary is ready.
Continuation admission also rejects a foreign helper nonce or wrong version
and preserves the original queue bytes.
The portable startup fixtures verify that the idle Qt updater saves its
restart policy before launching the helper. A valid ticket from an older
updater with an admitted idle profile reports Qt ready with Watcher idle.
The native gallery fixture captures the Legacy Tk notice and action in
desktop and narrow Photos layouts and exercises the coordinated restart
callback.

The same opt-in suite verifies installed updates using the published WinApp
1.7.1 onefile setup and the published WinApp 2.0.0 onedir setup from Gallery
release `v_1.8.0`, plus one hosted common onedir setup built from the exact
candidate's tracked WinApp version. The PHP audit verifies the candidate setup
descriptor and complete SHA-256 before passing that one artifact to the update
harness. The harness obtains and authenticates both published predecessors
itself, then runs the upgrade journeys and retains a sanitized per-scenario
report. The installed journeys, native credential sentinel and active-Watcher
continuation use disposable profiles and source folders.

For the installed Tk-to-Qt Settings switch, the harness sends the real
`Ctrl+Shift+B` shortcut and waits within the existing `INSTALLED_SMOKE_SECONDS`
deadline for the exact-PID marker `Desktop backend picker focus ready; pid=<pid>`.
The marker is emitted only after a one-shot post-idle check confirms the real
Settings combobox is `root.focus_get()`; the harness then sends the selection
keys and verifies both the saved choice and restart prompt. A fixed delay alone
does not establish focus. The Qt-to-Tk switch path is unchanged.

The same hosted workflow admits the paired Photos comparison for an
explicit comparison checkpoint. The central `watcher-tk-performance`
suite retains exact workload identity, raw child samples, runner/API facts
and paired intervals. This diagnostic measures decoded data, provider
publication and frame or idle-paint proxies for an equivalent viewport under
synthetic transport. Its reports include actual dependency versions obtained
through the same application manifests and constraints as the production build.
`winapp/requirements-benchmark.txt` supplies the separate process sampler.
The prepared qualifier checks that the Windows build, source and paired Photos
use the same relevant versions. Physical frame rate and GPU memory require
separate measurements.

The central complete WinApp discovery covers gallery controls. The read-only
`watcher-recovery` profile of **WinApp diagnostics** can run its serial
partitions on Linux and Windows for an exact selected feature SHA and retain
native screenshots. Protected integration separately owns canonical preparation,
independent BASIC, shared source contracts, Chromium and real database coverage.
The temporary Issue 385 development workflow was retired after qualification.

`test_gallery_controls.py` covers complete reverse paging and newly inserted
photos and resumable quota waits, persistent gallery/account isolation,
fresh full editor baselines,
single-use raw revisions and automatic field-intent reconciliation. Cases include
lost acknowledgements, definite revision conflicts, late first commits, changed
unknown state, rejected authority and cancellation. Unknown changed revisions
must never cause another automatic write.
Metadata progress observers also hold 500-, 2,000- and 5,000-photo scans
between validated pages, checking cumulative counts, complete reverse ordering,
cancellation and retained-cursor resumption. Invalid pages publish no progress;
observer exceptions cannot change a successful metadata read or its existing
single safe header-timeout retry.

`test_gallery_load_progress.py` exercises real Tk progress controls and the
mounted viewer through the existing complete WinApp discovery. Held newest-first
scans use 500, 2,000 and 5,000 descriptors with both renderers, observing count
updates and native bar animation before releasing the request. During the
existing animation window the observer checks every pumped Tk event turn, so
a return to the original indeterminate value preserves the observed motion.
Only presented visible thumbnails contribute a determinate fraction. Small
oldest-first reads, cached reopen during a held refresh, manual quota Retry,
safe header-timeout retry, transient thumbnail waits and viewer cancellation
retain their owner behavior. The coalesced count slot stays outside the photo
result queue, and stale generations cannot repaint the current indicator.
Native captures check painted progress and its drop shadow within the mapped
renderer at both widths. The held-metadata screenshot allows up to 0.5 seconds
for Windows to compose the shadow, then asserts its painted pixels.
Component checks cover elapsed/last-progress text, unknown delays and terminal
cleanup.

The same discovery exercises retained panel switching with native notebook
and scroll widgets, stable header geometry during Watcher transitions, steady batch
admission, localized Settings persistence, centered modal bounds, focus
restoration and updater progress. The Windows shell tests retain screenshots
and selection-to-mapped-idle samples under
`cache/test-audit/winapp-shell/`. The updater fixture compares client,
dimmed backdrop and shadow pixels. The header fixtures check that switching
Photos and Watcher keeps the link address, requested width and row placement
stable with the compact gallery-picker and disconnect icons.
The switch samples are software
timings from a populated fixture, with repeated mutations checked separately.

The `ui-regression` profile of **WinApp diagnostics** runs this feature on
Windows and Linux/Xvfb, bound to the exact event SHA and its immutable
`origin/main` merge base. Its artifact contains the actual Tk desktop/narrow
phase screenshots under `cache/test-audit/gallery-load-progress/` alongside
the complete central audit report. These synthetic fixtures and bounded
widget/queue checks do not establish physical display latency, installed-client
acceptance, live server recovery or a statistical CPU/RAM comparison.
`test_gallery_retry_progress.py` joins the real thumbnail session, owned fake
HTTP boundary and mounted Tk viewer for HTTP 502, HTTP 503 and response-header
timeout recovery. The existing session regressions separately retain exact
attempt counts, gate release, refusal/manual-wait cases and observer failures.

The Watcher recovery owners also cover **Photo is OK — upload**. The actual
coordinator and FIFO consumer retain exact-head/source/target validation,
one-use approval and the previous unknown attempt. Normal duplicate checks
still apply. A failed linked-history save cannot release approval from an
unpersisted in-memory archive; fresh-state intent repair commits it once.
Native review tests exercise the enabled action without a receipt,
desktop/narrow English and Czech layouts, coalesced clicks and stale decisions.
Local review is available while a comparison preview request remains pending.
The Windows job requires the existing recovery screenshot capture and retains
its English/Czech desktop/narrow PNGs under `cache/test-audit/watch-recovery/`.
These fixtures do not upload files to a live gallery.

Factory-reset regressions in `winapp/tests/test_watcher_continuation.py` exercise
confirmation cancellation, a held Watcher transport, queue cleanup across
destinations, corrupt completion data and retry after a failed write. They
verify persisted defaults and explicit reconnection, preserve original media,
reports, Import state and logs, and assert safe waiting and terminal diagnostics.
`winapp/tests/test_redesign.py` checks the icon and Watcher-tab action wiring.

`app_linking_gallery_edit_test.php` exercises the real metadata service with
isolated persistence boundaries: one-field saves, unchanged peer columns,
pre-commit rollback, revocation and post-commit sidecar uncertainty. Existing
disposable linking tests retain real SQL/grant qualification.
The native Windows fixture exercises actual anchored editors and grouped
menus, repeats A/B/A/B title edits without remounting the viewer, retains an
editable unresolved draft without reload actions, and captures desktop/narrow menu and
information screenshots under `cache/test-audit/gallery-controls/`.

The native Qt title-editor scenario keeps a linked Watcher active while it
renames an unpublished gallery. It checks accepted-write ownership, live
capture, the returned title and the blocked disconnect and conflicting actions.
The disposable MySQL/MariaDB gallery edit fixture moves a protected subtree
through the actual Picture manager route and checks stable IDs, visibility,
destination ownership, original bytes and refusals, including a pending
visibility recovery in a descendant. The catalog-picker browser
fixture submits the committed destination and verifies the in-place refresh.
Its desktop and narrow panel screenshots are under
`cache/test-audit/picture-manager-move/`.
These fixtures do not establish an installed-client upgrade, target-host
sidecar failure recovery or production account consent.

The native preload-dismissal regression closes cancelled, complete, partial and
failed results, repeats worker polling, gallery remounts and desktop/narrow
resizing, and verifies that an explicit new preload restores progress. Final
cache accounting still runs after dismissal. Screenshots are retained as
`cache/test-audit/preload-dismissed-desktop.png` and
`cache/test-audit/preload-dismissed-narrow.png`.

### Watcher uncertain-head recovery

Select `watcher-recovery` in **WinApp diagnostics** to check the exact feature
SHA through `scripts/audit.php`. It runs `--profile=source-contracts` separately
from `--suite=winapp-partitioned` on Linux and Windows. The WinApp job uses
the registered serial partitions for complete discovery. Feature BASIC owns
the required source result.

Aggregate partition reports use the canonical complete-discovery settings even
when a child fails or is missing. Child-only `partition_selection` remains in
the original child report; the mandatory partition proof separately records
incomplete coverage, duplicate IDs and adverse outcomes. Normalizing aggregate
metadata never changes those failures into successful coverage.

`test_watch_recovery.py` exercises the durable decision model, exact head and
generation checks, separate skip counts, linked/pipeline ownership, interrupted
publication repair and preserved originals.
`test_watch_recovery_integration.py` uses the actual Watcher, linked history and
native leases with a synthetic transfer boundary, including first dispatch of
the blocked new source, receipt mismatch and repair after linked publication.
It also checks that remote comparison stays with the bound target and drops
cancelled or rebound results without changing the original source or journal.
The combined 503 fixture replays acknowledgement 443, an ambiguous dispatch
of 444 and 80 later accepted originals. It checks the exact journal bytes
across read-only inspection and verifies that only explicit skip admits 445.
The existing Qt backend matrix runs the native uncertain Finish and comparison
case in `test_qt_backend.py`. It verifies action availability at the transport
boundary, a loaded local preview while the comparison is working, and that
the comparison leaves receipt confirmation unavailable. Distinct preview
pixels carry through to the two native labels. At 420×390, unbroken target
identifiers and filenames must wrap without a horizontal scrollbar, while
vertical scrolling keeps both preview images reachable above the fixed decision
controls. The desktop and narrow captures are `watcher-review.png` and
`watcher-review-narrow.png` in the Qt native artifact.

The opt-in Windows SimBrief preview in `issue-445-winapp.yml` retains
`01-nacist-simbrief.png` and `02-simbrief-nacten.png` for review. The
`[simbrief-preview]` commit marker enables it on the SimBrief feature branch.
The central `winapp-simbrief-preview` suite checks the exact named Qt case. It
supplies the same synthetic linked Photos view to both captures and drives
the actual load action.

The Finish fixtures distinguish unknown results, known blockers, and scheduled
transport retry. The manual upload overlap fixture keeps the exact same-target
uncertainty marker for identical bytes and for a changed original. It checks
the warning, retained source bytes and refusal before network dispatch.
`test_child_termination_restores_uncertain_head` terminates an isolated Python
child after the write-ahead dispatch record has been persisted and read back.
It verifies the uncertain head, successor order and both original files after
a new owner restores the journal. Physical suspend and power loss require
separate evidence.
Restart recovery fixtures cover the Photos action and queue refresh when the
worker is absent, coalesced exact-target verification, and local closure under
the native pipeline and target leases. A failed plan write retains the original
file and journal and can be retried after the queue marker was already written.
The diagnostics fixture checks that a later successful inspection leaves the
earlier fixed HTTP refusal in the support snapshot. Closure fixtures check
distinct reasons for the blocked pipeline lease and failed plan publication.
The Qt recovery fixtures distinguish receipt confirmation, explicit skip,
earlier-blocker review and cancellation. The hosted Windows workflow runs the
native Qt cases. Source assertions and synthetic native screenshots do not
establish installed-client or production behavior.

The `WinApp diagnostics` workflow's `watcher-recovery` profile has an opt-in
`watcher_liveness` selection for focused native Windows Qt lifecycle coverage.
It runs the exact centrally declared `winapp-watcher-liveness` suite and fails
if any selected test or fixture skips. The normal
profile continues to run the complete Linux/Windows recovery partitions.
Focused process-restart cases run in the separate `restart-qt` job on that SHA.
This keeps the native restart, tray and retry timing within the existing audit
limits and retains every selected test.
When a selected audit case belongs to a native Qt fixture class, the delegated
child receives the same validated selected-ID file and executes only that class's
requested canonical IDs. Full discovery still runs the complete class. Both modes
require an exact child report, so the delegation cannot widen a bounded selection
or count missing child cases as success.
The native Qt Watcher workspace case opens a synthetic gallery and watched
folder with an active capture. It verifies the page and tray Start guards,
the pending queue caption and the order and equal width of the cards. The
ultrawide and narrow cases assert zero horizontal scroll and record
`watcher-workspace-ultrawide.png` and `watcher-workspace-narrow.png` in the
native Qt artifact. The test continues through exact pending upload review.

The focused selection exercises partial Photos thumbnail recovery in the native
viewports. The Qt case keeps both fixture cards in the native grid, opens two
successive details while physical completion is held, and retries the missing
thumbnail after the Lightbox closes and the previous owner releases. The
legacy no-delay throttle retains its manual path. A virtual
clock verifies monotonic wait, physical completion, coalescing and capped
backoff at the shared retry owner.
The native Qt catalogue regression holds a typed transport release, retries the
same authorized album, and checks that a new row leaves the open Lightbox and
current selection intact. The status shows the next retry and then the held
prior read. Changing albums drops the earlier retry.
Qt Support exercises a held update check and installer checkpoint. It reads a
bounded current phase and age, keeps the previous sanitized failure after a
new check, and excludes raw exception messages. A blocked installer checkpoint
keeps its exact helper ticket and prevents launch.
Optional cleanup of a superseded Qt installer session uses its same marked
directory on a separate lane. A native held cleanup checks that exit and other
pages remain available, the exact old private session is eventually removed,
and an installer already handed to the shell stays available.
The focused Qt Reset fixture confirms once and holds an injected SimConnect
setter under the current UTC manager. It verifies a native heartbeat, fenced
corrections and exact original bytes before the setter releases. Only then can
the actual Watcher command finish removing the owned queue. Windows filesystem
identity uses the platform loader while only the UTC module sees the simulated DLL.
The language tests hold and refuse a local preference write. The native event
loop services a heartbeat while the previous saved value stays effective
until exact readback. Later preserves the running Qt session. A permanent
language preference refusal retains the exact saved file and the editable
selection with one inline message.
The restarted native Qt Import also holds the exact next upload response while
the independent thumbnail preference encounters and recovers from sharing
refusals. Photos and Activity each service a heartbeat with both owners alive.
The fixture samples cached Support at two virtual Import ages, records exact
FIFO bytes and dispatch count throughout the hold, and proves the preference
can verify before the transport releases. Retry and GUI clocks stay real.
The Qt startup Import check injects a temporary refusal at the strict state
reader. The native shell holds its recheck while Photos stays selected, then
makes the exact paused job available without an upload admission or page
switch. Permanent and malformed refusals retain the existing safe boundary.
The native Flight preference case holds post-command readback outside Qt,
checks a heartbeat and keeps the last known selection after an unreadable
result. An unrelated capture command performs zero preference reads.
Shared Flight settings also test a refused file sync with exact old bytes, a
replace that succeeds before its reply is lost, and denied or missing reads.
Qt Support samples the existing profile recheck's scope, age, physical reader
and next observation while storage is held. The same field clears on success.
The focused selection exercises recovery without operator action for a verified
restart and retains ambiguous uploads for review on the native Qt restart.
The retired `watcher_workload_baseline` job pinned the earlier runtime and
recorded both source revisions and the exact workload fixture hash. Those
results remain historical diagnosis in [Watcher liveness](docs/WATCHER_LIVENESS.md).
Current qualification runs the current Qt fixtures on the exact candidate.

For #483, the focused selection renders the actual Qt Watcher workspace at
840 × 620 and at a 1920 × 900 virtual viewport. The full `watcher-recovery`
profile also discovers the Qt endurance case that holds a replacement
producer scan while 37 synthetic sources arrive and then verifies the
original FIFO, captured incident, recorder and window responsiveness. That
case controls the simulated recorder inputs and gallery responses. The
physical device and service limits remain observable through Support.

The historical synthetic liveness workload admitted 52 source generations in 13
rolling four-source waves over three virtual capture hours. The real producer
admits the first wave before an injected discovery outage; one later wave is
admitted while the first synthetic transport remains held, and the remaining
waves arrive while FIFO consumption continues. Each wave has three unique byte
payloads and one repeated payload. The harness records synthetic positive
dispatch hashes and compares every retained original against its captured
SHA-256. Its passive latency is a recovery-coordinator snapshot callback, not a
native GUI measurement; its virtual clock, local files and synthetic transport
do not establish real flight-hour, network or installed-client behavior.

The focused hosted selection also verifies that lifecycle health remains
readable while the journal lock is held, distinguishes publication request,
readback and failure, and reports incomplete discovery with its checkpoint age.
It also checks separate blocker and no-progress ages, simultaneous lifecycle,
discovery and transport conditions, truthful recent-progress classification,
transport active/idle/unknown/not-applicable states, receipt state and
localized Qt safe-action details. Health is projected from worker-cached
facts without acquiring the blocked queue or lifecycle owner.
Admission coverage holds local preflight hashing while an independent mode
operation proceeds. Qt regressions cover retained-stop and Force Finish
publication after a missed UI wake, live transport review, callback failures,
terminal recorder checkpoint readback and the existing exact-cohort result
owner. These deterministic cases exercise cached state and synthetic work;
they do not qualify native hardware, installed-client behavior or server
recovery.
Folder inspection checks availability on its background owner and returns a
distinct actionable missing-folder result without changing the queue journal.
Startup filesystem inspection is held by an Event in the integration fixture;
canceling that preparation cannot start the Watcher or release ownership for an
operation that is still running. A durable startup receipt also prevents late
completion from reviving a cancelled start. Capacity handoff fixtures verify
the retained source boundary used by strict overlap checks. Qt Start checks
cover a fresh capture while older source evidence remains on disk, an explicit
request retained behind an active Import writer, and transfer of the exact
temporary key from the Photos gallery action.

The opt-in `watcher_capacity_benchmark` input runs the separate
`winapp-watcher-capacity` central suite on Windows. It measures valid synthetic
journals at 1,000, 5,000, 10,000 and 19,900 generations, including bytes,
verified load, durable publication/readback, reconciliation, consumer lock
contention during a held publication, tracemalloc and optional process working
set. The exact test report and benchmark output are
retained in a distinct artifact; ordinary recovery partitions and baseline
replay do not execute this costlier diagnostic.

The incident vectors are 81 pending accepted items after last confirmed sequence
443, with uncertain sequence 444, and a different first item in a new session
blocked before dispatch by the older target-scoped uncertainty. Inspection must
compare complete persisted journal bytes before and after, without refreshing,
starting, finishing or reconciling accepted work. Later items may progress only
after a head-specific durable decision. A prior-history review must not create
an acknowledgement for a never-dispatched new item.

The empty-Finish regression models an installed 1.1.2 report with zero pending,
206 confirmed photos, a new passive Watcher and an empty Finish identity. A
different live producer must not hold that Finish for its graceful-drain
deadline or cause an automatic timeout/resume loop. A matching queue still
requires its actual final scan and preserves any dispatched request owner.
Force-finish fixtures cover durable terminal restore, pending/unknown originals,
new-dispatch fencing, late responses and stale UI callbacks, failed publication,
repeated clicks, refresh/startup suppression and bounded normal Exit. Native
Windows desktop/narrow fixtures check the Continue/Interrupt actions.
Recovery covers a missing Finish worker, unavailable authority with unchanged
pending state, stale operation/binding callbacks and coalesced recovery.
Saved API-key fixtures cover Watcher startup and an admitted update continuation
with an unmigrated profile. Target verification tests require
standard admission off Tk and reject a concurrently changed mode, account or
scope. No installed-client or production acceptance is inferred
from these disposable hosted fixtures.
`test_watch_force_finish.py` exercises the actual app hook and event pump with
durable queues, session plans and native upload leases, including a held late
response and normal Close while its daemon request remains owned. UI projections
and explicit retry behavior remain in `test_flight_ui.py`; rendered controls
and all four language labels remain in `test_watch_recovery_ui.py`.

Remote evidence must identify the candidate SHA, immutable main merge-base,
workflow run, per-test results and native screenshots. Report failures, skipped
native cases and unperformed installed Windows, sleep/power-loss, target-server
and real ambiguous-response acceptance separately. This task's local application
and test execution are prohibited; synthetic hosted fixtures use disposable
sources and profiles.

### Automatic generated-candidate integration

After the reviewed integration workflow is installed on main,
`auto_squash_generated` defaults to true. Read-only preparation may produce only
the three allowlisted generated files. Its trusted publisher retains the
prepared
tree in one commit directly above the observed develop parent, conditionally
replaces only the selected feature ref under its exact old-head lease,
dispatches
fresh BASIC and authenticates the exact run/attempt and native/custom checks
before FULL. No-op preparation retains the original SHA. Disabled automatic mode
retains the manual squash checkpoint; recovery and authority updates are
excluded.

The registered `tests/develop_integration_test.mjs` fixture covers atomic
feature
ref inputs, preserved messages/tree/parent, no-op preparation, rejected leases,
dispatch identity, queued/successful/failed/cancelled/mismatched BASIC, bounded
waiting with an injected clock, moved feature/develop refs, superseded evidence,
native-suite failure, final-SHA FULL gating and final publisher input bindings.
It also reproduces delayed required-check enforcement, bounded retry exhaustion,
unrelated/mixed API failures and invalidation by moved refs, changed checks,
cancelled publishers, superseded BASIC or failed native FULL owners between
attempts.
Execution belongs to the central hosted audit. For live acceptance, install the
qualified main-owned workflow first, then select a one-commit feature with stale
generated data. Confirm one prepared commit above the same P, successful fresh
BASIC-A, FULL-A and guarded develop FF. Also verify no-op preparation does not
rewrite the branch. A green feature BASIC alone does not test this automation.

After a successful normal integration and record upload, also confirm that the
selected remote feature ref is removed. A moved source ref must survive the
exact-SHA deletion lease; failed integration, `qualify_only`, recovery and a
failed record upload must never reach deletion. Cleanup failure leaves the
completed develop integration and retained evidence intact. BASIC alone does
not execute this final cleanup step.

### Admin Logs and maintenance measurements

Issue [#609](https://github.com/klusik/PHP_gallery/issues/609) compared the
audited develop commit `9c03889b` with the implementation using disposable
fixtures. Twenty unchanged source images with six variants each executed 120
variant UPSERTs before reconciliation and zero afterward on both MariaDB 11.4
and MySQL 8.4. The candidate performed 20 bulk variant SELECTs and both runs
performed 120 geometry checks. A separate two-slice checkpoint fixture recorded
six saves carrying 6,084 JSON bytes before and four saves carrying 3,960 bytes
after. The required per-image execution and completion checkpoints remain
separate so an interrupted run can distinguish the last durably completed
image from the image it was processing.

The complete ZIP fixture verified all 26,500 records across 173 retained parts
in a 120,300,657-byte output. It compared each inner ZIP to the manifest digest
and confirmed the CSV and JSON IDs for every part. The PHP 8.1.34 CLI download
used approximately 4 MiB peak memory and took 1.5 seconds while writing to a
local output file. HTTP transfer time depends on the hosting server and client.
These fixtures measure application SQL calls, emitted bytes and local runtime.
Database page writes, redo volume and production foreground latency require
separate evidence.

The browser telemetry fixture submitted nine aggregate contributions with
duplicate keys and rounding edge cases. Five tuples produced identical values
on both database engines. In a separate warm-state MariaDB observer fixture,
100 SELECT calls took 14.3, 14.6 and 16.8 ms in OFF, Lightweight and Full runs.
Observer capture took 0.28, 1.86 and 2.66 ms, respectively. Flush took less than
0.01, 1.56 and 2.50 ms and persisted zero, one and three aggregate rows.
Those are isolated single runs, independent of production configuration.

### Remote work checkpoints

Save each meaningful batch on the authorized working branch for the task.
Refresh and verify `origin/develop` before creating a branch. Reuse an existing
suitable branch after verifying its history and remote head. The existing
integration branch validator accepts `feature/`, `fix/`, `bugfix/`, `hotfix/`
and `codex/`. Continue using the same branch through development and final
candidate preparation.

Before each working push, verify that both `origin` URLs identify
`klusik/PHP_gallery` on GitHub. Verify branch authorization, write access and
the advertised head. Stage explicit paths and review each
outgoing commit, including its message, binary files and changes later
removed in the series. Exclude credentials, private configuration, workstation
artifacts and private fixture data. Preserve repository and provider safeguards.
Push each shareable batch when ready, even if its application checks are
pending or failing. BASIC and any scoped push checks provide feedback.

Use fast-forward updates to save work. Set `branch` to the authorized name and
`expected` to the last confirmed remote SHA, or an empty value for a fresh
branch. Run these checks from the task checkout after reviewing the outgoing
commits and the exact `origin` URLs:

```bash
set -euo pipefail
test "$(git symbolic-ref --short HEAD)" = "$branch"
node --input-type=module -e '
  import {validIntegrationBranch} from "./.github/scripts/integration-branches.mjs";
  if (!validIntegrationBranch(process.argv[1])) process.exit(1);
' "$branch"
ref="refs/heads/$branch"
advertised=$(git ls-remote origin "$ref" | cut -f1)
test "$advertised" = "$expected"
outgoing=$(git rev-parse HEAD)
if test -n "$expected"; then
    git merge-base --is-ancestor "$expected" "$outgoing"
fi
git push origin "$outgoing:$ref"
test "$(git ls-remote --exit-code origin "$ref" | cut -f1)" = "$outgoing"
git branch --set-upstream-to="origin/$branch" "$branch"
```

If the remote ref moved, fetch and preserve the other writer's commits before
retrying. After an ambiguous response, inspect the remote SHA before making
another write. Recover work by fetching the same branch in a new checkout and
verifying the fetched SHA against the recorded remote head.

When the work is ready for integration, refresh `origin/develop`, prepare the
one-commit candidate and verify its generated artifacts. An authorized squash
of the published working ref uses the exact old-head lease. Review local
evidence against the final inputs and rerun checks whose inputs or identities
changed. Submit only the exact candidate with the required local evidence to
protected integration. Hosted BASIC and FULL authenticate their own exact
candidate. The protected publisher owns integration and leased source cleanup.

### Agent execution rule

Read the [root verification and branch rules](AGENTS.md#mandatory-agent-verification-contract)
and the applicable scoped instructions. Verify the branch and its remote before
writes. Refresh `origin/main` and `origin/develop` before choosing the branch
and comparison base. Use a checkout with complete history. During
implementation, run quick focused checks as needed. The default complete
qualification runs inside the existing owner-authorized **Integrate into
develop** workflow. After preparation and exact-SHA BASIC, the read-only
inherited BASIC job runs the unmodified `authoring` and disposable
`local-integration` profiles on an Ubuntu GitHub-hosted runner against the same
final prepared SHA. Both must pass before FULL and publication. Download the
`develop-integration-hosted-qualification` artifact for the source-bound reports,
including fixture preflight, all suite outcomes and cleanup. An incomplete
profile blocks integration. A separate complete Codex audit is unnecessary.

The same commands remain available in a complete local environment when useful
for diagnosis or manual verification.

```bash
php scripts/audit.php --profile=authoring
```

For focused local feedback, run the central planner and its selected cases on
the same source inputs as authoring.

```bash
php scripts/audit.php --profile=local-focused
```

The plan checks an approved integration branch and verifies ancestry against
the fetched develop ref. It records Git status and a coverage reason for every
tracked change. Only modifications of reviewed leaves admit focused coverage.
Both sides of a rename, new and deleted paths, and file type changes require the
complete local integration profile. An incomplete Git inventory blocks planning.

The Admin Logs stylesheet and module select the existing component, browser,
and frontend policy cases that consume them. Changes limited to the standalone
archive browser or PHP export selection cases and the export selection policy
fixture select their respective cases. Reviewed documentation keeps the global
checks. Shared inputs, including the gallery entry point, locale bundles,
maintenance scheduler, shared test fixtures, and policy require the complete
local profile. Preserve the plan JSON, authoring report and selected case
outcomes.

The focused run verifies checked-in translation mirrors and runtime module
plans before selected cases. Missing selected capabilities or coverage block
local qualification. Independent hosted BASIC and FULL remain required.
Hosted preparation and exact-candidate preflight own the final generated
production inventory and manifest. A complete local run can prepare those
artifacts in a disposable checkout. When local preparation is authorized, run
`php scripts/prepare_candidate.php` on the final staged membership before the
expensive audit and verify it with `--check`. The protected workflow still
checks the exact prepared candidate and can regenerate under its own lease.

The Admin Logs change in PR #596 continues to require the complete local profile
because it changes shared localization, scheduling, and frontend entry points.
PR #598 also requires the complete profile because the edited shell block
validates authorization in the same step that deletes an exact leased ref
after protected publication. File count, diff size and runtime-plan equality
do not establish an isolated contract for protected workflow steps.

An explicitly selected earlier `report.json` can satisfy the reviewed focused
Node case via `--reuse-local-focused=cache/test-audit/RUN/report.json`. Both
checkouts must be clean with matching tree, source, index, runtime and fixture
inputs. The report retains the original SHA and time as historical evidence.
Unavailable, changed or incomplete evidence runs the selected case again.
Git, Chromium, PHP and Qt checks retain their current execution requirements.
Hosted owners never consume this option.

The #476 local-integration recovery trial was rejected on cost. In the Cloud
sample the visit-progress and frontend operational-policy Node cases ran fresh
in 0.169 s and 0.404 s. One complete checkout fingerprint took 0.316 s for
2,870 files. One Node runtime and native-library fingerprint took 0.495 s
after clearing the Cloud loader overrides in the diagnostic process. The
proposed recovery needed before-and-after checks, which cost more than the
two fresh cases, even before accounting for concurrent Node scheduling.
The local-integration profile still executes these cases. No replay admission
was established for PHP database fixtures, complete Node regression, or native
WinApp partitions.


For a complete local run, use the existing fixture launcher.

```bash
php scripts/gallery_workflow_run.php --audit-local-integration
```

The launcher runs `php scripts/audit.php --profile=local-integration` with
its owned database and HTTP fixture. The profile requires real Chromium,
Apache with the PHP module, and the full partitioned WinApp inventory with
native Qt. It runs the complete PHP and Node suites, source contracts,
packaging and generated-state preflight, including localization. PHP and Node
case skips block qualification. PHP's built-in multi-worker server is
unavailable on Windows, so run that coverage on a non-Windows host.
Use the final candidate and prepare generated artifacts in a disposable
checkout when needed. Both audit reports record the worktree and index
fingerprints and block if the source changes during the run. Set up missing
local prerequisites and resolve failures before protected integration. Record
native platform-dependent WinApp cases separately. If the candidate changes,
rerun affected checks and apply the existing evidence contract to any proposed
reuse. Hosted qualification covers its operating systems and database
combinations independently.
[Disposable database setup](docs/GALLERY_WORKFLOWS.md#already-disposable-database-services-and-ci).

On Linux, use the CPython patch version in `.github/ci-python-version`, PHP
CLI 8.5 with a `512M` memory limit, Node 22, and the native Linux job's Xvfb,
xauth, DejaVu Sans, Liberation Sans, fontconfig and XCB/graphics packages. Install Chromium with a working
sandbox and configure Apache's PHP module and a dedicated MySQL or MariaDB
service as described in the disposable fixture instructions.
[Linux WinApp job](.github/workflows/winapp-gallery-sections.yml) · [Disposable database setup](docs/GALLERY_WORKFLOWS.md#already-disposable-database-services-and-ci).

Use a private, writable `TMPDIR` when the container default fails the
preflight inode or lock checks. For example, an overlay can expose a system
temporary directory whose inode exceeds PHP's signed integer range. Select a
workspace-owned directory that supports creation, locking, renaming and
positive Linux inode values before starting the fixture.

Select the pinned base interpreter with `PHP_GALLERY_PYTHON` and prepare or
refresh the dedicated environment. The command prints its prepared
interpreter path for later runs. Its cache key includes the interpreter,
platform architecture and every declared environment input.

```bash
export PHP_GALLERY_PYTHON
PHP_GALLERY_PYTHON="$(php scripts/gallery_workflow_run.php --prepare-local-python)"
php scripts/gallery_workflow_run.php --preflight-local-integration
php scripts/audit.php --suite=winapp-partitioned --local-winapp
```

The live public-widget fixture shares its existing startup and target-readiness
reserve across the journey up to the trusted pointer click. The browser may
use the unused startup reserve to finish publication and gallery navigation.
The 225-second child limit and native fullscreen checks still apply.

The prerequisite check exercises PHP and Node capabilities, GD WebP round-trip and JPEG EXIF parsing, temporary storage,
the owned database, an Apache PHP request, and the sandboxed Chromium fixture.
The local and hosted native Linux coordinators share Xvfb at 1280 × 1024 × 24,
XCB, a proportional font, pinned dependencies and the canonical partition plan.
The preflight checks the actual screen and font. It refreshes checked-hash
bytecode for `winapp/tests` and `winapp/uploader` once. The native
processes read this cache and the installed interpreter cache with bytecode
writes disabled. Equal-size source changes with a preserved timestamp still
invalidate checked-hash entries.
That plan retains all fourteen partitions and runs each native Qt case in
its own process. Reusing an XCB process across a cohort can crash PySide6
when the next Photos window is created. Isolated Linux fixtures close the
widgets, drain deferred deletion and retain the QApplication through process
exit. Explicit application destruction in an isolated Photos case caused
Python garbage collection to crash after unittest had reported success.
The Linux local coordinator and
disposable fixture account for the additional process startups. Each local
Linux partition wrapper allows 240 seconds. The 101 cases in partition nine
completed in 202 seconds in the Codex Cloud reproduction. Native fixtures
and hosted partitions continue to use their existing deadlines.

The local fixture launcher prints the exact run directory. Inspect its compact
progress with the following command and follow the reported log for a failure.

```bash
php scripts/audit.php --local-status 'cache/test-audit/local-<run-id>/progress.json'
```

The progress file identifies the source fingerprint, environment, current suite,
completed and remaining counts, child exit details, and the complete report
path. A released progress lease with a running checkpoint means
`INTERRUPTED`. Restart the complete audit after fixing and verifying the affected
owners. A prerequisites-only `PASS` leaves qualification incomplete. A full
run requires successful fixture cleanup, all 18 suites and the final unchanged
source check. The existing candidate integrity suites now run before functional
owners in local integration. The Linux fixture allows 50 minutes for the
whole local audit. The previous 40-minute ceiling interrupted its final
Chromium owner on Cloud. Suite and child deadlines still apply.
[CI inventory and baseline](docs/CI_LOCAL_QUALIFICATION_567.md).

#### Failure inventory and repair batches

Build the inventory from saved JSON and read the compact console summary first.

```bash
mkdir -p cache/test-audit/repair-before
php scripts/failure_inventory.php cache/test-audit/repair-before \
  'cache/test-audit/local-<run-id>/report.json' path/to/integration-diagnostics.json
```

Pass paths to the reports you actually have. The importer accepts central audit
reports (including PHP, Node, Chromium and embedded WinApp results), standalone
WinApp test reports, local progress and Chromium checkpoints, and hosted
integration diagnostic JSON. Use the run's `progress.json` in place of its final
report if the run stopped early. Keep its referenced `task-*.json` beside it for
the completed child results. Include other independently retained reports even
when one report is missing or corrupt. Result rows contain evidence pointers
and only the identity, assertion details and diagnostic fields provided by the
producer. Keep raw artifacts private and read linked logs as needed. Review
inventories before external sharing because retained evidence can contain
sensitive text even after redaction of recognized credentials.

Batch failed, timed-out and previously blocked cases after restoring their
prerequisites. Add other relevant ordinary suite IDs explicitly when needed.

```bash
php scripts/gallery_workflow_run.php --audit-diagnostics \
  cache/test-audit/repair-before/failure-inventory.json node-full
```

For a diagnostic batch consisting only of browser, Node or native WinApp
owners, invoke the central audit directly. It admits the relevant capabilities
and does not provision disposable DB or Apache. Set the required runtime
executable for the selected owners. Its output remains diagnostic evidence.

```bash
php scripts/audit.php --profile=local-integration --diagnostic-inventory=INVENTORY.json
```

Diagnostic batches with web owners retain the disposable fixture and web preflight. PHP regressions,
packaging, Node and Chromium use registered child IDs where available. Other
owners, including partitioned WinApp, run the complete owning suite to retain
their discovery and isolation contracts. An explicit additional suite always
runs whole. Hosted-only outcomes, missing reports and interrupted unexecuted
suites require operator selection of a suitable local owner. Use reports of the
same candidate or of a repair candidate with the same immutable comparison
base. Reports cannot supply commands or admit capacity workloads.

Build a second inventory from the selected batch's final report, then run
`php scripts/failure_inventory.php --compare BEFORE.json AFTER.json`. A resolved
case requires a unique explicit child PASS with matching suite, test identity,
base and environment. Skips, unmatched environments, incomplete outputs and
unexecuted tests cannot resolve a case. Diagnostic output carries no
qualification authority. Stabilize the complete diff before the protected authoring, local-integration,
BASIC and FULL gates.

The authoring audit tests current worktree bytes and changes already committed on the
branch. It includes staged edits present on disk, unstaged edits, new admitted
paths, deletions and moves. It checks PHP and JavaScript syntax, changed
declarations, runtime policy comments and native headers, whole-tree source
inventories, Python import policy, MVC and workflow contracts. It reuses the
registered evaluators and writes diagnostics to ignored audit storage.

The base is the unique merge-base of `HEAD` with fetched `origin/main`, which
is the feature BASIC comparison. An explicit `PHP_GALLERY_SOURCE_BASE` must
match the resolved full SHA. Missing or ambiguous history blocks the run.
The report records the profile, selected suites, main ref SHA, HEAD, immutable
base, worktree and index fingerprints, and staged, unstaged, untracked and
partially staged path counts. A difference between the starting and ending
source snapshots blocks the result. The direct command runs in ordinary and
managed checkouts without versioned hooks. An equivalent `pre-commit` hook would
need to check an isolated staged snapshot. If the index holds different bytes,
align the edits before committing or run authoring in a clean checkout of the
exact commit before protected integration.

#### Runtime and isolated fixtures

Reuse compatible installed tools. Authoring needs PHP CLI 8.1 or later with
ctype, JSON, PDO, tokenizer and process support, Git, Python 3.10 or later for AST
analysis, and the explicit JavaScript syntax modes supported by the hosted
Node.js 22 runtime. Use `PHP_GALLERY_GIT`, `PHP_GALLERY_PYTHON` and
`PHP_GALLERY_NODE` to select compatible executables. Composer, npm packages,
application databases and browsers are unnecessary for source preflight.

During edits, choose functional coverage from the affected owners and consumers. Use the
central `php-fast` and `node-fast` suites when their registered selection covers
the change. Use `php-regression` or `node-full` when a narrower scope would miss
an affected behavior. Select a registered suite with `--suite=<id>` and check
its required PHP extensions in `scripts/audit_registry.php`. Record the
selection, its reason and any gaps.

The updater regression in `php-fast` checks generated file membership. If a
change adds or removes managed paths, use a disposable checkout with its
intended paths staged. Run `php scripts/generate_production_files.php` in that
checkout before the suite to refresh its fixture inventory. The integration
workflow generates the inventory for the protected candidate.

For integration work, use the existing fixture owners with bounded execution.

- Chromium fixtures use `browser-map`, an existing compatible browser and their
  owned profile and loopback server. Set `PHP_GALLERY_BROWSER` when discovery
  needs an explicit path and `PHP_GALLERY_BROWSER_REQUIRED=1` when browser
  coverage is required. [Chromium prerequisites](#required-chromium-ci).
- Database and application HTTP tests use the disposable workflow fixture. Use
  a private migrated database, synthetic data and separate HTTP processes.
  The fixture owns cleanup of the database, HTTP service and temporary data.
  [Disposable workflow setup](docs/GALLERY_WORKFLOWS.md).
- WinApp portable tests use `winapp/requirements-core.txt` and the checked-in
  constraints. Hosted CI selects Python 3.14.10. Reuse an existing compatible
  virtual environment or install the declared dependencies in an ignored virtual
  environment for the selected tests. Qt tests use `winapp/requirements.txt`
  and a compatible display.
  Use the existing WinApp suite for the affected behavior and retain platform
  or dependency gaps. [WinApp verification](winapp/README.md#verification).

Keep production data, credentials and installations outside fixture inputs.
Provision only dependencies needed by the selected owners. Retain reports for
fixture setup and cleanup failures. Capture missing required coverage as
BLOCKED and optional unavailable coverage as SKIP with the reason. Preflight
reports optional fixture capabilities as observations. The owning suite
verifies actual startup and coverage. Keep capacity workloads on the standalone
owner-requested path.

#### Results and hosted qualification

Read the compact task results and the printed report path. Authoring saves
`report.md` and `report.json` under its own `cache/test-audit/<run-id>/`.
Use the run's `source-failures.md` and linked JSON before reading raw logs for
FAIL, BLOCKED or material SKIP.
Keep the first failure and use the smallest retry justified by a changed input,
source fix or documented infrastructure cause. Successful prior results apply
to the source identity and coverage recorded in their reports.

Finish staging and commit the tested source, tests and docs. Push the exact
authorized working ref and inspect hosted **Basic source checks** for that SHA.
Authorized integration prepares the candidate and requires exact-candidate
BASIC and FULL. Its shared owners and required checks remain the authority for
protected publication. Report the workflow URL, branch, prepared SHA, immutable
comparison base, mandatory job outcomes and material or manual gaps.

The MVC boundary checker requires `scripts/mvc_boundary_baseline.json` to record
zero strict violations and an empty signature list. It rejects creation and
refresh modes. Every strict finding fails the audit. Fix the responsibility
boundary in the owning source. The suite writes
`<run-directory>/mvc-architecture.json`, a machine-readable whole-runtime
inventory produced with `token_get_all()` without including or executing the
inspected PHP files. Its `runtime_inventory.review_candidates` and
`accepted_boundaries` explain ownership signals for semantic review. The strict
gate evaluates its own findings independently of those classifications.


#### Profile reference

`quick` runs `php-fast`: the explicit `quick_tests` subset in
`scripts/audit_php_registry.php`, selected for audit infrastructure,
core/bootstrap/routing, security, and mutation contracts. It also runs MVC
boundaries, the whole-tree Python import policy, strict changed-source
documentation/policy checks, fast Node fixtures, mutation/version contracts,
clean-child runtime performance probes, and changed PHP/JavaScript syntax
checks. It excludes the complete PHP regression tree, whole-tree source
inventory, WinApp tests, slow Node work, and Chromium. If Git
metadata is unavailable, changed-file linting safely falls back to the full
source tree. A quick PASS does not replace full handoff verification.

`basic` checks PHP/JavaScript syntax and complete named-declaration
documentation. With `--changed`, it requires and records an immutable
comparison base. Evaluator or configuration edits expand syntax checks to the
admitted tree. Hosted BASIC runs the whole-tree Python import policy separately.

`full` retains the complete PHP regression tree, whole-tree zero enforcement,
WinApp tests, all deterministic source checks, the slow ZIP64
boundary fixture, full PHP/JavaScript syntax validation, and available Chromium
fixtures. It also records runtime performance probes. `release` retains all full
coverage and adds release consistency, source-fingerprint binding,
`app/core-manifest.json` freshness, and `git diff --check` when checkout
metadata is available. The historical browser suite ID remains `browser-map`;
its label is Chromium browser integration. `php tests/run.php` still delegates
to `--suite=php-regression --no-report` and always means the complete PHP suite.

`local-integration` uses the full inventory with partitioned WinApp, adds
changed-source headers and CI-workflow checks, and requires Qt, Chromium and
the disposable database fixture for final local qualification.

`patch_notes_ai_evidence_test.php` runs in the full/release PHP suite with an
exclusive process barrier. It exercises output larger than pipe buffers, exact
optional metadata bounds, generic diagnostic refusal, forced deadline cleanup
and
byte-for-byte complete UTF-8 text. Its owned Git repository executes the actual
release prompt CLI against a multi-megabyte diff, checks content from later
changed files and generated-artifact exclusion, and verifies that large
immutable metadata remains complete for external handoff. The CI workflow
contract also retains the evidence step's independent two-minute timeout. These
fixtures collect local evidence only; they do not call Copilot, prepare release
metadata or compile PDFs. The companion `tests/patch_notes_ai_chunks_test.php`
exercises complete source-byte reconstruction and SHA-256 provenance,
multibyte/oversized-line boundaries, missing and tampered responses, bounded
final synthesis and an additional digest-reduction level. The release workflow
now routes large changes before provider setup: at most 100000 source diff
bytes,
20 source files and 180000 complete prompt bytes admit one evidence request plus
synthesis. Larger changes, missing credentials, explicit external mode and
provider/setup/invalid-prose failures retain a complete external handoff.
`patch_notes_handoff_test.php` covers exact routing boundaries, UTF-8 evidence,
the maintained template, JSON transport, stale/foreign identity, changed prompt
hashes, malformed/oversized responses and mandatory editorial headings.
`start_new_release_test.mjs` covers maintainer dispatch reuse and refuses
dispatch
initialization without an authenticated Begin Release handoff or with stale
event identity. Its real disposable Git remote also covers a Begin Release
workflow selected on main while current develop supplies a different source,
create-only branch publication, lost-dispatch retry, active-run suppression,
advanced-ref refusal and actual origin initialization by a bot authenticated
against the initiating maintainer run/attempt/version. Foreign repository,
workflow, version, failed and superseded handoffs remain negative cases.
These fixtures use isolated server adapters; live token dispatch needs a
separately authorized release. Workflow policy fixtures retain the
pending-state qualification guard and mandatory filesystem application.
Feature CI verifies
deterministic chunk orchestration but cannot validate Copilot entitlement,
provider quotas or editorial quality without a release run using
`COPILOT_GITHUB_TOKEN`.

The real Git evidence fixture separates a feature reference and its changed
paths from a historical origin-only reference and previous-release style links.
It retains every quoted byte while checking the contextual output contract.
Digest and final-prose validation reject an exact `NOTES_REVIEW_REQUIRED`
response so the existing provider-failure path can export external work;
external JSON cannot apply that signal as completed notes. The handoff fixture
retains the same relevance instructions and source identity. The real-Git
release completion fixture verifies that new origin messages and PR wrappers
inject no historical references while preserving contextual links in supplied
notes. These checks do not prove semantic issue selection by a real model.

The release-note evidence regression also verifies that the generation contract
and validator share all three mandatory main headings, including for
tooling-only releases with no direct public behavior change. Missing headings,
inline mentions, renamed headings and incorrect heading levels must be rejected
with the exact section name. Bounded evidence reduction must preserve this
contract in its final prompt. The CI workflow contract keeps rejected-provider
retention of raw model prose in `release-notes-rejected-response` for seven
days; authentication diagnostics are excluded. The separate 30-day
`release-notes-handoff` artifact intentionally includes the complete prompt,
template and source diff only when notes are pending. NOTES_PENDING creates no
qualification record/check or release PR. Supplied JSON is environment data and
must match the freshly rebuilt source/prompt before ordinary assembly resumes.
Push and workflow-dispatch assembly retain the same authenticated completion
and draft-asset bindings. Live Copilot allowance, first-install UI/CLI dispatch
and the full paused/resumed release need maintainer acceptance. Real Copilot
output
remains subject to strict validation before any notes are applied.

### Hosted coverage ownership

GitHub Actions owns an ordinary candidate's qualification. BASIC is triggered
by pushes to the allowed
`feature/**`, `fix/**`, `bugfix/**`, `hotfix/**`, and `codex/**`
branches. A protected integration dispatch prepares the final candidate and
calls the reusable workflow for its exact SHA. A generated bot update is
qualified through its caller's explicit workflow.

| Mandatory hosted owner | Registered coverage and environment | Failure boundary |
| --- | --- | --- |
| `candidate-preparation:basic` | Whole-tree Python imports, BASIC syntax and changed declarations on the exact feature SHA | A failed check blocks admission of that SHA |
| `develop-integration:prepare` | Generate runtime modules, production inventory and complete-file manifest; publish prepared artifacts to the integration workflow | Source changes or a preparation failure block the leased candidate update |
| `candidate-preparation:prepare` (maintenance only) | `release-preflight` and canonical generation for an explicitly selected maintenance run | A source-policy or preparation failure stops qualification. Generated commits belong to the authorized working branch |
| `gallery-workflows:preflight` | Read-only central `candidate-preflight`: workflow integrity and canonical generated-state freshness | Stale/unprepared source cannot enter expensive jobs |
| `source-contracts` | Central `source-contracts`: whole-tree PHP 8.5/JS syntax, documentation/policy inventories and unchanged debt budgets, strict changed-source gates, Python imports, MVC, mutation and version contracts | Required same-candidate owner; starts beside safety preflight because it does not consume generated artifacts |
| `portable` | Central `portable`: every registered non-browser Node fixture, including ZIP64, and the complete canonical WinApp inventory through the existing partitioned coordinator; the report retains task identity `winapp` | Required once for the candidate, starts beside preflight; the adapter preserves child limits, exact inventory, and fail-closed outcomes |
| `runtime-compatibility` | Four central `hosted-full` PHP shards in each PHP 8.1 Unicode/intl and PHP 8.5 ASCII/no-intl environment; runtime probes remain per shard; floor shard 1 also owns whole-tree PHP 8.1 syntax | All eight native jobs required; no environment compatibility case removed |
| `real-database-browser` | One central `hosted-full-db` complete PHP regression/runtime audit per PHP 8.5/MySQL 8.4, MariaDB 10.11 and MariaDB 11.4 environment. Each runner provisions one private database and application fixture. MySQL must execute both real-browser fixtures with required Chromium; MariaDB browser skips use only the registered policy | All three native jobs required. Aggregate checks each raw report's exact inventory and each test's modulo 4 assignment; it retains 12 derived database shard rows. The complete matrix has 18 native outcomes |
| `browser-tests` | Required Chromium `browser-map` fixtures via `scripts/audit.php --suite=browser-map` | Missing browser or fixture failures block the matrix |
| `production-package` | Compact real-builder negative scenarios and complete production folder/ZIP membership and raw-byte integrity on Ubuntu and Windows | Both OS jobs required with zero missing mandatory package cases |
| `gallery-workflows:ci-gate` and `candidate-preparation:gate` | Aggregate required jobs, exact prepared SHA, immutable source base and current remote branch HEAD | FAIL, BLOCKED, missing, skipped, cancelled, superseded or stale required evidence refuses green handoff |
| `release-audit` (release only) | Central `release` profile and mandatory sibling matrix after final hosted manual PDFs/metadata/manifest | Full release qualification of the exact prepared release candidate |

Each shared database owner runs `runtime-performance` immediately after the
fixture is seeded and before `php-regression` children can mutate it. The audit
executes profiles sequentially in registry order, then appends the required
checkout-integrity task after both suites. This preserves the route-memory
baseline and retains the complete PHP tree on the same disposable fixture. No
TeX manual impact: this is an internal CI execution-order correction without a
user-facing or administrative behavior change.

This table describes source contract 5, with 18 required native owners and 27
logical result rows. The database logical shard rows are derived from complete
central reports; they are not native jobs. Contracts 1–4 retain their
authenticated historical owner mappings. Its
protected installation remains separate from feature maintenance qualification;
see `docs/CI_COVERAGE_REUSE_CONTRACT.md`. The five PHP/environment combinations
retain their complete regression trees, partitioned deterministically rather
than selected from changed files. The shared Node/WinApp suites and source
contracts are executed once on the same candidate. Legacy standalone `full`
and `release` remain complete, unsharded interfaces. For live acceptance record
the workflow URL, source event SHA, generated candidate SHA, immutable base, all
required job outcomes and remote-head check. Measure step/job wall time and
runner cost separately; avoid inferring savings from a static ownership map.
Use the current source identity and complete hosted results to assess qualification.

After preparation, integration dispatches `Advisory macOS production package`
through the existing reusable workflow's separate manual-dispatch mode,
selecting
the feature branch and checking out the exact prepared SHA. It executes the same
central package suite on PHP 8.5 and retains its real outcome and diagnostics.
The separate run has independent concurrency and cannot emit the protected
`Complete required CI matrix` context. A queued, failed, timed-out, cancelled or
unavailable advisory run never blocks integration. Regression fixtures cover
those outcomes, missing mandatory Linux/Windows owners and provider refusal.
Historical contracts 1–3 still require macOS: authenticating their immutable
workflow source prevents missing old owners from being reinterpreted as
advisory.

### Source-only authoring feedback

The central Node registry owns hosted release policy, pushed-origin and
completion
contracts. `tests/start_new_release_test.mjs` and
`tests/release_completion_test.mjs`
use real disposable Git objects and bare remotes with isolated CI/review
metadata.
They cover version forms, immutable origins, same-run handoff, exact Q, no
duplicate
PR/commit, sole human approval, standard merge parents/tree, tags, interrupted
tagging, true FF and preservation of parallel develop. Red CI, unapproved/stale
heads, conflicting tags and unavailable policy inventory fail closed. The
completion fixture runs two successive releases before manual publication;
the existing linear graph independently verifies absence of previous-M ancestry.
The registry gives the completion child 60 seconds for real Git work across its ten isolated
scenarios. A passing disk-backed Cloud run took about 45 seconds. The ordinary
Node default and the fixture's individual Git command limits still apply to
their respective owners.

GitHub Release create/publish is absent from the automatic pipeline. Historical
asset digest/reconciliation parsers retain regression coverage. Actual GitHub
token
readback is retained separately as `live-release-readiness`; source CI is not
live
operational acceptance. Follow the owner-approved disposable-repository E2E plan
in
`docs/RELEASE_LIFECYCLE.md`; no production release is an implementation test.

Hosted maintenance and release bootstrap use `release-preflight` for syntax,
changed declarations and policy, whole-tree inventory and budgets, Python
imports and workflow contracts before generation. `release-stage-b` covers MVC
and mutation contracts during release bootstrap. `candidate-preflight` checks
generated-state freshness and changed native headers before the reusable FULL
matrix. Use [authoring](#agent-execution-rule) for worktree feedback.

### Clean PHP include-phase probes

`production_file_policy_test.php` validates canonical positive membership,
private-path exclusion, safe contained paths, additive companion membership and
source-archive activation. `updater_inventory_compatibility_test.php` retains
the frozen pre-WinApp reader and a trusted companion-aware reader from 0.135.1.
It reproduces reference `C35BC3B622B0` for resources in the historical field,
then proves that the real incoming inventory and additive resource fixture
preserve installed CMS activation ownership. The archive check uses an isolated
snapshot of the complete real package inventory; the running checkout can
contain scanner bytecode and other test artifacts. It retains exact unexpected
file rejection in that owned snapshot. This is a schema-generation
regression, not a matrix of all historical releases or a complete database
upgrade certification. Policy cases reject malformed, unordered, duplicate,
private and updater-owned resource entries, while retaining published resource
placement. The WinApp catalog check covers all three locale paths, rejection in
the old inventory fields and the published 1.5.7 font/license constraint.
Compact real folder/ZIP fixtures preserve the exact font, license and catalog
bytes. They also validate the locked backend dependencies, Qt Quick scene,
notices and onedir build inputs through the additive companion backend field.
The installed-reader fixture preserves the historical field allowlists and
checks the unchanged activation scope with the new package.
`updates_path_safety_test.php` checks updater destination ancestors. The
compact `production_package_test.php` uses the real canonical PHP builder with
a minimal isolated payload: folder and ZIP membership, complete SHA-256
content, deterministic output, missing/stale/unsafe inputs, links, destination
protection, no-clobber and cleanup. The central packaging owner runs it
independently of the SQL engine. The `production-package` CI matrix
additionally builds a complete production folder and ZIP on Ubuntu and Windows
and verifies every file against its source bytes. Independent advisory macOS
packaging repeats that suite without blocking integration. Windows owns real
junction/reparse-point rejection. A missing required capability or incomplete
proof fails that owner. Legacy FTP, interactive collision naming and
source-review/media packaging options have been removed with their
implementation; their old tests are retired.

`tests/cli_http_boundary_test.php` exercises real direct HTTP requests to CLI
entrypoints through a PHP server without rewrite rules, checks empty refusals
before bootstrap/mutation, and retains CLI execution. Its isolated Apache
fixture
loads the shipped internal-tree authorization rules without `mod_rewrite` and
checks public query-string routing. Set `PHP_GALLERY_APACHE` and
`PHP_GALLERY_APACHE_PHP_MODULE` to the local executables/module when automatic
discovery is unavailable. Missing Apache coverage is reported explicitly; it is
separate from the always-required PHP HTTP boundary checks.

The quick/full/release profiles start `scripts/audit_runtime_probe.php` as a
fresh CLI child for the `early-runtime` and `application-bootstrap` entry
sequences in `scripts/audit_performance_registry.php`. The first includes the
real `app/early_runtime.php`; the second includes `app/early_runtime.php`,
`app/diagnostics/admin_test_run_early.php`, then `app/bootstrap.php`. These
include-only probes stop before `cms_run()` and do not start sessions, load
installation configuration, access a database, or dispatch a request. The
separate registered runtime-performance suite measures actual route lifecycles
through the public entrypoint when the runner receives an owned disposable
workflow fixture.

The curated quick registry also runs the MVC scanner's paired fixtures. Ordinary
route `prepare()` calls must remain distinct from typed PDO receivers, aliases,
construction and SQL-bearing calls. Provenance must stay local to its
declaration
scope and assignment order. The architecture JSON retains raw observations and
reports accepted Core boundary path/signal pairs with their purpose and
evidence;
accepting a response or diagnostic signal never exempts unrelated
responsibilities
in the same file. Session-boundary fixtures assert actual key values, one-time
consumption, language separation, OAuth expiry and gallery-grant expiry rather
than testing only that superglobals disappeared from source.

Included PHP files and peak memory are hard ceilings: early runtime is 1 file
and 16,777,216 bytes (16 MiB); application bootstrap has a 24-file baseline, a
40-file ceiling, and a 16,777,216-byte (16 MiB) ceiling. Wall time is
observational and never compared to a machine-specific limit. Each include-probe
entry in the audit report's `details.metrics` has `schema_version: 1`, `probe`,
`scope: include-only-before-cms_run`, `php_version`, `php_int_size`,
`included_php_files`, `included_paths`, `bootstrap_wall_ms`,
`peak_memory_bytes`, and `limits`. The compact Markdown report prints raw file
counts, byte counts, and wall milliseconds.

### Route lifecycle performance probes

The central `runtime-performance` owner exercises the real
`public/index.php` through the fixture's loopback PHP server. It retains a
fresh isolated CLI request for every case to establish an independent PHP
allocation peak. Each loopback case makes one first observation and three
warm observations. Median and median absolute deviation use the warm samples.
Each source tree starts with a newly migrated and seeded fixture. OS and
database buffers warm naturally as the cases run.

| Route case | Expected context | Peak PHP allocation ceiling |
| --- | --- | ---: |
| `robots` | Anonymous robots directives | 32 MiB |
| `home` | Anonymous gallery index | 40 MiB |
| `gallery` | Anonymous seeded gallery | 48 MiB |
| `thumb` | Anonymous thumbnail | 40 MiB |
| `media` | Anonymous authorized media read | 40 MiB |
| `admin` | Authenticated dashboard | 48 MiB |
| `admin_telemetry` | Authenticated telemetry | 40 MiB |
| `admin_denied` | Anonymous dashboard denial | 48 MiB |
| `admin_telemetry_denied` | Anonymous telemetry denial | 40 MiB |
| `admin_maintenance_center` | Authenticated read-only Maintenance Center | 48 MiB |

`scripts/audit_route_probe_registry.php` owns the route identities, outcomes,
and MiB tiers. The 32 MiB robots tier bounds the small public text response.
The 40 MiB tier covers the public index, media and telemetry paths. The 48 MiB
tier covers the wider Gallery and Admin layouts, including the Maintenance
Center read. Denials retain the ceiling of the route they protect. Each tier
has space for allocator granularity, regular extension variation and the
fixture instrumentation. A peak above the registered absolute byte ceiling is
a resource failure. The PHP 8.1 server reports its worker high-water mark.
The isolated child supplies the enforceable request peak on every supported
version. PHP 8.2 and later also enforce the resettable HTTP allocation peak.

The fixture uses the real Admin login and checks the expected HTTP status and
response marker or raster format. Its nonce binds each response to a single
server observation. The report retains actual PHP includes, PHP version, DB
engine and version, fixture size, request context, cache observations, database
operations reported by the existing PDO observer, bootstrap and loader
timings, and server and client wall time. On supported runners it records
the process's block input/output operation deltas from `getrusage()`.
These counters measure block I/O. General filesystem syscall counts are
unavailable through this instrument.
Timings are descriptive. A request that exhausts the
transport deadline fails to supply a response. The aggregate checks the raw
samples and re-evaluates peak allocations against the budgets from protected
develop. Structural include counts stay visible in the report.

In the shared FULL database owners, the same harness measures immutable P and
A in separate migrated, seeded schemas on the same engine service. The route
reports bind both observed SHAs, fixture counts, PHP version and engine version.
The raw central `hosted-full-db` report retains the paired results under
`runtime-performance` → `details.route_evidence`. The FULL aggregate binds
their digests in `full-ci-logical-owner-proof.json`. Its three database owners
use MySQL 8.4, MariaDB 10.11 and MariaDB 11.4 on PHP 8.5. The required runtime
compatibility owners cover PHP 8.1 and PHP 8.5.

For an explicitly requested local reproduction, the owned disposable MySQL
wrapper can run `--audit-quick` or `--audit` with
`GALLERY_WORKFLOW_ENABLE=disposable-only` and `GALLERY_WORKFLOW_MYSQL_BIN`
pointing to the private MySQL 8 executable. The fixture generates its own
configuration, database name, login and HTTP listener. Set
`PHP_GALLERY_ROUTE_BASE_ROOT` to an archive of the exact comparison commit,
`PHP_GALLERY_ROUTE_BASE_SHA` to that SHA and
`PHP_GALLERY_ROUTE_CANDIDATE_SHA` to the checked-out candidate SHA for a
paired run. The standalone `audit_route_performance.php` capture also
allows an owned fixture-only diagnostic. It can write a labeled file
`cache/test-audit/issue-69-routes-<label>.json`; when a base is supplied, the
report contains both sides. A run without an owned fixture explicitly skips
the database-dependent cases. Shared FULL requires all ten paired cases.

### Runtime-plan qualification and review

The tracked `scripts/runtime_plan_baseline.json` retains the October 2026
composition and PHP 8.3.30 route history. The old gate used the larger of four
files or 5 percent for planned, shared and included files and direct entries,
two extra modules, and 4 MiB above the recorded peak. Global duplicate totals
also froze the reviewed composition count. The current policy uses absolute
request memory ceilings and exact owner validation. The early runtime's
single-file, dependency-free boundary and the include-only bootstrap owner's
existing 40-file and 16 MiB guards remain independent. Storage, work bounds,
authorization, and data-integrity contracts continue under their own owners.

The protected comparator reads the generated plans from P and A and records
file membership, module membership, direct and shared overlap, dependency
edge count and maximum fan-out. It reports added/removed closure paths and
edges by route and module. `PASS` records an unchanged valid graph.
`INFORMATIONAL` records a structural reduction. `REVIEW_REQUIRED` records
growth, reassigned non-probe owners, or changed policy inputs.
`FAIL` blocks malformed graphs, incorrect required route owners, new duplicate
direct loading within one route, and other violations of the hard contracts.
The trusted comparison preserves legitimate sharing between different routes.

A structural or policy review uses the exact candidate and retained report
digest. Review the dependency differences and paired HTTP resources, then
provide the authorized owner's reason and bound approval through the
protected integration workflow. An altered historical snapshot or a failed
resource budget blocks qualification. A newly integrated graph becomes the
comparison tree for the next exact candidate. The historical snapshot and
the provider's qualified comparison receipts retain the previous provenance.

The deterministic #487 fixture reproduces the old limit crossing from
[run 48316788867](https://github.com/klusik/PHP_gallery/actions/runs/48316788867).
The added incident dependency moves Gallery from 164 to 165 planned files
and both telemetry contexts from 81 to 82. The fixture verifies the former
failure and the new exact dependency review result. The incident record in
[#489](https://github.com/klusik/PHP_gallery/issues/489) links the original
source shards and resource-probe outcome.

The module-plan fixture compares composed and flattened legacy loading in
separate
fresh PHP processes for every logical module. It checks actual include order,
including files required by module entrypoints, callable route handlers, and no
include-time output, headers, sessions or umbrella loading.

The registered 240-second limit covers full graph compilation and both
clean-child loaders; the measured Windows run took 72 seconds. The complete
`runtime_module_plan_test.php` compiler/freshness and composed-versus-legacy
clean-child matrix belongs to `full`/`release`. `quick` retains
`runtime_dependencies_test.php`, `runtime_plan_ratchet_test.php` (the runtime
plan structural comparison), runtime
kernel/route contracts and fresh-process include probes, without starting every
logical module in both loaders on each edit. This changes feedback scope only;
full release coverage is unchanged.

The archive-media policy regression remains in the automatically discovered
FULL/release PHP registry. It is not added to the curated quick subset, whose
existing cardinality limit remains unchanged. The isolated photo manifest
fixture explicitly enables PDF/music capabilities and primes an empty settings
snapshot so missing archive preferences exercise the default photo-only path.

### Module loader phase measurement

For an explicitly authorized local performance investigation, set
`GALLERY_WORKFLOW_ENABLE=disposable-only`, `GALLERY_WORKFLOW_MYSQL_BIN` to a
MySQL 8 `mysqld`, `PHP_GALLERY_LOADER_LABEL=before` or `after`, and
`PHP_GALLERY_LOADER_OPCACHE=off` or `on`, then run
`php scripts/gallery_workflow_mysql.php --loader-benchmark`. This is a targeted
diagnostic, not another test orchestrator or a substitute for hosted CI.

The tool reuses the owned migrated database, real Admin login, registered route
response contracts and all nine existing CLI lifecycle probes. It then records
five representative loopback HTTP routes: robots, Home, Gallery, Admin and Admin
telemetry. Each route has one first observation and seven warm observations.
With OPcache enabled the first observation follows a successful opcode reset;
without it the first observation has no claim of a cold filesystem. All raw
numeric samples and CLI reference results are retained under
`cache/test-audit/loader-{before|after}-{off|on}.json`.

The server alone receives optional interpreter options. OPcache uses a unique
Windows cache ID, timestamp validation enabled, zero-second revalidation, and
zero-second copied-file protection so newly copied fixture sources can enter
the cache immediately. These integer/boolean settings apply only to the owned
benchmark server: zero revalidation checks deployed timestamps each request,
and zero file-update protection avoids an arbitrary sleep before measurement.
The active installation's PHP configuration is never changed.

`PHP_GALLERY_LOADER_TRACE=1` opts the existing CLI probe and disposable HTTP
router into the in-memory Admin Test Run phases. Metadata measures plan require;
validate measures full constructor validation; plan measures each dependency
preflight including physical path checks; execute includes canonical selection,
includes and completion accounting; include measures individual require calls.
The include scope stays in the loader method. Timings overlap: do not add
execute
and include together. Phase call counts expose repeated load calls; warm opcode
hits and misses verify the cache state rather than assuming it from an INI flag.

Wall times include tracing overhead and application/database/shutdown work.
Disk and database buffers are not flushed; PHP built-in-server results do not
establish Apache/FPM, remote-host or production latency. Included-file counts
include nested application includes and are structural observations. Peak bytes
describe the PHP allocator, excluding process RSS and shared OPcache memory.
Compare identical harness conditions and response semantics against the exact
trusted-base capture; enforce only declared absolute memory ceilings. HTTP wall
time and structural counts do not gate qualification.

`runtime_kernel_test.php` retains legacy/composed invalid path, missing file,
whole-plan cycle, canonical-order and partial-failure checks. Shared-path,
empty/repeated-load, include-scope and later-load filesystem replacement cases
protect the optimized accounting and preflight lifetime. These scenarios belong
to the central PHP registry; BASIC syntax/docs alone does not execute them.
Active-trace assertions also require empty loads to omit canonical execution
and failed preflights to retain their exception without including feature code.

### PHP worker scheduling

Hosted `hosted-full` partitions the sorted, discovered PHP regression basenames
into four disjoint round-robin shards through `audit_partition_php_tests()`.
Packaging membership remains separately owned. The registry fixes the shard
count; YAML contains environment axes, never a second test list. Invalid,
missing or mismatched owner/candidate/shard coordinates block before execution.
Every shard retains its existing exclusive-test barriers and private workspace,
DB service, HTTP server and fixture identity. The aggregate and downstream
evidence readers require every exact native shard label, shared owner and
candidate SHA. Each split owner verifies the tracked checkout, HEAD and
comparison base remained clean after its tests.

Four local process workers share one runner's CPU and RAM; the twenty PHP
shard jobs receive independent GitHub runners. No `max-parallel` cap assumes an
account plan. GitHub queues eligible jobs according to the actual account
capacity; created/start/end timestamps and runner resource logs describe the
observed run. Runtime-plan child isolation, measured session contention windows
and real-browser assertions are unchanged.

Both `php-fast` and `php-regression` use the same portable `proc_open` worker
scheduler. The default is four workers; set `PHP_GALLERY_AUDIT_WORKERS` to an
integer from `1` through `8` to override it. Invalid values produce BLOCKED
coverage. Parallel-safe tests run within this bound. Explicit `serial_tests`
entries in `scripts/audit_php_registry.php` include their reason and are merged
into central PHP requirement metadata as `serial`/`serial_reason`. Before each
exclusive test, all active workers finish; no other test starts until that
exclusive test finishes. Tests with contention, shared resources, servers or
their own child processes must be reviewed for this policy when registered.

Each child has isolated file-backed stdout/stderr captures, including on
Windows. Its timeout starts when that child actually starts, and a timeout
terminates that process, attributes FAIL to its test, and leaves other scheduled
tests able to finish. Results and failure logs use deterministic input order
rather than completion order. Failure details include the test name, exit code
or timeout, and captured diagnostics. Full regression still discovers every
`tests/*_test.php` entry; the fast subset is centrally curated rather than
inferred from filename patterns.

PHP/JavaScript syntax checks and independent Node/Chromium fixtures use the same
bounded worker scheduler and `PHP_GALLERY_AUDIT_WORKERS` limit. PHP lint uses
`-n -l`: it parses without loading php.ini or extensions and never executes
application code. PHP regressions dispatch the parallel batch before exclusive
fixtures, preserving the relative order of exclusive tests and the original
report order while draining the pool only once. Node registry entries may
declare `serial` when a fixture owns shared resources; current independent
browser fixtures use unique profiles and loopback ports. Node reports retain
per-test outcomes and timings.

The MVC scanner indexes namespace/import context changes once per file and
reuses the active context at each token in strict MVC, Core persistence and
architecture scans. PDO provenance, namespace transitions and source-position
aliases retain their regression coverage; it no longer walks every preceding
token for each function call.

The source policy scanner preserves declaration identities and records while
skipping unused enclosing-body fingerprints; changed-declaration enforcement
still hashes executable bodies. Complete release coverage includes serial
database/recovery/contention scenarios, so elapsed time depends on the machine
and configured fixtures. Use the recorded suite and child durations to locate
remaining costs rather than dropping coverage.

### Required Chromium CI

`.github/workflows/gallery-workflows.yml` contains one `browser-tests` job on
PHP 8.5 and Node 22. It explicitly discovers Chrome/Chromium, prints its
version, exports the executable as `PHP_GALLERY_BROWSER`, sets
`PHP_GALLERY_BROWSER_REQUIRED=1`, and runs
`php scripts/audit.php --suite=browser-map`. This executes the registered Node
entries marked `browser` through the existing confined headless Chromium
fixtures. No npm install, Playwright, Selenium, or Composer stack is added.
Missing/unstartable Chromium, skipped required fixtures, or zero executed
browser coverage produce nonzero failure or BLOCKED coverage.

Database and runtime jobs disable the separate `browser-map` suite. The hosted
MySQL lane requires the registered real-application Chromium journeys and the
MariaDB lanes declare their browser journey skips. Local browser coverage is
optional unless required mode is enabled. See the [disposable fixture
setup](docs/GALLERY_WORKFLOWS.md).

The existing `gallery_workflow_browser_test.php` owner exercises Admin Logs
through real sign-in, a migrated database and a disposable Chromium profile.
It checks exact Severity results, desktop row density, narrow card layout,
expanded identifiers and messages, and the database status of selected and
unselected records after a bulk action. The export path checks the native TXT
attachment and the new clipboard value against seeded IDs, Unicode messages
and the complete canonical bytes.
The clipboard regression crosses the historical 1,000-record boundary with a
sparse fixture at the persistent-storage limit. It also checks that no export
job appears, simulated clipboard denial exposes the complete manual copy text,
and an injected HTTP 503 leaves the original clipboard value in place. The
archive-refresh Chromium owner retains polling and replacement behavior, and
the Node export fixture retains request-ordering and feedback edge cases.

Browser failures print the fixture filename and its specific `BROWSER FAIL`
assertion or runtime error directly in the central audit console and Markdown
report. Console output is bounded to five problems per suite; full child output
remains in `browser-map.log` inside the `required-chromium` Actions artifact,
retained for seven days. `Report: cache/test-audit/latest.md` is a runner-local
path, not a downloadable GitHub link. Open the run's **Artifacts >
required-chromium** ZIP for `latest.md`, `latest.json`, and the timestamped
suite log.

The local browser checkpoints retain startup, document readiness, result and
browser exit timings. Repeated wait heartbeats update one entry so that a long
journey preserves the earlier phases. Use the central case duration alongside
these timings to include work outside the browser process.

The shared Admin browser harness retains a bounded Chrome stderr tail and page
exceptions on failure and reports the last assertion progress when its deadline
expires. Browser process and fixture deadlines remain hard limits; failures are
not retried into success. For asynchronous UI completion, await observable
postconditions with a bounded deadline instead of assuming a short timer proves
completion. The SimBrief review contract waits up to two seconds for native
close-event cleanup, then independently checks dialog closure, editor
visibility, unchanged URL, focus containment, and background isolation. It
exercises repeated native Cancel clicks at 320/390/1280px and after replacing
the editor fragment; cancellation must not submit a dispatch.

### Recovery, real workflows, and release evidence

- [Recovery assurance](docs/RECOVERY_ASSURANCE.md) describes the read-only
  recovery evidence CLI and synthetic corruption/omission drill.
  [Off-host recovery](docs/RECOVERY_OFF_HOST.md) records the required
  hosting/operator checks. Fixture PASS does not prove production recovery.
- [Isolated workflows](docs/GALLERY_WORKFLOWS.md) describes the generated MySQL
  database, disposable application copy, real HTTP/browser journeys, and
  mandatory MySQL/MariaDB CI job. The opt-in PHP workflows and existing
  concurrency test run through the central audit; absent local prerequisites are
  explicit SKIPs, while required CI coverage cannot skip. Never configure these
  tests against the Gallery database.
- [Title completion](docs/TITLE_COMPLETION.md) documents server budgets,
  matching behavior and synthetic measurements. The real DOM-event fixture
  covers IME, Unicode, selection, modified keys, two-stage Escape, pointer
  acceptance, replaced forms and stale responses. Human assistive-technology
  review remains separate.
- [Browser lifecycle](docs/BROWSER_LIFECYCLE.md) defines the single
  nearby-preview queue owner and its reset/disposal contracts. Runtime seam
  tests cover both thumbnail renderer labels and repeated owner replacement.
- [Release qualification](docs/RELEASE_QUALIFICATION.md) binds human review and
  central release reports to exact source/PDF bytes. Automated PASS never marks
  PDF or manual browser checks approved.

The central process runner captures stdout/stderr in temporary file-backed
streams, preventing verbose failing assertions from blocking Windows pipes and
bypassing timeouts. Registered PHP fixtures may declare a bounded setup-aware
timeout; ordinary tests retain the default. Disposable workflow runners only
provision/clean fixtures around the same central audit, not a parallel test
suite.

The runner captures subprocess stdout/stderr instead of streaming passing-test
noise. Its console output is deliberately compact, but it prints and flushes a
`RUN` line before every suite and that suite's normalized result immediately
after completion, so long Windows process-spawn phases never look like a hung
command. Normal persisted output is:

```text
cache/test-audit/latest.md
cache/test-audit/latest.json
cache/test-audit/<run-id>/report.md
cache/test-audit/<run-id>/report.json
cache/test-audit/<run-id>/mvc-architecture.json
cache/test-audit/<run-id>/*.log
```

Read the report path printed for the run. Authoring uses its run-specific paths
and leaves the shared `latest` paths for the other profiles. Open logs for FAIL,
BLOCKED or a relevant SKIP. PASS means the check executed successfully. FAIL
records a detected failure. SKIP records optional unavailable coverage. BLOCKED
records missing required source, environment or test evidence. The command
exits `0` on PASS, `1` on FAIL, and `2` on BLOCKED.

Node execution is registry-driven through `scripts/audit_registry.php`, not a
blind `*_test.mjs` glob. This is required because ZIP writer fixtures need
temporary output arguments, the ZIP64 test is deliberately slow, and the real
lightbox browser test needs a Chromium-family executable. Per-test PHP
environment requirements also belong in that registry.
`tests/audit_runner_test.php` prevents unregistered Node tests and profile
drift.

Breadcrumb settings cover nine stable registry IDs, physical and Smart Gallery
overrides, inheritance/fallback resolution, omitted-field preservation,
persistence, and semantic escaped markup. Theme, physical-gallery, and Smart
Gallery controls must show each style as a native radio card with a real sample
rendered through production styles; the inherit sample must reflect the
effective Theme choice. Verify keyboard selection and all controls with
JavaScript disabled, and confirm decorative sample ancestors create no links or
extra navigation landmarks. The registered `breadcrumb_browser_test.mjs` uses
the production renderer and stylesheet cascade to verify all nine styles and
deep paths at desktop and 320px widths, including keyboard focus. Every public
ancestor remains reachable through wrapping; no client-side initializer is
required. The serial `breadcrumb_workflow_integration_test.php` exercises
authenticated Theme/gallery saves, public inheritance/override rendering,
canonical panel completion, invalid-input atomicity, sidecar persistence, and
Trash restore against the disposable workflow fixture. Gallery, access-gate,
Picture Game, tag, and Smart Gallery navigation share the renderer; Smart
Gallery image-source provenance remains separate.

The registered `breadcrumb_theme_settings_test.php` also compares the Theme enum
and physical-gallery accepted values in `docs/ADMIN_SETTINGS_INVENTORY.md` with
the real `breadcrumb_style_registry()`. It rejects missing, duplicated, or
unregistered IDs, a Theme `inherit` value, and a fallback that differs from the
shared default. New styles must update both documented lists.

The registered map browser fixture also exercises saved route maps with zero
photo cards, both with and without lightbox markup. It checks complete route
coordinates, route-point marker roles, fit/reset controls, unchanged URL,
teardown and reinitialization, plus the normal no-coordinate empty state. Its
Leaflet boundary is a test double; it does not qualify live map tile providers.

The registered `lightbox_dev_dashboard_browser_test.mjs` runs the actual viewer
against isolated synthetic media. It covers disabled DEV without loading the
dashboard module, a warm immutable obsolete module cache followed by the current
application revision, current media identity and quality, sanitized source URLs,
graph legends/scales, persistent section selection, Freeze/Resume, rapid
navigation, quality failure warnings, fullscreen subtree ownership, no
diagnostic media requests and teardown. Its compact and expanded views contain
no scrolling regions; Expand is a separate control beside Freeze and Collapse.
The central full audit owns this coverage. For visual qualification, check
compact/expanded views and each detail page in normal/native fullscreen at
desktop, narrow portrait and short landscape sizes; retain access to viewer
controls and confirm long filenames/URLs fit without scrollbars.

Python discovery is execution-based rather than filesystem-only. The runner
probes `python3 --version`, `python --version`, and `py -3 --version` in order
and accepts only a successful Python 3 response. This is intentional on Windows:
App Execution Aliases and launchers can be runnable from `PATH` even when PHP
does not expose the alias as an ordinary file to `is_file()`.
`PHP_GALLERY_PYTHON` remains available as an explicit executable-name/path
override and is validated by the same Python 3 probe before WinApp tests start.

WinApp tests that exercise optional host integrations must remain isolated from
the developer workstation. In particular, SimConnect tests must not assume that
a deliberately invalid manual override means no usable SimConnect DLL exists:
the runtime intentionally falls back to automatic DLL discovery. The regression
fixture therefore stubs DLL resolution when testing the nonfatal missing-DLL
branch.

`winapp/tests/test_windows_startup.py` covers default-on migration, persistent
opt-out, quoted per-user Run registration/removal, source-mode isolation,
immediate switch persistence, duplicate admission before app-state access,
minimized startup, deferred recovery, tray failure and native handle cleanup.
API fakes keep the host platform/profile untouched. Windows-only subprocess
fixtures exercise real mutex/event activation, clean exit and abandoned-owner
recovery while a secondary still retains handles. Other hosts report these
native cases as named skips. Central WinApp discovery owns execution.

Installed-Windows acceptance remains separate: clean install with the final
Launch checkbox cleared, logoff/logon into the tray without a window flash,
double-click activation with active work, immediate opt-out and another logon,
upgrade retaining opt-out, uninstall cleanup, original-user UAC behavior and
tray initialization failure. Run these with a disposable app profile; preparing
source without publication/build does not establish that acceptance.

The registered `develop_integration_test.mjs` also exercises WinApp version
admission against complete immutable main/candidate trees and authenticated Git
version blobs. Equal/lower versions with runtime additions, edits, deletion,
rename or mode changes are rejected before preparation/FULL. Tests/docs-only
changes pass without a bump; several integrations of the same upcoming version
pass while main retains its older version. Numeric ordering, malformed versions,
missing/symlinked versions, truncated/hash-mismatched blobs/trees and a main-ref
race remain explicit negative cases. The check is repeated when sealing and
publishing and does not change release's trust in protected develop.

The central audit uses a reporting adapter around the same standard Python
`unittest` discovery (`winapp/tests`, `test_*.py`); it owns the process and the
existing 90-second deadline. The adapter records actual named test callbacks,
durations, skip reasons, subtest events and fixture errors/skips in structured
JSON. The central
consumer validates complete, unique identities, outcome/count consistency and
the real process exit/timeout before accepting coverage. Missing, malformed or
incomplete evidence cannot become PASS from a successful process or aggregate
trailer alone. Expected failures remain explicit non-PASS outcomes; unexpected
success and failing subtests remain failures. The compact console retains the
suite totals, while audit JSON retains individual outcomes and the original
structured report. No Python test list is copied into YAML and no new audit
entry point is introduced. Top-level test counts, nested subtest counts and
class/module fixture counts remain separate; a parent with a skipped subtest
does not become individual PASS coverage. Repeated subtest labels retain their
observed event order instead of losing events through identity deduplication.

`winapp/tests/test_server_discovery.py` defines isolated discovery tests for
HTTPS roots, mounted installations and upload aliases; it checks no credentials
are sent, response limits, JSON types and version, duplicate keys, redirects,
errors and the distinct unavailable, unsupported and reported-available
states. `winapp/tests/test_redesign.py` defines dialog/controller regressions
for a single in-flight check, temporary unsaved inputs, changed-URL stale results
and closed-dialog callbacks. These are test definitions, not a claim that the
current candidate has passed. With a responsive Tk event loop, the dialog
reports timeout after 12 seconds, without interrupting socket or DNS work. At
most one worker remains occupied until it finishes; its late result is ignored.
The HTTP socket inactivity timeout is eight seconds, not a complete request
deadline, and response bodies are limited to 8 KiB. Actual Windows UI, HTTPS
server and network behavior need separate qualification; a server reporting
linking does not mean the client can link.

`winapp/tests/test_flight_comparison.py` belongs to this same discovery owner.
It replays original samples with accelerated simulator time, separates initial
fuel loading from net burn, checks weighted MAE/RMSE/P95 and graph-only
thinning,
and refuses full-flight claims across refuelling, gaps, missing pressure/mass,
unmatched airports and incompatible altitude references. It covers legacy
dispatch defaults, session reanalysis, all four comparison catalogs, real vector
charts and a PDF whose last table contains planned/actual flightplan values.
Native-provider fixtures cover optional pressure, parking and Zulu calendar
normalization separately. These deterministic cases do not establish live
MSFS/add-on fuel compatibility, real OFP field availability, printed layout or
stand detection. Hosted BASIC only checks source syntax/declarations; functional
execution belongs to the hosted central WinApp owner during qualification.

`test_flight_report.py` renders the maximum phase timeline and extracts the PDF
text to verify repeated headings and every milestone in order. Its oversized
element fixture checks the localized omission warning, content on both sides
and the private omission record. `test_flight_recorder.py` replays short
vertical excursions, a capture gap and sustained phase changes at both 1 Hz
and 20 Hz, checking the phase sequence and confirmed onset times.

`test_flight_render.py` uses a real spawn pool and a shared marker barrier to
prove all four language jobs overlap in distinct child processes. It verifies
parent-thread callbacks, one shared map preparation and requested result order.
Controlled running workers cover cancellation/error draining and retained
successful outputs. Workflow fixtures assert that every selected render finishes
before the first upload and that renderer failure cannot upload a partial set.
UI fixtures cover out-of-order language completion, single-version direct files,
descending numeric v10/v2/v1 groups under heading sorts, descendant aggregates,
stable file selection and restored flight/version expansion. Catalog fixtures
keep version numbers independent of file modification order and reject malformed
catalog numbers without changing PDF bytes. This source
coverage does not establish frozen-executable process startup, live Windows
layout or a measured speedup on a user's machine.

The same owner covers repeated navlog/airport anchors, rejected coincident
intermediate aliases, grouped-phase total preservation, opposite fuel-stock/
fuel-consumption color polarity and legacy AMSL/UTC table context. PDF layout
checks inspect explicitly requested report editions separately from hosted
qualification; rendering previews does not qualify FULL or a simulator.

The native Windows update smoke remains optional and its actual skip reason is
reported by name. Linux Python fixtures do not establish installed-Windows,
UAC/restart, installer or live simulator acceptance. These records improve
origin evidence; they do not authenticate workflow source or enable inherited
coverage. Protected-main verifier policy and real consumer proof remain the
separate #142/#185 activation prerequisites.

`winapp/tests/test_simconnect.py` uses fake native DLL calls and real packed
ctypes packets to cover MSFS 2020 aircraft position, MSFS 2024 camera/fallback,
unknown-generation capability handling, explicit exceptions, response
correlation, bounded waits, cleanup, repeated acquisitions and nonfatal upload
integration. Independent wire-format packets cover nonzero reply object IDs,
request/definition mismatches, the 40-byte metadata header plus three FLOAT64
values, truncated payloads and valid zero coordinates. Diagnostics checks cover
bounded receive metadata/dispatch sequence, specific rejection reasons,
redaction preserving the primary failure and one displayed SimConnect marker.
Build tests verify the x64 runtime, required exports, embedded DLL
hash and the installer entry that distributes only the application EXE with its
embedded runtime. These tests run through the central WinApp regression suite.

`winapp/tests/test_simconnect_time.py` extends the native fake layer for both
OPEN identities, UTC epoch/calendar conversion, the 60/61-second boundary,
ordinal date setters, fresh readback, bounded ignored/rejected setters, queued
flight changes, pause/active pause, menus and non-1x states, malformed/foreign
packets, cancellation and saved watcher/tray admission. Held native calls and
injected thread startup faults exercise the single UTC owner, rejection of late
entry, nonblocking stop and automatic reconciliation of the latest eligible
request. Application and update shutdown observe the draining owner's real
lifetime. `test_runtime_check.py` and
build fixtures cover x64 CPython 3.14.patch attestation, early frozen reporting
and refusal before installer publication. Central discovery owns these fixtures;
YAML adds no test registry.

`test_watcher_utc_preference.py` exercises the shared live UTC choice, failed
atomic saves, passive retry, thread-start refusal and latest OFF/ON intent.
It restores a workspace-scoped OFF from a controlled relaunch while the
last verified file still says ON. The native Qt switch fixture turns UTC
off while the same Watcher and recorder are active. It and the shared tests
check the native write gate, persistent save failure, continued capture
ownership and the protected configuration boundary. The exact native transport
fixture holds an already-admitted time setter so subsequent setters must stop
while the GUI still responds. These deterministic cases inject native and
storage failures. They do not model an abrupt process loss that also prevented
the last local save.

The Qt Windows startup switch fixtures hold the Settings writer and
observe the GUI loop advance before its result is delivered. A local save
refusal restores the previous choice. A simulated registry refusal after
verified readback retains the saved choice, leaves unrelated editing intact and
reports the separate failure. The registry fixtures use injected calls.

The Qt Photos refresh fixtures exercise one exact catalogue read, same-session
row and selection retention, gallery and session replacement, and an authorized
throttle retry held by the previous read lane. The native Qt profile includes
these cases alongside the actual thumbnail and Photos interaction fixtures.

The Import control regression holds the shared worker just before the
write-ahead dispatch marker. Pause then resumes the same head with one attempt.
Cancel leaves the original and a cancelled row with zero dispatches. Both cases
assert that withdrawing the prepared request creates no automatic retry wait.
The saved Import outcome fixture checks that a confirmed label with an invalid
receipt and an inventory-only duplicate leave the original, incomplete job and
exact FIFO unchanged. Neither reaches the next dispatch. No TeX manual impact
for this internal validation of a retained queue.

The Qt Watcher folder picker fixture holds the existing Settings writer while
the native loop advances. It verifies the narrow field delta, a read-back path
that differs from the selected input and preservation of the prior path after
refusal. It also checks that the picker does not reload the config on Qt.

The Qt connection test fixture holds the authoritative mode read. Connection
labels use the separately cached mode and Qt keeps processing events. The
fresh linked selection prevents the legacy test request despite an older
API-key label. No TeX manual impact for moving the existing check off Qt.

After hosted native run 46783194371 lost an optional Activity publication,
the Activity fixture injects one `PermissionError` before and after the atomic
replace. The writer reuses the already composed snapshot under the same owner.
It verifies one copy of each event and unchanged accepted-work bytes. No TeX
manual impact for this bounded retry of optional history.

Historical Windows allocation at run 46771158582 assigned the complete WinApp
inventory by whole class. Its reports measured roughly 40 seconds for the two
real Tk restart journeys, 11 seconds for WatchDrain and six seconds for native
Review. The former coordinator weighted those groups by observed cost. The
current six/eight Windows plan and its Qt chunks are documented in the WinApp
diagnostics section above. The original child and whole-run deadlines and exact
discovery proof remain in force. No TeX manual impact for this audit scheduling
adjustment.

Windows run 46781221955 recorded 649 of 653 tests before its ninth child
reached the deadline. The coordinator weights the measured Import, thumbnail
cache, backend preference and native process classes with their observed cost.
Whole-class assignment and complete discovery still apply. No TeX manual
impact for this audit scheduling adjustment.

Windows run 46804172626 measured 9.67 seconds for the Flight Report class
and reached the same shard deadline while the long Watcher workload was
still producing its original waves. The weights now distribute those two
durable filesystem workloads across the existing shards. The deadlines and
exact test inventory still apply. No TeX manual impact for the assignment.

Historical Windows diagnostics for runs 46806763111 and 46807958882 split the
fourteen canonical children between two Actions runners. The first held two
native viewer slices and four isolated media benchmarks; the second held the
remaining classes and native restart cases. Both reached the 480-second
coordinator cap without individual test failures. The current six/eight Qt
chunk allocation is documented in the WinApp diagnostics section above. The
90-second child and 480-second coordinator caps are unchanged. Collection
still checks exact source SHA, immutable base, workflow attempt and segment
scope, then requires the complete disjoint union. Serial and protected audit
modes retain their own plans.

Windows run 46810258461 exposed a Photos slideshow variable that still looked
up a default Tk root when opening an embedded viewer. The native batch probe
now opens the viewer with only its explicit host. No TeX manual impact for
binding the existing tooltip to its own window.

The focused Watcher projection case interrupts a separate Python process
immediately after the exact damaged bytes have been verified as a witness,
and again after replacement of the primary before readback. A fresh owner
checks the exact FIFO, saved Finish, witness and both original files. No TeX
manual impact for this extension of the existing projection fault fixture.

SimBrief dispatch fixtures cover HTTP 429 alongside gateway failures. They
verify the same pilot and endpoint on both GET attempts, use the shared HTTP
date and delta parser, and reject a delay that exceeds the original fetch
deadline. Malformed hints use the existing bounded fallback. No TeX manual
impact for the internal retry budget behind the existing Load SimBrief action.

Updater discovery shares its monotonic budget between the release API and
the same-release digest manifest. The focused fixture spends most of the
budget on the API page, observes the remaining manifest open timeout, then
holds partial reads past it. No installer is offered. No TeX manual impact
for the internal deadline on existing metadata reads.
The installer download fixture advances the same absolute transfer deadline
during open and during a partial body read. Each case records a timeout, no
second request and no promoted installer. The budget remains finite at the
maximum accepted installer size.

Native Tk Photos fixtures refuse a viewer thread before entry and observe
one automatic attempt on the same live read. The thumbnail test exercises
both the serial and framed HTTP batch owners, with the original pending
rows and zero user clicks. No TeX manual impact for recovering worker
admission through the existing Photos retry.

Tk Photos support fixtures count host callbacks for repeated diagnostic summaries.
An identical consecutive summary in the same session and generation uses one
history entry and one callback. A distinct summary or observed recovery allows
a new entry. A replaced session cannot publish into the current history.

Windows run 46814846787 exposed an optional Tk catalogue write racing the
saved-link fixture's temporary profile teardown. The fixture closes the
workspace and waits for its read workers and catalogue publisher before
removing the profile. It also waits for the optional Activity writer after
the window closes so a live history lock cannot race temporary-directory
removal. No TeX manual impact for test cleanup.

Qt Photos opens an authorized detail while the preceding thumbnail request's
physical-release witness is held. An obsolete detail cannot replace the new
selection. Closing the Lightbox re-arms the existing thumbnail retry without
issuing it before the physical release. The fixture verifies the same missing
row and the bounded view resources afterward. No TeX manual impact for the
retry ownership behind the existing Lightbox controls.

The legacy key revocation fixture keeps its optional recorder and UTC
barriers held until explicit fixture cleanup. Its existing bounded wait for
the revoke dispatch remains in force. No TeX manual impact for synchronizing
the fixture's independent owners.

The focused Qt UTC close case holds an actual UTC worker in its native setter
seam. It checks timer delivery, a newer Exit superseding a queued Restart, and
the physical reservation releasing before the shell exits. A paused recorder
still counts as another owner. No TeX manual impact for applying the existing
retained-close behavior to the Qt UTC drain.

Portable SimConnect UTC fixtures emulate Windows only inside the transport
module. Host profile/path lookup and the real diagnostic redactor remain active
through disconnect/reconnect coverage on Linux and Windows runners.
The held native open/close fixture sends 100 start/stop pairs across both fake
DLL barriers. It verifies the same physical thread throughout both holds, then
observes the latest capture open its own connection after the first thread exits.
The native Qt AI close fixture holds a real heartbeat thread at its request
boundary. The Qt timer keeps running after explicit Exit. A verified claim
completion and the release of the physical heartbeat are observed before close.
The historical Tk recorder case held the external simulator close on a real
recorder thread, then exercised the Import tab, Photos browser action and
visible Activity. The current bounded Qt fixture verifies the same independent
surfaces. Flight Report completion still requires the recorder checkpoint.
The native Qt saved-browsing fixture uses existing exact consent, checks
independent local Photos work, and verifies that the passive retry resumes the
same account without opening a new consent prompt. The former Tk fixture used
its ordinary startup path for the same check.

The Qt AI Settings fixture holds the shared RuntimeSettings writer and checks
Activity navigation, the exact retry draft and deferred AI Start. Fresh reads
for unchanged preferences never write the profile. The Import restart fixture
uses the normal worker entry point with a missing queue. Attempted or
inconclusive histories keep their exact bytes and never reach dispatch. It
also covers the single unattempted predecessor and a fresh multi-file FIFO.

`test_import_pause_native.ImportPauseNativeTests` drives each real native
window across two separate Windows processes. One Pause click fences the next
item while the first request can settle. The reopened window processes events
with the same job paused, zero automatic dispatches and zero prompts. One
Resume click finishes the original FIFO. The parent compares the accepted job,
binding, item sequence, wire attempts and original bytes. The deterministic
response fixture replaces the HTTP boundary and leaves production admission,
persistence and native controls in the path.
After the resumed worker finishes, each completed-navigation sample waits for
the Activity writer to finish its accepted batch. The resource and file
snapshots still require exact equality across navigation cycles. No TeX manual
impact for this fixture timing change.
The portable exact-admission case also compares durable bytes after a discarded
preparation, a missing or reordered FIFO, a changed target, and a superseded
pause revision. Legacy rows remain readable but cannot authorize Resume.
An injected transient sharing refusal retries the same prepared Resume only
after the previous mode owner releases. Cancellation before the next read
leaves the pause and FIFO untouched.
During the held native request, both Support reports show the active Import
worker and its phase age from cached facts. The legacy transport status stays
unknown until its response provides evidence. After the worker retires the
reports show it as idle. The original credential is absent.

`test_import_pause_endurance.ImportPauseEnduranceTests` advances six virtual
days across seven physical worker lifetimes. Two safe inventory failures retain
the same head without dispatch. Successive explicit Resumes keep the original
five-file FIFO and target, with one dispatch per source and one admitted worker
at any time. The artifact records oldest pending age, durable bytes and worker
counts against the existing storage envelopes.
It also loses confirmation after the first Pause is durably written. Exact
readback adopts that revision with a single publication.
The Qt mailbox regression tags the existing retained events at admission and
measures their age when native polling consumes them after three virtual days
of saturation. It records the queue's high-water count, the native heartbeat
and the empty mailbox after its final drain.

`test_import_pause_native.ImportPauseNativeTests.test_qt_import_multi_day_failures_remain_bounded`
runs one real Windows Qt window for six virtual days on the same admitted
Import. Each original hits one controlled pre-send inventory failure. The
fixture observes the real FIFO retry deadline, advances the Import and Watcher
clocks and keeps Qt timers on the real clock. A held optional Activity write
overlaps the repeated failures. One Start admits the work. Recovery requires
zero further upload actions or prompts. The `winapp-qt-import-endurance.json`
artifact records event queue and FIFO depths, waiting age, last verified
progress, worker and child process counts, timers, cache and retained files at
each checkpoint. The final state must drain and every source must receive one
receipt in its original order with matching bytes.

`test_recovery_retry_owners.RecoveryRetryOwnerTests` injects distinct samples
into independent Photos and FIFO backoffs. It checks spread at the local cap,
short and long server floors, and removal of the retry status after recovery.
The SimBrief case compares bounded per-invocation spread, explicit zero and
positive Retry-After values, and the same monotonic request deadline.
The retired Tk preload fixture previously covered a proven start refusal with
one automatic retry and a worker exit without an outcome. It recorded zero
new media requests after the unknown result.

`test_ui_layout_writer.AsyncLayoutWriterTests` observes real profile lease
ordering. A successor can wait while an outgoing writer is already publishing.
Sealing withdraws the queued old sample, and only the successor can publish
after the old lease releases. The fixture also tests coalescing, a refused
thread start and a failed optional write. The Qt Import restart fixtures
hold the real final geometry write after Resume and observe an event-loop
turn before verifying the released geometry and ordinary Exit.

The same native Qt journeys select a thumbnail batch size once, hold
the first preference write and inject two temporary sharing refusals. An
event-loop callback still runs, the old size remains effective while held,
and the third write saves the selected size. Focused preference tests also
check cancellation and retained drafts after terminal refusal.
After Resume and preference readback, the native benchmark repeats six
Settings, Photos and Activity cycles. The artifact records live Python
threads, retained worker handles, Qt widgets and timers, and
the owned profile's byte sizes at each completed checkpoint. The six virtual
days are measured by the separate durable Import fixture.

The retired Tk Photos foreground regression held the original thumbnail
owner at the media read boundary. Two Lightbox selections checked the original
photo identity, the latest pixels, and physical retirement.
Shared transport tests continue to measure actual authenticated FIFO admission.
The retired Tk linked picker fixtures held the Settings worker and checked
publication after readback, stale-mode refusal, and stale picker results.
The retired Tcl Stop case held a SimConnect transmit at the native adapter
boundary and observed an independent event while the exact UTC owner drained.
It checked release before replacement.

The native Qt updater case exercises one accepted button activation while the
checkpoint is held. It records the existing confirmation once and launches
the prepared helper only after release. Retired Tk worker cases had covered
failed cleanup, admitted abort and physical exit without a terminal. They
recorded the retained offer and absence of automatic installer replay.

The retired late Tk restart case shortened only the initial Finish inspection
window and held the armed journal outside the session. Photos and Activity
remained available while Finish and upload were withheld. Restoring the
original bytes let the same window finish the original session without a
recovery action. The Qt case verifies the same restored-session outcome.

The installed upgrade artifact retains fixed setup stage codes when a helper
stays open. The recorded stages distinguish runtime owner recheck, either
runtime rename, file copying, post-install and confirmed Setup completion.
The artifact leaves the raw Windows setup log in its disposable profile.

`test_app_linking.LinkingTransportTests` also advances virtual time through
multiple cancellation polls with the linked transport slot held. It verifies
that each poll keeps the same FIFO ticket, deadline expiry withdraws it and
the physical owner retains the slot. A separate gate fixture verifies that a
later preload cannot jump waiting requests.
The sustained-contention fixture holds the actual shared slot and checks the
same foreground ticket across repeated cancellation-poll slices while later
preloads enter the real fair queue. On release the foreground is served first,
then the preloads in admission order. This measures transport admission rather
than acceptance order of original files in a capture.

The retired `test_redesign.WatcherActionTests` exercised event delivery with a
paused Tk consumer. One fixture drove 1,000 live queue projections through
`WatcherThread.emit_queue_snapshot()`, interleaved with terminal controls and
Activity tuples. The latest projection kept its original worker identity and
accepted count. Controls and Activity tuples kept their publication order.
Other cases verified publication with no consumer and fenced projections from
the previous capture.

Retired Tk updater and ordinary close fixtures held or refused checkpoint
preparation. They checked that the install gate preceded dispatch, that close
kept its generation through restart-record verification, and that helper
staging followed writer drain and readback.
The retired updater identity fixture checked the normal Tk poll and verified
that opening the exact cached installer in source mode left Watcher running.
The retired Tk ordinary close case had checked duplicate close and event-loop
responsiveness during workspace lease verification and checkpoint publication.
The native Qt close test opens Activity during the held publication and
confirms that the lease remains exclusive. Close waits for matching primary
and mirror records with the original session and nonce. The queue stays
byte-identical across publication. The retired Tk case also compared the
original source bytes.

The Qt saved API-key fixture holds the mode publication callback after
one explicit selection. The existing Settings lifetime keeps the command
owned and fences competing changes. Qt navigates to Activity while it waits.
Only verified saved mode is presented, and the previous browser grant stays
separate from the selected upload mode.

The Qt close fixture holds Watcher startup and checks that one Exit or Restart
survives its physical ownership. The retired Tk case had verified cancellation
of the old intent after a startup generation change. The Qt case injects
an initial cancellation request before startup registration and observes the
background recheck without a second click.
The retired Tk ordinary-close regression held the UTC owner through the
shutdown deadline while Tcl served its heartbeat. The exact Exit completed after
physical release without another action, a UI-thread join or a modal prompt.
The companion scenario kept the retained upload transport fenced after Force
Finish.
The close-to-tray fixture explicitly withdraws a draining Exit and verifies
the retained update offer. Secondary Flight actions and updater installation
also respect final close admission.

Retired Tk cache and Photos fixtures covered construction and start refusal,
physical reader retention after entry, and result delivery after a failed
completion callback. They also checked diagnostic redaction.
The Import presentation fixture verifies a cached source-availability wait,
normal clearing and the priority of explicit Pause.
The retired Tk AI fixture verified delivery from Settings and withdrawal of a
pending launch on Stop. The linked response-header case observes the
expired caller, the held physical transport, and progress by the next caller
after release. It verifies a single dispatch for each authorized request.
The Canvas preference fixture checks verified asynchronous save, a passive
restart hint, protected-owner refusals, and retention of the running renderer.
The Watcher repair tests compare literal journal bytes, including formatting,
and exercise failures before the witness and before the primary replace. A
fresh owner reuses the same FIFO and preserves the exact damaged witness. The
native Qt restart case compares its SHA-256 with the injected corruption.
The Qt saved-browse fixture holds the credential transaction at the request
boundary, proves that an unrelated account can persist its local Photos
preferences, and releases a proven pre-dispatch failure. It checks the exact
saved issuer, account, scope and refresh bytes and records zero consent actions.
The physical HTTP slot has its own held-response-header fixture.
The DNS, TCP and TLS cases hold the real admission path at separate phases.
When the first caller expires, later work still observes the same slot. A
late TCP completion cannot enter TLS or dispatch the expired request.
The confined upload fixture distinguishes interruption after the first body
fragment from a lost reply after full receipt. Each yields exactly one
dispatch with an unresolved result and a physically completed client request.
The recorder fixture restarts several seconds into a verified dense rollout.
It preserves the exact pre-restart telemetry, records each new frame through
taxi confirmation, and returns to the ordinary sparse cadence. A gap in the
saved evidence keeps the ordinary startup cadence.

A real FlightRecorder and Finish fixture holds native close. The exact
Finish stays in drain until terminal readback succeeds. Analysis then runs
under the same Finish. Empty telemetry still produces no flight report.

The updater cancellation fixture holds fsync with a byte-exact owned `.part`.
Cancel and Tk polling return while that writer remains alive. The target
remains unverified until the writer unwinds. Terminal cancellation retires
only the owned partial, with no install or helper handoff.

`test_activity_writer.ActivityWriterTests` holds Activity sidecar publication
while a real `JobStateStore.save_job` completes. It checks exact ledger bytes,
legacy inline seed and fallback, and refusal to overwrite a malformed sidecar.
`test_app_linking.NativeMediaSessionTests` holds thumbnail fsync and verifies
authorized foreground full-photo bytes can arrive before it releases, with
no cache write receipt or change to the old full-photo entry.

Legacy transport fixtures cover bounded metadata and streaming responses,
oversized routing responses without fallback, partial asset cleanup, and
suppression of a second AI completion after an ambiguous reply.
The AI worker fixtures distinguish an explicit empty queue, malformed claim
responses, and a verified pre-dispatch failure. A missing completion reply
keeps uncertainty and ends further claims under the legacy protocol. The
recovery-capable protocol starts two fresh interpreter processes with one
profile. The replacement accepts the original work only after exact status
confirms the scope and job. The fixture records one simulated committed claim
and zero repeat or contradictory submissions. The HTTP probe fixture decodes
the old server's exact 400 response and refuses lookalikes. A separate bounded
wait fixture verifies one passive status, Retry-After precedence and automatic
continuation after 429 and 503 without creating a claim.
The legacy metadata URL-error fixture distinguishes DNS/refusal before body
dispatch from a reset whose outcome remains ambiguous. SimBrief fixtures
exercise a slow drip, an eligible identical-GET retry under the same deadline,
overflow, and a terminal provider error behind virtual time.
The Ollama fixture accepts a valid body at its metadata size cap and refuses
an oversized body with the same valid JSON prefix.
The Flight Delivery slow-body fixture combines the production reader and
receipt-status client with a virtual clock. It verifies that a deadline
after a committed upload leads to one status reconciliation rather than
multipart replay. The framing fixture checks complete and truncated bodies.

Qt Settings saves have native held-save and failed-save fixtures. Event-loop
and unrelated navigation progress are observed while the save owner is held.
Only its verified result can close the sheet or continue Save and Test.
An actual Qt Exit during a held Settings save also retains one request.
Successful readback closes once. A failed save keeps the exact draft editable.
Explicit Exit supersedes a queued Restart, and a new Photos owner cancels
the deferred action. Tk covers the same Settings boundary through its event
pump and normal checkpoint owner.
Separate Tk and Qt fixtures keep one explicit close behind an admitted Finish.
They verify the latest visible choice, physical release and withdrawal on
changed or unsuccessful Finish. Tk exercises a close before cutoff publication
has entered its draining phase and withdrawal when the user explicitly hides
to the tray. Qt keeps waiting while the capture command remains busy after
Finish reports completion.
The contextual-gallery cases retain the exact close through key verification,
the pending server operation and an uncertain result. They replace the key
owner as a negative control and confirm a close chosen after Finish completes
still waits for the original access to detach.
The Qt Photos fixture also closes a live Music menu, disposes that exact
native popup, and exercises late close and toggle without stale widget calls.
Tk Settings fixtures hold the captured save, keep a Tcl heartbeat moving,
and verify that only the delivered readback changes the live configuration.
The native Tk credential fixture exercises the editor's failure and retry,
keeps its controls alive while the writer is held and verifies that Save & Test
receives the read-back configuration.
A separate Tcl heartbeat fixture holds the follow-up save of the endpoint that
passed an explicit test. It checks readback publication, protection for a newer
unsaved edit and handoff of the existing deferred-close intent to the same Settings
generation.
The saved-link fixtures hold a discovery read or refresh operation, then allow
one same-scope retry after physical release. Refresh retry requires evidence
that dispatch never started and that the original credential fence rolled back.
The Qt startup fixture observes independent local work during that wait and
records zero browser consent or new permission requests.
The Qt AI close fixture holds a real worker thread behind the AI worker port
and verifies the continued event loop and eventual explicit close after release.

The Watcher readback fixtures distinguish a transient I/O error followed by
exact confirmation from a mismatched row and from a failed restore. The
normalizing read-only restore fixture compares a later write against the
literal disk row. The Tk Finish fixture injects a temporary read failure and
retains the original cutoff and source bytes until one automatic admission.
It temporarily moves the exact journal away, verifies the active-scope
restriction, and restores the literal file before the existing timer retries.
Qt shares the Finish verification rule in its command owner. Startup candidate
tests use durable plans and refuse retained Stop, force Finish and multiple
sessions. The Qt profile fixture also verifies exact admission after a missing
journal returns. The native startup timer fixture keeps one held inspection
across the startup deadline. The late-recovery journey restores the literal
journal after the restricted Qt window has presented Photos and Activity. It
checks that the same open window retains the selected page, that eligible
upload controls attach once, and that the exact original Finish completes
without an extra command or prompt. A separate native fixture holds the reader
through explicit Exit or a replacement authority and checks that the result
cannot mount upload commands. The regular Finish command timer separately
checks a transient failure without a confirmation.
The portable saved-authorization cases exercise the real configuration and
capture owners. A missing live grant can be restored using the exact saved
record. Replaced evidence, a changed scope or cancellation refuses that path.
The queue fault fixtures reject offline, hard-linked and replaced file handles.
They inject disk exhaustion at witness synchronization and permission denial at
the primary replace. A fresh owner restores exact order and the retry deadline,
with original source bytes and the forensic witness intact. The Import job and
continuation fixtures each require one synchronized replace and an exact
readback, and also exercise a divergent or still-unavailable case.
The portable admission fixture verifies the effect of cancellation before the
claim and the retained owner when cancellation arrives after the claim.

The native Qt close fixture holds real optional Activity writes while driving
the event loop. It checks the latest Exit or Restart, the bounded timeout, and
an intervening protected owner that refuses closure while Activity stays
writable. The close timer is created only when there is pending Activity.
The Tk counterpart withholds a cancelled startup wake behind one full event
batch. The first drain retains the exact startup owner and close request.
The next scheduled drain recovers its terminal result and completes the same
Exit or Restart once. The optional map fixture advances a fake clock between
partial tile reads. A late response produces the offline map without caching
partial provider data.

The native Tk Photos endurance fixture follows one real Retry-After callback
and reopens and retires the view four more times while the retry is pending.
It measures the Tkinter callback registration count and shallow bytes in each
view and checks Tcl commands, `after` timers and workspace references after
teardown. On the repeated Qt cycles the test advances the retry deadline while
continuing to hold the physical transport.
The paired Qt Photos fixture changes galleries between three held thumbnail
recoveries. It checks release before retry, only the missing row on the retry,
and the same reader and retry timer across cycles. It compares current texture
bytes and checks retired keys, queued values and pending results after each cycle.

The catalogue cache fixture holds a real optional fsync in a child process.
Normal child exit leaves the previous complete catalogue readable and ignores
the unfinished staging file. One process-wide owner coalesces pending writes.

The Flight Recorder publication fixture stops a terminal metadata replace
after a complete chronological JSONL row has been flushed. Restart uses the
original session and full sample, keeps the exact canonical and staging bytes,
and marks the next sample with the restart gap. The staged terminal checkpoint
cannot authorize report analysis.

Installed profile comparison validates the exact roaming Activity sidecar and
the ordered presence of prior events after restart. New optional Activity rows
can appear while the app resumes. Other inventoried files retain the same
byte checks, with the original separate Import and continuation checks.

Native recorder fixtures inject failed `SimConnect_Close` and a throwing
warning callback. They verify the same handle remains owned, sampling and
opening stay fenced, and the recorder can publish a terminal checkpoint only
after confirmed native close. The report dependency is distinct from a
photo-only Finish.

The restarted-queue workload retains one explicit Finish and one saved
Retry-After across real Watcher worker and lease replacement. An injected
dispatched lost reply remains uncertain, with the original's SHA-256, cutoff
and queue identity unchanged. This workload has no GUI prompt owner and does
not measure prompts or prove that this ambiguous request committed remotely.

A separate successful mixed-fault restart uses one exact Watcher source. It
holds the real optional Activity writer while an Import save and an independent
queue projection complete. It injects a temporary readback failure into the
saved Retry-After transition. A replacement Watcher owner reads its original
Finish, reaches the injected confirmation without another Finish action, and
verifies the literal terminal journal. The fixture records synthetic dispatch
counts and source hashes. GUI prompts and live Gallery HTTP require distinct
coverage. The existing 13-wave virtual workload retains its original scope.

The native restart cases use two separate processes per journey. The first
process uses the production Watcher to accept photos and persist Finish. The
next process starts the real Tk or Qt shell with the same profile, exact linked
selection, journal and cutoff. Its local Gallery fixture reads the real
multipart requests and checks their original bytes and FIFO order.
The linked profile owner admits Windows and macOS paths. These cases are
mandatory in the hosted Windows selection. Linux discovery records explicit
platform skips and continues to exercise the portable queue and Tk owners.

In the two-photo lost-reply journey, the loopback server stores the first photo and
closes the socket without a response. After restart, a matching inventory
observation leaves receipt confirmation disabled. Native Activity can be
visited while the first row is uncertain. Only the exact Review and Skip
action releases the later item. The first source stays on disk and the queue
records it as skipped. The later photo encounters an HTTP 429 before storage,
honors a Retry-After above the local retry floor, and receives one fresh
insertion receipt. Each native driver observes the same startup finalizer at
admission and durable completion. The native Watcher also receives one
temporary permission failure during initial journal verification. The physical
owner retries once before permitting dispatch.

The three-photo unattended journey restarts after the first receipt and the
second photo's durable Retry-After. After the first process exits, the fixture
reverses the two remaining paths in the saved `pending` list and preserves the
item records. The restarted store must synchronize and read back the exact
original journal hash while Activity is held and before sending the retry.
After the second receipt, the server drops a read-only inventory response for
the third photo. The client must retry inventory before uploading that photo
once. Both journeys exercise a held optional Activity sidecar and one
interrupted retry-row readback. The native drivers count button actions and
blocking prompts and verify the terminal queue and exact flight plan. The
four selected tests publish redacted JSON, including original hashes, request
order and the damaged and repaired journal hashes for the unattended case.
Portable fixtures also verify read-only inspection and refusal when membership
or order evidence is invalid. The hosted profile uses loopback transport.

Live MSFS 2020 and MSFS 2024 remain separate acceptance: record exact build,
before/after UTC in two distinct flights, pause/rate transitions, checkbox/tray
stop, reconnect and observed Live Time/Live Weather selections. Confirm the
one-based ZULU_DAY_SET convention per available runtime, particularly leap day
and year rollover. Native mocks do not establish live/installed acceptance.

The installer contract also covers forced shutdown before file replacement,
exact installation-path matching, verified exit, and refusal on unknown state.
Compile the real script with the existing Inno Setup compiler. Manual upgrade
acceptance must check a running/tray uploader and both onefile processes, silent
installation, an uploader copy in another directory, and refusal when shutdown
or WMI verification is unavailable. Compilation/source contracts do not prove
live shutdown behavior; WMI query latency is controlled by Windows.

Self-update regression uses fake releases/transports to cover numeric versions
across paginated CMS releases, stable filtering, identical/conflicting
duplicates,
highest-version missing hashes, metadata/URL limits, same-release manifests,
streaming hash/size refusal, cancellation and unrelated partial-file
preservation.
UI fixtures cover the persistent version banner/header mark, Later/reopen
behavior, notice placement followed by content-driven sizing,
tray badge/menu/tooltip routing, clearing after a successful no-offer check, and
retaining a validated cached offer after failed rechecks and restart. Helper
fixtures exercise hourly scheduling, safe drain, ticket ownership, exact target
identity and elevated installation. AST contracts enforce documented, typed
definitions and absence of future imports in new updater modules/tests.
The central WinApp suite owns these checks; tests never download a live
installer.
The hosted portable job installs the constrained `winapp/requirements-core.txt`
in the Python interpreter selected for the audit. It sets
`PHP_GALLERY_REQUIRE_PILLOW=1`, so the tray-badge pixel fixture must run there.
Dedicated Qt jobs install the complete source requirements.

Frozen updater regression must distinguish the bundled `VERSION` text file from
Windows `version.dll`. Source tests cover explicit `version.dll`, `kernel32.dll`
and `shell32.dll` names with System32 search; build qualification also runs the
read-only native API smoke switch in a copied frozen helper before ISCC.
The smoke check must not install, elevate or mutate updater state. Verify an
installed 0.3.2 application's future helper handoff on Windows. A 0.3.1 app
copies
its old helper before installing 0.3.2 and may still show the earlier DLL error;
manual installation of the verified 0.3.2 installer avoids that old-helper path.

Manual installed-Windows acceptance covers automatic/manual checks, UAC
acceptance
and cancellation, a running/tray uploader and both onefile processes, active
uploads/watchers/media preparation, worker-drain timeout, genuine installer
progress, disconnects, and restart as the original user with saved
settings/jobs.
Self-update must refuse replacement while the exact installed process remains,
preserve unrelated copies and never force-kill workers. Verify native
Python/source
mode's manual installer workflow. Installation failure has no automatic
rollback.
Fakes/source contracts do not establish live UAC, pipe progress or
target-machine
process behavior.

The incorrect reply-object-ID filter is a confirmed code bug, but the reported
FS2020 timeout did not record the returned object ID. Do not claim that a
nonzero
ID was observed or that fake tests establish its live fix. Retest on the
affected
PC and retain the bounded receive/rejection diagnostics if acquisition still
fails.

Real-simulator acceptance requires separate Windows runs with MSFS 2020 and
MSFS 2024: capture a watched screenshot during a flight, confirm provider/source
and degrees/feet in logs, and verify the uploaded image's map position. In 2024,
compare camera coordinates with an external/drone camera, then make the camera
unavailable and verify aircraft fallback. With the simulator closed, upload must
still succeed. Capture several screenshots quickly and confirm per-file metadata
and optional source deletion. In an installed build, check that the local log
resolves the bundled `runtime/simconnect/SimConnect.dll` in PyInstaller's
extraction directory. Copy diagnostics must show the last result without
triggering a
new connection. Fake-DLL tests and packaging checks cannot establish live native
compatibility or simulator response timing on another workstation.

`php tests/run.php` is retained for compatibility and delegates to
`scripts/audit.php --suite=php-regression --no-report`. Agents use the central
entrypoint with reports and select focused checks according to changed behavior.
Reuse a successful result while its source, inputs and coverage remain current.

## Gallery integrity and panel integration

Use the central audit for these checks, not a second manual test loop. The
disposable MySQL workflow wrapper accepts `--quick` during implementation and
`--audit` for the final full profile. Explicit fixture opt-in and validated
MySQL/browser executable paths remain mandatory; it must never reuse live
configuration, galleries or database state.

The registered regression tree now includes displaced-folder catalog
preservation, owned-worker image-move interruption/recovery, independent-session
edit revisions, portable duplicate-column migration replay, pre-activation
enforcement refusal, replay-safe
operation keys, raster decode admission and bounded destination search.
The disposable HTTP journey also covers duplicate-title creation and replay,
rename past occupied disk and catalog slots, descendant/photo preservation,
stable sibling URLs and numbered sidecar import. The pure names-only report
fixture checks that canonical numeric suffixes need no automatic repair.
Full-profile browser fixtures cover panel load ownership, native keyboard focus,
in-memory drafts and parent-picker integration. A passing Node seam test is not
reported as real browser interaction.

The source contract task stores complete value-free inventories under the
individual audit run directory. Its PASS means discovery succeeded and reliable
category counts stayed within reviewed historical caps; the console still
reports
remaining documentation/policy debt. Changed-declaration/MVC contracts remain
distinct enforcement checks. Manual mobile, Firefox/WebKit and
assistive-technology acceptance are not inferred from Chromium results.

### Gallery title-picture selection

`tests/gallery_cover_selection_test.php` owns the ordered selection decoding and
resolver contracts: legacy `NULL`, explicit Automatic, direct-photo ownership,
the four-photo bound, deterministic two-photo selection, accessible child
fallback, public visibility filtering, stale selections, and selection revision
changes. `tests/gallery_edit_writer_snapshots_test.php` covers atomic ordered
persistence, direct ownership, migration readiness, the four-photo write limit,
sidecar refresh, and reuse of the exclusive single-cover writer. Sidecar and ZIP
ID remapping are implemented by their existing transfer owners and still need
transfer-level qualification. Three-state action logic is added to the existing
`tests/admin_side_panel_delegation/cover_stars.mjs` fixture and is consumed by
the registered `tests/admin_side_panel_delegation_test.mjs` suite. The browser
editor-preservation and lost-response fixture is
`tests/support/admin_gallery_cover_stars_browser.mjs`; the existing registered
`tests/admin_panel_lifecycle_browser_test.mjs` runs it for its default lifecycle
fixture. The real HTTP cover cycle extends
`tests/gallery_edit_concurrency_mysql_test.php` and uses its existing disposable
database/HTTP setup. These are additions to existing audit-owned suites: they do
not add YAML owners, create an alternate runner, or change the protected
evaluator registry. `tests/runtime_module_plan_test.php` and
`tests/support/runtime_module_fixture.php` protect the selective Admin bulk
route's authored dependency closure and actual prepared module availability.
These sources describe coverage ownership; their presence alone does not prove
that a run passed.

Hosted candidate preparation is authoritative for regenerated runtime modules,
inventory, and exact-SHA qualification. Manual browser acceptance remains
separate: verify G2 -> G3 -> arm G3 -> add G2 -> reset to G2, then repeat with
the order reversed; verify persistence after reload and a new Admin session;
change to Automatic and verify direct-photo, child-only, and mixed galleries.
During each star click, confirm the right panel, selected tab, scroll position,
unrelated draft fields, and loaded/preloaded image rows remain in place while
the public gallery refreshes. Also verify a lost/failed response triggers the
passive authoritative state GET and reconciles a changed revision in place
before any retry, since a server error may occur after persistence. No live
manual acceptance or hosted CI result is asserted by this documentation update.

## Canonical Feature Capability Policy

The optional-feature architecture is protected by five focused PHP contracts
that are registered in the normal PHP regression suite:

- `tests/feature_policy_core_test.php` validates canonical definitions,
  configured/effective state, dependency semantics, simple and compound route
  ownership, registry validation, and compatibility wrappers.
- `tests/feature_policy_adapters_test.php` validates default feature-flag
  storage, explicit app-setting storage, domain adapters, subordinate-setting
  preservation, and idempotent fresh-install seeding.
- `tests/feature_policy_admin_test.php` validates grouped Admin > Features
  state, stale revision rejection, scoped patch validation/preservation,
  idempotent factory reset, fresh-install defaults, dependency blockers and
  bounded health presentation.
- `tests/feature_policy_inventory_test.php` statically audits registered
  capability literals, owned UI/routes, Admin navigation/settings metadata, and
  feature-specific guard placement.
- `tests/feature_policy_stage13_contract_test.php` applies reusable OFF/ON route
  checks across the registry, dependency recovery, bounded/redacted health
  diagnostics, non-destructive data policy, and early exits for expensive
  optional work.

`tests/admin_features_browser_test.mjs` uses the real controller/view and
capability service against isolated settings through
`tests/fixtures/admin_features_view.php`. The central browser suite checks
390, 1200, 1700 and 2560 px layouts with production/legacy CSS: one, two,
three and at most three occupied columns. Whole groups remain intact and stack
with the same small gap regardless of neighboring group heights. A constrained
450 px workspace also stays in one column on a wide viewport. Layout is checked
again after autosave and reset replace the groups. Coverage retains switches
before names, compact rows, touch targets, serialized scoped saves, group
actions, factory reset, dependency blockers, focus retention and a committed
write
whose response is lost. Recovery must read without replaying that mutation.
The real-database HTTP journey also exercises authenticated autosave/passive
reads, anonymous and CSRF rejection, stale revisions and state restoration.

These tests do not replace subsystem regressions. Multilingual content still
proves loader suppression and translation recovery, Gallery Trash tests still
own Trash data/settings behavior, Viewer tests still own account data, and
feature-specific tests still own Smart Gallery, duplicate detector, tag,
updater, database-maintenance, favicon, benchmark, and thumbnail behavior. The
capability tests protect the cross-feature orchestration boundary.

For Features UI acceptance, resize the workspace through one, two and three
columns with the production cascade, including expanded/collapsed navigation.
Groups flow down each column before continuing to the next, remain whole and
do not share row heights. Check long labels, keyboard reading order and help
near a column edge. Group tint/indentation must distinguish bulk switches from
feature switches; the latter precede names. Toggle a row and a mixed/all-on
group,
inspect factory differences and a dependency blocker, then test factory reset.
Keep the starting preference snapshot and restore it after a live acceptance
journey. Verify the plain question mark opens beside its trigger, Escape/outside
click closes it, and keyboard focus remains visible after saving. Confirm no
JavaScript errors or page navigation and no second Save action with JavaScript.

For manual Admin acceptance after a policy change, verify one enabled and one
disabled capability in **Admin > Features**, one dependency-blocked capability
when applicable, a direct owned route, the corresponding navigation/control
visibility, and OFF -> ON restoration of already stored subsystem state. On a
mixed core page, verify read-only/core actions remain reachable while only the
disabled optional mutation is refused. Do not trigger every optional schema
merely by opening Admin > Features.

## Multilingual Content

For exceptional focused diagnosis of multilingual behavior, the registered tests
include `php tests/content_localization_model_test.php`,
`php tests/admin_content_localization_test.php`,
`php tests/public_content_localization_test.php`,
`php tests/openai_text_assist_model_test.php`,
`php tests/public_language_preference_test.php`,
`php tests/translation_catalog_consistency_test.php`, and
`php tests/migration_consistency_test.php`.

Coverage includes unclassified existing content, all maintained languages,
invalid-language rejection, independent gallery-field fallback, non-mixed photo
caption variants, blank-row deletion, batch/cache behavior, side-panel FormData
ownership, access-before-localization ordering, server-rendered
cards/lightbox/SEO, translated search terms, sidecar transfer, and review-only
provider drafts. Translation behavior must not alter slugs, paths, ordering,
filenames, visibility, access, NSFW, or media authorization. Required
GitHub-hosted `full` CI owns PHP syntax checks and complete regression
qualification for the prepared SHA; avoid duplicating them locally.

## Path Resolution In Split Modules

`tests/module_split_path_resolution_test.php` protects the one regression class
that a mechanical module split introduces without changing a single byte of a
function body: a part file lives one directory deeper than its module entry
file, so a moved `dirname(__DIR__, 2)` resolves to `app/` instead of the project
root. The code still parses and still runs; it just reads and writes the wrong
location, so neither `php -l` nor a byte-for-byte function comparison detects
it.

The test discovers every part directory in the repository, ignores comments so a
docblock may warn about the wrong depth, proves each `dirname(__DIR__, N)`
resolves to the repository root, and then asserts the concrete outcomes that
matter: Admin test-run storage stays at `cache/admin-test-runs`, migration job
storage stays at `cache/gallery-migrations`, neither moves inside `app/`, the
migration instance identifier stays derived from the repository root because it
feeds migration job identity, and SQL callsite reporting still excludes the
whole
instrumentation module. Extend it whenever a split module gains a new
project-root path or a new stored location.

## Source Contracts Against Split Modules

Several services and controllers are split into part files under a sibling
directory named after
the module, with the original file kept as the module entry point. A source
contract that reads such a module with `file_get_contents()` sees only the entry
point and silently stops protecting the implementation.

Read the whole module instead:

- in a PHP test, `require_once __DIR__ . '/support/module_source.php';` and call
  `module_source(__DIR__ . '/../app/services/<module>.php')`;
- in `scripts/check_admin_mutation_contracts.php`, `contract_file()` already
  appends part files, so existing contract calls need no change.

In a test that uses bracketed `namespace X { }` blocks, put the `require_once`
inside a namespace block rather than before the first one.

Both helpers append parts in `require_once` order, so assertions that require
one
token to appear before another keep their meaning. Both are safe for modules
that
were never split, including JavaScript paths, so a shared source helper used for
mixed file types can route every read through them. The current split modules
are
listed under "Split Modules" in `ARCHITECTURE.md`.

For PHP fragments affected by source formatting, require
`tests/support/php_source.php` and use `php_source_contains()` instead of an
exact layout-dependent substring. It retains raw partial-string/markup matches
and can compare significant PHP tokens across whitespace and optional trailing
commas. Argument order, literals, operators and parentheses remain exact.
`php_source_contract_test.php` protects those positive and negative boundaries.
Token streams are also available through `php_source_contract_tokens()` when
an assertion must retain an exact call count. Markdown prose contracts must
accept continuation lines within their existing paragraph.

## Maintenance Center Regression and Manual Verification

The routine database export fixture also runs each Maintenance Center step
in a fresh selective PHP process. It covers passive loading, a full read-only
analysis with retention followed by export, idle and active scheduler estimates,
an optional-task storage error, and authorized execution through lease contention,
checkpoint continuation and exact artifact completion. The fixture prints the
elapsed time of these Maintenance Center operations and reuses the bounded
export dataset and disposable database.

`tests/maintenance_center_test.php` is the focused no-database contract for the
central Maintenance Center. The central PHP regression suite executes it
automatically. It covers registry keys/dependencies, deterministic pipeline
order, state-machine transitions, optional deep-media selection, weighted
monotonic progress, persistence/lock schema, read-only Analyze boundaries,
task/phase selective-module mapping and controller loader injection before
callbacks, reviewed dynamic dependency policy, stale-plan revision inputs,
one-table-per-step ANALYZE/OPTIMIZE wiring, current eligibility rechecks,
cooperative cancellation evidence, automatic site-maintenance lock precedence,
independent download/cache operation order and failure isolation, bounded
exception classification and raw-message redaction, POST/CSRF/Admin
mutation-envelope contracts, route wiring, browser continuation without reload,
Dashboard/navigation integration, and Maintenance Center translation-key parity
across English, Czech, German, and Swedish. The compact review keeps required
preflight and final verification automatic, shares switches across optional
tasks, routes deep media verification through the thumbnail administration
owner, and defaults the optional music-repository relocation to selected.
The optional attachment-usage task is also selected by default, remains behind
preflight, and reuses the existing attachment owner. The fixture executes its
read-only schema analyzer and adapter-backed worker executor across resumable
slices, checking cumulative cursor/counters, per-slice metrics and terminal
warnings for failed snapshots.

The execution regression reads the saved JSON checkpoint after each real
execution step. It checks activity counts across single-step and resumable
tasks, including ANALYZE, OPTIMIZE and final verification. It also checks
equal messages from separate slices, warning severity and task context,
fallback activity, progress, and the separate job completion entry. A fixture
job store and physical-operation adapter exercise recovery from a saved atomic
attempt, terminal retry, cancellation, disabled tasks and failed statements.

The same contract exercises regional versus whole-cache completion, boolean
scheduler yields versus integer preserved-file counts, and the exact central
32-slice boundary. `tests/cache_lifecycle_registry_test.php` executes the real
central cache adapter against disposable SQLite/filesystem state with failed
regions in retry backoff and healthy regions not yet due. It verifies bounded
deferral logging, unchanged checkpoints and isolation of invalid status JSON.
`tests/maintenance_center_controls_test.mjs` exercises the production async
control owners with held responses: pause during execution, cancellation during
analysis/execution, cancel taking priority over pause, cancellation flag
consumption and a queued cancel surviving transport failure. It uses no live
maintenance data. Real browser/server cancellation remains a manual check.

A real MySQL/MariaDB physical rebuild is environment-dependent and is not proven
by the source-level fixture. On a disposable migrated installation, manually
verify:

1. Open **Maintenance > Maintenance Center**, start Analyze, and confirm the UI
   explicitly states that analysis is read-only. Reload during analysis and
   confirm the same job continues from its persisted task index. Confirm
   separate analysis/execution requests load the site, log-archive and database
   maintenance owners without missing-function errors. On a disposable
   installation with a missing migration ledger, confirm the pending-migration
   inspection refuses readiness without creating the ledger.
2. Review the compact ready plan. Confirm Cleanup, Media, and Database tabs
   group the optional work under shared switches, with short task labels and
   question-mark details. Confirm preflight and final verification run
   automatically without disabled checkboxes, music relocation starts selected
   but can be turned off before execution, and deep thumbnail verification
   remains opt-in and available even with no findings, through its thumbnail
   owner.
   Confirm large/protected/unknown database tables are not silently scheduled.
   Change an application/schema/registry revision on a disposable instance and
   confirm an old ready plan is rejected as stale.
   Confirm important status and errors stay visible, technical activity is
   available on expansion, and diagnostic error context exposes only the
   source basename and line rather than a private path or stack trace. For an
   undefined PHP function, class, or constant, the safe symbol name may appear;
   raw exception text remains hidden.
3. Start maintenance, reload during normal cleanup, close/reopen the Admin page,
   and confirm progress resumes without restarting completed tasks. Open a
   second tab and confirm it cannot advance the same job concurrently or start a
   conflicting central mutation job.
4. Trigger ordinary automatic `site_maintenance` while the central job owns its
   mutation claim and confirm the automatic run yields before telemetry or other
   mutations. Public read-only gallery traffic should remain available.
5. Request cancellation during bounded cleanup and confirm it takes effect
   before the next operation without claiming rollback. If cancelling while an
   `OPTIMIZE TABLE` call is already running, confirm the current atomic
   statement returns first and cancellation applies before the following table.
6. Force a browser/network interruption immediately after a physical table
   request. Confirm persisted `atomic_inflight` evidence prevents automatic
   replay of that same table on the next request and records the outcome as
   client-visible unknown instead.
7. Complete a run and verify the report separates logical rows removed, files
   removed, tables analyzed, tables optimized, skips/warnings/errors, and
   physical DB before/after bytes only when inventory data actually supports the
   claim.
8. Verify the Admin Dashboard card shows idle, resumable/running, and
   last-completed states correctly, including a central job owned by another
   administrator.
9. Make the legacy download-artifact cache unavailable on a disposable host.
   Confirm that its step records a bounded warning without a raw exception or
   private path, preserves completed manifest cleanup, continues to
   generated-ZIP cleanup, and does not fail the central job.

For ordinary source handoff, use hosted candidate preparation and its mandatory
`full` CI for the exact prepared SHA; releases use the hosted `release` profile.
Use relevant focused checks below as implementation feedback and retain their
coverage and environment limits. The hosted matrix qualifies the prepared SHA.

## Test Layers

### 1. Syntax Checks
Syntax checks are owned by the central audit during normal agent verification.
For targeted diagnosis of a parser failure, a single file can still be checked
directly:

```bash
php -l path/to/file.php
```

The full profile performs repository PHP and JavaScript syntax validation
automatically. Do not duplicate that work with a second manual tree walk after
the audit.

### Version 0.97 recoverable gallery trash

`admin_trash_rendering_test.php` retains production POST/CSRF/confirmation,
availability, escaping and lifecycle-action assertions with the visible
preference group. The synthetic `admin_trash_confirmation.html` browser fixture
also covers immediate coupled preference writes, task serialization, canonical
panel refresh/focus, authoritative refusal, and lost-response locking followed
by a GET-only reload. No live Trash preference or payload is changed by those
fixtures. They run under hosted FULL; BASIC remains syntax/declaration feedback.

`tests/gallery_trash_model_test.php` is the focused Version 0.97 contract. It
verifies default and bounded settings, independent automatic-purge opt-in,
token/path validation, retention countdowns, positive optional-column discovery,
disjoint live/trash roots, real nested filesystem moves, verified
cross-filesystem copy fallback, schema preflight ordering, guarded rollback,
bounded maintenance purge, route authentication/POST/CSRF ownership, canonical
Admin mutation envelopes, both ordered migrations, and maintained-language keys.
The central PHP regression suite also retains mutation-schema policy, migration
consistency, dashboard deferral, Admin side-panel, cache-revision, translation,
deployment-policy, and function-documentation coverage.

For manual release acceptance on a disposable migrated installation, delete one
gallery with nested subgalleries, originals, generated thumbnails,
branding/sidecars, translated metadata, and tags from each supported Admin
delete surface. Confirm it immediately disappears from public discovery, appears
under **Maintenance > Trash**, and restores to the original hierarchy with
metadata intact. Confirm restoration refuses an occupied original path without
overwriting live content. Permanently delete one entry, then empty more entries
than the configured cleanup batch and verify the browser continues bounded
requests while the Maintenance panel and browser URL stay in place. Disable
Trash and confirm only future gallery deletes use the legacy permanent path
while existing trash remains accessible. Enable automatic purge after a paused
period and confirm existing recoverable entries receive a fresh retention
window; exercise scheduled reconciliation and purge only on a disposable
fixture. Repeat with missing and unknown trash schema states and confirm enabled
recoverable deletion stops before filesystem or database mutation.
Individual-photo deletion must remain permanently destructive and outside this
gallery-trash workflow.

### Version 0.96 recursive gallery migration

Select the registered gallery migration checks for changes to manifests, API
routes, package planning, target-tree creation, resume state, the Admin form,
translations or browser orchestration.

```text
php tests/gallery_migration_model_test.php
php tests/mutation_schema_policy_test.php
php tests/stage3_auxiliary_mutation_contract_test.php
php tests/translation_catalog_consistency_test.php
node --check public/assets/gallery-modules/admin-gallery-migration.js
```

The focused model test exercises production helpers for legacy and recursive
manifest normalization, parent-first tree validation, cross-gallery asset
identity, atomic original/thumbnail grouping, deterministic receiver-sized
package plans, soft and hard byte limits, package JSON validation, and
malformed-tree rejection. The full suite retains route, feature-flag, SEO guard,
schema policy, localization, function-documentation, cache-revision, and
manifest integration coverage.

For manual verification, use two same-version disposable installations and
gallery-scoped API keys. Exercise both push and pull with **Include
subgalleries** enabled and disabled. Confirm the imported root is created as a
child of the selected receiving gallery, descendants retain their hierarchy and
supported metadata, and the selected parent is neither overwritten nor moved.
Include originals, multiple existing thumbnail formats, gallery branding,
translations, and flight-map data. Interrupt a package request, reload, and
verify target status skips installed asset keys before retrying. Confirm
completion is refused with a missing asset and succeeds only after every package
is present. Repeat with mismatched versions, wrong-gallery keys, malformed
package membership, checksum mismatch, path-like ZIP names, an unavailable
schema inspection, and a package above the receiving upload limit; each refusal
must occur without unauthorized target mutation. Revoke temporary API keys after
testing.

The Stage 1 through Stage 6 download sections below preserve the acceptance
criteria that applied immediately after each incremental stage. Later stages
intentionally supersede some earlier compatibility expectations, for example
Stage 4 removes Stage 2 tokenless manifest/source access and legacy capability
issuance from the progressive start response. For the current post-Stage-7
release, execute the Stage 7 checklist plus the retained invariants referenced
there; use earlier sections when bisecting or validating a rollback to that
specific stage.

### Public download hardening: Stage 1

Stage 1 keeps the existing download contract unchanged while adding operational
diagnostics and crawler hygiene. Before moving to the capability stages, verify
all of the following against the deployed build:

1. A normal physical-gallery Download click still opens the progressive browser
   dialog, fetches `download_gallery_manifest`, streams source files, and
   produces the ZIP locally.
2. Direct navigation to `index.php?page=download_gallery&id=<public-gallery-id>`
   still reaches the bounded no-JavaScript/server-ZIP fallback. Repeat the
   equivalent Smart Gallery checks.
3. Public download anchors render both `rel="nofollow"` and the `download`
   attribute while retaining `data-gallery-download` and
   `data-gallery-download-manifest-url`.
4. All physical and Smart Gallery legacy/manifest/source download responses
   include `X-Robots-Tag: noindex, nofollow`. A normal `gallery` or
   `smart_gallery` page must not receive that header from this policy.
5. `robots.txt` explicitly disallows all six download route names in
   query-string routing.
6. Force one controlled legacy preparation failure in a local/test gallery and
   inspect the Admin log. The event must contain the resource ID, exception
   class, sanitized exception message, request method, route, request ID when
   available, `download_mode=legacy`, stable failure stage/reason, bounded
   User-Agent, Referer without query/fragment data, and a keyed client-IP
   fingerprint rather than a raw address. SQL, stack traces, filesystem paths,
   cookies, share/access tokens, and arbitrary headers must not appear.

Hosted candidate preparation refreshes and checks the manifest, and the required
central CI checks PHP syntax; do not repeat those steps locally except for
explicit diagnosis. The deployment ZIP normally omits `tests/`, so absence of
the source test tree in a production deployment package is expected and must not
be "fixed" by adding ad-hoc runtime test files.

### Public download hardening: Stage 2

Stage 2 adds optional stateless HMAC download capabilities while preserving
every tokenless Stage 1 route. Verify both paths because the capability path is
intentionally parallel, not mandatory yet:

1. Request `index.php?page=download_gallery_start&id=<public-gallery-id>` and
   confirm the JSON response contains `ok=true`, a `progressive` capability, a
   separate legacy capability, expiry metadata, and capability-bearing
   manifest/legacy URLs. No ZIP artifact should be created by this request.
2. Open the returned physical-gallery manifest URL. Confirm it succeeds, every
   returned source URL carries the same progressive capability, and the browser
   ZIP can be assembled normally. Repeat with a public downloadable Smart
   Gallery using `download_smart_gallery_start`.
3. Change one character in a capability, use it with another gallery ID, use a
   physical-gallery token on a Smart Gallery route, and use a progressive token
   on the legacy route. Each request must fail cheaply with HTTP 403 before
   manifest traversal or ZIP building.
4. Verify expiry by issuing a test token with the service-level test harness or
   by temporarily shortening `runtime_limits['download.capability_ttl_seconds']`
   in a local config. Expired capabilities must return 403. Oversized/malformed
   capabilities must also be rejected before JSON/resource work.
5. Re-run the original tokenless `download_gallery_manifest`,
   `download_gallery_file`, `download_gallery`, and all Smart Gallery
   equivalents. They must behave exactly as Stage 1 did. This is the Stage 2
   rollback/compatibility invariant.
6. Confirm `download_gallery_start` and `download_smart_gallery_start` are
   behind the existing Downloads feature flag, receive
   `X-Robots-Tag: noindex, nofollow`, and are listed in `robots.txt`.
7. Confirm existing `config.php` files need no edits. Capability signing must
   derive a purpose-specific key from the existing stable application secret
   unless a dedicated `download_security.capability_secret` override is
   explicitly configured.
8. Review `app/configuration_defaults.php` as the canonical source for
   download/browser-upload operational limits. Feature modules must consume
   these values through `cms_runtime_limit()` rather than redeclaring numeric
   policy constants.

Run the relevant capability regression when changing this flow. Hosted
preparation checks generated integrity and the mandatory matrix independently
checks PHP syntax and the capability regression.

### Public download hardening: Stage 3

Stage 3 moves the normal JavaScript downloader to header-transport capabilities
while keeping the bounded query transport only for compatibility. Verify:

1. Click Download on a physical gallery and a downloadable Smart Gallery. The
   browser must POST to the corresponding `*_start` route before any
   manifest/source request and must not navigate away from the page.
2. In Network, confirm normal manifest and source URLs contain no `capability=`
   query parameter. Requests instead carry `X-PHP-Gallery-Download-Capability`,
   responses are `private, no-store`, and `Referrer-Policy: no-referrer` is
   present.
3. Remove the header, alter the token, use the wrong scope/resource type/ID, or
   let the token expire. Manifest/source requests must return 403 before bounded
   enumeration/source resolution.
4. Exercise the documented query-token compatibility path manually and confirm
   it remains resource/scoped, bounded, and noindex. Supplying different header
   and query tokens must fail.
5. Confirm the browser still validates source `Content-Length` against manifest
   `size`, handles source-version 409 by failing/retrying the download rather
   than silently creating a corrupt ZIP, and preserves ZIP64 behavior for large
   local archives.

### Public download hardening: Stage 4

Stage 4 makes every crawler-reachable legacy GET/HEAD route cheap and
non-building. Verify:

1. `GET` and `HEAD` for `download_gallery?id=<id>` and
   `download_smart_gallery?id=<id>` may render/describe the explicit fallback
   confirmation, but must not enumerate a manifest, create a partial ZIP, or
   change the immutable artifact/cache tree.
2. The public hero control is an explicit POST form containing resource ID plus
   a valid `legacy` capability. With JavaScript enabled, progressive enhancement
   intercepts it and uses the progressive start handshake. With JavaScript
   disabled, POST submits the bounded legacy fallback.
3. A POST without capability, with malformed/expired capability, wrong resource
   ID/type, or a `progressive` token must return 403 before manifest enumeration
   or ZIP building.
4. Confirm large legacy requests still stop at configured file/byte caps with a
   controlled response. Normal progressive browser downloads are not subject to
   the smaller legacy fallback cap.
5. Confirm no normal public page contains a crawlable URL whose GET alone can
   trigger server ZIP construction.

### Public download hardening: Stage 5

Stage 5 adds canonical single-flight and global build admission around the
remaining deliberate legacy build path. Verify with two or more parallel POST
requests against an uncached small gallery:

1. Only one request owns the canonical build lock. A duplicate build receives
   HTTP 503 plus bounded `Retry-After`, or reuses the completed result if
   publication wins the race.
2. Start builds for different resources until
   `download.legacy_max_concurrent_builds` is reached. Further uncached builds
   must return 503 without waiting indefinitely or beginning ZIP work.
3. A completed cache/artifact hit must not consume a global build slot and
   transfer speed must not be throttled.
4. Changing only capability nonce, request ID, User-Agent, host, or irrelevant
   query parameters must not change the canonical build key. A true
   gallery/result revision must change it.
5. Kill a local build process while it owns a lock and retry. Kernel `flock()`
   release must allow recovery without manual lease deletion; incomplete partial
   output must never be served.

### Public download hardening: Stage 6

Stage 6 makes completed legacy fallback ZIPs immutable managed artifacts.
Verify:

1. First authorized legacy POST builds and atomically publishes one artifact.
   The next POST for unchanged content reuses it without invoking ZIP
   construction again.
2. Mutate a physical gallery or change the canonical Smart Gallery result. The
   new revision/fingerprint must use a distinct artifact identity; the old
   artifact remains isolated until maintenance eligibility.
3. Inspect `metadata.json` in a local cache fixture. It may contain bounded
   artifact identity, timestamps, size, and expected count, but never capability
   tokens, visitor/client identity, public URLs, or source paths.
4. Simulate interrupted publication. `.partial-*` content must not be returned
   by artifact lookup/serve paths.
5. Run maintenance while one artifact is served/built under its lease. Active
   content must be skipped. Eligible expired artifacts, abandoned partials, and
   stale inactive coordination state may be removed only from managed cache
   roots.
6. Temporarily lower `download.legacy_artifact_cache_max_bytes` or raise the
   free-space margin enough to refuse a new build. Confirm HTTP 507, no partial
   published artifact, and an Admin event
   `download.legacy_cache_capacity_refused`.
7. Restore production limits and confirm physical default retention is seven
   days, Smart Gallery retention one day, partial retention six hours, and
   inactive coordination retention 24 hours unless locally overridden.

### Public download hardening: Stage 7

Stage 7 reduces repeated progressive-manifest filesystem cost without weakening
current authorization. Verify both physical and Smart Gallery routes:

1. Use an Admin test run or browser/devtools timing against a small, medium, and
   large gallery. On the first authorized request inspect the
   `download_manifest_profile` component, `Server-Timing`, and
   `X-PHP-Gallery-Manifest-Cache: miss`. Record SQL query delta when Admin test
   instrumentation is active, gallery/image row counts, filesystem checks/size
   reads/realpath checks, elapsed time, and memory. Repeat immediately and
   expect `hit` with the per-source filesystem work absent while normal
   authorization/query work remains.
2. Repeat the exact request with irrelevant parameters such as `&noise=1`, a
   different request ID, or a newly issued capability for the same content. It
   must resolve to the same revision-keyed cache entry. Do not use arbitrary
   query parameters that the dispatcher itself rejects as a proxy for cache
   identity; verify the cache header and on-disk revision filename instead.
3. Inspect one cached `.download-manifests/<type>/<id>/<revision>.json` fixture.
   It may contain only format/resource/revision/timestamp plus normalized
   `name`, `size`, `image_id`, `version` data and totals. Search the file for
   the active capability token and confirm it is absent.
4. Change gallery/image metadata that affects the physical content revision, or
   change Smart Gallery rules so the ordered result changes. The next manifest
   must miss the old identity and produce current metadata. Changing only
   title/host/client/query data that does not affect downloaded file content
   must not create a new revision entry.
5. While a metadata cache entry exists, revoke access or make a source
   image/gallery non-public. A request that is no longer authorized must fail
   before the cache can grant content. Smart Gallery membership must be
   recomputed before cache reuse. Capability validation remains mandatory on
   every protected manifest/source request.
6. Request one manifest/source with POST or HEAD,
   malformed/oversized/non-decimal IDs, array parameters, or malformed source
   version. Expect 405/400 before DB/filesystem work as applicable. Valid GET
   follows capability, resource lookup, authorization, revision/cache, bounded
   work, then transfer ordering.
7. Source-file requests must still independently resolve gallery/Smart Gallery
   membership, image visibility, containment, size, and optional `v` version.
   Generated URLs also contain `mr` and `s`; confirm the SEO request guard
   accepts both parameters on `download_gallery_file` and
   `download_smart_gallery_file` before dispatch. When the actual size differs,
   the endpoint must return 409 and invalidate only an exact cache entry that
   proves the same image/version/expected-size tuple. Tampering with `s` must
   not evict a valid cache entry. The successful response retains exact
   `Content-Length`, no intentional bandwidth throttle, and authorized PHP
   `readfile()` streaming.
8. Exercise the SEO guard with a deliberately unexpected parameter while the
   same request also contains a fake `capability`, `token`, or `share` value.
   The sampled Admin security event may record the request path and unexpected
   parameter names, but its `request_uri` field must replace the entire query
   string with `?[query-redacted]`; no bearer/query value may appear in the
   event context.
9. For the no-JavaScript legacy path, mutate a source file size after a manifest
   has been cached. Before any ZIP build, the server must recompute current
   aggregate source bytes, invalidate stale manifest metadata on mismatch, and
   enforce `download.legacy_max_source_bytes` against actual bytes rather than
   the cached total.
10. Run scheduled/site maintenance and confirm expired/corrupt manifest metadata
    and old partials are removed within
    `download.manifest_cache_cleanup_max_entries`; unrelated ZIP/cache/media
    files must not be touched by this cleanup.
11. Disable JavaScript and verify the explicit Stage 4-6 bounded legacy POST
    fallback still works for a small physical and Smart Gallery. Re-enable
    JavaScript and verify both progressive downloads end-to-end, including ZIP
    creation in the browser.
12. Require the hosted PHP 8.1 compatibility job, central syntax checks,
    canonical candidate manifest preparation, and full CI qualification of the
    exact published SHA. The central full profile already owns the registered
    Node suite. Production deployment ZIPs normally omit `tests/`, so record
    that absence rather than inventing runtime tests.

Stage 7 runtime defaults are centrally merged and require no existing
`config.php` edit: physical manifest metadata retention 86400 seconds, Smart
Gallery retention 900 seconds, maximum single metadata file 16777216 bytes, and
bounded cleanup scan 10000 entries. A rollback may delete only the private
`.download-manifests` subtree; the next authorized request follows the
cache-miss path and the progressive protocol remains unchanged.

### Gallery download dialog UX regression

The centrally registered `gallery_download_dialog_browser_test.mjs` fixture
owns the focused rendered-browser regression for the public gallery and Smart
Gallery download dialog. It must load production markup, styles and browser
module code and use a small representative manifest. Keep authorization,
capability, manifest revision, source delivery, size-limit, memory-fallback and
no-JavaScript server-ZIP assertions in their existing download owners; this
dialog fixture must not replace or duplicate those contracts.

In Chromium at 100% zoom, cover desktop, ultrawide desktop and narrow/mobile
viewports in light, dark and user-configured Theme states. Verify the gallery
name when available, resulting ZIP filename, compact Files/Source data/Format
row, and that source bytes are not presented as the exact compressed ZIP size.
The disclosure starts collapsed. Opening it renders only a bounded view of a
large manifest, not thousands of DOM nodes up front. Each bullet-free row must
show a safe archive entry name and source size; photos show positive stored
pixel dimensions when available, while PDF/music entries show size only. Check
long-name wrapping, no horizontal overflow, text-only rendering and the cap
notice only when entries are omitted. The preview comes from the same manifest;
do not add a request solely for these facts. Internal URLs, authorization
capabilities and server filesystem paths must not appear.

Exercise the action-availability matrix through manifest preparation, ready,
active transfer, safely interruptible finalization, successful browser handoff,
recoverable failure, cancellation, empty gallery, unsupported mode and a second
open after completion. For every state, check computed visibility and
keyboard reachability of Start/Save, Retry, Cancel and Close, including the
computed `display` of hidden shared buttons. Check focus return, Escape,
touch-sized interaction targets and accessible names without relying on hover.
Progress checks cover total completion, percent, transferred/total source data,
completed files, current filename and phase; updates must remain presentation-
rate-limited to a reasonable presentation frequency while chunks arrive.
Distinguish transfer, ZIP finalization and
handoff. A browser-mediated handoff must not be reported as proof that the file
was saved to disk.

The hosted central `browser-tests` job runs
`php scripts/audit.php --suite=browser-map` in FULL qualification and executes
this registered Chromium fixture. Feature BASIC checks changed-source syntax
and named-declaration documentation only; it does not execute browser or other
functional regressions. Separately review the same viewport and Theme matrix
in the applicable production WebKit build, and record its exact browser
version. If testing actual Safari, identify it as Safari; WebKit automation is
not evidence of testing actual Safari. Preserve the existing no-JavaScript
bounded server-ZIP fallback and Stage 1 through Stage 7 security and lifecycle
invariants in their current owners.

### 2. Script-Level Tests

Historical focused commands below are diagnostic references. The
[agent execution rule](#agent-execution-rule) selects local qualification
before protected integration. The hosted matrix still qualifies the exact prepared candidate.
For local diagnostics, the existing full audit command is:

```bash
php scripts/audit.php --profile=full
```

The central full profile owns every registered standalone Node model. Do not
glob `tests/*_test.mjs` manually: the ZIP writer tests require managed temporary
output paths, ZIP64 is classified as slow coverage, and browser integration has
a different environment contract. When diagnosing one Node failure directly, use
the exact invocation recorded in `scripts/audit_registry.php`. The central
runner creates and removes temporary ZIP outputs automatically.

Production packages contain only the reviewed production and companion
inventory. Build an explicitly requested folder or ZIP with
`php scripts/package_production.php --root=<source> --directory=<new-directory> --zip=<new-archive.zip> --timestamp=<candidate-epoch>`.
Tests, gallery media, credentials and runtime state have no opt-in in this
builder; source review uses the separate Git source archive. Membership-only
inspection remains available through `scripts/release_files.php` and must not be
represented as content-hash verification.

Browser ZIP-import changes must additionally verify stored and Deflate archives,
nested image paths, mixed supported and unsupported entries, empty archives,
damaged central directories, encrypted/ZIP64 archives, traversal names, hidden
`__MACOSX` metadata, oversized entries, expansion-ratio limits, duplicate
filenames, and a ZIP selected while browser-assisted upload is unchecked or
unsupported. The archive itself must never reach the classic PHP upload request;
extracted valid images must still use the existing browser preparation,
batching, server validation, thumbnail, and Admin side-panel progress pipeline.

For Windows upload-automation regression testing, exercise both the
watched-folder screenshot path and manual WinApp upload. The canonical multipart
request must use `X-Gallery-API-Key`, `images[]`, `create_thumbnails`, optional
`image_client_ids[]`, and optional `client_thumbnails[]` metadata. With local
thumbnail generation available, verify the client can submit the full JPG+WebP
compatibility matrix against both thumbnail modes: a modern WebP-only server
must accept the original and WebP variants while counting valid JPG extras as
skipped without returning an upload error or triggering watcher fallback to
server-side thumbnail generation; a legacy server must accept both formats. Keep
invalid/unknown formats, MIME mismatches, unsupported sizes, and malformed
thumbnail uploads as hard request failures. Watched screenshots should also
preserve optional Flight Simulator camera metadata and inventory-based duplicate
suppression.

For create-with-upload regression testing, also create a new child gallery with
one or more photos while browser-assisted upload is enabled. Confirm exactly one
gallery row/folder/card is created and each selected photo is stored once. The
successful browser result contains canonical `fallback` metadata as an object;
this must not cause the classic upload path to run afterward. With selected
photos and browser processing checked, deliberately break one required browser
capability or worker preparation step and confirm the upload stops before
persistence instead of switching to classic PHP upload. A browser batch with
thumbnail creation enabled must carry `prepared_thumbnails_required=1`, and PHP
must reject an incomplete prepared-thumbnail manifest before storing originals.
The literal `fallback === true` path is reserved for an empty create-gallery
submission with no files. Run `php scripts/check_admin_mutation_contracts.php`
to protect these invariants. Repeat once with browser preparation disabled to
confirm the classic path still creates exactly one gallery and remains the
explicit server-side choice.

Run the registered `tests/admin_upload_clipboard_browser_test.mjs` owner in
Chromium for the browser-prepared upload summary. Hold the server response
after sending the ZIP and verify that the transfer meter fills while confirmed
picture and batch counts stay at their earlier values. Force a retry and confirm
that only the current transfer restarts. Then start a new upload and verify that
its counters reset. Use a photo without browser-detected metadata. Compare the
compact and standard native progress bars at matching viewport widths in the
light and dark Themes, and observe the metric region and upload queue while
counters change.

Run `node tests/browser_upload_zip_worker_test.mjs` for the generated
stored/Deflate mixed-archive worker fixture, manual mixed-selection streaming,
sparse large-archive admission above 64 MiB, global/drawer ordering, real worker
integrity skips, exact lost-ACK batch replay and pre-write refusal of a
malformed
later archive. The clipboard Chromium fixture verifies that a prepared source
ZIP has no PHP-size warning while direct originals and classic selections retain
theirs. Manually select a large real ZIP on desktop and narrow layouts, then
confirm bounded outgoing requests and the unchanged target gallery, including
Retry after interrupted transport. Physical process memory and Safari/Firefox
remain separate manual coverage. Node is a development-only test convenience;
it is not required by the deployed PHP application.

Run one focused test directly when diagnosing a failure:

```bash
php tests/gallery_visibility_model_test.php
php tests/duplicate_photo_detector_test.php
php tests/duplicate_photo_ledger_test.php
php tests/browser_upload_settings_test.php
php tests/gallery_public_paths_test.php
php tests/migration_consistency_test.php
php tests/migration_legacy_runner_compatibility_test.php
php tests/database_maintenance_test.php
php tests/database_maintenance_schema_repair_test.php
php tests/updater_safety_model_test.php
php tests/updater_resumable_state_machine_test.php
php tests/thumbnail_warmup_model_test.php
php tests/public_thumbnail_rendering_model_test.php
php tests/public_thumbnail_markup_test.php
php tests/hero_tag_theme_model_test.php
php tests/tag_metadata_mysql_compatibility_test.php
php tests/translation_catalog_consistency_test.php
php tests/lightbox_zoom_lifecycle_test.php
php tests/lightbox_zoom_integration_test.php
php tests/lightbox_zoom_translation_test.php
php tests/lightbox_zoom_quality_candidates_test.php
php tests/lightbox_zoom_quality_rendering_test.php
php tests/lightbox_zoom_quality_lifecycle_test.php
php tests/lightbox_zoom_quality_indicator_test.php
node tests/lightbox_zoom_model_test.mjs
node tests/progressive_thumbnail_renderer_test.mjs
```

The favorite shortcut test covers zero configured shortcuts, direct gallery
links, the optional main-page shortcut, duplicate/missing-gallery cleanup,
public visibility filtering, and HTML escaping.
The gallery dates test covers manual date range normalization, reversed-range
rejection, public display formatting with en dash separators, rendered date
attributes, and branch matching used by scoped EXIF suggestion reviews.
The duplicate photo detector tests cover exact checksum matches, normalized EXIF
candidates, file-size-only rejection, selected-branch/global scope,
deterministic and bounded pair expansion, persistent pair/exact-gallery
filtering, parent/child gallery independence, clickable public context links,
delete and ledger scope validation, detector-job pruning, database migration
contracts, reuse of the existing image deletion service, and in-place AJAX
side-panel integration for delete/ignore/clear actions. The ledger test
separately covers canonical pair storage, per-administrator keys, exact-gallery
semantics, cascade constraints, current-admin clearing, and protected
maintenance policy.
The gallery public-path test covers Czech transliteration, decomposed accents,
invisible Unicode characters, HTML entities, hierarchical paths, and sibling
slug collisions.

`admin_tag_catalog_filters_test.php` executes the real model/service over an
in-memory typed and confirmed-legacy tag schema. Gallery-only, image-only,
shared, music, unused and reserved-PDF records verify scoped membership,
counts/sorting and the unchanged default vocabulary for other callers. Unknown
schema, malformed scopes and reserved PDF queries retain their refusal paths.
The filter selects usage, not separate gallery/image tag identities: edits to
a shared tag still affect every assignment. Documents remains a disabled future
choice; direct requests show a pending explanation without a PDF editor.
The existing Settings browser fixture also imports the real tag coordinator:
filter and sort changes each cause one native GET submit, usage changes clear
old selection, sort keeps it, enhanced Apply hides, and content fields remain
explicit saves. The fixture prevents navigation and writes no tag data.

`admin_tags_layout_test.php` renders the real Admin tag view using prepared
page/panel, mixed-media, music and empty states. It checks catalog/editor/usage
containment, native selected links, field/help associations, distinct panel IDs,
existing POST/CSRF/limits, escaped text and media-specific public actions.
Hosted
FULL discovers this standalone regression through the central PHP registry.
For visual verification, inspect one/two/three group layouts, the narrow editor
jump below sticky navigation, transparent actions and 44px touch targets. Open
field help, verify viewport bounds, Escape/focus return and outside dismissal.
Use read-only filter/sort/selection actions. Exercise persistence in a
disposable
workflow fixture rather than changing a real tag for layout QA.

The tag metadata MySQL compatibility test guards the Admin tag-usage query
against MySQL error 3065 by requiring every DISTINCT ordering expression that is
not already projected to be included in the SELECT list.
The migration consistency test validates every migration definition, preflights
the complete migration set, and proves that old schema_migrations rows remain
harmless after obsolete migration files are removed.
The legacy migration-runner compatibility test verifies that PHP repair
migrations work both with the current definition-aware runner and with the
former SQL-only runner that may still be present during a partial patch
deployment.
The database maintenance test covers information_schema normalization, compact
and legacy schema detection, SQL-literal reference scoping, obsolete thumbnail
objects, orphan and expiry rules, deterministic duplicate survivor selection,
protected content/log/telemetry tables, report-only unsupported thumbnail
variants, Admin authentication, CSRF, confirmation contracts, and the absence of
filesystem cleanup side effects.
The Admin log scaling test covers indexed age/grouping migration contracts,
grouped browsing, bounded keyset exports, retention normalization, and the
archive-first deletion boundary. The Admin log archive maintenance test covers
protected day archive paths, self-describing JSON/HTML output, row-count
verification, interrupted-work recovery, resumable state, and retention cleanup
without exposing archive data publicly.

The archive discovery regression exercises the shared directory traversal in
read-only mode, including more than a recent index's worth of archived days and
a day with both an older daily ZIP and published parts. It removes consumed
work entries between discovery slices and checks the resumed scan finds the
same archive days. The central
`admin_log_archive_refresh_browser_test.mjs` fixture delays the passive status
response and checks request overlap, polling completion, focus, scroll, the
retention editor and open archive disclosures. Use an isolated installation
to check the rendered inventory states and archive actions. Compare identical
datasets and viewports across versions and record visible rows and workspace
geometry. At 390 × 844 and 100% zoom, record the first row position, row height,
fully visible rows, width and touch targets in both themes and all four
languages. Exercise the archive date link, download, More, calendar filter,
retention editor and segment navigation. The ordinary regression fixtures use
small representative archives.

The ordinary archive scheduler regression provisions its own migrated database,
archive tree and PHP workers. Its 1,001- and 501-row historical dates cross the
500-row segment boundary on both days, with current-day inserts running
concurrently. Independent calls to the `logs` owner check the durable retry
clock, verify every archived identity and hash, finish exact database cleanup,
and reach `caught_up`. A further due run verifies an empty workset, zero
eligible work and an unchanged archive hash map.

The isolated pipeline and admission fixtures cover deterministic scratch
reconciliation and repeated interrupted work. The pipeline fixture records
workspace bytes and checks 1,000 controlled failures. The orphan scan fixture
uses sparse files to represent a large historical tree. The retention fixture
checks the safety boundary in a child without ZipArchive. The child retains
other extensions from the runtime's primary or scanned PHP configuration.

The disposable archive crash fixture stops owned PHP workers with `SIGKILL`
around publication and after the database commits before the deletion receipt
is written. It then uses actual maintenance to verify the retained ZIPs, recover
the durable receipt, and establish idempotent exact-row cleanup. It derives its
publication, receipt and database-retry dates from one reference day, keeping
them distinct even if the wall clock crosses midnight during setup.

The ordinary complete TXT case crosses the 200-row worker boundary with 240
matching entries, three excluded entries and an independent 201-row mutation
case. It checks ordered output identities, authorization, cursor recovery,
competing-job admission, mutation refusal and a private bounded artifact.
Hosted database owners require individual PASS results for ordinary archive,
TXT, crash recovery and no-ZIP retention tests. The central routine audit
uses the existing 1,200-second watchdog.

For the export capacity run, invoke
`php scripts/gallery_workflow_run.php --log-capacity=export` with the disposable
workflow database configuration. The fixture records exact output IDs, slice
latency, sampled checkpoint storage, PHP peak allocation, batch bounds and
final artifact size. Run against the exact candidate under qualification.

Each of these same two fixtures accepts an explicit `--capacity` argument for
the original 200,000-row workload. The central suites are `log-archive-capacity`
and `log-export-capacity`. Both retain all identity and resource assertions.
The central execution inventory records the actual command arguments, class
and capacity workload. A routine profile or nested audit cannot admit an
explicit capacity suite.

The archive scheduler fixture captures one reference day before its writes
begin and binds that cutoff in the cleanup and live-row checks. Its database
regression inserts fixtures from both sides of UTC midnight and the preceding
day, then verifies the counts for both explicit reference days. This runs in
the existing ordinary and capacity variants. The lock-backoff logger check
uses the timestamps surrounding that invocation. Export fixture rows already
use a single seed timestamp per scenario and their assertions compare row
identity, ordering and content across export batches.

The repository owner can run **Isolated gallery workflows** directly on the
current policy revision. Set `log_capacity` to `archive`, `export` or `all`,
`checkout_ref` to the exact prepared SHA and `source_base` to its immutable
base. Each selected owner runs on pinned MariaDB 10.11, MariaDB 11.4 and
MySQL 8.4. The central orchestrator records the actual test, arguments and
verified row count. The job checks PASS and records the source, base, workflow,
attempt, environment and report digest in each lane's attestation. Inspect the
selected lanes and their artifacts together when reporting a result. The
ordinary database regression continues to require each short fixture to pass.

Integration and release preparation have no capacity selection, dispatch,
wait or evidence condition. If a change can materially affect archive or
export capacity, explain the effect and recommend the corresponding workload
to the owner. Dispatch only on the owner's explicit request. See the
[CI coverage contract](docs/CI_COVERAGE_REUSE_CONTRACT.md#owner-requested-admin-log-capacity).

The earlier #490 incident replay and provider ZIP verification are historical.
Reproduce them from the immutable trial revision and the matching evidence
inventory. The original capacities, test results and decisions retain their
recorded identity. [Historical replay source](https://github.com/klusik/PHP_gallery/tree/46dfb2069110316bc24e76eb962d95fd2353f9f2/tests) · [Issue #490](https://github.com/klusik/PHP_gallery/issues/490)

No TeX manual impact. This policy changes maintainer qualification only.

The database maintenance schema-repair test uses a mutable PDO fixture to verify
audit-table creation, absent thumbnail tables, partially compacted schemas,
geometry migration before destructive DDL, obsolete index/foreign-key cleanup,
already compact schemas, idempotent retry, and the absence of row or filesystem
deletion.
The updater safety test verifies that critical runtime files, the core manifest,
and the resumable update service are required before deployment starts and that
valid top-level app entries such as `app/views.php`, `app/views/`, `app/lang/`,
and migration support modules are never classified as misplaced project copies.
`tests/updater_resumable_state_machine_test.php` additionally covers complete
atomic checkpoint replacement, staging cleanup and destination preservation on
refusal (including Windows read-only checkpoint protection), ordered stage
transitions, bounded time budgets, package-path rejection, manifest coverage,
corrupt-archive rejection, safe error redaction, worker locking, stale-lock
recovery, rollback snapshot copying, activation ordering,
stable/beta/reinstall/restore job routing, background continuation, migration
checkpoint wiring, Admin in-place controls, side-panel event delegation, browser
reopen continuation, and the absence of page reload/navigation in the JavaScript
updater.

The translation catalog consistency test requires English, Czech, German, and
Swedish to remain key-for-key complete, verifies placeholder parity across all
four maintained catalogs, detects duplicate JSON keys, verifies the historical
PHP fallback key membership and generated values, and checks that literal PHP/JavaScript
translation calls exist in English, validates dormant future-language skeletons
as safe subsets of English, confirms that only `en`, `cs`, `de`, and `sv` are
selectable in `config.example.php`, and guards the Admin/Public selector
filtering plus the English default/fallback contract.

After changing a bundled JSON catalog, regenerate its compatibility output with
`php scripts/generate_translation_fallbacks.php` and commit the changed files
together. `php scripts/generate_translation_fallbacks.php --check` checks the
exact bytes and is included in candidate preparation. The generated PHP files
use LF in Git checkouts on every platform. The catalog chunk test
exercises JSON precedence and PHP-only packs.

The public thumbnail rendering model test covers progressive default/fallback
normalization, supported setting persistence, invalid Admin input normalization,
the narrow renderer dispatch boundary, the unchanged responsive
eager/lazy/fetchpriority thresholds, and progressive small-thumbnail thresholds.
The public thumbnail markup test covers complete responsive srcsets, small-only
progressive active srcsets, inert larger candidates, WebP/JPEG structures,
missing variants, synthetic bounds, intrinsic dimensions, media fallback,
warm-up attributes, and selected-gallery NSFW gate ordering. The hero tag Theme
model test covers 20-tag and five-row defaults, server-side clamping,
display-all and scrollbar booleans, usage/alphabetical mode normalization, Admin
persistence wiring, complete server-rendered hero groups, full-width CSS
overrides, anonymous/logged-in browser entrypoints, accessible disclosure state,
row-based scrollbar activation, and English/Czech public strings.
`tests/progressive_thumbnail_renderer_test.mjs` covers browser-independent
candidate parsing, smallest-adequate selection, capped DPR width calculation,
queue deduplication, visible priority, and the two-worker concurrency bound. DOM
intersection, actual browser network order, decode timing, cache reuse,
lightbox/maps/votes interaction, hero tag wrapping at real browser widths, and
reduced-motion rendering remain manual checks.

These tests are maintained against the current namespaced production code. They
are best for pure logic, helper functions, and regression checks that do not
require a browser session. Do not publish a release without the exact-candidate
hosted release audit and required job results; local full PASS alone is
insufficient.

### Temporary Admin support-access contract coverage

Run the focused no-database implementation contract after authoring:

```text
php tests/admin_support_access_test.php
```

This verifies one-time hash-backed invitation/session storage, UTC expiry,
revocation and audit semantics, support identity/route restrictions, CSRF
redemption, no secrets in browser URLs/audit contexts, grant-management UI,
locale parity and route/runtime references. A real disposable migrated
MySQL/MariaDB fixture and browser exercise remain part of the later integration
workflow. The hosted BASIC workflow runs only after implementation and
repository preparation. See
[support-access runbook](docs/TEMPORARY_ADMIN_ACCESS.md).

### Viewer Phase 0 security-foundation coverage

Phase 0 viewer foundations deliberately have no HTTP route, so focused tests
exercise services and static architecture boundaries without requiring an
external mail provider, browser, or Internet service:

```text
php tests/viewer_security_foundations_test.php
php tests/viewer_schema_foundations_test.php
php tests/viewer_identity_boundary_test.php
```

`viewer_security_foundations_test.php` verifies disabled-by-default/fail-closed
configuration, service-level refusal before database access while disabled,
independent viewer session namespace behavior, preservation of administrator
session keys, cryptographically random opaque tokens, authority
hashing/verification, deterministic email normalization, native password
hash/verify/rehash behavior, no silent bcrypt-length truncation, one-time-token
expiry/consumption policy, fixed abuse-policy names, identifier/subnet
normalization, configured hard subject caps, trusted-proxy CIDR behavior,
default rejection of spoofed forwarding headers, and security-event context
redaction.

`viewer_schema_foundations_test.php` validates that the migrations are additive
and ordered, creates every intended viewer table including the Phase 0.6
durable-account counter, leaves historical identity/media tables untouched,
stores token authority hashed, defines expiry/invalidation/single-use lifecycle
fields, uses canonical `images.id` references, protects favourite/collection
uniqueness with database constraints, provides deterministic collection
ordering, keeps collection/share rows free of gallery/media permission fields,
stores no passkey private key, uses bounded rate-limit storage, defaults the
feature and registration off, defaults trusted proxies off, exposes no viewer
controller/dispatcher route, and verifies scheduled viewer cleanup is no longer
gated by feature enablement.

`viewer_identity_boundary_test.php` guards the most important
repository-specific security invariant: `current_user()` continues to use only
the administrator `users` table and `$_SESSION['user_id']`, while
`current_viewer()` uses only viewer session/tables. It also proves the
historical `visitor_can_access_gallery()` administrator bypass still depends
only on `current_user()`, public media does not consult viewer auth, existing
administrator auth/persistent-login code remains viewer-unaware, the existing
CSRF contract is unchanged, and historical gallery share-token validation
remains separate from future collection sharing.

These focused tests supplement, rather than replace, the mandatory hosted `full`
audit, `tests/migration_consistency_test.php`, authentication schema-policy
tests, gallery-access schema-policy tests, and the Node model tests. Fresh
installation and upgrade safety are represented by the shared migration
directory/runner contract plus migration preflight/replay tests. When a
disposable MySQL/MariaDB instance is available, release qualification should
additionally execute a fresh install and an upgrade from a pre-Phase-0 database
because MySQL DDL cannot be rolled back as one transaction.

### Viewer Phase 0.5 registration/mail-abuse foundation coverage

Phase 0.5 remains route-free and transport-free. Run:

```text
php tests/viewer_registration_foundations_test.php
php tests/viewer_mail_abuse_foundations_test.php
```

`viewer_registration_foundations_test.php` verifies disabled/fail-closed
staging, generic public-result foundations, optional invitation email binding,
claimed/revoked/expired invitation rejection, transactional invitation-state
revalidation after preflight, revocation availability while admission is
disabled, scanner-safe non-consuming verification predicates, replay rejection,
three-state schema availability, binary-unique pending-email deduplication,
unique invitation use, hashed invitation/verification authority, indexed expiry
cleanup, the locked registration-capacity counter, absence of password storage
in staging, and Phase 4.1 reuse of the same registration service rather than a
parallel signup subsystem.

`viewer_mail_abuse_foundations_test.php` verifies independent
verification/reset/invitation mail budget plans, per-address cooldown/hour/day
limits, per-client and installation-wide limits, narrow-to-global reservation
ordering that protects the global circuit breaker from suppressed-request
exhaustion, generic future external outcomes, fail-closed invalid
recipient/client handling, corrected `max_attempts` semantics, and the
deliberate absence of PHP `mail()`, SMTP sockets, provider APIs, queues, or
other delivery code. Existing administrator password-reset mail is not
refactored by Phase 0.5.

These tests intentionally do not claim live transactional concurrency coverage
because the standard sandbox/repository test environment may not provide a PDO
MySQL/MariaDB driver. The SQL paths use row locks, unique constraints, and
transaction-scoped capacity admission. Release qualification on a disposable
MySQL/MariaDB database should additionally race duplicate pending requests, one
invitation claim, and one verification confirmation to confirm exactly one
durable state transition.

### Viewer Phase 0.6 authentication/request-security foundation coverage

Phase 0.6 remains route-free, UI-free, cookie-emission-free, and
mail-transport-free. Run:

```text
php tests/viewer_authentication_phase06_test.php
```

`request_https_proxy_test.php` covers shared Core/Viewer transport for direct
HTTP/TLS, disabled TLS indicators, trusted IPv4/IPv6 proxies, separate header
opt-in, invalid peers/configuration and conflicting/multiple protocol values. It
verifies configured/inferred public URL schemes and actual Admin session cookie
parameters using disposable session storage. It runs in the central quick/full
PHP suites without a database or changes to installation configuration. Live
proxy qualification must also verify that the proxy overwrites enabled incoming
protocol headers and its direct peer matches the configured trust scope.

`viewer_authentication_phase06_test.php` exercises the aggregate three-state
viewer-auth schema capability (available/missing/unknown), 15-code-point native
password policy, Unicode/spaces/no-composition behavior, native
hash/verify/rehash, viewer/admin CSRF separation, short-lived activation and
reset pre-auth namespaces, activation-state HMAC binding/expiry, forged versus
trusted forwarded HTTPS, invalid proxy config, IPv4/IPv6 trusted-proxy behavior,
strict configured security-link origin and Host-header poisoning resistance.

The same test statically protects database transaction/locking contracts that
cannot be executed without PDO MySQL: singleton `viewer_account_state`
serialization, invitation re-lock during activation, staging retirement, login
throttle ordering before account/password work, deterministic session/remember
caps, remember selector/verifier rotation, security-version-aware reset
locking/revocation, collection-share revocation on account state changes,
viewer/pre-auth no-store classification, cleanup while disabled, and the Phase
0.6 service boundary remaining free of direct cookie emission and mail
transport. Phase 1.0 HTTP adapters may now consume those established services.

A release environment with MySQL/MariaDB and `pdo_mysql` should additionally run
live races for durable account-cap admission, two concurrent activations,
session-cap admission, remember restore rotation, reset-token final use, and
security-version invalidation. If that database capability is absent, release
notes/test reports must state those integration races were **not run** rather
than presenting static/model checks as live concurrency coverage.

### Viewer Phase 0.7 lifecycle/content-authorization coverage

Phase 0.7 is still HTTP-free and UI-free. Run the focused deterministic contract
test with:

```text
php tests/viewer_account_lifecycle_phase07_test.php
```

It covers three-state lifecycle schema capability, recent-reauth namespace
clearing/expiry, interactive-login versus remember-restoration semantics, strict
future content-quota parsing, 120-code-point/480-byte plain-text title policy,
invalid UTF-8/NUL/control/bidi rejection, scanner-safe staged email change,
security-version-aware password/email mutation structure, account-deletion
capacity reconciliation, no-admin-bypass source-image authorization, and the
continued absence of Phase 0.7 lifecycle HTTP wiring while keeping the Phase 0.7
content-foundation service policy-only; later favourite CRUD is covered
separately by the Phase 1.1 test and private collection CRUD is covered
separately by the Phase 2.0 test.

A real MySQL/MariaDB race harness is optional and intentionally separate from
the default suite:

```text
GALLERY_TEST_MYSQL_DSN='mysql:host=127.0.0.1;dbname=php_gallery_test;charset=utf8mb4' \
GALLERY_TEST_MYSQL_USER='gallery_test' \
GALLERY_TEST_MYSQL_PASSWORD='...' \
php tests/viewer_phase07_mysql_concurrency_test.php
```

The database must already contain the current migrated schema and must be
disposable test data. The harness creates isolated fixture rows, launches
independent PHP worker processes with independent PDO connections, releases them
through an explicit process-pipe barrier, and cleans up/reconciles viewer
capacity state afterwards. It exercises seven storage-level race invariants
separately: duplicate verified activation, hard durable-account cap, active
session cap, remember-token rotation, one reset-token final use,
security-version invalidation competing with authentication authority, and
account deletion versus account-capacity consistency. It is a low-level
InnoDB/row-lock integration harness, not a replacement for service-contract
tests.

If `pdo_mysql`, the DSN, or the required migrated tables are unavailable, the
harness prints `SKIP` with the exact reason and exits without claiming that a
race ran. Static SQL inspection is not equivalent to this live test.

### Schema-inspection reliability regression coverage

The schema-inspection reliability conversion is complete. Repository-wide review
should still search for `SHOW COLUMNS`, `SHOW TABLES`, `information_schema`,
`db_column_exists`, `db_table_exists`, `schema_ready`, `column_exists`, and
`table_exists` when adding or modifying schema-sensitive code. A direct metadata
query is acceptable only when its purpose cannot be represented as inspection of
a
known table/column/index/definition and the exception is documented and tested.

Behavioral coverage must preserve all three inspection states:

- successful inspection with the object available;
- successful inspection with the object missing;
- failed inspection with state unknown.

Tests must prove that unknown state cannot become a permissive access default,
an unthrottled authentication path, an accepted upload, a partial destructive
mutation, or a misleading “migration missing” diagnostic. Presentation-only
fallback tests should prove that the base page can continue only when omitting
the optional feature cannot reveal protected content or authorize a write.
Migration tests must also prove that request-local inspection state is reset
after successful DDL when inspection and validation happen in one PHP process.

The Phase 2 primitive test is available now:

```text
php tests/schema_inspection_model_test.php
```

It covers table, column, and index availability and absence; generic and PDO
inspection failures; safe SQLSTATE handling; secret and hostname redaction;
identifier rejection before query execution; request-local cache reuse and
reset; state predicates; feature requirement preservation; and
`unknown > missing > available` aggregation. The dedicated Phase 3 hardening
also verifies the production `information_schema` query definitions and bound
parameters, `DATABASE()` scoping, registration before consumers, independent
cache identities, cached missing/unknown results, executor-triggered cache
reset, mutually exclusive predicates, private-path/token redaction, and
rejection of incomplete aggregate requirements. It uses a narrow executor seam
and does not connect to a live database.

The first security-sensitive caller test is available now:

```text
php tests/nsfw_schema_policy_test.php
```

It verifies unchanged gallery-level and image-level NSFW enforcement with a
complete schema, the documented historical compatibility path for confirmed
pre-feature schemas, and fail-closed behavior for unknown inspection state. An
isolated dispatcher fixture runs the real dispatcher and 503 response helper to
prove that unknown state blocks media, thumbnails, lazy lightbox metadata, and
map metadata before their handlers emit output; returns translated HTML, JSON,
or plain text with status 503 and a safe request reference; and never exposes
fixture SQL or secrets. The same test distinguishes missing from unknown Admin
health, proves unknown never becomes disabled, verifies logged-in anonymous
preview follows the same safe public policy, preserves complete-schema route
behavior, and protects the explicit bulk-mutation refusal contract. It uses the
isolated schema query executor and does not connect to a live database.

The response boundary has an additional focused test:

```text
php tests/service_unavailable_response_test.php
```

It renders the real response helper with isolated translation, request-ID, and
Admin-log doubles. The test verifies HTTP 503 status; HTML, JSON, and plain-text
bodies; stable public and internal error codes; request correlation; bounded
security log context; absence of representative SQL, credential, token, stack,
and private-path values; and the no-store, retry, crawler, and content-type
header contract. It requires no database or web server.

Admin health interpretation has a focused pure-model test:

```text
php tests/admin_nsfw_system_health_test.php
```

It covers available, confirmed missing, unknown, intentionally disabled, and
malformed states; request-reference ownership; migration and operational
suggested-check keys; validated affected-object identities; rejection of raw
diagnostics and malformed object names; dashboard Maintenance/System Health
action badges; and shared Runtime Diagnostics ownership. The disabled case
protects the common health vocabulary. NSFW Guard itself currently has no
configuration feature flag and therefore does not produce disabled in normal
runtime operation.

Phase 8 adds migration/cache integration coverage:

```text
php tests/migration_schema_cache_reset_test.php
```

The test uses a minimal PDO double plus the schema-inspection executor seam, so
it needs no live MySQL or MariaDB service. It first proves that a cached
`missing` result is reused during the request and remains cached across a
data-only migration statement. It then executes the real
`apply_migration_statement()` boundary with simulated DDL and proves that the
next capability check performs a fresh inspection and sees the changed schema.
The duplicate-DDL replay path is covered as well because interrupted shared-host
updates can encounter objects that already exist. Source contracts additionally
protect cache invalidation after the `schema_migrations` bootstrap and after
successful migration repair callbacks, which may perform their own DDL.

`tests/nsfw_schema_policy_test.php` also counts the pilot's metadata calls. A
complete NSFW capability requires exactly one request-local lookup for
`galleries.nsfw_enabled` and one for `images.nsfw_enabled`; repeated readiness,
gallery, and image policy helpers must not add more `information_schema`
queries in the same request.

For exceptional Phase 8 failure diagnosis, these focused tests can be run
separately; ordinary development uses hosted full CI:

```text
php tests/schema_inspection_model_test.php
php tests/nsfw_schema_policy_test.php
php tests/service_unavailable_response_test.php
php tests/admin_nsfw_system_health_test.php
php tests/migration_schema_cache_reset_test.php
php tests/migration_consistency_test.php
```

Manual NSFW outage verification should simulate an inspection failure on a
disposable installation. Confirm that gallery pages receive translated 503
HTML, lightbox/map/search requests receive 503 JSON, media and thumbnail routes
receive 503 plain text, no protected URL or metadata appears, and Admin System
Health shows an inspection failure with a safe reference. Confirm that gallery,
image, and bulk NSFW changes are refused, then restore database access and
verify existing restrictions behave unchanged.

### Phase 9 security and authentication schema policy tests

Phase 9 adds three focused test scripts plus an isolated dispatcher fixture:

```text
php tests/gallery_access_schema_policy_test.php
php tests/auth_schema_policy_test.php
php tests/security_schema_system_health_test.php
```

`tests/gallery_access_schema_policy_test.php` covers the public authorization
side of the conversion. It verifies:

- complete gallery-access schema preserves password inheritance and unlisted
  behavior;
- confirmed legacy compatibility is permitted only when all five core access
  columns are absent;
- a partially applied access migration fails closed instead of substituting
  `normal`/`listed`;
- access metadata inspection failure remains `unknown` and redacts simulated SQL
  and credential material;
- confirmed historical visibility vocabulary stores canonical `unpublished` as
  `draft`, while unknown enum inspection refuses to guess;
- missing share-token display storage disables token use, while unknown storage
  raises the dedicated policy exception;
- the real dispatcher returns 503 before gallery, public-media,
  public-thumbnail,
  lazy-lightbox-data, and gallery-download sentinel handlers for partial access,
  unknown access, and unknown visibility states;
- response representation remains HTML, JSON, or plain text according to route;
- bounded logs contain only the feature, state, route, response format, and
  request correlation, never fixture secrets, DSNs, passwords, or SQL.

`tests/support/security_schema_policy_dispatch_fixture.php` provides the
isolated
real-dispatcher environment for those route tests. Keep it aligned with the
central sensitive-route preflight in `app/bootstrap/dispatch.php` whenever a new
public endpoint can expose protected gallery state, metadata, archives, or
media.

`tests/auth_schema_policy_test.php` covers authentication capabilities without a
live database. It verifies:

- `admin_remember_tokens`, `users.email`, `password_reset_tokens`, and
  `user_google_accounts` available/missing/unknown states;
- request-local cache reuse, including one metadata query for `users.email` even
  when both email-login and password-reset status request it;
- confirmed missing remember-token storage degrades to ordinary PHP-session
  login
  instead of failing authentication;
- unknown remember-token storage refuses persistent-token issuance/use and logs
  only bounded feature/operation context;
- password reset becomes incomplete when either its table or `users.email` is
  missing and remains unknown when the shared email dependency cannot be
  inspected;
- confirmed missing external-identity storage can safely disable read/link UI,
  while unknown storage refuses both lookup and mutation;
- configuration-disabled persistent login short-circuits before metadata
  queries;
- schema-policy-only checks do not touch application data tables.

`tests/security_schema_system_health_test.php` protects the generic four-state
Admin health model, bounded affected-object normalization, request-reference
behavior, the complete Phase 9 capability registry, the System Health action
badge contract, and Runtime Diagnostics use of the same status set.

For exceptional Phase 9 regression diagnosis, these focused tests can be run
separately; ordinary development uses hosted full CI:

```text
php tests/schema_inspection_model_test.php
php tests/gallery_access_schema_policy_test.php
php tests/nsfw_schema_policy_test.php
php tests/auth_schema_policy_test.php
php tests/security_schema_system_health_test.php
php tests/admin_nsfw_system_health_test.php
php tests/service_unavailable_response_test.php
php tests/migration_schema_cache_reset_test.php
php tests/translation_catalog_consistency_test.php
```

Manual Phase 9 outage verification should use a disposable installation and
exercise more than the NSFW card. Temporarily deny metadata inspection or make
the selected database unavailable, then confirm: public gallery/media/thumb/
lightbox/download requests fail before protected output; System Health shows the
affected access/visibility/auth capability as unknown; password login does not
turn an inspection failure into an invalid-credential result; persistent login
is not issued; password reset and Google link/login operations report temporary
storage unavailability; an already authenticated PHP session remains usable
where the failed optional capability is not needed. Restore metadata access and
confirm normal behavior without restarting the PHP process when testing through
a same-process migration path.

Manual partial-migration verification should remove or rename one access column
only on a disposable database. Confirm that the installation is not treated as a
fully legacy unprotected gallery. Restore/apply the migration and verify the
existing password, unlisted, share-link, media, and download rules again.

### Phase 10 destructive and ingestion schema policy tests

Phase 10 adds `tests/mutation_schema_policy_test.php` and extends the updater
safety fixture. The focused test is intentionally mixed behavioral/static
coverage because the mutation policy itself is database-independent while many
production mutation functions also require filesystem, HTTP upload, or full
Admin
runtime context.

`tests/mutation_schema_policy_test.php` verifies:

- available, confirmed missing, and unknown aggregate state for a destructive
  gallery capability;
- redaction of simulated database connection/SQL/credential details from unknown
  inspection results;
- confirmed missing optional columns return the documented compatibility answer,
  while an unknown optional column raises `MutationSchemaUnavailableException`
  instead of being converted to `false`;
- upload-automation issuance/authentication requires the complete token schema,
  while `upload_automation_revocation_schema_status()` remains available with
  the
  smaller identity/revocation column set;
- mobile WebDAV issuance/authentication requires the complete credential schema,
  while the independently verified deletion capability can remain available;
- `upload_ingestion_schema_status()` uses exactly twelve metadata probes for its
  complete gallery/image requirement set on first use and zero additional probes
  when repeated in the same request;
- every converted Phase 10 mutation service is free of `db_table_exists()` and
  `db_column_exists()` authorization logic;
- `mutation_schema_policy.php` is loaded before destructive consumers;
- all ten mutation capability keys are registered in Admin System Health and the
  same set is consumed by Runtime Diagnostics;
- classic upload performs thumbnail-write compatibility preflight before
  `move_uploaded_file()` can commit a source to the gallery;
- prepared browser upload performs the same preflight before writing an original
  gallery file;
- thumbnail generation checks its complete metadata write shape before creating
  the derivative directory;
- each beta/stable/reinstall/restore/rollback update job calls
  `application_update_assert_activation_schema_known()` before the
  `ready`/activation boundary;
- updater source validation requires `app/services/schema_inspection.php`,
  `app/services/mutation_schema_policy.php`, `app/services/updates_jobs.php`,
  and
  `app/core-manifest.json`;
- all normal preparation stages checkpoint before active files change, while
  `activate` contains only prepared local replacements and is retry-safe rather
  than pretending to be interruptible;
- migration continuation uses `run_migrations_bounded(1)` and the
  `schema_migrations` row as its durable file-level checkpoint.

`tests/updater_safety_model_test.php` now builds a Phase 10-capable incomplete
snapshot fixture. The fixture contains the two schema-policy services so its
historical assertion still proves that a missing core runtime file such as
`app/views.php` prevents update activation.

Run the Phase 10 focused regression set after any deletion, ingestion, token,
migration, thumbnail, database-maintenance, updater, or mutation-health change:

```text
php tests/mutation_schema_policy_test.php
php tests/schema_inspection_model_test.php
php tests/migration_schema_cache_reset_test.php
php tests/duplicate_photo_ledger_test.php
php tests/browser_upload_settings_test.php
php tests/gallery_migration_model_test.php
php tests/thumbnail_compatibility_model_test.php
php tests/thumbnail_warmup_model_test.php
php tests/database_maintenance_schema_repair_test.php
php tests/updater_safety_model_test.php
php tests/security_schema_system_health_test.php
php tests/translation_catalog_consistency_test.php
```

Manual Phase 10 outage verification must use a disposable installation with a
coordinated filesystem/database backup. Temporarily deny metadata inspection or
select an unavailable database, then verify these workflows are refused
**before**
their target mutation:

1. Delete a gallery/image and confirm the source file, gallery folder, and rows
   are
   unchanged.
2. Move/copy an image or gallery and confirm both old path/ownership and target
   location are unchanged.
3. Add/clear a Duplicate Photo Detector ledger item and confirm the existing
   ledger
   remains unchanged while System Health shows the ledger capability as unknown.
4. Submit a classic upload and a prepared browser ZIP. Confirm no source image
   is
   moved/written into the gallery. The PHP temporary upload or prepared package
   should remain the recoverable source for the failed request where the hosting
   runtime permits it.
5. Attempt upload-automation and mobile-WebDAV credential creation/use. Confirm
   no
   credential is created/trusted. Separately verify revocation still works when
   the
   full schema is intentionally incomplete but the narrow revocation columns are
   present and inspectable.
6. Start/resume a gallery migration and confirm the job remains resumable with
   no
   new target original/thumbnail when the relevant preflight is unknown.
7. Generate/repair/delete thumbnails and confirm derivative files are untouched
   on
   unknown metadata schema. Repeat with a **confirmed absent** metadata table on
   an
   old-schema fixture to verify the documented file-only compatibility path.
8. Start database cleanup/schema repair and confirm no cleanup batch or repair
   DDL
   executes while metadata inspection is unknown.
9. Stage an application update and confirm download/extraction may complete, but
   active files are not replaced when activation schema readiness is unknown.
10. Open Admin System Health and Runtime Diagnostics. Confirm all ten mutation
    capability cards use the same state, missing/unknown produces an Action signal,
    and visible/copied diagnostics contain no SQL, raw exception text, DSN,
    password, API/WebDAV token, upload path, migration source path, or staging path.

Restore metadata access and rerun the operations. Also test confirmed-missing
states
separately from unknown states: pending migrations should be reported as
migration
requirements, while explicitly audited compatibility/bootstrap paths continue
only
where documented. This distinction is the core Phase 10 acceptance criterion.

### Phase 11 optional presentation and reporting schema policy tests

Phase 11 adds `tests/presentation_schema_policy_test.php` and extends existing
lightbox, translation, upload-automation, telemetry, dashboard and report source
contracts. The focused policy test is intentionally database-free and uses the
schema-inspection executor seam so `available`, confirmed `missing`, and
`unknown`
can be reproduced deterministically.

`tests/presentation_schema_policy_test.php` verifies:

- complete voting storage resolves to `available` and requires exactly **ten**
  first-use metadata probes; checking the same voting capability again in the
  same
  request performs zero additional probes because object results are cached;
- a confirmed absent voting column produces `missing`, safe optional rendering
  is
  omitted, `presentation_schema_assert_known()` allows only the audited
  compatibility path, and `presentation_schema_assert_write_available()` blocks
  a
  write that requires the feature;
- an injected metadata exception produces `unknown`, safe optional rendering is
  omitted, dependent writes throw `PresentationSchemaUnavailableException`, and
  bounded logs contain neither the injected secret marker nor a
  credential-bearing
  DSN;
- `presentation_schema_health_definitions()` registers exactly fifteen Phase 11
  capabilities and is **lazy**: building the registry performs zero metadata
  queries.
  Resolving only the voting health entry performs only the ten voting probes;
- complete Picture Game requirements aggregate correctly after composing the
  voting
  and game-specific storage requirements;
- converted Phase 11 service files, including gallery sidecar creation/import
  and
  metadata-organizer capture-date readiness, do not contain legacy
  `db_table_exists()`,
  `db_column_exists()`, or direct `SHOW COLUMNS` policy probes;
- gallery creation/import verifies voting storage before enabling voting and
  refuses
  unknown lightbox override persistence instead of silently dropping an explicit
  or
  inherited override;
- the Complete Admin Gallery Report uses structured named-object checks for
  known
  dependencies, retains the explicitly justified dynamic
  `information_schema.TABLES` base-table inventory query, and does not export
  raw
  `$exception->getMessage()` database text;
- the AI worker endpoint preflights the AI metadata capability before queue
  writes
  and its Phase 11 action handler does not return or log raw service/database
  exception text;
- the optional AI claim recovery capability distinguishes an old schema from
  failed inspection. Recovery verifies exact API credential and gallery scope
  and rejects a different attempt, worker or model. PHP and WinApp fixtures
  exercise duplicate or missing replies, the durable empty result, expiry,
  restart with a pending completion, and backward-compatible standard claims;
- Picture Game bulk mutation uses the exact Picture Game status instead of the
  old
  unrelated `admin_feature_schema_ready()` aggregate;
- Admin System Health and Runtime Diagnostics consume the final Phase 11
  registry.

`tests/gallery_lightbox_mode_model_test.php` now drives lightbox schema
readiness
through the structured schema-inspection executor instead of stubbing the old
boolean database helper. This keeps model coverage representative of production
policy.

Run the Phase 11 focused regression set after changes to maps, voting, Picture
Game,
lightbox overrides, OpenAI/AI metadata, SimBrief, navigation data, telemetry,
the
Admin report, presentation health, or the schema inspector:

```text
php tests/presentation_schema_policy_test.php
php tests/gallery_lightbox_mode_model_test.php
php tests/openai_text_assist_model_test.php
php tests/simbrief_description_model_test.php
php tests/schema_inspection_model_test.php
php tests/migration_schema_cache_reset_test.php
php tests/security_schema_system_health_test.php
php tests/mutation_schema_policy_test.php
php tests/translation_catalog_consistency_test.php
```

Manual Phase 11 verification should use a disposable database or a database user
whose metadata permissions can be temporarily restricted. Verify both confirmed
missing and unknown states separately:

1. Enable GPS maps, then make one required GPS/EXIF metadata object
   uninspectable.
   The public gallery must remain usable without the optional map, while System
   Health reports the GPS capability as unknown. Restore access and confirm the
   map
   returns.
2. Attempt to change the per-gallery GPS override while its nullability/column
   definition is unknown. Confirm the setting is not changed and the Admin
   notice
   points to System Health rather than claiming a migration is missing.
3. For image voting and Picture Game, confirm read-only UI omission where
   applicable,
   but vote submission, displayed-pair recording, game votes and Admin bulk game
   toggles refuse unknown schema. A confirmed missing migration should instead
   show
   migration guidance.
4. Make the lightbox override definition uninspectable. Existing gallery viewing
   may
   use the safe inherited/default mode, but a submitted per-gallery override
   must not
   be persisted until inspection succeeds.
5. Make OpenAI settings or AI image-analysis storage uninspectable. OpenAI
   settings
   saves and AI queue mutations must refuse the write. The companion AI worker
   must
   receive a bounded operational error with no SQL, DSN, raw PDO message, token,
   or
   private path.
6. Test SimBrief with route-map storage confirmed missing and then unknown.
   Draft/OFP
   generation may continue, but no route-map database write may be claimed.
   Unknown
   must appear in diagnostics.
7. Test navigation account persistence with a confirmed pre-account schema and
   with
   an inspection outage. Session-only compatibility is allowed only for
   confirmed
   absence. Unknown storage must refuse persistence. Separately verify the
   narrow
   verified disconnect/delete capability can still remove stored credentials.
8. Test telemetry dashboard/export/settings/maintenance. Confirm a missing
   schema is
   presented as migration-required, while unknown is presented as database
   status
   unavailable. Setting changes, rollup, and purge must not silently succeed on
   unknown schema.
9. Export the Complete Admin Gallery Report with one optional section absent and
   with
   a simulated inventory/read failure. Confirm absent sections degrade safely
   and
   report output contains generic unavailable text, not raw database exception
   text.
   Confirm Picture Game statistics show completed selections versus
   displayed-without-selection rows.
10. Disable each feature-flagged Phase 11 capability and load System Health.
    Confirm
    it reports `disabled` without inspecting that feature's schema. Re-enable the
    feature and confirm the resolver runs and shows available/missing/unknown.
11. Copy Runtime Diagnostics and confirm the same fifteen capability states are
    represented with only validated object identities, safe suggested checks, and a
    request reference for unknown state.

After restoring metadata access, require a fresh hosted qualification of the
exact candidate. Release acceptance requires
every currently registered PHP regression test to pass, translation catalogs to
remain
aligned across English/Czech/German/Swedish, all changed PHP files to pass
central hosted syntax checks,
all changed JavaScript modules and Node fixtures to parse and pass, the
integrity
manifest to be current, the four manuals to be built once during final hosted
release preparation, with manual visual review where required,
and no temporary implementation roadmap to remain in the repository or release
package.

### Gallery audit remediation regression ownership

The audit-remediation program is protected by focused tests registered in the
normal
PHP/Node regression suites. Automated agents should use `scripts/audit.php`
according
to `AGENTS.md`; the list below documents ownership and is not an instruction to
replay
the tests manually after a successful central audit.

- authorization/media ownership: `public_media_authorization_contract_test.php`;
- corrected session/page-view semantics: `telemetry_semantics_contract_test.php`
  and
  `telemetry_semantics_fixture_test.php`;
- photo activation lifecycle/privacy: `telemetry_photo_lifecycle_test.mjs` and
  `telemetry_photo_privacy_contract_test.php`;
- traffic segmentation: `telemetry_traffic_segment_contract_test.php`;
- page/image/media/cache/database observability: the
  `telemetry_*observability*`,
  `telemetry_page_load_metric_contract_test.php`, and
  `telemetry_database_observer_contract_test.php` fixtures;
- cardinality/storage evidence:
  `telemetry_dimension_normalization_contract_test.php`,
  `telemetry_dimension_normalization_workload_test.php`,
  `telemetry_storage_diagnostics_contract_test.php`,
  `telemetry_daily_rollup_consistency_test.php`,
  `telemetry_report_query_profile_contract_test.php`, and
  `telemetry_report_query_plan_contract_test.php`;
- legacy server-ZIP cache health: `legacy_download_cache_health_test.php` plus
  the
  download controller/service tests;
- legacy JPEG inventory and explicit cleanup:
  `thumbnail_compatibility_model_test.php`;
- complete-report semantics: `admin_gallery_report_semantics_contract_test.php`;
- maintenance failure isolation/redaction:
  `site_maintenance_diagnostics_contract_test.php`;
- final cross-stage integration:
  `gallery_audit_remediation_stage11_contract_test.php`.

Stage 6 has an intentional production-evidence boundary. The code can reduce new
hourly aggregate dimensionality and expose exact operator diagnostics, but index
or
retention changes require representative hosting measurements first. When
reviewing
those measurements, compare exact table rows, data/index bytes, approximate
recent
rows/day, oldest/newest rows, retention horizons, per-metric dimension
cardinality,
request-local report-query timings, sanitized EXPLAIN plans, and completed-day
hourly-vs-daily rollup consistency. The representative normalization workload
also
proves that irrelevant page-view dimensions collapse materially while
image-level
photo metrics keep their required cardinality. Do not infer an index change
solely
from table size, and do not move long-window reports to daily storage while
rollup
consistency reports a mismatch or missing daily data.

### 2.1 Release preparation and handoff

`RELEASE.md` owns the hosted release lifecycle. The ordinary coding agent must
not invoke release publication, protected-branch promotion, or local release
audits.

1. Finish the source changes, regression fixtures, applicable Markdown
   documents,
   and all four TeX manual sources on the authorized working branch.
2. A trusted maintainer prepares a `release/v_*` branch and reviews the diff
   from
   the previous stable release, including migrations, dependency/asset changes,
   translations, packaging and source-contract changes.
3. GitHub Actions performs the cheap source preflight before expensive release
   work, prepares version metadata and reviewed patch notes, builds all four PDF
   manuals together in one hosted batch, and generates canonical release
   artifacts.
4. Qualify the exact prepared release SHA with the centrally registered
   `--profile=release` and mandatory platform, database, runtime and browser
   jobs.
   Do not add redundant local quick/full/release runs.
5. Record the immutable comparison base, prepared SHA, workflow URL, every
   required
   job, manual acceptance gaps and any recorded maintainer override. Missing,
   skipped, blocked, cancelled, failed or stale required results cannot be
   green.
6. Promotion, tagging and publication require the separately authorized
   protected
   workflow. Never reuse an earlier candidate's green result after source
   changes.
   Perform required post-publication updater and application smoke checks.

Only for an explicitly requested offline/recovery procedure may the maintainer
use
the local commands documented in `RELEASE.md`; the resulting local evidence is
not a substitute for GitHub-hosted candidate qualification.

Release promotion fixtures also reject dispatch-only PR qualification
eligibility,
foreign/red/unavailable exact checks, auto-merge and a non-owner merger.
GitHub's
live PR evaluation remains separate: require push-triggered release
qualification,
the exact Actions integration binding, an owner-approved bot PR and its actual
merge parents/tree. A manual-dispatch green run alone cannot prove merge
eligibility.
Fixtures also model GitHub's normalized check URL and require exact external
kind/run/attempt/SHA identity; missing or substituted bindings are rejected.

### Version 0.94.2 thumbnail-policy regression

The hosted full regression covers
`php tests/thumbnail_format_metadata_consistency_test.php`,
`php tests/thumbnail_compatibility_model_test.php`,
`php tests/public_thumbnail_markup_test.php`,
`php tests/public_thumbnail_rendering_model_test.php`,
`php tests/thumbnail_warmup_model_test.php` when changing thumbnail
compatibility, metadata, manifest, bundle, generation, maintenance, or public
rendering code. Verify that the default and explicit `modern` mode advertise
only WebP derivatives, including progressive and responsive candidates, even
with historical valid JPEG metadata or files present. Verify that explicit
`legacy` mode continues to advertise valid JPEG and WebP derivatives, and that
cleanup removes stale JPEG metadata whether or not the generated file exists.
Confirm old `.jpg` requests in modern mode do not generate files or mutate
settings.

### Version 0.94.1 runtime-hardening regression

Run `php tests/version_094_audit_hardening.php` and
`php tests/public_media_version_routing_test.php` after changing the root/public
rewrite rules, `app/early_runtime.php`, either front controller, updater
activation publication, or public media URL generation. With real Apache, verify
protected top-level internal trees under both a subdirectory installation and
document-root installation return `403` or `404`, while later public slug
components with the same words still route normally. Verify uncaught, PDO-style,
missing-require, fatal-shutdown, JSON, and already-streaming fixtures with
`display_errors=0`; no emergency response may expose a path, trace, SQL, or
credential. Simulated activation must return private/no-store `503`, completed
state must recover, corrupt state must fail closed, and all temporary marker
state must be removed. Public originals must have stable version identities,
unchanged payloads, and conditional `ETag`/`304` behavior. Production acceptance
also requires `display_errors=0` at the hosting layer.

When checking Admin dashboard performance, verify that opening `?page=admin`
does not request `admin_dashboard_maintenance` until `#admin-tab-maintenance` is
selected. Then verify that the authenticated JSON response replaces the
placeholder, nested maintenance tabs initialize, and direct or no-JavaScript
fallback links remain usable.

For compact Maintenance Content, inspect one/two/three flowing group columns,
native factory tooltips and the absence of enhanced Save buttons. Toggle Public
search, verify persistence on reload and restore its original value. Check
saving/error feedback, stable URL and retained controls. The existing
`admin_content_display_test.php` covers JSON authority, GPS schema refusal and
factory metadata; `admin_dashboard_workspace.html` covers coupled preferences,
pending-write exclusion and lost-response locking with synthetic persistence.
Security-related switches are exercised in that disposable fixture, not by
weakening the running installation. Hosted FULL owns execution of these tests.

For System health, inspect the flowing groups at desktop and narrow widths,
including keyboard/outside dismissal and viewport-bounded help. Keep missing or
unverifiable states actionable and disabled integrations distinct from ready
storage. `admin_maintenance_health_test.php` covers purpose/help markup, named
presentation checks, problem ordering, escaped identifiers, and malformed or
unexpected records. `runtime_support_surfaces_test.php` retains shared runtime
labels and rejects blanket system-readiness claims. The Content controller
fixture also covers viewer-diagnostics authentication/CSRF, canonical boolean
responses, native Save and allowlisted System returns. The workspace browser
fixture adds pending/lost-response cases with disposable diagnostics state.
Do not toggle live diagnostics, run migrations, or test a real restore merely
to verify this presentation. Hosted FULL owns those fixtures; a manual visual
check alone does not qualify their behavior.

### Live Slideshow Speed Verification

The registered `lightbox_slideshow_speed_test.mjs` executes the production
closure with controlled timers and
deferred full-image decode, using the real navigation owner. It covers unchanged
medium defaults, independent
Fast/Medium/Slow values, rapid interval replacement, stale decode after timer
expiry, and gating on both the current original and the next decoded source.
It also covers changes during presentation, stop cancellation, closed-viewer
scheduling, and idle HUD hiding despite stationary pointer and focus events.
It checks the trusted movement gate, pointer-drag retention and release, native
three-position markup, keyboard scope and EN/CS/DE/SV JSON/PHP catalog
membership.

The registered gallery-music Chromium fixture holds the next original's HTTP
response beyond the stable interval at desktop and narrow widths. It verifies
that the displayed photo and accessible busy state remain while visual progress
stays hidden. It sends native mouse movement and Tab, checks the real HUD idle
timer and cursor, releases the response, and verifies that the full source
appears without reviving the HUD. A following original fails while a preview
exists. Playback stops, the last frame and recovery feedback remain visible,
and manual Next succeeds.

The fixture also launches the production mobile viewer in a narrow iframe
with a touch detection adapter. It checks that Close, the speed ranges, and
soundtrack controls hide at idle, then taps the stage to reveal and hide them
while photos and music continue. This exercises the mobile CSS shell in
Chromium. Physical Android touch remains part of device acceptance.

In a real local gallery, start slideshow and move the pointer to reveal the two
compact outlined rows. Change each
range with pointer and arrows/Home/End; left must be Slow and right Fast for
both ranges; confirm immediate independent timing, readable selected values,
visible
focus and no accidental navigation/voting. Change repeatedly during a blend and
while the next original is loading;
there must be no double advance, flash or overlapping animation. Stop input
while leaving a range focused and the
pointer over it. After inactivity the complete HUD and cursor must disappear.
Move again to reveal the HUD. Hold a drag past the idle interval and release
outside the panel to verify retention and cleanup.
Stop/resume, manually navigate, exit fullscreen and close/reopen; choices
remain within the viewer instance, and page reload restores Medium. Repeat with
slideshow disabled and in the
supported desktop/mobile browsers; disabled playback must expose neither speed
control. Local Chromium evidence
does not replace the hosted FULL matrix or Firefox/Safari/touch acceptance.
On a phone, let the slideshow controls fade and confirm both speed ranges and
the soundtrack panel disappear with the arrows. Tap the photo to restore usable
controls, tap again to hide them, and confirm photos and music keep playing.

### Public Lightbox Zoom Verification

The existing Node model owner also covers conservative content-fit vectors:
letterbox/pillarbox/asymmetric/four-sided mattes, deterministic compression-like
noise, unchanged ordinary/dark/black/transparent frames, subtitle contamination,
oversized bands and malformed samples. The registered lightbox race browser
owner additionally runs `tests/fixtures/lightbox_content_fit.html` at 1440x900
and 390x844 with production styles and compressed in-memory JPEGs. It covers
original-frame override, crop aspect, zoom, CSS fullscreen refusal, cache reuse,
sample bounds and denied pixel reads. These assertions are hosted FULL coverage,
not part of BASIC syntax/declaration feedback.
The model and JPEG corpus also cover a bright upper content edge paired with
a dark lower edge, retained blended boundary rows and natural dark side
gradients. An unpaired dark edge must remain unchanged. Caption assertions keep
the annotated edge visible while allowing an independently proven opposite
matte to fit. The reported local concert image was additionally inspected
through
the actual protected preview route; no personal image is embedded in fixtures.
Paired dim game edges cover both reported failure classes: a crop on only the
bright side and no crop when both sides are dim. Node vectors exercise both
axes and unequal dim mattes; compressed browser JPEGs require both pillars to
disappear. Uniform dark frames remain unchanged. Additional sparse/flat edge
vectors model samples 0003/0004 on both axes and
in both orientations. Sharp mean steps need an independently qualified opposite
transition; gradual boundaries and flat dim pairs remain intact. The compressed
browser corpus includes sparse illumination and a dim flat wall. Actual reported
Mass Effect samples are diagnostic inputs only, not committed fixture assets.
The 0051--0053 corpus adds dark starfields and near-black content that the
ordinary band scan can absorb. Both axes/orientations cover stricter symmetric
cuts, while absent/unequal opposite bands, uniform dark fades, isolated points
and gradual boundaries remain unchanged. Compressed browser patterns require
both pillars to disappear while retaining all near-black content.
The cross-installation 0059 regression models the measured boundary means
1.87 and 5.49 on both axes/orientations. One/two ordinary-black blended lines
must recover the same content cuts; three lines, nonblack contamination and
gradual brightness ramps cannot authorize alignment. The production browser
fixture includes two compressed WebP variants in addition to the JPEG corpus.
The actual public/local previews and originals remain diagnostic inputs only.
The same fixture snapshots outgoing source/surface styles synchronously at
navigation, checks incoming full-source proportions and unconstrained computed
maxima during fades, and observes intermediate outgoing opacity. Its automatic
slideshow changes between different crop aspects. Include a viewport resize
inside the fade; incoming geometry must refit without exposing an original-frame
intermediate, and cancellation/teardown must restore live-surface opacity.
The same owner runs `lightbox_content_fit.html?pixels` at both viewports.
It holds the final live-node decode acknowledgement after the actual fade has
finished, captures the opaque cover, releases the commit and captures the live
image. It compares mean RGB values of flat 5x5 screenshot patches within one
8-bit channel level for cropped-to-original and original-to-cropped slides.
These are browser-composited pixels, not canvas copies of the source image.
The incoming layer and live stage must share a transparent isolated figure;
including the overlay background adds its color until the cover disappears.
For tests against a live gallery, launch a presentation with
`presentation=1&presentation_music=0` or confirm its soundtrack is off before
playback. The standalone content-fit fixture has no playlist/audio source.

Manual acceptance should compare film/game screenshots with bars on each side,
including asymmetric borders, dark scenes and captions. Use the frame icon by
the zoom percentage to compare the entire original frame and content fit.
Verify fit in normal/fullscreen/map-split, after rotation, zoom/pan and repeated
slideshow navigation. Keep legitimate viewport letterboxing when content and
display aspects differ. Record actual low-end-phone timings and image corpus;
the 256-pixel sample budget alone does not establish a latency guarantee.

Require the registered seven PHP zoom contracts and Node model test in hosted
full CI after changing lightbox markup, browser events,
fullscreen/mobile CSS, quality candidates, cache-busting, translations, maps,
voting, or lazy metadata. The model test
covers scale bounds, reset, two-axis pan clamping, centered and fractional
anchors, repeated off-center zoom through 400%,
required source pixels, density caps, malformed candidates, and no-downgrade
selection. PHP contracts cover semantic
controls, reset ordering, server/lazy candidate rendering, immediate
deliberate-zoom source promotion, passive 100%
quality evaluation, accessible loading feedback, stale-request cancellation,
failure fallback, fullscreen/map
remeasurement, event scope, browser-modifier preservation, catalog coverage, and
the existing gallery/NSFW access
boundary. The central hosted audit owns JavaScript/PHP syntax; local syntax
checks are optional reproduction steps only.

Manual browser coverage remains required because the repository has no
production browser-automation dependency:

The registered `public_ux_browser_test.mjs` also covers public header preview,
date-sort help and reorder feedback with the production stylesheet cascade.
Idle reordering reserves no row; progress and errors remain visible. The shared
header rendering fixture checks native preview/exit URLs and actual-admin-only
visibility, including the anonymous-preview exit action.
Map checks retain viewport bounds, compact glass chrome, the native follow
switch and 44px narrow controls. The map navigation fixture retains normal and
fullscreen/lightbox behavior; manual review also includes slideshow split maps.
Narrow layouts retain 44px actions, wrapping labels and visible failure
feedback.
Help uses the production media-panel owner and must remain viewport-bounded,
avoid moving its bar, leave the page usable, close on outside click/Escape and
restore keyboard focus. Manual desktop/narrow review includes active preview,
all date choices, explicit Save, long translations and light/dark Theme colors;
real touch devices and assistive technology remain separate acceptance work.

The registered `public_ux_browser_test.mjs` adds isolated 320/390px and rotated
landscape checks with production CSS. It covers tag-card width, modal focus
entry/wrap/return, background isolation, reparented editor focus, unavailable
maps,
header route context, one-finger swipe and two-finger pinch/pan handoff.
Background probes count native `inert` property writes and attribute mutations,
not only the final boolean: navigating the retained viewer and installing,
replacing or removing transition children must produce zero writes on unchanged
covered gallery branches. Late siblings, removed branches, pre-existing inert
state and nested map/editor moves retain their separate restore/focus checks.
Fullscreen coverage also checks paint suppression without layout removal,
explicitly visible descendants, exact original marker restoration, class-only
exit, moved editor visibility, body-level nested maps and synchronous native
dialog focus. Closed native dialog hosts remain exempt so `showModal()` does
not have to wait for an observer to restore visibility.
The content-fit screenshot journey includes conspicuous gallery content behind
selected production public/mobile stylesheets. It checks shell DOM geometry
and computed styles on each animation frame, plus a corner screenshot patch
outside the photographs during
a paused fade and both sides of the live-image handoff. Separate lanes cover
desktop/narrow CSS fallback, a real trusted S key after ordinary photo opening
with native fullscreen ownership, and touch swipe styling. Both photo layers
must retain real opacity transitions. Native backing must match the viewer's
`#050505` shell. These captures request only the visible viewport, verify equal
CSS-to-raster scale on both axes and retain failure PNG/geometry/RGB evidence.
The native lane uses wider cropped/original sources so screen aspect changes
leave visible letterboxing; every lane verifies that the backing patch lies
outside both image boxes before reading pixels. The other lanes retain their
16:9 and 4:3 corpus. The background patch is inset from the native viewer's
rounded keyboard focus outline, rather than interpreting that visible control
chrome as gallery leakage. This isolated fixture does not load the authenticated
Admin
bundle, generated Theme/custom styles or actual Smart Gallery markup. It cannot
prove absence of every GPU/display-only frame artifact on a user's Chrome
installation; retain actual-device acceptance.
Both physical and Smart metadata now run the native and touch pixel journeys.
Smart fixtures include the production source-gallery glass link, require zero
DOM mutations for an unchanged source, and verify in-place destination/title/
accessible-name changes and clearing absent source metadata. Per-frame checks
require the covered gallery to remain unpainted during fullscreen. These probes
verify the rendering contract, not the absence of every compositor/capture
artifact on real hardware.
The map browser fixture also
checks marker names and standalone-map Escape. The PHP
`public_ux_presentation_test.php` exercises rich-text snippets, all four
languages' count forms and authored/numbered photo-name precedence. These
fixtures do not replace a physical phone or assistive-technology session.

Also open a photo from a direct link and from a paginated album at 320/390px.
Check that the stage and captions fit, and that the counter never covers F/S/M.
Open its map, Tab around it and press Escape: only the map closes and focus
returns to its action. Closing the lightbox returns to its photo opener. Switch
language after closing a direct photo; the album must stay visible. Check dark
Theme search, tags, media tables and map text over the actual image background.
Review floating widgets with both populated and empty preview areas: the saved
placement may float only when the existing solver finds clear space.

1. In current Chromium/Edge, Firefox, and Safari/WebKit where available, open a
   normal gallery photo and use `+`, `−`,
   percentage reset, `+`/`=`, `-`/`_`, `0`, wheel/trackpad, drag, and pinch.
   Verify the limits at exactly 100% and 400%.
2. Verify the 100% photograph is centered and the photograph frame itself grows
   when zooming. In normal lightbox the
   enlarged frame may extend beyond the original stage instead of behaving like
   a fixed crop window. In fullscreen the
   browser viewport remains the clip boundary.
3. Put the pointer on a recognizable off-center detail and zoom repeatedly from
   100% toward 400%. The same photograph
   point must remain under the cursor after every step, including rapid wheel
   input while the 120 ms transition is still
   animating. Repeat with touch pinch around an off-center midpoint. Confirm
   there is no cumulative top-left or
   bottom-right drift.
4. While zoomed, drag to all photograph edges. In fullscreen verify both
   horizontal and vertical pan are available for a
   wide image once zoom creates overflow. Confirm the close button and other
   fullscreen HUD controls remain clickable at
   125%, 200%, and 400%, and that photo pan does not steal their pointer events.
5. In desktop browsers, verify unmodified mouse-wheel and two-finger trackpad
   scrolling **do not zoom** an image.
   They pan an enlarged image horizontally and vertically and have no scale
   effect at 100%. Ctrl+wheel and a physical
   trackpad pinch zoom only the photograph at the pointer, even in fullscreen;
   Command+wheel remains browser-owned.
   Neither gesture changes the HUD's size or navigates photographs. Check zoom
   limits at 100%/400%, including small
   deltas, large mouse-wheel steps, Safari GestureEvents and scrolling entirely
   outside the photo stage.
   On iPhone Safari/Chrome and Android Chrome, at 100% a one-finger horizontal
   swipe must navigate; at larger scales one
   finger pans and two fingers pinch. Begin a swipe, add a second finger, pinch,
   then lift one finger and continue panning:
   no accidental next/previous or synthetic stage-click/fullscreen toggle is
   allowed. Cancel a gesture mid-motion.
6. With Network and Elements tools open, use an image substantially wider than
   the generated preview. A sufficiently
   small 100% stage may remain on the preview, while a large/high-DPI stage may
   be promoted passively. Perform one
   deliberate zoom-in action and confirm a high-priority request for the
   protected `data-full-src` begins in that same
   input task. The request must not wait for resize, fullscreen, an animation
   frame, or a mode toggle. While it transfers,
   the existing preview remains usable and the translated loading pill/ring plus
   `aria-busy` are present. When the live
   image finishes loading the original, sharpness must improve in the current
   mode without changing scale, pan, or
   fullscreen state.
7. Navigate previous/next while an original request is pending, select
   picture-strip and 3D-carousel neighbors, and open
   a lazy non-visible item. A late result must never mutate the new photograph.
   Each new image starts centered at 100%,
   and zooming one photograph must not prefetch adjacent originals. Simulate a
   failed full-media request and confirm the
   protected preview is restored without repeated retries.
8. Toggle browser/CSS mobile fullscreen while enlarged and confirm scale is
   preserved, the fitted frame is recentered for
   the new viewport, and translation is safely reclamped. Start slideshow and
   confirm zoom resets before automatic
   navigation. Open/close fullscreen map split and confirm Leaflet, votes, help,
   metadata, strip/carousel items, navigation,
   and the close button remain independent controls.
9. In a physical gallery with enough GPS-tagged photographs to span multiple
   HTML pages, open the gallery map and choose
   **Open photo** on a marker from the current page, then on a marker beyond the
   current page. Both actions must open the
   correct photograph in the existing lightbox without exposing a raw-media URL.
   Repeat in desktop fullscreen split-map
   mode and confirm the map stays mounted while only the photograph pane
   changes; click two markers rapidly and confirm
   the second click does not toggle fullscreen on the underlying stage. From the
   ordinary map overlay, confirm the overlay
   closes before the selected photograph appears. Re-select a previously loaded
   off-page marker and confirm no new target
   request is needed. Delay metadata responses, select a second marker, then
   close the map or viewer: cancelled/older work
   must neither change the photo nor navigate away, including after reopen.
   With a map open in native fullscreen, press Escape once: the ordinary
   lightbox must remain open with the split map and all its actions hidden,
   without large blue controls or an extra Escape to repair the layout.
   Compare F and the fullscreen button, including while map loading is pending,
   after rapid exit/reentry, and on desktop/narrow viewports. In CSS fullscreen
   the page-delivered Escape follows the same transition. A later Escape closes
   the ordinary viewer; M still toggles the map independently while fullscreen.
   Repeat after exiting fullscreen or changing
   photos with the keyboard. Fail a current lookup deliberately and confirm its
   canonical photo-page fallback still works.
   Copy a popup's canonical link, disable JavaScript, and open that URL directly
   to verify the authorized page fallback.
   Repeat as a public visitor and Admin, with password/share access where
   configured, and confirm no access rule is weakened.
10. After changing `lightbox.js`, reload page source and confirm
    `data-gallery-asset-revision` changes even if another
   dependency has a later filesystem modification time. Confirm the deferred
   `lightbox.js?v=...` request uses the new
   revision. Disable JavaScript and confirm the ordinary server-rendered
   photo/navigation fallback remains usable. Watch
   the console and memory while repeatedly opening, zooming, promoting,
   navigating, toggling fullscreen, and closing;
   there must be no stuck pointer capture, stale pan state, uncancelled
   listener, unbounded decoded-source cache, or
   zoom-caused URL/history change.
11. On a parent gallery view with no lightbox-capable photo cards, create a
    subgallery through the Admin side panel, then
   delete a visible subgallery card and repeat create/delete once more without
   reloading the browser. Each mutation must
   refresh the parent fragment in place, and the console must remain free of
   temporal-dead-zone errors such as
   `Cannot access 'lightboxHiddenCleanupTimer' before initialization`. This
   specifically exercises teardown of an earlier
   `setupGalleryLightbox()` instance that returned before mounting a viewer.
12. Enter fullscreen or mobile fullscreen and trigger a full-quality load
    (passive 100% promotion or deliberate zoom) on a
   photograph large enough to transfer for a visible duration, throttling the
   network if needed. Confirm the shared
   progress bar with a percentage and a dynamically unit-scaled byte readout
   (for example `8.4 MB / 22.7 MB`) appears at
   the bottom of the stage in normal, fullscreen, and mobile-fullscreen modes,
   fills smoothly toward 100%, and disappears
   once the sharper image is installed. Confirm the obsolete compact loading
   pill/ring is absent. With Network tools
   open, start a full-quality transfer, then immediately navigate to another
   photograph, close the lightbox, or trigger a
   second deliberate zoom before the first finishes: the in-flight request must
   show as cancelled, the aborted transfer must
   not be recorded as a failed source, and the progress bar must not resurrect
   on the wrong photograph. Repeat with a
   simulated failed/aborted response and confirm the existing preview-recovery
   behavior from step 7 is unaffected.

### 3. Manual Functional Smoke Tests

Map-photo navigation regression commands:

```text
php tests/seo_lightbox_target_guard_test.php
node tests/lightbox_map_navigation_test.mjs
node tests/lightbox_map_browser_test.mjs "C:\Program Files\Google\Chrome\Application\chrome.exe"
```

The PHP test executes the real request guard in isolated public/Admin requests,
including rejection of unknown parameters
and rejection of `target_image_id` on an endpoint that does not support it. The
Node test executes production closure
functions with controlled fetch/DOM/timer boundaries; it covers detached-cache
reuse, cancellation, supersession, close/reopen,
and genuine-failure fallback. The browser runner requires an installed Chromium
executable and uses a fresh profile under
`cache/` plus a loopback-only fixture server. It loads the complete production
lightbox module with synthetic photographs
and controlled metadata responses. Its popup-shaped links exercise real DOM
event routing and CSS fullscreen split state;
it also checks browser-owned fullscreen exit without a page keydown, a single
Escape from CSS fullscreen with a map, duplicate exit notifications, disposal
of the split-map runtime/geometry and late Leaflet completion after
exit/reentry.
it does not validate Leaflet rendering, native fullscreen, touch gestures, or
live database/media authorization. Run the
manual matrix above for those integration checks. `--baseline` on either Node
runner loads the committed `HEAD` lightbox
source to reproduce a regression before committing a fix.

For feature work, use the same end-to-end scenario every time. Keep one
dedicated test installation or local database so you can create and remove test
content freely.

Recommended flow:

1. Log in as admin.
2. Open the dashboard and confirm it renders without errors.
3. Create a new gallery. Type at least two characters matching an existing
   sibling title and confirm the newest sibling suggestion appears; accept it
   once with `Tab`, once with `ArrowRight`, and once by pointer. Change the
   selected parent and confirm ranking updates. Repeat in a dynamically opened
   right-side-panel form, then verify ordinary manual entry and the
   JavaScript-disabled form still submit the normal title field.
4. Edit gallery title, description, manual date range, visibility, tags, and
   ordering settings.
5. Upload 2 to 3 images.
6. Open the gallery on the public site.
7. Open an image in the lightbox.
8. Reorder images if the change touches ordering.
9. Open an existing gallery that contains photos with EXIF dates, use **Apply to
   this gallery**, and confirm the From/To fields plus the compact suggestion
   fragment update without a full page reload when JavaScript is enabled. Repeat
   from a side-panel editor opened while viewing that gallery, then from its
   parent/root gallery-card context. In both cases confirm the browser URL
   remains unchanged, the drawer stays mounted, the server-rendered hero/card
   date updates through the shared mutation coordinator, and the resulting
   branch range uses the en dash separator. For the enhanced endpoint, also
   verify expired Admin authentication returns JSON with
   `error_code=auth.admin_required` and an invalid CSRF token returns JSON with
   `error_code=security.invalid_csrf`, rather than a login redirect or
   plain-text response.
10. Open **Review branch suggestions** for a parent gallery and confirm the
    table only lists that gallery and its subgalleries.
11. Open Admin **Gallery dates** after scanning images with EXIF dates, then
    apply one suggestion and confirm the gallery card displays the resulting
    date range.
12. Rename or move the gallery if the change touches file or path logic. Confirm
    the public URL uses lowercase ASCII slugs, contains no encoded spaces or
    diacritics, and still resolves after moving the gallery under another
    parent.
13. Create a gallery named **Testovací fotky** with a child named **Test
    nahrání** and confirm the child URL is
    `/gallery/testovaci-fotky/test-nahrani/`.
14. Delete the test gallery and confirm cleanup succeeds.


### Setup Wizard release acceptance

The central audit owns the PHP `admin_setup_wizard_*` contracts, the registered
Node browser-module fixture, reversible URL tests and shared Theme-layout
coverage. They cover registry completeness/localization, strict normalization,
owner-bound draft revisions, skip and navigation behavior, final approval,
conflicts before writes, transaction rollback/URL compensation, telemetry row
locks, secret redaction, preview hooks, inclusion controls, subsection switching
and summary disclosure. The Node wizard fixture uses a synthetic DOM; it does
not replace authenticated browser review.

For the final Version 0.111 browser smoke review, use disposable data and record
the browser/device and results in the release qualification record:

1. Start and resume from Settings, visit all eight sections at desktop and
   narrow mobile widths, and verify the launcher remains visible after Settings
   navigation/save.
2. Switch in-step subsections, expand Advanced/Expert groups, change values and
   toggle inclusion off/on. Confirm values survive presentation switches and no
   setting is persisted before Apply.
3. Check supported appearance/layout/GPS/hero-tag/media preview against Theme;
   exercise both `progressive` and `responsive` thumbnail choices without
   weakening access checks.
4. Skip one setting and a whole section, navigate Back/Next, and verify the
   final review exposes changed values first. Show/hide unchanged settings and
   confirm unchanged-only groups follow the control.
5. Apply only after explicit approval, reopen Settings and verify persistence.
   Test stale revision and concurrent setting changes; verify refusal rather
   than overwrite. Cancel/restart must discard the draft.
6. Check coupled Trash and Scheduled Maintenance preferences, telemetry
   availability/refusal, and website-address rollback using disposable
   configuration. Keep specialist operations informational and inspect output
   for secret leakage.
7. Disable JavaScript and repeat navigation, skip, approval and save. Verify
   keyboard access, labels, readable validation errors, and
   subsection/disclosure content.

### Centralized Admin Settings Tests

Run the focused contracts after changing the Settings hub, any registered
setting owner, Admin navigation, or shared tab behavior:

```bash
php tests/admin_settings_registry_test.php
php tests/admin_settings_normalization_test.php
php tests/admin_settings_controller_test.php
php tests/admin_settings_entry_runtime_test.php
php tests/uploads_settings_merge_test.php
php tests/admin_settings_navigation_contract_test.php
php tests/admin_settings_rendering_contract_test.php
```

The registry test checks stable unique IDs/keys, known sections, ownership
metadata, secret redaction and specialized routes. The normalization test locks
safe thumbnail fallback, browser-upload numeric clamping, central site-name
normalization and unknown-write rejection. The navigation test locks the route,
Admin menu, specialized backlinks, Gallery tags deep link, stable section IDs
and href-history tab mode. The rendering contract checks headings, fieldsets,
labels/help wiring, tab ARIA state, hidden inactive panels, error summary and
secret redaction.

The controller contract records which projections run during direct POST, JSON
save and validation failure, and verifies that the response reads persisted
values. The real registry and upload tests cover conditional editability,
omitted preferences, coupled limits and deferred reads. The registered
`gallery_workflow_integration_test.php` uses the migrated database and real
HTTP routes to check Settings authorization, CSRF, cross-section rejection,
persisted values, refreshed navigation and redirect. The fixture restores the
mutated preference even when an assertion fails. The registered Setup Wizard
and Settings browser workspace tests cover their existing navigation and form
contracts.

Manual browser verification:

1. Load every direct section URL from `general` through `advanced` and confirm
   the section query agrees with the visible heading and does not add a
   scroll-driving fragment.
2. Change sections with pointer and keyboard. Verify arrow/Home/End tab
   movement, Browser Back/Forward, and refresh preserve the active section.
3. Disable JavaScript and use the section links. Each link must load the correct
   server-selected section and all specialized links must remain usable.
4. At mobile width, confirm the top-level tab strip remains a single
   horizontally scrollable row rather than a multi-line wall.
5. Submit each centrally editable group and verify only that group is posted.
   Confirm success notice and redirect stay on the same section.
6. Force an invalid language/renderer value with a direct POST test and verify a
   page-level error summary plus field error. Unrelated fields must retain
   submitted values, including unchecked checkboxes.
7. Verify Theme, Tags, Upload settings, Telemetry, Account and Dashboard
   settings still save directly when opened without visiting the central hub.
8. Verify central links to Theme Gallery tags use
   `appearance_subtab=admin-theme-appearance-subtab-gallery-tags#admin-theme-tab-appearance`.
9. Confirm `password_reset_smtp_password`, site-maintenance tokens, OpenAI keys
   and upload API keys never appear in central page source, error output or
   Admin logs.
10. Require fresh hosted full CI to run the registered hero/tag, upload/settings
    and telemetry regressions on the exact prepared SHA; retain the preceding
    steps as manual browser acceptance.

#### Section save performance (#415)

Measure the baseline `f297bf7b642d7029b5aca76da18889fdf29fe060` and the candidate
with fresh copies from `GalleryWorkflow\Fixture` on the same MariaDB instance.
Use the seeded Admin, English locale and migrated schema. Seed Theme page width
`wide`, pagination columns `5`, tag-page columns `3`, browser workers `4/8/20`,
maximum batch items `11`, and automatic upload rename on. Submit General with a
changed site title and its existing English, viewer selector and navigation
preferences. Submit Uploads with worker defaults `12` (classic) or `13` (JSON)
and max workers `16`, leaving the hard cap, batch size and rename preference out.
Verify the saved rows and either the redirect or the visible control in the
refreshed HTML.

Use the fixture router's route probe for PHP execution time and SQL calls, and
cURL for loopback TTFB and response body bytes. Record PHP heap high-water with
`memory_get_peak_usage()` in a fixture shutdown callback. Capture a separate
function trace with Xdebug and argument collection disabled to count the full
registry and the relevant domain resolvers. Warm both installations twice per
case, then alternate baseline and candidate for seven timed samples. The local
run used PHP 8.4.28 CLI server, MariaDB 10.11.20, and disabled CLI OPcache.

| Request | Full registry calls | SQL queries | PHP time, ms | TTFB, ms | Peak PHP heap, bytes | Body, bytes |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| General direct POST | 1 → 0 | 29 → 25 | 77.41 → 60.03 | 78.10 → 60.60 | 3,980,496 → 3,337,888 | 0 → 0 |
| General JSON POST | 2 → 0 | 31 → 25 | 92.02 → 67.58 | 91.82 → 67.34 | 3,980,720 → 3,338,112 | 19,374 → 19,374 |
| Uploads direct POST | 1 → 0 | 29 → 25 | 71.50 → 56.89 | 72.65 → 57.69 | 3,969,064 → 3,332,976 | 0 → 0 |
| Uploads JSON POST | 2 → 0 | 45 → 39 | 92.33 → 70.27 | 92.15 → 67.91 | 3,969,288 → 3,333,200 | 22,961 → 22,961 |

Each direct POST used one edit projection and each JSON save built an edit
projection followed by a fresh section projection. Across both sections, Theme,
home grid and tag grid calls fell from one per direct POST and two per JSON POST
to zero. Global pagination calls fell from three and six to zero, respectively.
Browser settings reads fell from 8 to 0 and 9 to 0 in General, and from 9 to 1
and 10 to 2 in Uploads. Uploads still performed one coupled merge and save per
request. The JSON path read browser tuning again to display the saved values.

#### Website address configuration

The central audit discovers `tests/site_url_config_test.php` for URL validation,
source preservation, and safe filesystem persistence/refusal. It uses disposable
configuration files rather than the checkout's `config.php`.

For browser acceptance, use an isolated installation with a writable
configuration and directory. Open **Settings > Website address**, save a
loopback HTTP/HTTPS URL with a real installation path where applicable, and
confirm the redirect uses the new address and returns to the `site` section.
Compare configuration bytes and database settings before and after: only the
top-level `base_url` literal should change, with no database setting update.
Repeat without JavaScript. Submit an empty address, credentials, query,
fragment, and malformed URL; verify field errors and unchanged configuration.
Repeat with an unwritable file/directory and a computed `base_url` expression;
verify refusal preserves the original file.

### Parent gallery listing presentation

On desktop and mobile, open a parent gallery with child galleries and compare
its listing with the public Home grid and a leaf gallery's photo grid. The child
cards and their controls should sit directly on the site background without an
outer panel background, border, shadow, or padding. Confirm the gallery content
aligns with the page width, the listing retains its bottom spacing, and sorting,
reorder controls, and pagination remain usable for an administrator.

### Public Thumbnail Rendering Smoke Test

Use a gallery with enough photos to create several viewport lengths. Test with
browser DevTools, an empty cache, and a simulated slow connection. Perform the
checks both anonymously and while logged in.

1. Leave Admin > Theme > Layout > Public thumbnail rendering on **Progressive
   thumbnail sharpening - Default**. Confirm a missing/fresh setting also
   selects this mode. On an upgraded installation, confirm the renderer
   migration changes the previously persisted responsive default to progressive
   and bumps the public content revision.
2. In the Elements panel, confirm progressive photo cards contain
   server-rendered `<picture>/<img>` markup, expose only the small candidate in
   the active `srcset`, and keep larger bounded candidates inert in
   `data-progressive-srcset` before browser activation. The `src` should prefer
   the 300 px derivative when available.
3. In Network, reload with an empty cache. Confirm the small progressive request
   begins first and larger requests appear only after renderer activation for
   visible or near-visible cards.
4. Switch to **Responsive browser selection - Legacy**. Confirm responsive photo
   cards expose their complete available bounded WebP/JPEG `srcset` immediately
   and the browser directly requests the candidate it selects without requiring
   JavaScript. Then switch back to the progressive default for the remaining
   checks.
5. Reload with an empty cache and slow throttling. Confirm the small request
   begins first. Larger requests must begin only after the small image is loaded
   and only for visible or approximately 720 px near-visible cards. Scroll
   slowly and verify far-offscreen cards remain unupgraded.
6. In Network, verify no more than 2 progressive larger preload/decode jobs are
   active at once. Visible cards should overtake merely near-visible queued
   cards when both are waiting.
7. Watch one sharpening card under heavy throttling. The small image must remain
   visible until the replacement loads/decodes. Force a larger request to fail
   and confirm the small image remains functional. No fake percentage indicator
   should appear.
8. Resize the window and change device emulation DPR. Relevant cards may upgrade
   further when a larger candidate is required, but they must not downgrade,
   loop indefinitely, or repeatedly download an already adequate candidate.
9. Check for accidental double downloads by filtering Network to one photo
   basename. In progressive mode, one small transfer plus at most the needed
   larger replacement is expected. Repeated requests for the same larger URL
   after resize/reinitialization indicate a regression. Responsive mode should
   not perform the progressive small-then-large sequence intentionally.
10. Disable JavaScript and reload progressive mode. Confirm small thumbnails,
    direct photo/gallery links, alt text, layout, password/access behavior, and
    navigation still work. Responsive mode must remain fully functional too.
11. Confirm stable card dimensions before decode. Stored intrinsic width/height
    should be present when known, and the existing thumbnail background should
    paint the slot without shifting surrounding cards.
12. Open the lightbox, vote on an image, use photo maps where available,
    search/navigate normally, and exercise thumbnail warm-up fallback. These
    features must behave identically in both modes.
13. Verify restricted NSFW cards and inaccessible/password-protected galleries
    do not expose protected thumbnail/media URLs through progressive data
    attributes.
14. Enable `prefers-reduced-motion: reduce`. The progressive renderer introduces
    no required pulse/shimmer animation; the card remains static while
    sharpening occurs.
15. Compare perceived readiness rather than claiming total bytes are lower.
    Progressive mode can transfer both the small image and a larger replacement,
    so record transfer totals separately from first useful paint/interaction
    observations.

The browser/network observations above are manual verification only. The
standalone PHP and Node tests do not claim coverage of real browser request
scheduling or visual decode behavior.

### Live Visual CSS Editor Acceptance Test

`theme_custom_css_rendering_test.php` verifies the visible disabled accessible
fallback without JavaScript. `public_visual_preview_asset_url_test.php` covers
six document-root/mount layouts, HTTP/HTTPS,
localhost/nondefault-port/production
hosts, rewrite modes, configured foreign origin/port/mount and both audiences;
it also checks marked-preview asset paths and Home navigation while retaining
ordinary URL assertions. `public_media_url_rewrite_test.php` additionally covers
clean/query gallery and image navigation, media, thumbnails and fresh manifest
bases under foreign configured origin, actual root/subdirectory mounts,
nondefault ports and both preview audiences. `request_https_proxy_test.php`
covers internal Home under trusted and untrusted TLS forwarding. Existing SEO,
route/method/Admin,
private-media, no-store, stylesheet refusal and draft-only contracts remain
required. `theme_visual_editor_browser_test.mjs` verifies enabled launch,
localized malformed/origin/marker refusals, one-shot setup failure, and missing
workspace/draft/resize/import modules while Manual CSS Clear/Undo and other
Theme controls remain functional without navigation or persistent requests.
The browser fixtures also stage a File before optional loading completes, keep
its operation through import/setup failures, exercise fallback Keep/Remove and
require successful mocked CSS Save to preserve the disabled visual launcher.

For deployment diagnosis, distinguish an absent server-rendered editor subtab
from a disabled launcher and from a post-launch iframe refusal. Inspect only
sanitized reason categories and failed asset status/MIME/redirects. Hosted
fixtures establish behavior for their isolated installation. Verify deployed
bytes, OPcache, proxy/session handling and asset delivery in the target
environment.

Use a disposable installation with a public gallery, at least one private or
password-gated gallery, representative photographs, and an administrator
account. The automated coverage is split across
`tests/public_visual_preview_policy_test.php`, the mandatory database-backed
`tests/public_visual_preview_workflow_test.php`,
the serial database-backed `tests/theme_visual_background_workflow_test.php`,
`tests/theme_visual_css_draft_model_test.mjs`,
`tests/theme_visual_css_resize_model_test.mjs`,
`tests/theme_visual_editor_browser_test.mjs`, and the existing custom CSS
preservation contracts, plus
`tests/custom_css_visual_preview_inspection_test.php`
for unsafe and oversized stylesheet refusal. The real HTTP workflow must execute
in each required
database job; the synthetic browser fixture supplements it and does not replace
real server rendering or media authorization.

The disposable Admin/PHP Chromium journey in
`tests/support/gallery_workflow_browser.js` also exercises real server-rendered
gallery-card selection and Follow, a managed color edit on an actual gallery
heading, and Back/Home draft retention before it continues into the explicit
background Save flow. It applies a managed width and image-opacity draft, saves
the CSS and reviewed background through the existing form, then loads a fresh
ordinary homepage without preview markers. At the same iframe viewport it
compares the rendered `.site-main` width, image opacity, and manually authored
body outline with the preview; it also requires no editor-only draft style and
fetches the rendered Theme asset URL as nonempty image bytes. The separate
synthetic editor fixture provides broader interaction coverage but is not
evidence for the PHP-rendered routes.

1. Open **Admin > Theme > Custom CSS > CSS overrides / Editor**. Start the Live
   Visual CSS Editor and confirm it loads the actual public home page. Navigate
   to a public gallery and a photo page; the Admin controls remain outside the
   public document and the preview does not execute public scripts or submit
   forms. Confirm `app/controllers/shared_layout.php` prepares marked stylesheet
   URLs and `app/views/layout.php` only renders them. Bootstrap may inherit
   preview/audience context for dependent resources only on same-origin,
   in-mount GET/HEAD requests with an exact-origin `Referer`; cross-origin
   resources receive no preview URL. With a saved stylesheet containing
   `@import`, verify that launch is
   refused while the CSS textarea remains byte-for-byte unchanged and Manual
   CSS remains available for editing and explicit saving. Also test an installed
   `public/assets/custom.css` larger than 8 MiB and an unreadable or linked
   stylesheet: visual inspection must fail closed with the generic localized
   refusal, without exposing a path or filesystem error. This bound is only for
   preview inspection; Manual CSS remains available. After reducing an
   oversized installed file to 8 MiB or less, visual inspection can be tried
   again.
2. Check the signed-in and anonymous audience modes. Anonymous simulation must
   hide unpublished/private content under the same visitor rules as a fresh
   visitor. A password/share/NSFW gate remains enforced, and denied routes do
   not reveal media. Confirm public media and thumbnails load through the
   normal authorization path.
3. In the browser network panel, verify preview document and dependent responses
   are private/no-store. Compare telemetry and thumbnail/derivative state before
   and after home, gallery, thumbnail and media requests. No preview request may
   record visitor analytics, create/repair a derivative, or update thumbnail
   metadata. Check that an unmarked same-origin dependent resource inherits the
   valid preview marker and anonymous audience only through its exact-origin
   referrer; an unrelated or cross-origin referrer must not confer that context.
   Confirm POST is refused with 405 and `Allow: GET, HEAD`; an
   authorized HEAD has no body. Original Theme background assets and other
   unapproved routes remain denied.
4. Select elements with unique and repeated stable selectors. Inspect effective
   and visual-editor-managed values without changing the draft. Try site,
   tablet and mobile scopes; changing the viewport preset alone must not create
   or move a media rule. Only deliberate values from the supported property and
   value grammar enter the generated CSS. Unsupported functions/variables are
   directed to Manual CSS rather than serialized from computed styles.
   Check page-width modes Default, Wide, Custom and Full width across the
   header, main area and footer. In Custom mode, edit both the 1024–2048 px
   slider and numeric field and confirm they stay synchronized with an explicit
   `px` unit. The separate effective-width readout must match the rendered
   `.site-main` width in the iframe, including viewport clamping; it must not
   merely echo the requested custom value. Reset must reveal the saved Theme
   Appearance width without writing Theme settings. Switch from Default to
   Custom and confirm the last custom pixel value returns; explicitly try
   Custom at 1120 and 1440 px and keep the control enabled. Switch through a
   preset and back to Custom, then Undo/Redo; the selected mode and custom value
   must return together. Reset visual session must restore the exact entry CSS
   and width controls.
   Background opacity affects only the image layer, not page content.
5. Verify color alpha and the hero overlay behavior. A hero color edit updates
   the primary declaration and its owned `::before` background-image `none`
   companion in one undo step. Reset removes only that linked companion; an
   independent pseudo-element override and manual CSS outside the managed block
   remain unchanged. Corrupt or duplicate managed markers and malformed
   provenance fail closed with a repair warning.
6. Exercise undo/redo and the visual-session lifecycle. **Reset visual session**
   restores the exact CSS and pending File captured when the workspace opened,
   clears visual undo/redo history and keeps the workspace, route, audience and
   viewport open without a request. **Clear draft** empties CSS and removes the
   pending File; **Undo clear draft** restores that one-step snapshot. **Restore
   saved CSS** replaces textarea and CSS revision with the last confirmed saved
   snapshot rendered on the page or returned by the last successful Save, and
   clears the pending File; when the draft is dirty, confirm first. It makes no
   request and does not fetch or reconcile a save made by another tab or
   administrator after that snapshot. A later explicit Save may therefore be
   refused as stale. Escape first closes an open
   inspector/popover; otherwise verify the in-workspace choices Apply, Discard
   session and Continue editing. Apply merges only the managed block into the
   current textarea and retains a pending File, with no request. Discard
   restores the entry CSS and File and closes the workspace, also without a
   request. The separate confirmed **Clear overrides** form action still
   deletes persisted CSS. Reopen the editor and verify authored rules outside
   the managed block, including CRLF bytes, survive unchanged.
7. Inspect the persistent background review and HUD source/mode labels. Confirm
   that the resolver reports the actual visible global Theme image, Theme
   gallery fallback, gallery-specific background, or no image, without
   revealing hidden gallery sources or local paths. On a route using an
   independent gallery asset or Theme fallback, Replace/Remove must be disabled
   with Home guidance; Keep remains available to clear a pending global draft.
   When background revision inspection fails because its lock or configured
   global image is unreadable, verify the localized unavailable message,
   disabled image operations, and continued Manual CSS/CSS-only Keep Save. A
   ready state with no saved image must still permit the first upload. If the
   preview URL is unavailable, the launch stays hidden; background controls may
   initialize, but no preview frame is claimed.
   When the preview workspace is available, choose an image and inspect its
   in-memory preview, then explicitly choose
   Keep, Replace, or Remove. Selection and Apply must not send a request or
   persist the file; object URLs and local paths must never enter CSS or
   serialized editor state. Use the existing explicit Save with target `theme`,
   operation `keep|replace|remove`, and opaque `theme_background_revision`;
   `theme_background_file` is sent only for Replace. CSS-only Save remains
   compatible. Test that Remove affects only the global Theme image and
   preserves `theme_background_source`, every gallery `background_source`, and
   gallery cover assets. Test stale CSS/background revisions
   (409), invalid images (422), and operational/uncertain rollback failures
   (503); keep the local CSS and File available for review. Inject activation
   and settings-commit failures: confirmed rollback restores prior settings,
   CSS bytes/mode and assets and removes staging files. If rollback cannot be
   confirmed, retain any immutable assets that may still be referenced and
   verify the bounded warning directs the administrator to review Theme
   settings. On Home, verify the global Theme image offers Fit (`cover` or
   `contain`) and horizontal/vertical positions from 0% through 100%, with the
   percent units visible and exposed to assistive technology. Change axes with
   both sliders and numeric fields; confirm the controls stay synchronized,
   effective-value outputs match the computed image-layer presentation, and
   the page content and authoritative CSS textarea stay unchanged. Add a
   temporary unsupported `background-position` such as a percentage combined
   with a pixel offset and verify both numeric axes start blank; changing only
   one axis must not create a draft, while a complete explicit pair does. An
   empty numeric change must restore the effective value without an undo step.
   For conflict handling, add a stronger `!important` rule in Manual CSS and
   confirm the override-conflict status appears while computed output differs,
   then clears when effective and
   managed values match. Reset fit and position independently, then use
   Undo/Redo to restore the grouped draft. Apply to the CSS editor, reopen the
   workspace, and confirm the controls and computed values are reconstructed
   from the managed CSS block; the server revisions remain unchanged until the
   existing explicit Save. Then follow to a gallery whose visible background
   has target `none`; confirm a previously visible global conflict and the
   fit/position groups are actually hidden, and cannot change that independent
   gallery background. For the public CSS round trip, Apply the reviewed width
   and image-opacity draft, use the existing explicit Save, and reload the
   ordinary public homepage without preview markers. At the same viewport,
   compare the real `.site-main` width and image-layer opacity with the preview,
   confirm the manual CSS still computes on the page, and verify no
   visual-editor
   draft style is injected. Confirm both documents load `base.css` from the
   same canonical asset path, the preview copy has only the visual marker, and
   the body-margin reset applies in both. The Theme image URL emitted by the
   saved page must deliver an authorized, nonempty image response.
8. Test resizing with mouse and touch on a narrow 390 px viewport. Verify only
   approved hero/layout vertical handles and effective card/media axes appear;
   media keeps its aspect ratio and stays within the visible bounds. One drag
   creates one undo entry. Escape, pointer cancellation, selection replacement,
   iframe navigation, and workspace teardown remove transient styles/handles
   and restore the pre-drag preview and handle positions. During a held drag,
   verify the parent overlay temporarily shields the iframe hit-test boundary
   for the gesture; the same overlay listener must continue the active
   pointerId-guarded transaction when a trusted move targets the shield rather
   than the handle. Verify the overlay returns to its original pointer-event
   behavior after commit or cancellation. Tab through controls,
   check visible focus and resize-handle accessible labels, and check
   scroll/resize alignment. In the preview, focus a link or button and use Enter
   or Space to select it without activating its ordinary page action. Use the
   focused ancestor, Style element and conditional Follow link controls by
   keyboard; only the explicit Follow action may navigate. External, Admin,
   download, and new-window links remain selectable for styling but never offer
   Follow.
9. Repeat the essential navigation, audience, selector, apply/cancel and save
   flows in supported Chromium, Firefox and Safari-family browsers, including
   Edge where available. Headless Chromium does not establish Safari pointer
   behavior, physical touch, trackpad gestures or high-DPI rendering. Keep
   those as separate manual checks; report each actual browser/OS/device tested
   and leave untested combinations open.

The dedicated browser fixture validates UI interaction in a controlled page;
it does not establish compatibility for every browser engine. Record real PHP
workflow and manual browser evidence separately as described in
`docs/LIVE_VISUAL_CSS_EDITOR.md`.

### Gallery Hero Tag Theme Smoke Test

Also verify the adjacent public tag-page settings: use Configure tag display
from Edit tags and confirm it opens Theme > Appearance > Gallery tags; set
columns, rows, and card design; save; and verify the dedicated grid, pagination
capacity, and card layout on a public tag page without changing ordinary gallery
pages. Use Manage tag metadata to verify the reverse link. Run php
tests/tag_page_theme_model_test.php.

Use a gallery with more than 20 direct and/or contained tags, including several
tags with deliberately different assignment frequencies. Perform the public
checks both anonymously and while logged in, because the two render pipelines
use different browser entrypoints.

1. Open **Admin > Theme > Appearance > Gallery tags**. With a fresh installation
   or missing settings, confirm **Most used first** is selected, **Display every
   tag immediately** is off, the initial tag limit is 20, scrollbar support is
   enabled, and its row threshold is 5.
2. Move the visible-tag slider and confirm the exact number field follows it.
   Edit the number field and confirm the slider follows it. Repeat for the
   scrollbar-row slider and number field. Values must remain within 1 to 200
   tags and 1 to 12 rows.
3. Enable **Display every tag immediately** and confirm the initial-limit
   controls are hidden because they no longer affect public disclosure. Disable
   it and confirm the controls return with the previous value. Disable the
   scrollbar and confirm its row controls are hidden; re-enable it and confirm
   the saved row value remains available.
4. Save the Theme page, reload it, and confirm all five values persist. No
   database migration should be required because the settings use
   `app_settings`.
5. Open the tagged public gallery at desktop width. Confirm the hero tag panel
   itself and each tag list use the full available hero width. Tags must
   continue wrapping toward the right edge rather than stopping at the normal
   readable paragraph width.
6. With the default 20-tag limit and more available tags, verify the first
   response already limits the preview, including before module startup. Open
   the ellipsis control and confirm the shared animated panel shows every direct
   and contained tag in server order without a request, reload or change to
   header dimensions. Close with the summary, outside click and Escape; verify
   Escape restores focus. Check Theme animation duration, zero duration and
   reduced motion.
7. Put the preview limit exactly at a group boundary and confirm a
   containing-group label is absent when none of its tags are previewed; the
   panel must retain the heading and every group. Test an exact-limit gallery
   and display-all mode: neither should render an unnecessary disclosure
   control.
8. Switch to **Alphabetical**, save, and verify each semantic group is
   alphabetically ordered. Switch back to **Most used first** and verify tags
   with more direct gallery plus photo assignments appear first within their own
   group; equal counts should be alphabetical. Direct gallery and contained
   groups must not be merged together.
9. Resize through desktop and narrow widths with long tag names and classic
   scrollbars. The server-rendered row cap must remain stable at module startup.
   Verify wrapping preview pills and internal scrolling only when content
   exceeds the cap; disabling the scrollbar permits natural growth. Open the
   panel and verify its bounds remain inside the viewport, its tags wrap and
   neither the header nor the preview clips it. Confirm no horizontal page
   overflow.
10. Disable JavaScript and reload. Confirm the configured preview and native
    keyboard disclosure remain available from the initial HTML; opening places
    the complete grouped tag panel below the header and keeps long lists
    reachable by scrolling without changing header dimensions. Re-enable
    JavaScript and repeat anonymously and in the authenticated public view.
11. Replace the header fragment dynamically and repeat opening/closing without
    rebinding. Open a card panel while the header panel is open and confirm
    shared dismissal. The registered `tests/fixtures/gallery_tags.html` uses
    production markup and checks group-boundary, exact-limit and display-all
    variants, first-paint and open/close geometry, native Enter, Escape/focus,
    narrow viewport bounds, clipping, long names and delegated replacement.
    `tests/hero_tag_theme_model_test.php` retains the Theme/rendering contracts.
    The repeated module initialization assertion alone permits at most 0.02 CSS
    pixels of DOMRect rounding noise per coordinate, observed as 0.01 pixels
    on Chrome 156. Tag count, labels and order remain exact; deliberate
    one-pixel shifts and changed labels are rejected by negative controls.
    First-paint, disclosure, responsive and overlay geometry tests stay strict.
    Hosted candidate preparation invokes the full matrix; hosted release
    preparation invokes the release audit without redundant local runs.


### Duplicate Photo Detector Smoke Test

1. Apply pending migrations, including
   `202608080001_duplicate_photo_ledger.php`, then log in as an administrator
   and open a gallery containing prepared duplicate photos across the selected
   gallery and one or more nested subgalleries.
2. Open **Find duplicate photos** from the gallery Images section and confirm it
   uses the existing right-side Admin panel rather than a second modal or
   standalone route.
3. Confirm **Search all galleries** is unchecked on a fresh detector view. Run
   local and explicit global scans and verify the scope labels and bounded AJAX
   progress while the panel remains open.
4. Verify exact SHA-256 and normalized-EXIF possible matches still behave as
   specified, including different file sizes for valid EXIF candidates and
   rejection of size-only matches.
5. Confirm completed findings are rendered as deterministic left/right pairs.
   Verify each side shows image id, filename, file size, dimensions/MIME where
   stored, EXIF/camera/lens context, and matching signals.
6. Click each gallery title/path and verify it opens the correct public gallery
   in a new tab. Click each preview, filename, and gallery-relative path and
   verify it opens the correct public photo context in a new tab. The Admin page
   and detector panel must remain unchanged.
7. Click **Ignore this pair from now on** on one finding. Verify the action
   completes through AJAX with no reload/navigation, the right-side panel
   remains open, the pair disappears immediately, and the ledger count
   increases. In the JSON response verify
   `mutation.type=duplicate_photo_ledger.ignore_pair`,
   `panel.workflow=duplicate-photo-detector`, and an empty `contexts` array
   because ledger state does not alter the public gallery render.
8. Start a new duplicate search with the same administrator and verify the
   ignored pair is not shown again while other relationships from the same
   source group remain eligible.
9. On a left/right pair from different galleries, click **Ignore all from this
   gallery** on only one side. Verify all currently displayed/future pairs
   involving that exact gallery are suppressed. Verify a parent or child gallery
   with a different gallery id is not suppressed automatically.
10. Repeat the exact-gallery action from the opposite side of another pair to
    confirm left/right controls are independent and the server derives the
    stored gallery from the submitted result image rather than a
    browser-provided gallery id.
11. Use **Clear ledger**. Verify it runs through AJAX, the panel stays open,
    counts return to zero, and a new search can show previously ignored
    pair/gallery findings again. Verify the successful response uses the
    canonical `duplicate_photo_ledger.clear` mutation envelope.
12. Confirm ledger decisions are per administrator by testing with a second
    administrator account when available. One account's ignored pairs/galleries
    must not suppress another account's results.
13. On a disposable duplicate, press **Delete this** once. Confirm there is no
    confirmation dialog, no reload/navigation, the browser URL stays unchanged,
    the panel remains open, and refreshed pair counts/results reflect the
    deletion.
14. Confirm deletion reuses the existing gallery image mutation semantics for
    original files, image rows, derivatives, cover references, path safety, and
    Admin logging. Repeat for a nested subgallery and global-search result.
15. Confirm forged/stale pair IDs, image IDs, moved images outside an immutable
    local scope, and missing/expired detector jobs are rejected server-side. For
    AJAX requests, also test an invalid CSRF token and an expired/non-admin
    session: both must return JSON error envelopes rather than plain text or a
    login-page redirect.
16. Disable JavaScript or use the detector route directly and verify normal
    POST/redirect forms still work as fallback for scan continuation, ledger
    actions, and explicit deletion. This fallback is not the expected JavaScript
    interaction path.
17. Verify that the hosted full CI includes the registered duplicate detector,
    ledger and migration checks for the prepared SHA; the preceding browser
    steps remain manual acceptance.


## What To Retest After A Change

### Low-Risk Changes
For CSS, text, layout polish, or small UI tweaks, test the affected page and one
nearby page.

### Medium-Risk Changes
For controllers, forms, admin tools, or display logic, retest the touched
feature plus the main gallery browse flow.

### High-Risk Changes
For routing, permissions, uploads, deletes, renames, migrations, public media
serving, or feature flags, retest:

- admin login
- gallery create/edit/delete
- photo upload and public rendering
- lightbox and navigation
- any route or tool the change can disable
- schema migration or install flow, if database code changed

## Practical Rule
Ask these questions before and after the change:

- Can an admin still manage galleries?
- Can visitors still browse public galleries?
- Can media still upload, render, and delete?
- Did I touch a route, permission check, or database schema?
- If an action starts in the Admin right-side panel, does the JavaScript path
  keep the panel open and avoid page navigation/reload?

If the answer is yes to any of those, perform the manual smoke test alongside
the centrally owned hosted syntax and regression evidence.


### Admin side-panel mutation pipeline

For any change to a persistent Admin side-panel mutation, its server response,
batching layer, or dynamic form wiring, run the repository contract check first:

```bash
php scripts/check_admin_mutation_contracts.php
```

Use the focused PHP/Node mutation owners for changed behavior and the central
audit for syntax feedback. Run from a source checkout with `tests/` available.
Report its absence as unavailable coverage when inspecting a deployment ZIP.
Handoff requires hosted FULL for the exact prepared source checkout.

The mutation contract check protects strict canonical-envelope consumption,
stable ID survival through classic upload aggregation, Metadata Organizer
envelope preservation, dynamic form interception, centralized retry ownership,
the known bulk visibility/NSFW JSON return boundary, exact effective-visibility
postconditions for gallery Published/Unpublished transitions, direct-card-first
gallery membership verification, current-origin posting of server-rendered
side-panel mutation forms, clean JSON authentication/CSRF/delete response
boundaries, and the absence of hard reload/history rewriting in enhanced
side-panel completion. It intentionally permits direct-page navigation fallbacks
outside the mounted-panel success path.

For manual browser qualification, exercise the highest-risk applicable
operations: child gallery create; title edit; gallery Published -> Unpublished
-> Published transitions; slug/folder rename; reparent; delete; upload to
existing gallery; create-with-upload; image delete/move/visibility/NSFW/cover;
scan/import; Media Renamer; Metadata Organizer; Duplicate Detector delete; image
reorder/edit; tag slug edit; and Smart Gallery placement. For every applicable
case verify the persisted server state, panel remains mounted/open, browser URL
stays byte-for-byte unchanged, no full-page navigation/reload occurs, the
current public context reaches the declared postcondition, replacement controls
work on the next mutation, back/forward remains sane after closing the panel,
and the direct-page/non-JavaScript fallback still redirects correctly. For
gallery visibility transitions specifically, the declared postcondition must be
`gallery_visibility` with the newly persisted effective visibility rather than a
timestamp-only proxy.

For the parent-gallery card workflow, explicitly test creating a child while
viewing its parent and confirm the new server-rendered card appears without
reload. Repeat on an unpaginated parent and on a paginated parent where the new
child may sort onto another page; direct card presence must win over an
auxiliary count mismatch, while off-page completion must still require the full
context count to converge. Then delete a visible child through its card trash
button and confirm the request returns `application/json`, the card disappears
without reload, and the browser URL is unchanged. Repeat with an expired Admin
session and an invalid CSRF token: both must return JSON with
`error_code=auth.admin_required` or `error_code=security.invalid_csrf`, never an
HTML login page or plain text. On a disposable installation with
`display_errors=1`, inject a temporary warning inside the gallery-delete
mutation path and confirm the browser still receives valid JSON while
`gallery.public_json_output_discarded` or the PHP error log records the
discarded diagnostic. Also test the same installation through any supported host
alias/scheme used in development or hosting and confirm server-rendered form
fetches retain the active session by posting to the current origin.

### Resumable application-update verification

`updater_download_transport_test.php` runs the actual download owner with real
temporary archive files and persisted jobs. Only cURL/HTTP stream and GitHub
metadata boundaries are confined. It covers a previously statted empty file,
partial and completed transfers, conditional Range append, ignored-Range full
replacement, durable bounded fallback selection, stream short writes and
unresolved redirects. Published fallback must perform one metadata call per
slice, retain its full source commit, refuse draft/duplicate/unbound/digestless
assets and another tag commit, preserve the old prefix on refusal, resume the
selected asset, and verify its exact digest before ZIP parsing. Retry clears
partial transfer state without changing the selected release identity. Flat
production and wrapped source roots both remain accepted. Hosted FULL discovers
this fixture through the existing PHP registry; BASIC checks syntax and
declaration documentation only. The fixture
requires cURL, already installed by all hosted PHP owners, and performs no
external network requests or real installation writes.
This source-archive fallback fixture is for explicitly pinned commit jobs;
it preserves the same-commit fallback only for historically persisted jobs.
New Advanced beta jobs must remain on their selected source archive, while
normal stable jobs start with the published, identity-checked production asset.

Release discovery regression must distinguish no published release from
unavailable metadata, treat incomplete/draft/prerelease assets as nonterminal,
and observe later publication after an uncached absence. It must bind the exact
tag ref, including annotated-tag peeling, to the published release and asset
ids, canonical URL, positive size, provider SHA-256 and full commit. Same or
older published releases remain available for explicit stable return while
automatic installation stays strictly newer than the installed version.
Discovery must work when branch metadata is unreachable; Force-check branch
diagnostics cannot make a release eligible. Explicit new beta jobs must never
switch to a production asset, while older persisted fallback jobs remain bound
to the exact same commit.
Retry coverage must preserve immutable identity and completed checkpoints,
honor provider wait windows, stop automatic repeats for deterministic invalid
artifacts, and auto-release a proven untouched pre-activation job 30 minutes
after the last failure once historical retries stop. A visit/cron should
trigger the reset without an Admin click; valid same-candidate resume keeps
trusted bytes/checkpoints, while deterministic invalid candidates stay
excluded. No release is allowed after live-write intent. Preserve the separate
ten-minute killed-manual-slice path and manual FTP/repair policies. These are
acceptance requirements; this guide does not claim their hosted result or
deployed-client acceptance.

The 2026-10-28 read-only provider observation for develop `9cb0125e` received
HTTP 200 for a source ZIP Range request. Its complete 16,485,474-byte response
took about 2.23 seconds on that connection; a separately capped two-second
request ended with 11,182,369 bytes. The published `v_0.144.14/production.zip`
returned HTTP 206 and exactly 1,024 requested bytes. These are observations of
one connection, not hosting performance guarantees. Real slow-host acceptance
must verify the old-client first hop and published-asset continuation on an
owned staging installation; the new downloader cannot run before it is
installed.

The recovery fixture overlays the real declared updater file set in its owned
installation, retains extra local PHP and old backup bytes, simulates a legacy
active/gated job, and completes the new manual FTP operation through the real
state machine. It also requests pausing at every stage before executing its
next checkpoint and resumes the same final-stage job. Browser coverage rejects
a delayed continuation overwriting an explicit pause, then resumes in place.
Explicit FTP/stable recovery records differing file hashes as warnings while
preserving required-file/path checks and pinning the actual selected bytes.
The fixture covers the live stylesheet mismatch, a failed FTP retry restarting
verification instead of download, real predecessor worker contention, stable
replacement at the same version, all declared files being copied, preserved
local extras/backups and final gate closure. Ordinary package corrupt-byte
rejection remains a negative control, including relative file/hash diagnostics.
Stable activation provisions and observes a real gallery revision column in the
fixture; a missing-column negative runs first. Source extraction distinguishes
class methods from namespace functions while retaining global duplicate refusal.
Server-policy finalization receives the same validated installation root as the
other updater stages; legacy standalone bootstrap callers keep their old
default.
Browser coverage includes reset controls, enabled stable recovery during old
work, pending ownership takeover and retained desktop/narrow drawer layout.

The central FULL PHP registry discovers `tests/updater_recovery_test.php`.
It checks the original-byte proof required to release an untouched job,
preserved snapshots, finite retry budgets, failed-package exclusion, malformed
legacy marker retirement and serialized explicit replacement. Ordinary
background installation verifies the release ZIP digest and runs extraction,
activation, migration replay and cleanup with a legacy runtime lock held.
Private diagnostics record evidence and safe failure details. Redacted PHP
logging survives unavailable Admin logging. Legacy rollback jobs cannot write
the live tree. SQL tests preserve ledger and migration-byte checks, including
historical absent files and missing or corrupt declared files.

The real HTTP continuation fixture uses authenticated, single-use tickets.
Only the successful kickoff starts the chain. A later request returns HTTP 200
without a second kickoff. Worker contention, replay, capability OFF and
forbidden maintenance calls retain negative coverage. Worker and chain locks
are released before handoff.

`activation_maintenance_response_test.php` extracts a ZIP with the actual public
entry point and early runtime over a fixture with a failed `migrate` job.
It verifies HTML, JSON, image bytes and HEAD with a held legacy runtime lock.
A successful response removes the old marker even when it was empty or corrupt.
The old job remains available and cannot restart over the newer installation. A separate PHP installer is terminated
after its first actual rename. Requests succeed while it is held and after
termination. A second worker cannot advance the occupied job. The original job
then retries and completes through the normal worker API with its backup intact.
The isolated `php -S` process uses `opcache.enable=0` so each HTTP assertion
observes the actual bytes published by the independent installer. Its
`cli-server` SAPI uses the web OPcache setting. The fixture still checks every
partial and final state through the real entry point.
The full Admin drawer fixtures retain desktop and narrow screen coverage.

The central scheduler fixture verifies failed rather than pending state and
honors OFF without hiding safety recovery or inventing blocked deadlines.
The existing Admin drawer fixture renders stopped guidance at desktop/narrow
widths, with no new controls or CSS. These fixtures do not establish production
hosting, arbitrary external writers or post-migration data compatibility.

The readability regression disables Python bytecode writes before importing
repository tools. Its PHP bridge also uses `-B`, preserving a pristine package
checkout for concurrent updater safety tests. The production inventory continues
to reject unexpected files, including `scripts/__pycache__/*.pyc`; do not add a
production bypass or remove that negative check to accommodate fixture
pollution.
This fixture isolation has no additional TeX manual impact: the product and
maintainer qualification behavior documented in all four manuals is unchanged.

Do not run destructive update tests against a real installation. Automated
updater tests must use temporary directories, fake job state, corrupt synthetic
archives, or static wiring assertions unless a disposable filesystem and
database are explicitly configured.

For a disposable shared-hosting test instance, verify these interruption points
separately:

Verify the compact release summary at desktop and narrow widths. Complete an
update and confirm the installed version/channel/status refresh in place,
obsolete stable-update controls disappear, the URL stays unchanged and the panel
remains open. Induce a passive summary failure, retry from the dynamically
rendered control, and confirm installation is not repeated and no GitHub
discovery request is issued.

1. Start a stable update and close the browser during download, extraction,
   manifest validation, file staging, and backup. Reopen **Updates** and confirm
   the same job id resumes from its persisted cursor.
2. Kill a worker after a bounded request returns and confirm completed stages do
   not repeat. Create a synthetic archive with more than 500 entries and confirm
   `archive_validate_index` advances in multiple requests. For a package-stage
   failure, confirm Retry discards untrusted archive/extract artifacts, Range
   validators, and source URL state before restarting download.
3. Open the update page in two browser sessions and confirm only one worker
   advances the job. Address an older failed/running job id directly while
   another job owns `active-job.json` and confirm the old job cannot execute,
   retry, cancel, or clear the active owner. Also leave stale text in
   `worker.lock` without holding the OS lock and confirm the next worker
   proceeds.
4. Corrupt or truncate a ZIP, add a traversal entry, add a symbolic link, add a
   file above 32 MiB, exceed the expanded-size cap, remove a required runtime
   file, modify a manifest-covered file without updating its hash, and add an
   installable managed file without adding it to the manifest. Each case must
   fail before `activate`. Confirm deterministic manifest/hash/version
   mismatches hide retry, retain cancel, and explain that a newer build is
   required. For a resumed stable download, change the branch snapshot between
   slices and confirm `If-Range` causes a clean restart rather than an append
   across two snapshots.
5. Confirm byte-identical release files are excluded from `activation_files`,
   then confirm `ready/` and `rollback/original/` are complete before the first
   active-file replacement. Also confirm a managed symbolic-link destination and
   an oversized (>128 MiB) active rollback file fail before activation. A
   pre-activation failure must leave the active tree byte-for-byte unchanged.
6. Interrupt activation only on a disposable installation. The next worker must
   recognize already matching prepared hashes and finish the remaining files.
   This test documents the unavoidable mixed-tree window on hosts without atomic
   release-directory switching.
7. Add a disposable migration whose callback is intentionally interrupted once,
   then rerun it. Verify the migration definition is safe to replay and that a
   recorded `schema_migrations` version never runs again.
8. Before activation, use **Cancel prepared update** and confirm the active job
   is released and application files remain byte-for-byte unchanged. After a
   completed or failed post-activation update, run **Rollback application
   files**. Confirm the pre-update file snapshot is restored through a new
   resumable job and that database migrations are not reversed. Confirm
   cancellation is rejected once activation has begun.
9. Initiate the update from the Admin side panel. Progress must refresh in
   place, dynamic forms must remain intercepted, and no normal success path may
   call `window.location.reload()` or assign `window.location.href`. Repeat with
   JavaScript disabled and use the normal Continue/Retry POST fallback.
   Start a beta install from **Advanced tools** and verify the synchronized job
   card and progress bar remain visible in both **Advanced tools** and
   **Status** throughout the job.
10. Close the browser with a running Admin job, reopen the update UI, and
    confirm continuation starts from durable server state. For unattended stable
    updates on an idle site, run
    `php scripts/application_update.php --time-budget=8` repeatedly or from cron
    and confirm it advances only `trigger=background` jobs. When no job exists,
    confirm one invocation performs bounded metadata discovery and only creates
    the job; package work starts on the next invocation.
11. Run with low `max_execution_time` where possible. Confirm the reported
    worker budget stays below the PHP limit reserve and remote metadata
    discovery stops at its own request budget. Do not treat successful
    `set_time_limit()` calls as evidence of safety; the updater must remain
    correct when that function is disabled or ignored by hosting.
12. Inspect Admin JSON/log output from induced transport, ZIP, migration, and
    filesystem errors. Only generic text plus a short reference fingerprint may
    be exposed. Paths, URLs containing tokens, raw SQL, credentials, stack
    traces, and exception messages must not appear.

### Configurable automatic discovery cadence (#198)

`autoupdate_background_chain_test.php` uses the actual updater entry point,
durable job storage, kernel locks and cleanup worker on a random disposable
installation. One kickoff drains 720 private prune payloads across multiple
single-use continuations without another visitor or browser callback. It checks
duplicate admission, wrong/replayed/expired tokens, chain/worker contention,
lease recovery, failed-delivery throttling, hashed token storage, installer OFF
and manual/beta isolation. The existing interval fixture also verifies that a
live chain prevents foreground worker execution. Transport fixtures ensure that
private maintenance requests perform no implicit updater work before token
validation. These fixtures are discovered by the central FULL PHP registry;
BASIC does not execute them.

`autoupdate_background_http_test.php` starts a private two-worker PHP server in
hosted Linux CI. A single successful anonymous response launches the real
shutdown callback, configured-origin transport, maintenance controller and
multiple updater cleanup workers; the parent only observes durable completion.
It separately rejects a 503 kickoff and an unauthenticated maintenance request.
The router uses an owned temporary root and a fixture-only loader/configuration
adapter. It does not qualify production bootstrap, TLS or release activation.

On deployment, select five minutes and visit an ordinary public gallery in a
fresh anonymous browser after the discovery boundary. Repeat with an admitted
robot user agent. Close the browser after the single visit and confirm actual
independent HTTP arrivals and a completed stable job. Compare with an
authenticated gallery visit without opening Updates. A SEO-guard 503 must not
start discovery or a chain. Inspect private
`cache/updates/background-chain.json` for actual arrival time and redacted
dispatch/worker failure; a socket write alone does not prove arrival. Exercise
an unreachable configured origin and verify that later visits recover bounded
work. Production TLS, reverse-proxy queuing and a complete release activation
remain deployment evidence, separate from isolated cleanup-fixture success.

Run `php tests/autoupdate_interval_policy_test.php`,
`php tests/autoupdate_request_latency_safety_test.php`,
`php tests/updater_metadata_budget_test.php`, and the normal hosted source
and full/release audit before integration. The isolated policy fixture asserts
strict saved-value validation, the five-minute fallback, exact 299/300-second
boundaries, 5/15/30/60-minute preferences, live 60-to-5 and 5-to-60 changes,
eligible GET/HEAD vs POST, disabled/beta state, active-job priority, nonblocking
discovery lock contention, and exponential secondary-limit backoff without
real GitHub calls or sleeps.

On an **expendable** shared-hosting installation, save each selector option in
Admin > Updates and reload to verify persistence. Confirm an invalid/missing
POST value fails validation without changing the enable preference; a disabled
checkbox remains disabled when only the interval changes. Test a five-minute
hosting cron entry separately from request-triggered checks, including an idle
site. Check the persisted last-attempt time and API diagnostics rather than
assuming every cron execution emitted a remote request. Start an existing
background job and verify the next invocation advances the job rather than
waiting five minutes for metadata. Confirm concurrent GET/HEAD, CLI cron and
explicit Admin check-due produce no duplicate ordinary discovery. Verify
GitHub `Retry-After`, primary reset and 403/429 backoff in controlled HTTP
fixtures or logs without exhausting a real shared-host quota. Inspect output
for credential/header leakage and confirm anonymous ETag/304 is not treated
as a guaranteed zero-cost request. Verify the PHP executable and cron
availability on the deployed environment.

For side-panel work, full-page POST/redirect behavior is a fallback test, not
the expected JavaScript behavior. Test the in-panel path first. A panel action
should update its fragment or affected page elements in place. If the feature is
specified as one-click, also verify that no unrequested `window.confirm()` or
other intermediate prompt was introduced.
For persistent side-panel mutations such as ignore/review ledgers, verify every
action through the JavaScript path first: the request must ask for JSON, the
browser URL must not change, the panel shell must stay open, only owned
fragments/page elements may refresh, and controls rendered by the replacement
fragment must still be intercepted by delegated handlers.

## Recommended Habit
Keep a short test note for each significant change:

- what changed
- what you tested
- what you did not test
- any warning signs or follow-up work

That makes regressions easier to track and helps future changes focus on the
highest-risk paths first.

### Duplicate Photo Detector side-panel deletion

1. Open a gallery while authenticated as an administrator and launch **Find
   duplicate photos** from the existing right-side Admin panel.
2. Complete a scan that contains at least one duplicate group.
3. Click **Delete this** once and verify no browser confirmation dialog appears.
4. Verify the delete request starts immediately through AJAX, the browser URL
   does not navigate to the standalone Admin Duplicate Photo Detector page, no
   full-page reload occurs, and the right-side panel remains open.
5. Verify only the detector fragment refreshes in place, the deleted photo
   disappears immediately, and a group with only one surviving member is
   removed.
6. Repeat from a result belonging to a nested subgallery and, separately, from
   **Search all galleries** scope.
7. Refresh the underlying gallery afterward and verify the deleted image remains
   deleted and no unrelated image was removed.
### Smart Galleries

Select the relevant Smart Gallery regressions during implementation. The hosted
FULL matrix retains these registered tests.

```bash
php tests/smart_gallery_rules_test.php
php tests/smart_gallery_cycle_placement_test.php
php tests/smart_gallery_presentation_test.php
php tests/smart_gallery_public_contract_test.php
```

`smart_gallery_presentation_test.php` exercises Theme/site inheritance,
malformed JSON, unknown presentation versions, explicit booleans, invalid
grid/renderer/lightbox values, Admin preview precedence, normalized thumbnail
ranges, and physical-gallery thumbnail guardrails.
`smart_gallery_public_contract_test.php` protects the shared public membership
predicate, stable ordering, bounded page/lightbox windows, route policy,
side-panel enhancement, preview renderer reuse, download authorization
structure, and normal-gallery slideshow default.

`gallery_display_editor_layout_test.php` also renders the physical gallery's
Smart attachment section from a 100-definition catalog. The registered
`gallery_display_browser_test.mjs` exercises bounded name results, escaped
labels, duplicate exclusion, keyboard commitment, staged add/detach fields,
viewport-bounded panels and dynamically replaced editors without writes.
The confined keyboard adapter admits Enter for this fixture, and the fixture
requires successful adapter responses before asserting focus or commitment.
`lightbox_content_fit.html`, owned by `lightbox_race_browser_test.mjs`, checks
additive windowed fades and opaque incoming layers in fullscreen during manual
navigation and slideshow. It checks outgoing geometry and the gradual
exposed-edge fade in both paths.
Its `?pixels` journey also compares actual screenshot colors on both sides of
automatic crop/original handoffs, including the final cover removal.

Manual acceptance: open a physical gallery's editor from its public page and
standalone Admin; verify the compact Identity attachment section at desktop and
390px widths. Attach by name, change Above/Below and order, detach, then save
through the existing drawer and reopen to confirm persistence. Confirm keyboard
Escape/outside dismissal, no horizontal overflow and 44px narrow targets. Keep
live installations read-only; use localhost for writes and disable soundtrack
playback when inspecting slideshow brightness. Older blend-mode support and real
mobile/GPU behavior remain separate manual coverage.

The registered `gallery_workflow_integration_test.php` exercises photo-tag
membership through a disposable migrated MySQL/MariaDB database and the real
public Smart Gallery route. Its owned image rows distinguish direct image tags
from direct physical-gallery and inherited-ancestor tags, plus deliberately
mismatched music/PDF categories. Strict membership failures report the sorted
expected and actual image IDs alongside the three scoped IDs for diagnosis;
it checks all five operators, same-photo `has_all_tags`, nested `AND`/`NOT`,
version-1 persistence, and unchanged legacy `tag` inheritance. It also removes
and restores a direct tag through the authenticated quick-tag API while keeping
the same saved rule, then checks that public result membership and lightbox
total change with the assignment. Repeated rule saves include the existing
Smart Gallery ID in the edit URL, matching the Admin controller's GET-based
update selection so each case updates the same rule and public route. The
post-mutation alpha-rule save uses the same URL identity; otherwise that case
would create another gallery while the assertion continued reading the prior
rule.
Later upload-replay and subtree-restore assertions take fresh pre-operation
image-row baselines after the photo-tag fixtures have added rows. The prepared
upload also snapshots the existing JPG file count and requires exactly one new
row and file, then no increase on replay; subtree restore must return to its
pre-delete row count.
`image_quick_tag_workflow_test.php` exercises authenticated targeted mutation,
CSRF and inline-administration refusals, stale physical-gallery ownership,
duplicate-add idempotence, targeted removals, direct-tag preservation, and the
canonical mutation postcondition against real rows. Before checking for the
disposable HTTP/database fixture, it also calls the production tag model with
an in-memory PDO double that fails the targeted `image_tags` insert after the
model creates a typed tag; the regression asserts that the model begins and
rolls back its transaction and restores both tag and prior-assignment state.
This model-level rollback case does not exercise the controller's HTTP 503 or
Admin-log persistence path. The HTTP fixture retains real authorization, CSRF,
ownership, category, idempotency, and targeted-mutation assertions, but requires
the disposable workflow database and was not executed locally because that
harness is unavailable. The controller's bounded failure-log envelope is
covered by the existing Stage 4 source contract, not by this model double.
The relational workflow
also repeats removal after the assignment is absent and confirms the saved
Smart Gallery result remains unchanged.
The existing registered `gallery_tags_browser_test.mjs` exercises the
production quick-photo-tag module against card and active-viewer controls. It
covers the compact single-row add field, remembered-tag prefill, context-ranked
suggestions while typing, Tab/Enter acceptance, successful-add memory without
duplicate/no-op replacement, physical source identity, canonical error-only API
envelopes, safe server-error references, and retaining the last successful tag
after an unconfirmed failure. Its later assertions cover T-to-focus in normal
and fullscreen viewers, direct-tag state, fullscreen HUD, Escape dismissal,
close/toggle controls without mutation, save-and-refresh close behavior, lock
fallback/ownership and focus restoration. In the current run, this fixture
stopped at its earlier hero-geometry assertion before reaching those quick-tag
assertions. A focused run passed 148 assertions after temporarily bypassing
only that earlier row check; the fixture was restored, so this is not a pass of
the registered full fixture.

The same browser fixture waits for the focused card's own CSS transform
transition to finish before taking geometry snapshots after focus or collapse.
This keeps the strict, rounded snapshots independent of the fractional
`focus-within` translation while preserving the original geometry assertions.

The registered `lightbox_race_browser_test.mjs` exercises sparse lightbox
metadata and the production quick-tag/lightbox modules. The fixture now loads
the production deferred viewer entry with its canonical initial-loader markup,
asserts that the visible loading shell has no active photo identity, and then
opens the first photo after full viewer setup. This covers the race where an
already-visible loading shell could be mistaken for a committed photo during
setup-time order reconciliation. The fixture records each native Keyboard Lock
request by its current fixture phase and waits for each actual browser request
to fulfill or reject before advancing. The stale resolve case deliberately
holds only the wrapper continuation after native fulfillment; the controlled
stale reject case is reported separately. Native Escape acquire/release
assertions use the current phase's settled request, not a lifetime acquisition
counter. If the viewer uses application-managed fullscreen, diagnostics
explicitly mark native Keyboard Lock coverage as not applicable; no synthetic
acquisition is counted. Failure diagnostics retain fullscreen mode, per-phase
request state, aggregate attempt/acquire/reject/release counts and the last
unlock phase. Browser fixtures cannot establish physical Mac keyboard handling;
post-fix physical Chrome and Safari Escape behavior remains manual coverage.

The existing gallery-tags fixture also authors canonical Smart Gallery
enter/leave refresh, result-count/page/cache-buster updates, viewer-order
notification, and unrelated-page no-fetch assertions. Those assertions were
not reached in the current run because of the earlier hero-geometry failure.
Detailed
tag inspection/removal stays in the existing photo-edit pencil workflow; the
browser fixture does not assert removal controls in the quick-add row. The
photo-card preview separately shows at most the first three direct tags and a
noninteractive fourth `…` indicator when more tags exist, with the
four-pixel horizontal chip gap preserved. The
backend API's targeted removal action remains covered by
`image_quick_tag_workflow_test.php` against real rows, including direct-tag
preservation and the canonical mutation postcondition.
The registered `lightbox_race_browser_test.mjs` also checks that sparse
lightbox metadata retains the physical source-gallery ID, quick-tag permission
and direct-tag state when breadcrumb context is absent.

Then require a fresh hosted `full` qualification for the prepared SHA. Manually
create a tag-plus-rating collection, preview and publish it, verify multiple
pages, then move one image between three and five stars and confirm membership
changes immediately. Test nested logic, deleted references, query-string and
clean URLs, search conversion, and inaccessible matching images. Logged-out
counts, covers, page rows, lazy lightbox metadata, and downloads must exclude
private, locked, unpublished, share-only-without-valid-access, and otherwise
inaccessible source galleries.

Test all placement modes: unlisted must remain absent from listings; root must
participate in homepage pagination; gallery mode must render independently
around the selected physical parent's normal content. For one parent attach at
least two Smart Galleries above and two below, give them differing and equal
order values, and verify the sequence is
`top -> normal subgalleries/photos -> bottom` with Smart Gallery ID as the
equal-order tie breaker. Attach one Smart Gallery beneath multiple physical
galleries, change placement/order in only one parent, remove it from another,
and verify every other assignment remains intact. Disabled or private Smart
Galleries must remain absent regardless of placement and must not leave an empty
attachment panel.

For presentation, first leave **Override Theme defaults** disabled and change
the global grid, thumbnail renderer, and lightbox mode. Verify the Smart Gallery
follows those changes. Enable its override and test columns, rows, pagination,
thumbnail min/max, responsive/progressive rendering, gallery-card layout,
metadata, lightbox mode, slideshow, voting, and download. Save, reload, and
confirm persistence. Corrupt or remove `presentation_json` in a test database
and confirm the page safely inherits defaults. Verify conflicting Smart Gallery
thumbnail bounds never bypass stricter physical gallery/image bounds.

For lightbox, use a Smart Gallery whose result set spans at least three HTML
pages. Open the last item on page 1 and navigate forward, then open the first
item on page 2 and navigate backward. Continue across another boundary. Verify
keyboard arrows, swipe, fullscreen, zoom, close/reopen, optional slideshow, and
the existing stale-request behavior. In Network tools, each
`smart_gallery_lightbox_data` request must be bounded to at most 80 metadata
rows and opening the page must not download all originals or all result
metadata.

For cycle safety, create a Smart Gallery whose positive gallery rule selects
physical Gallery A and attempt to attach it to A; the server must reject the
relationship. Repeat with a multi-step path through descendants and another
attached Smart Gallery. Attempt a physical-gallery hierarchy move and a complete
drag-and-drop tree change that would introduce a loop; rejection must occur
before the first filesystem move. Also exercise `sync_gallery_parent_ids()` and
public-path parent repair with a filesystem-derived parent map that would
introduce a Smart Gallery cycle; both must refuse before the first `parent_id`
update. For a valid multi-gallery drag-and-drop whose temporary move order would
create an intermediate invalid shape, verify the preflighted final map succeeds
and graph-dependent reads after each committed hierarchy mutation do not reuse
stale cached parents. Seed a legacy cyclic junction/rule combination in a
disposable database and verify public placement skips it, Admin shows a repair
diagnostic, detach remains available, unrelated Smart Galleries still work, and
no request grows without bound.

For the Admin drawer, open create/edit from the Smart Gallery list and verify
the right-side panel stays mounted, the browser URL does not change, Preview
shows real matching cards,
Save/Preview/duplicate/update-placement/remove-placement actions update the
drawer in place, and rule/presentation controls still work after repeated
submissions. In the physical gallery editor, save top/bottom/order attachment
changes inside the existing gallery-edit panel and verify that panel also stays
mounted. Repeat both workflows with JavaScript disabled and verify normal form
POST/redirect behavior remains functional. Also test a local host alias/port
that differs from configured `base_url` to ensure panel saves keep the
authenticated session.

For downloads, enable the global downloads feature and the Smart Gallery
download override, verify the ZIP contains only currently authorized matching
originals, and confirm disabling either setting removes/refuses the action.
Verify the independent 5,000-image guard and lower
`smart_gallery_zip_max_source_bytes` temporarily in a test config to confirm
cumulative original bytes are rejected before ZIP creation. Start two requests
for the same Smart Gallery/signature and verify only one builder owns the final
path, the waiting request reuses the completed cache after acquiring the lock,
no `.partial-*` file remains after success/failure, and the final ZIP appears
only through the atomic rename. Force a ZIP failure and verify the persistent
log contains only the Smart Gallery ID, exception class, and stable reason code,
never a raw exception message or filesystem/database detail.

#### Synchronous public Smart Gallery reads (#419)

`smart_gallery_rules_test.php` compares the independent and shared rule
predicates and checks count proof acceptance and rejection for selected
sources, different definitions, changed rules or available sources, public
mode, Admin anonymous preview, NSFW policy and failed encoding.
`gallery_workflow_integration_test.php` compares grouped totals and ordered
image IDs across pages, source selection, clamped and malformed pages and an
empty result. It exercises missing, unlisted, private and password-gated
sources, failed and successful password submission, separate sessions, Admin
anonymous preview, NSFW grants and independent direct media authorization.
The existing tag mutations exercise fresh reads without a new saved rule.
`gallery_workflow_browser_test.php` opens the real Smart Gallery at desktop
width, checks the Admin photo-tag overlay and follows the source and page
links in a scripts-disabled 390 px frame, including a real photo response.
[Count proof and paired request measurements](docs/performance/smart-count-scope.md)

### Public language preference

```powershell
php tests/public_language_preference_test.php
php tests/translation_catalog_consistency_test.php
```

These focused scripts verify that only complete maintained languages appear,
each selector language maps to an existing bundled SVG flag, and the viewer
selector defaults to enabled with all four languages. They also cover ordered
subset normalization, rejection of an empty selection, disabled-language query
rejection, complete feature disabling, query/cookie/session precedence, reset
behavior, same-page links, shared Theme/Settings panel registration, and catalog
key/placeholder parity.

Manual Admin regression:

`tests/theme_language_preferences_test.php` exercises the real Theme dispatcher
and translation services against disposable settings/session state, including
authentication/CSRF refusals, canonical values and unrelated draft isolation.
The Language rendering/browser fixtures also preserve scoped preference field
ownership, SVG flag choices, switches, native fallback and URL-backed subtab
state. The enhanced phase mocks only preference POSTs: canonical success,
validation refusal, pending exclusion and a lost response after persistence must
not replay another Theme draft. Real installation visual checks are read-only;
use disposable fixtures for preference writes.

1. Open Theme > Language and confirm the viewer-language panel appears beside
   the Admin and public default selectors with all four languages selected on an
   installation without explicit settings.
2. Open Settings > General and confirm the same panel structure and current
   values appear. Both the panel and Settings search descriptions must
   explicitly say that the selector is only for public viewers, that each
   personal choice is saved in that viewer's browser, and that it does not
   change the site default, Admin language, or another viewer. Search for
   “viewer language selector” and “viewer languages”; each result must open
   General and focus its owned control.
3. Disable Swedish, save, and confirm the Swedish flag disappears from public
   headers while Swedish remains available for Admin language, public site
   default, and pack editing.
4. Disable the viewer feature, save, and confirm public headers render no
   language buttons and `?lang=de` plus an existing public-language cookie no
   longer override the site-wide public language.
5. Re-enable the feature from the other Admin surface and confirm the saved
   language subset returns. Dynamically revisit both pages and verify their
   values remain synchronized.
6. Uncheck every viewer language and submit. Confirm the page shows a validation
   error, persists no partial selector change, and retains the rejected checkbox
   state for correction.
7. Confirm Settings > General shows only preset and flag design controls plus
   the Theme > Language detailed-settings link. Save a basic change and verify
   existing custom colors and dimensions remain intact. In Theme > Language,
   exercise Classic, Solid pills, Outline, Soft cards, and Minimal in the
   preview above the compact one-line controls. Change every
   color/range/select/toggle class of control, including each color's
   Transparent switch, and confirm the actual flags, code/name visibility,
   spacing, borders, active state, and responsive orientation update without
   saving or navigation.
8. Use an individual Reset and confirm only that value changes; use Reset this
   preset and confirm global choices plus other presets remain untouched; use
   Reset all and confirm Classic plus every canonical design default returns
   while selector enabled state and enabled languages remain untouched. Submit
   only afterward and reload both Settings surfaces to confirm synchronization.

## Pre-Phase-3 Viewer Feature Wrapper

Run the focused master feature regression:

```powershell
php tests/viewer_feature_wrapper_test.php
```

The wrapper test verifies that the canonical `viewer_accounts` Admin feature
defaults to disabled while established feature switches retain their historical
defaults. It checks the exact 38-key registry and the `thumbnail_batch` domain
adapter, saved setting key, ON defaults and empty route ownership. It proves that
historical `config.php` or `viewer_accounts_admin_mode=invite_only` state cannot
bypass the master switch,
every current `viewer_*` dispatcher route and the historical Admin
viewer-management route belong to the wrapper, the Admin Viewer accounts
navigation item is feature-owned, public disabled viewer routes use a generic
not-found result, production load order establishes feature flags before viewer
services, and every feature reference used by the current Admin menu/route map
resolves to a registered switch.

Manual regression:

1. On an installation with no persisted `feature_flag.viewer_accounts.enabled`,
   open **Admin > Features** and confirm **Viewer accounts and collections** is
   present under the account/personalization group and is OFF while the
   established feature cards retain their previous defaults.
2. With the master switch OFF, confirm public viewer Login/Account controls,
   favourite/collection UI, and the Admin **Viewer accounts** menu entry are
   absent. Direct viewer URLs must fail closed and must not advertise that the
   viewer subsystem exists. Existing viewer rows and content remain stored.
3. Turn the master switch ON. Confirm the Admin **Viewer accounts** menu entry
   appears. The subordinate Viewer Accounts registration mode remains
   independently configurable as **Disabled**, **Invite only**, or **Open
   registration** once the master switch is ON.
4. Keep the master ON but turn the subordinate viewer frontend mode OFF. Confirm
   Admin account creation/deletion and Phase 2.5 security controls remain
   available, while public viewer login remains unavailable.
5. Re-enable the subordinate mode and confirm an existing active viewer can
   authenticate normally. Turn the master OFF again and confirm the same
   credentials and any existing viewer session no longer establish
   `current_viewer()` authority, while Admin authentication and public gallery
   browsing remain unchanged.
6. Review **Admin > Features** after the registry audit and confirm the existing
   optional switches remain present. Core gallery/admin workflows such as
   ordinary galleries, Smart Galleries, tags, standard uploads, authentication,
   updates, integrity, and logs remain core behavior rather than being
   accidentally wrapped as optional features.

## Phase 1.0 Invite-only Viewer Account Boundary

Run the focused trust-boundary regression:

```powershell
php tests/viewer_http_phase10_test.php
```

It verifies the Phase 1.0 viewer/Admin account route surface, absence of open
signup/collections routes, isolation of later favourite mutation logic from the
Phase 1.0 account controller, Admin-only invitation mutations with Admin CSRF,
scanner-safe invitation/verification/reset GET handling, viewer/pre-auth CSRF,
mail-abuse authorization before verification transport, login delegation and
pre-hash rate limiting, viewer/Admin session separation, POST-only viewer
logout, dedicated remember-cookie rotation without recent reauthentication,
no-store plus no-referrer classification, secret-bearing viewer routes bypassing
the generic SEO query logger, suppression of viewer bearer URLs from the
Admin-login return parameter, feature-switch gating, and unchanged
gallery-authorization boundaries.

The historical Phase 0 through 0.7 tests remain active. Their route-free
assertions now protect the original service-layer separation rather than
incorrectly requiring the whole application to remain viewer-HTTP-free after
Phase 1.0. `translation_catalog_consistency_test.php` also requires all new
literal viewer UI keys to remain aligned across English, Czech, German, and
Swedish.

Manual Phase 1.0 regression on an HTTPS test installation should cover this
sequence:

1. Keep the master **Viewer accounts and collections** feature disabled in
   **Admin > Features**. Verify public galleries and Admin login behave
   normally, no public viewer Login entry is shown, and no Viewer accounts entry
   appears in the Admin Account menu. A direct public viewer route should return
   the ordinary not-found surface.
2. Enable the master feature in **Admin > Features**. Open **Admin > Account >
   Viewer accounts**, select **Invite only** with the subordinate Admin
   registration-mode selector, create an invitation, copy the show-once link,
   and verify no account row is created yet. Confirm this works even when the
   fallback `config.php` viewer block remains disabled.
3. Open the invitation link with GET and verify repeated/scanner-style GET
   requests do not consume it. Submit an incorrect bound email and confirm the
   public result remains generic. Submit the correct email and confirm a
   verification message is sent only through configured mail transport.
4. Open the verification URL repeatedly with GET and confirm no durable account
   exists. POST Continue, then choose a password of at least 15 characters and
   activate once. Replaying the original verification URL must not create a
   second account.
5. Log in as the viewer and, in the same browser session if desired, separately
   log in as Admin. Confirm `current_user()`/Admin access remains independent
   from the viewer account and viewer login does not unlock any password/private
   gallery.
6. Log out from the viewer account and confirm the Admin session remains alive.
   A GET to the logout route must not perform logout.
7. Log in with Remember me, allow the ordinary viewer PHP session to disappear,
   and confirm the dedicated viewer remember credential restores only viewer
   identity, rotates, and does not satisfy recent reauthentication.
8. Request forgotten-password mail for one known and one unknown email and
   confirm the browser-visible responses are equivalent. Repeated reset-link
   GETs must be non-consuming; final POST reset must invalidate old viewer
   sessions/remember authority without affecting Admin identity.
9. Inspect response headers for login, invitation, verification, reset, and
   account pages. They must be private/no-store. Public anonymous galleries must
   retain their existing cache/access behavior.
10. Re-disable viewer accounts and verify the viewer UI disappears/fails closed
    while ordinary galleries and Admin authentication continue normally.

Optional real MySQL/MariaDB concurrency coverage remains
`tests/viewer_phase07_mysql_concurrency_test.php`. It is executed only when
`pdo_mysql` plus `GALLERY_TEST_MYSQL_DSN`, `GALLERY_TEST_MYSQL_USER`, and
`GALLERY_TEST_MYSQL_PASSWORD` are actually available. A skip must be reported as
a skip, never as a pass.

## Phase 1.1 Viewer Favourites

Run the focused favourites boundary regression:

```powershell
php tests/viewer_favourites_phase11_test.php
```

It verifies the existing Phase 0 `viewer_favourites` table is reused, the
mutation route is POST-only and viewer-CSRF-protected, no Admin
principal/session state is used, every write delegates to
`viewer_source_image_can_reference()`, owner/security-version checks and quota
admission occur under the viewer-account row lock, and the controller contains
no favourite SQL. It also requires the private list to re-check
`viewer_source_image_can_render_reference()` before metadata rendering, optional
favourite-state decoration to fail closed on viewer-storage errors, normal/Smart
Gallery authorization code to remain viewer-independent, lightbox state to
remain server-provided, no secret-bearing gallery return URL to be relayed
through the mutation form, and keeps collection/share/profile/upload
responsibilities out of the Phase 1.1 favourites service/controller itself.

Manual Phase 1.1 regression on an HTTPS test installation should cover:

1. With viewer accounts disabled, verify anonymous/public galleries, protected
   galleries, Smart Galleries, Admin login, and existing share links behave
   exactly as before and no favourite control appears.
2. Sign in as an active viewer and open a public physical gallery. Add/remove a
   favourite from a card, reload, and confirm the state persists. Repeat in
   lightbox and confirm card/lightbox state stays synchronized.
3. Repeat on an authorized Smart Gallery item. Confirm the control refers to the
   canonical source image and remains synchronized when lazy lightbox navigation
   crosses the initial page/window.
4. Open the private Favourites page from Account. Confirm only currently
   authorized source photos render, inaccessible saved references disclose no
   image/gallery metadata, and removing a visible favourite works with and
   without JavaScript.
5. Verify a viewer cannot add a non-public, unauthorized password/private,
   expired-share, or NSFW-restricted source image by POSTing its numeric image
   id directly. Existing Admin access in the same browser must not make that
   write succeed unless the non-Admin source authorization independently
   succeeds.
6. Verify the configured `max_viewer_favourites_per_account` limit blocks the
   next add without deleting/changing existing favourites. Repeated add/remove
   requests remain idempotent and no duplicate row can exist.
7. Hold both Admin and viewer principals in one browser. Confirm favourite
   controls do not overlap Admin reorder/Picture Manager controls, viewer
   mutations never write `user_id`, and Admin authorization remains unchanged.
8. Inspect viewer gallery/account/favourites responses while signed in and
   confirm personalized responses remain private/no-store. Anonymous public
   gallery output must contain no viewer email or favourite state and must
   remain operational if optional viewer favourite storage is unavailable.
9. Inspect Phase 1.1 favourites code to confirm it does not implement collection
   CRUD/share, public viewer profiles, uploads, comments, open signup, CAPTCHA,
   OIDC, TOTP, passkeys, or magic-link authentication.

The optional real MySQL/MariaDB concurrency harness remains
`tests/viewer_phase07_mysql_concurrency_test.php`. It does not yet contain a
dedicated favourite-quota race scenario; if `pdo_mysql` or the configured test
DSN is unavailable, report that exact skip rather than claiming live concurrency
coverage.

## Phase 1.2 Viewer Account Lifecycle HTTP Wiring

Run the focused lifecycle boundary regression:

```powershell
php tests/viewer_account_lifecycle_phase12_test.php
```

It loads the real Phase 1.2 controller, directly exercises the bounded
recent-reauthentication destination parser, audits every imported project
function against a real source definition, and verifies the exact lifecycle
route surface. Static contract checks then protect viewer CSRF, GET/POST
boundaries, no-store classification, password-backed recent reauthentication,
remember-me exclusion, password-policy/service delegation,
staged/budget-authorized email mail, scanner-safe verification GET, tokenless
single-use final email POST, explicit destructive confirmation, service-owned
deletion, Admin/viewer principal separation, fail-closed feature/schema
behavior, translation alignment, absence of a new migration, and keeps later
private-collection/open-signup/public-profile/upload/optional-auth
responsibilities out of the Phase 1.2 lifecycle controller.

Manual Phase 1.2 regression on an HTTPS test installation should cover:

1. Sign in as a viewer with Remember me, expire/remove only the ordinary viewer
   PHP authentication state so remember restoration occurs, then open Change
   password. Confirm the sensitive action requires the current viewer password
   and a wrong password fails generically without establishing Admin identity.
2. With a normal recently password-authenticated viewer, change the password.
   Confirm the old password no longer authenticates, the new password does,
   viewer sessions/remember credentials follow the Phase 0.7 invalidation
   contract, favourites remain owned by the same account, and a simultaneous
   Admin login survives.
3. Start Change email and submit malformed, unchanged, already-used, and valid
   new addresses. Confirm public errors remain generic where appropriate and the
   current account email never changes at request time. Confirm mail is
   attempted only after the existing email-change mail budget authorizes/stages
   the request.
4. Open the valid email-change verification URL repeatedly with GET. Confirm GET
   never changes the durable account email. Complete any required recent
   reauthentication and use the tokenless CSRF-protected confirmation POST
   exactly once. Replay/stale/superseded/expired confirmation must fail. Confirm
   login moves from the old verified email to the new one according to service
   semantics and favourites remain attached to the same viewer id.
5. Hold Admin and viewer principals simultaneously. Repeat password and email
   changes and confirm `$_SESSION['user_id']`, Admin persistent login,
   protected-gallery authorization, gallery share grants, and Smart Gallery
   behavior are unchanged.
6. Open Delete account with GET and confirm no deletion occurs. After recent
   viewer reauthentication, submit without the explicit destructive confirmation
   and verify rejection. Then confirm deletion and verify viewer
   login/sessions/remember/reset/email-change authority and favourites are gone
   according to the existing lifecycle/cascade design, while the simultaneous
   Admin principal remains signed in and galleries/images/share links are
   untouched.
7. Inspect Account, reauthentication, password, email,
   verification/confirmation, and deletion responses. They must remain
   private/no-store; token/security pages must retain no-referrer/noindex
   behavior. Forms must contain only bounded lifecycle destinations, never
   arbitrary return URLs.
8. Disable viewer accounts and confirm every lifecycle route fails closed and
   account controls disappear with the viewer account UI. Break/withhold
   optional viewer lifecycle schema in a test environment and confirm unrelated
   anonymous public gallery browsing remains operational.
9. Confirm the Phase 1.2 lifecycle controller remains limited to lifecycle
   actions and does not implement collection CRUD/sharing, public profiles,
   comments, uploads, open signup, CAPTCHA, OIDC, TOTP, passkeys, or magic-link
   authentication.

The existing Phase 0.7 service/concurrency tests remain the source of truth for
atomic security-version, session/remember invalidation, email replay/race, and
account-deletion storage semantics. Run
`tests/viewer_phase07_mysql_concurrency_test.php` when `pdo_mysql` and the
configured MySQL/MariaDB DSN are actually available; otherwise report the exact
`SKIP` reason.

## Phase 2.0 Private Viewer Collections

Run the focused collection boundary regression:

```powershell
php tests/viewer_collections_phase20_test.php
```

It verifies reuse of the existing Phase 0 collection schema, strict
current-viewer ownership predicates, viewer CSRF and POST-only mutations,
bounded integer IDs, centralized plain-text title validation/escaping,
account/collection row locking around quotas, the dedicated collection-creation
rate limit, duplicate-safe image insertion, transactional reorder validation,
and reference-only delete/remove behavior. It also requires collection detail to
batch re-evaluate every stored image through the no-admin-bypass source
authorization path, checks dual Admin+viewer coexistence, confirms anonymous
public gallery HTML performs no collection lookup, audits imported PHP functions
against real definitions, and proves the Phase 2 collection service remains
independent from the dedicated Phase 3 sharing authority while public
profiles/uploads/optional auth remain absent.

Manual Phase 2.0 regression on an HTTPS test installation should cover:

1. Enable invite-only viewer accounts, sign in as Viewer A, create collections
   with ordinary Unicode titles and XSS-looking plain text, then verify titles
   render inertly. Empty, control-character, malformed-UTF-8, and
   over-120-character titles must be rejected.
2. Create Viewer B. Guess Viewer A collection ids from B and test GET detail
   plus rename/delete/add/remove/reorder POSTs. Every operation must fail
   generically without disclosing title, count, owner, timestamps, or item ids.
3. Add an authorized public image, repeat the add, and confirm one row/reference
   only. Confirm favourites are unchanged. Try a nonexistent/inaccessible image
   id and confirm no reference is inserted and no source metadata is returned.
4. Add a photo while its source gallery is public, then make that gallery
   private/password protected or expire/revoke the browser's existing source
   grant. Reload the collection and confirm the item disappears without
   title/path/thumbnail/EXIF leakage. Restore the normal source authorization
   and confirm the still-stored reference becomes visible again.
5. Repeat with a password-unlocked or valid gallery-share-granted source.
   Confirm only the canonical image id is stored and expiration/revocation of
   that independent source authority immediately affects collection rendering.
6. Hold Admin and viewer principals in one browser. Open an Admin-visible
   protected image that the viewer context cannot independently access. Confirm
   collection Add is absent/rejected and an already-stored item remains hidden.
   Viewer collection mutations and logout must not modify Admin
   session/authentication.
7. Fill a collection to `max_viewer_items_per_collection` and an account to
   `max_viewer_collections_per_account`; the next insert/create must fail
   without changing existing rows. Confirm the collection-creation rate bucket
   is enforced independently.
8. Reorder visible items repeatedly. Submit duplicate ids, an id from another
   collection, malformed ids, and an array above the item quota; each invalid
   request must leave the previous order unchanged. With temporarily
   inaccessible items present, confirm their hidden references keep stable
   ordinal slots while visible items reorder around them.
9. Remove an item and delete a collection. Confirm only collection references
   disappear; source images, galleries, Smart Galleries, favourites, gallery
   share links, and Admin authentication remain unchanged. Account
   password/email changes keep collection ownership, while viewer account
   deletion follows the existing FK lifecycle.
10. Inspect private collection list/detail/mutation responses for
    `private, no-store`. Disable viewer accounts and confirm collection
    UI/routes fail closed while ordinary anonymous galleries still render.
    Simulate unavailable collection schema and confirm unrelated anonymous
    browsing remains independent.
11. Inspect the complete route/UI surface and confirm there is no collection
    share/copy-link action, anonymous collection URL, public viewer profile,
    upload, comment, TOTP, OIDC, or passkey feature.

Optional real MySQL/MariaDB execution should exercise duplicate-add races,
collection/item quota races, reorder consistency, and FK cascade behavior when
`pdo_mysql`, `GALLERY_TEST_MYSQL_DSN`, `GALLERY_TEST_MYSQL_USER`, and
`GALLERY_TEST_MYSQL_PASSWORD` are available. If they are unavailable, report the
exact missing driver/configuration reason; do not report skipped live-DB
coverage as passed.

## Pre-Phase 3 Administrator Viewer Account Provisioning

Run the focused account-management regression:

```powershell
php tests/viewer_admin_account_management_test.php
```

It directly loads the new Admin provisioning service and the real viewer account
controller, verifies the migration and service-loader order, and protects the
direct-create/list/delete boundary. The test requires account-cap locking,
normal viewer password hashing, `must_change_password=1` on direct creation, no
Admin-principal reuse, no plaintext password persistence/emailing, show-once
Admin disclosure, viewer CSRF on the forced first-login POST, no-store behavior,
and viewer-only deletion scope. It also verifies `current_viewer()`, normal
session establishment, viewer content mutation, and remember-token issue/restore
all reject the temporary-password state; successful replacement must clear the
flag, increment the security version, revoke old viewer authority, reject
temporary-password reuse, and only then establish normal viewer authentication.

Manual regression on an HTTPS test installation should cover:

1. Enable the master viewer feature in **Admin > Features**, then open **Admin >
   Account > Viewer accounts** while the subordinate viewer frontend mode is
   disabled. Create a viewer with the temporary-password field blank. Confirm
   the account is created despite the disabled frontend mode, the generated
   password is displayed once after redirect, and no viewer login is possible
   until the subordinate viewer-account mode is enabled.
2. Repeat with an explicit policy-compliant temporary password. Confirm
   duplicate email, malformed email, weak password, unavailable schema, and
   installation-cap exhaustion fail without creating a second account.
3. Leave **Send notification** enabled and confirm mail contains the trusted
   login URL and first-login instruction but not the generated/supplied
   temporary password. Deliver the temporary password through a separate trusted
   channel. Refresh/navigate away from the Admin page and confirm the plaintext
   show-once value is gone.
4. Enable viewer accounts and sign in with the temporary password. Confirm login
   redirects to `/viewer/first-login`, `current_viewer()` is still absent, no
   viewer remember credential is issued/restored, and
   favourites/collections/account pages cannot be used as a normal signed-in
   viewer before replacement. A simultaneous Admin principal must remain logged
   in.
5. Submit a weak replacement, mismatched confirmation, and the same temporary
   password; each must fail while retaining only bounded first-login authority.
   Submit a new compliant password and confirm the flag clears, the security
   version advances, old viewer session/remember/reset/email-change authority is
   revoked, normal viewer login is established, and the temporary password can
   no longer authenticate.
6. On a direct-created account, use the normal forgotten-password flow instead
   of completing `/viewer/first-login`. Confirm the scanner-safe reset succeeds
   through its existing verification path, clears `must_change_password`, and
   the reset password signs in normally.
7. Delete a direct-created and an invitation-created viewer account from Admin.
   Confirm an explicit confirmation is required and only the target
   `viewer_accounts` identity plus viewer-owned dependent state is removed.
   Photographs, galleries, Smart Galleries, gallery share links, favourites
   belonging to other viewers, and Admin authentication/session state must
   remain unchanged.
8. Hold Admin and viewer principals simultaneously, then create/delete a
   different viewer. Confirm Admin `user_id`, current viewer ownership,
   protected-gallery authorization, and existing gallery share grants are
   unaffected.
9. Inspect the direct-provisioning surface and confirm it does not itself add
   public signup, a public user directory/profile, collection-share authority,
   uploads/comments, TOTP, OIDC, or passkeys.

## Phase 2.5 Administrator Viewer Account Security Controls

Run the focused security-control regression:

```powershell
php tests/viewer_admin_security_controls_test.php
```

The test directly executes the existing `viewer_account_suspend()`,
`viewer_account_restore()`, and `viewer_session_revoke_all()` helpers against a
deterministic PDO fixture, so the core suspension/restoration/logout-all
assertions are not source-only. It proves security-version rotation,
session/remember/reset revocation, dormant collection-share revocation on
account-state transition, restoration non-resurrection, `must_change_password`
preservation, first-login limited-state invalidation, Admin `user_id` survival,
matching viewer-namespace cleanup, other-viewer isolation,
favourites/collections preservation, feature-disable operation, and fail-closed
schema behavior. Static HTTP checks additionally require Admin auth, Admin CSRF,
POST-only action placement, strict positive account IDs without overflow,
SQL-free controller wiring, localized state-specific buttons, Admin audit
events, and no Phase 3 route/UI expansion.

Manual regression should cover:

1. With viewer accounts enabled, open **Admin > Account > Viewer accounts** and
   suspend an active viewer. Confirm the row becomes Suspended, the viewer loses
   authority on the next request, an old Remember me cookie cannot restore the
   session, and any simultaneous Admin login remains active.
2. Restore that viewer. Confirm the row returns to Active but every
   pre-suspension viewer session/remember/reset/share capability remains
   invalid. Sign in normally again and confirm favourites and private
   collections are still present.
3. Repeat suspend/restore for an administrator-created `must_change_password=1`
   account. Confirm the temporary password still enters only the existing forced
   first-login replacement flow after restoration and cannot obtain normal
   viewer authority before replacement.
4. On an active viewer, choose **Sign out everywhere**. Confirm all viewer
   devices require a fresh login, the account remains Active,
   favourites/collections/password/first-login flag are unchanged, and any
   simultaneous Admin login remains active.
5. Keep the master viewer feature enabled but disable the subordinate viewer
   frontend from the same Admin viewer page. Confirm Suspend, Restore, Sign out
   everywhere, and Delete remain available to the administrator while public
   viewer login remains disabled. Then disable the master feature in **Admin >
   Features** and confirm the Viewer accounts Admin entry itself disappears and
   its route is centrally guarded.
6. Simulate missing/unknown viewer lifecycle security schema. Confirm the
   security mutation fails with a normal operational message while Admin
   authentication and unrelated anonymous gallery browsing continue.
7. Inspect the Admin page and routes to confirm there is still no Disable
   action, viewer impersonation, collection Share/Copy link control, anonymous
   collection route, public viewer profile, upload, TOTP, OIDC, or passkey
   feature.

No Phase 2.5 migration is expected. Optional live MySQL/MariaDB qualification
should add races for suspend versus restore, suspend versus sign-out-all,
suspend versus delete, and restore versus delete when the configured external
harness is available; an unavailable driver/DSN must be reported as skipped
rather than passed.

The optional MySQL/MariaDB harness remains conditional on `pdo_mysql` plus the
configured `GALLERY_TEST_MYSQL_*` environment. A missing driver or DSN is a
`SKIP`, not a pass. The normal focused/static and complete PHP suites do not
require an external database.

## Phase 3.0 Unlisted Read-only Collection Sharing

Run the focused regression test with:

```bash
php tests/viewer_collection_sharing_phase30_test.php
```

The test verifies reuse of the dormant share table without plaintext storage,
the existing 32-byte opaque-token/SHA-256 primitives, strict 43-character token
syntax before lookup, fixed 30-day expiry, transactional one-active-share
replacement, owner/current-viewer and Viewer-CSRF POST boundaries,
un-rate-limited revoke, scanner-safe GET exchange, 303 token removal, isolated
and capped `viewer_collection_share_grants`, per-request durable grant
revalidation, live `viewer_source_images_resolve_authorized()` filtering,
explicit no-Admin-bypass behavior, no collection-share hooks in direct
media/gallery authorization, lifecycle semantics for
suspend/restore/sign-out-all/delete, master-feature default-OFF ownership,
independent share-schema failure, XSS/disclosure constraints, maintained
language parity, and runtime resolution of new PHP imports. It also executes
pure token/session-grant helper behavior without requiring an external PDO
driver.

Manual HTTPS qualification should additionally create Share A, open it in two
independent browsers/sessions, verify both exchange to token-free URLs, replace
with Share B and confirm both existing Share A clean sessions fail on their next
request, then revoke Share B and confirm its existing clean session fails
likewise. Repeat with a public image that is subsequently made private and with
a gallery that becomes password protected. The recipient must lose the item
until independently satisfying the existing source-gallery authorization. In a
browser that also holds an Admin principal, the shared page must still omit
content visible only through Admin bypass, while normal Admin gallery/media
routes retain their historical behavior. Verify renaming, adding, removing, and
reordering update the shared live view without regenerating the share.

With the global Viewer Accounts master feature OFF, both raw and clean Phase 3
routes must look like ordinary not-found requests and owner share controls are
unreachable. With the share table missing/unknown in a controlled schema-failure
test, sharing must fail closed while private collections and ordinary public
galleries continue to operate. Optional real MySQL/MariaDB race qualification
should cover replace/replace, replace/revoke, replace/suspend,
replace/delete-collection, replace/delete-account, and exchange/revoke. If
`pdo_mysql` or the `GALLERY_TEST_MYSQL_*` harness is unavailable, report that
qualification as skipped rather than passed.

## Phase 4.0 Open Registration Policy and Lifecycle Foundations

Run the focused policy regression with:

```bash
php tests/viewer_open_registration_policy_phase40_test.php
```

The Phase 4.0 test proves the backend registration policy recognizes only
`disabled`, `invite_only`, and `open`, with invalid values failing closed to
`disabled` and the global Viewer Accounts master switch still dominating every
subordinate mode. It directly exercises invitation-backed versus open-origin
classification from the existing nullable `viewer_invitation_id`, current-mode
authorization for both origins, `open -> invite_only` and `open -> disabled`
cancellation of only open-origin pending/email-verified rows, invitation
preservation, stale-authority cleanup before re-enabling `open`, and fail-safe
transition behavior when cleanup cannot complete. Static lifecycle contracts
additionally require current-mode authorization in verification validation,
explicit confirmation, and final activation before durable account creation;
serialized policy re-check during staging admission; no new schema origin
column; and no Viewer/Admin principal mixing. The historical temporary Phase 4.0
assertion that no generic route existed is superseded by Phase 4.1 only; all
lifecycle/security assertions remain.

## Phase 4.1 Public Verified-email Open Registration HTTP Flow

Run the focused regression test with:

```bash
php tests/viewer_open_registration_http_phase41_test.php
```

The Phase 4.1 test exercises the actual registration service with deterministic
staged-row fixtures and verifies: master OFF plus open is unavailable; disabled
and invite_only do not expose generic registration; open requires secure
transport plus viewer auth/registration storage; `/viewer/register` and
`viewer_register` are wired; generic POST passes a null invitation and persists
`viewer_invitation_id IS NULL`; the existing IP/subnet/identifier/global
registration buckets are consumed; an already-sent valid token is not rotated on
duplicate submission; `verification_send_count = 0` may retry; an expired sent
token may rotate; invite-backed policy remains valid in invite_only and open;
open-origin policy stops after a restrictive mode change; scanner-safe
verification and no-auto-login remain; the Admin selector is exactly
disabled/invite_only/open and uses the existing lifecycle-aware setting service;
Register discovery is open-only; all four language catalogs contain the new
strings; and no resend, Turnstile/CAPTCHA, public-profile, or Phase 5 route is
added.

Manual qualification should keep the global Viewer Accounts master OFF first and
confirm no viewer navigation or direct public registration surface is reachable.
Turn the master ON and test each subordinate mode: **Disabled** should keep the
viewer frontend unavailable; **Invite only** should retain login and Admin
invitation registration with no generic Register link; **Open registration**
should show Register on the viewer login page and anonymous public header,
accept only email plus Viewer CSRF, return the same generic notice for
accepted/suppressed requests, deliver neutral verification mail through the
configured transport, and continue through GET validation -> explicit
confirmation POST -> password selection -> durable activation -> viewer login.
In open mode, verify an Admin invitation still works. After creating an
open-origin staged request, switch to Invite only and confirm its old
verification link cannot continue, then switch back to Open and confirm the old
authority does not resurrect. Double-submit a freshly mailed request and confirm
the first emailed link remains valid and no second message is generated by the
duplicate path. Phase 4.1 itself intentionally introduced no explicit resend
UI/endpoint and no CAPTCHA/Turnstile; Phase 4.2 adds the resend path while
preserving every Phase 4.1 duplicate-submit protection.


## Phase 4.2 First-party Verification Resend and Recovery Hardening

Run the focused regression test with:

```bash
php tests/viewer_verification_resend_phase42_test.php
```

The Phase 4.2 test verifies `/viewer/resend` plus `viewer_resend_verification`
dispatch, the Viewer/pre-auth CSRF/input contract, and the availability matrix:
master OFF or registration `disabled` is unavailable, while `invite_only` and
`open` are route-capable when transport/auth/registration storage is healthy.
Per-request authority is tested independently: open-origin staging can resend
only under `open`; invitation-backed staging can resend in both `invite_only`
and `open`; restrictive mode changes block already-prepared open-origin
delivery; cancelled/stale state does not resurrect.

The test exercises the existing `viewer_resend_verification_identifier`
authorization and verifies delivery still references
`viewer_mail_authorize_send()` plus the existing verification mail bucket
family. It proves the Phase 4.1 primary token hash/expiry are unchanged by
resend preparation, a newly prepared child token is unusable before successful
handoff, successful handoff makes both A and B valid, and transport failure
leaves A valid while B cannot verify. Independent A-first and B-first
confirmation fixtures prove the first successful explicit confirmation
transitions the shared registration request and invalidates the sibling. A
historical primary-only Phase 4.1 request still validates and confirms after the
Phase 4.2 child-table migration.

Static HTTP/security assertions require one generic public response for
syntactically valid CSRF-valid submissions, no browser-supplied
registration/origin/invitation authority fields, scanner-safe verification GET,
no automatic Viewer/Admin identity establishment, no plaintext/hash disclosure,
bounded child-token storage/cascade cleanup, translation parity, and no
CAPTCHA/Turnstile/reCAPTCHA/hCaptcha, adaptive challenge, remote security API,
Composer/npm dependency, or new runtime service.

Manual qualification should confirm a freshly delivered verification link A
remains usable after requesting and receiving B, then repeat with B confirmed
first. Simulate mail failure for B and confirm A still verifies. Check resend
recovery links in relevant registration/verification UI only when the master
feature and registration mode make resend available. For a staged open-origin
request, change `open -> invite_only` and `open -> disabled` and confirm no
resend message is handed to transport; invitation-backed pending staging should
resend in `invite_only` and `open`. Let the whole staged request expire and
confirm resend does not revive it. Every syntactically valid resend submission
should return the same public notice regardless of
address/account/request/limiter/mail outcome.

## Phase 4.3 First-party Adaptive Anti-automation Gate

Run the focused regression test with:

```bash
php tests/viewer_anti_automation_phase43_test.php
```

The focused test verifies that `/viewer/register` and `/viewer/resend` receive
signed first-party form state and that authoritative action, nonce, issue time,
expiry, honeypot metadata, and challenge difficulty cannot be tampered with,
crossed between actions, crossed between PHP sessions, or replayed. It verifies
the 12-entry session cap and opportunistic expiry cleanup, server-measured form
age, randomized empty honeypot behavior, populated-honeypot suppression, clean
challenge-free requests, repeated/fast escalation, hard limiter suppression, and
existing `viewer_rate_limit_consume()` reuse through `viewer_automation_ip` and
`viewer_automation_subnet`. Existing registration, resend-identifier, and
verification-mail limiter families remain present and are not replaced.

Proof tests solve one real bounded SHA-256 challenge and reject
expired/tampered/replayed authority, invalid proof, challenge limiter denial,
and counters beyond the hard ceiling. Static JavaScript checks require the
solver to remain a local `public/assets/viewer-anti-automation.js` asset using
native `crypto.subtle.digest('SHA-256', ...)`, with no remote import, hashing
dependency, browser-fingerprint probes, or unbounded counter loop. The
no-JavaScript fallback is checked for Viewer-CSRF presentation,
signed/session-bound/short-lived/single-use challenge authority, minimum
server-measured challenge age, and existing local limiter use.

Controller-order assertions require Viewer CSRF and local syntax validation
before the Phase 4.3 authorization call and require hard suppression to branch
before `viewer_registration_request_begin()` /
`viewer_registration_verification_resend_prepare()` and therefore before
verification-mail authorization/transport. Challenge success still delegates to
the Phase 4.0 through 4.2 services. The focused regression protects generic
registration/resend results, Phase 4.2 primary token A preservation and
sibling-authority independence, current-mode revalidation, invitation-authority
independence, no Viewer/Admin principal creation, scanner-safe verification GET,
bounded event context, maintained translations, and the zero-third-party runtime
contract.

Manual browser qualification should test one ordinary registration and resend
request with JavaScript enabled and confirm no challenge on the initial clean
path. Submit immediately or repeat from the same client until escalation and
confirm the local panel solves via Web Crypto and only then continues to the
existing generic workflow. Disable JavaScript or Web Crypto and confirm the
explicit local fallback becomes usable only after its server-enforced delay.
Populate the randomized hidden field through developer tools and confirm the
public result remains generic while no registration/resend or mail work occurs.
Confirm no network request is made by the challenge page except normal same-site
form/asset requests and configured mail remains the only outbound transport.
Repeat open-origin mode changes and Phase 4.2 token-A/token-B verification
scenarios to confirm the anti-automation gate never changes registration origin,
verification authority, current-mode policy, or first-confirmed-token-wins
behavior.

## Phase 4.4 Viewer Registration Security Operations and Phase 4 Closure

Run the focused regression test with:

```bash
php tests/viewer_security_operations_phase44_test.php
```

The focused test verifies that security operations remain inside the existing
Admin Viewer-accounts surface and use the established
`require_admin()`/administrator identity boundary without adding a public or
Viewer metrics route. It verifies that no Phase 4.4 migration, metrics table,
event table, limiter table, telemetry coupling, Composer/npm dependency, remote
monitoring integration, CAPTCHA service, Redis/Memcached requirement, or new
persistent visitor identifier is introduced.

Capability tests cover Viewer Accounts master state, all three effective
registration modes, open-registration and resend availability, normalized Phase
4.3 anti-automation configuration, and `available` / `unavailable` / `unknown`
storage states. Capacity fixtures verify durable account count/cap and pending
registration count/cap, including aggregate open-origin versus invitation-backed
staging, without adding email to the operations metrics. Unavailable storage is
distinct from a real zero.

Event fixtures use fixed timestamps and prove rolling 24-hour and 7-day counts
include only the Phase 4 allowlist and exclude out-of-window/unrelated events.
The seven-calendar-day table groups accepted registration requests, verification
messages sent, verification resend messages sent, and the documented
anti-automation intervention definition
(`viewer.automation_challenge_required + viewer.automation_request_suppressed`)
by date. The implementation is checked for fixed aggregate SQL rather than an
individual-event browser or arbitrary date/report engine.

Limiter fixtures and generated-query assertions protect policy-owned bucket
selection and the current-pressure semantics. Active means `last_attempt_at`
remains in the configured policy window or `locked_until` remains in the future.
Locked means `locked_until > now`. Stale inactive rows and expired locks must
not inflate pressure. The registration and verification-mail global-day budgets
derive current usage only while `first_attempt_at` remains in the current policy
window. Rendering must not call `viewer_rate_limit_consume()`, reset/delete
limiter rows, or run maintenance.

Read-only/privacy assertions require the operations service to contain no
registration, verification, invitation, anti-automation-ticket, or telemetry
mutation path. Rendered operations HTML must not expose IP/IP hash,
user-agent/hash, limiter subject hash, request id, event context JSON,
verification authority, installation secret, or registration email dimensions.
Historical Phase 4.1 generic registration, Phase 4.2 generic
resend/token-A/sibling-authority, Phase 4.3 local anti-automation, current-mode
revalidation, invitation authority, scanner-safe verification, no-auto-login,
and Viewer/Admin principal-boundary regressions remain independently
authoritative and are run again in the full suite.

Manual qualification should open **Admin -> Viewer accounts** as an
administrator and confirm the new **Viewer security status** panel follows the
existing three-state registration selector. Verify status/capacity sections,
rolling 24-hour/7-day counts, the seven-day table, fixed limiter-family
pressure, and both global-day budget rows. Confirm no identity dimension is
shown in those new metrics. Disable or make one backing capability unavailable
in a test/staging environment and confirm the affected subsection reports
unavailable/unknown rather than zero while the rest of the Admin page remains
usable. Repeatedly reload the page and confirm limiter attempts, verification
authorities, staged registrations, and Phase 4.3 session challenge authority do
not change because of observation.

Phase 4 is considered complete when this focused regression plus the historical
Viewer, telemetry, translation, migration, packaging, complete PHP, and Node
suites pass.

## Explicit caller contexts and temporary-file ownership

The `authoring`, `quick`, `source-contracts`, `full` and `release` profiles run
`source-documentation-changed` and `source-policy-changed` through read-only Git.
The first enforces changed declaration contracts. The second checks documented
uppercase definitions, recognized
operational numeric assignments and direct timer literals in runtime PHP/JS.
Missing history or failed parsing blocks the relevant gate. The policy artifact
records unparsed formats, embedded scripts and configuration-map entries for
semantic review. JavaScript lint uses explicit module syntax checking because
Node 22 can accept malformed `.js` modules during format inference. The lint
allows ordinary `.js` scripts to pass in explicit script mode.

### Whole-tree source contracts

The required shared source owner for integration and release runs
`source-contract-inventory` on the exact candidate. The central audit runs each
analyzer once, retains `source-documentation.json` and `source-policy.json`,
and records the zero-policy evaluation in `source-debt-ratchet.json`. Quick
retains the focused policy regression and strict changed-source checks.

The two reports must cover the same complete, nonempty inventory. Every
reliable finding fails the gate, including findings in unchanged files and in
new reliable categories. Each failed category reports its exact paths, lines,
symbols and rules. Ownership scope, extension, declaration kind and rule family
organize evidence. The parameter name remains available in the detailed rule.

`scripts/source_contract_debt_baseline.json` pins the reviewed classifier, Git
provenance and original measurements. Historical counts serve as evidence.
Every reliable cap must be integer zero. Unknown rules, inconsistent reports,
coverage errors and altered policy evidence block verification. The compatibility
command `php scripts/generate_source_debt_baseline.php --check` performs a
read-only audit. It rejects initialization and refresh options.

| Mechanism | Owner and verification |
| --- | --- |
| Reliable source findings | The documentation and policy analyzers check native attribution, supported declarations and types, and identifiable policy sites. `debt_ratchet.php` requires complete, matching evidence and fails every reliable finding at its path, line and symbol. The debt-ratchet fixture covers positive caps, count offsets, unknown categories and damaged or incomplete reports. |
| Changed-source checks | The central audit runs immutable-base declaration, header and runtime-policy checks where its profile registers them. The scoped CLI selections and unchanged-declaration matching support diagnosis and early feedback. The required shared FULL owner still checks unchanged files. The changed-source fixture exercises both paths. |
| Discovery and provenance | `source_contracts/inventory.php` owns the native-format inventory, pruned private, generated and vendored trees, installation-local overrides and exact upstream SVG provenance. Other formats are counted by extension. The inventory fixture verifies these boundaries and first-party admission. Keep first-party source in the admitted tree. |
| Declaration semantics and false positives | The scanners allow genuine language forms such as anonymous callbacks without declaration docstrings and lexically unused opaque PHP inputs with documented rationale. Native typing, class documentation and other required fields still apply. The inventory, changed-source and PHP declaration fixtures pair legitimate cases with nearby violations. |
| Parser limits | Whole-tree declaration parsing covers PHP, JavaScript, Python and inline HTML scripts. Bash, PowerShell and batch declaration checks have a narrower changed-source scope. CSS, SQL, YAML, SVG, TeX and Apache configuration receive native attribution coverage. Policy scanning has separate PHP/JS, CSS and native-script coverage. Review unsupported semantics and disclosed gaps at the owner. Missing required parser, history or report evidence blocks qualification. |
| Independent contracts | The MVC checker enforces strict ownership at zero. Its wider PHP runtime inventory records reviewed adapter boundaries and advisory signals. The Python import-policy owner rejects forbidden imports across the admitted Python tree. Runtime and resource tests own functional limits and performance budgets, including the registered request-memory ceilings. |

The existing analyzers retain three advisory families. Review each new site in
its owning source and record its disposition with the implementation evidence.

- `constant.duplicate_name_review` needs scope and consumer verification. Check
  whether definitions can load together and whether they define the same policy.
  Scoped fixture mirrors and tested byte-identical compatibility assets can
  legitimately produce lexical matches.
- `policy.script_assignment_review` needs the actual binding, caller, units and
  purpose. Explain genuine operational policy at its owner. Computed counters,
  format values, ABI constants and fixture vectors require their own context.
- `policy.css_duration_review` needs cascade and component review. Use a shared
  owner when the same transition policy serves multiple consumers, and verify
  loading order and reduced-motion behavior before removing a duplicate.

Fix each confirmed violation in the source. When a demonstrated false positive
can be resolved mechanically, update the existing analyzer with both a valid
example and a failing regression. Preserve the documented language and parser
limits for rules that still need judgment.

Keep authored-source readability suggestions advisory (#237). Required
source contracts enforce objective rules (#467). Public response suites check
the emitted security, structure and behavior contracts (#522).
[Readability guide](docs/CODE_READABILITY.md) ·
[Generated HTML qualification](#html-section-comments-and-seo-qualification-522-p2-e-through-p2-g).

Both changed gates honor `--base=REF` or `PHP_GALLERY_SOURCE_BASE`, defaulting
to
`HEAD` for local compatibility. Use the event-appropriate immutable comparison
base for CI or multi-commit reviews. Missing or unreadable history remains
blocked. Review parameter and return shapes, side effects, ownership, security,
lifecycle and compatibility invariants alongside mechanical checks.
Preserve useful documentation when moving code; do not mass-generate comments.

### Documentation and declaration types across PHP, JavaScript and Python

Authoring, the hosted source owner, full and release audits scan the complete
admitted source tree through `source-contract-inventory`. Their changed-source
task and `quick` strictly check
added or materially changed
named functions, methods, and classes (including interfaces, traits, and enums)
through `source-documentation-changed`. Documentation-only regressions in those
declarations also fail. Anonymous functions, closures, arrow functions, and
callbacks
have no docstring contract, including callbacks assigned to variables or object
members. Variables, constants, and class properties also need no declaration
docstring. Named functions or classes nested inside callbacks remain checked.
File headers, native typing, operational-policy comments, and parser coverage
are separate contracts. The complete inventory permanently requires zero
reliable findings, including in unchanged source. Historic measurements serve
as provenance. Keep descriptions grounded in the declaration and its consumers.

The changed-source gate also recognizes ordinary brace-bodied Bash and
PowerShell
functions through a conservative, non-executing lexer. Added or changed
functions
need meaningful preceding hash comments or PowerShell comment-based help;
removed
comments fail even when the function body is unchanged. Quoted values, block
comments and literal here-documents do not create declarations. Unsupported
function
forms, dynamic `eval`/`Invoke-Expression`, unterminated literals and unbalanced
function boundaries remain `BLOCKED`. Native-script argument/result typing and
execution semantics remain manual. The batch lexer fingerprints the entrypoint
and standalone labels in files with commands or labels. Its fixture verifies
that new batch programs count their entrypoint as added, that `call :name`
labels require documentation, and that unsupported control targets block the
comparison. Empty or comment-only sources yield no declaration snapshot.
The whole-tree inventory retains its separate native header checks.

For named functions and methods, the shared contract is a meaningful summary,
one typed and described `@param` for
each explicit parameter, and one typed `@return`/`@returns`. Missing, extra or
duplicate
parameter names, missing types/descriptions, duplicate returns and definite type
disagreements are findings. Non-void returns require a description; `void`,
`never`
and Python `None` may omit it. PHP arrays and JavaScript objects/arrays must
describe
their members through shapes, generics or an explicit existing opaque contract.
Nested JSDoc field entries must refer to a real signature parameter. Class-like
declarations require a meaningful summary. Put documentation above its
declaration;
do not insert docblocks inside argument lists or extract named helpers solely
for
documentation coverage.

Use native syntax with the same contract:

```php
/**
 * Preserve the supplied selected record count.
 * @param int $count Selected record count.
 * @return int Preserved selected record count.
 */
function preserve_count(int $count): int { return $count; }
```

```javascript
/**
 * Preserve the supplied selected record count.
 * @param {number} count Selected record count.
 * @returns {number} Preserved selected record count.
 */
function preserveCount(count) { return count; }
```

```python
def preserve_count(count: int) -> int:
    """Preserve the supplied selected record count.

    @param int count Selected record count.
    @return int Preserved selected record count.
    """
    return count
```

Python also accepts typed Google-style sections (`Args: count (int): ...` and
`Returns: int: ...`, on their usual indented lines). Braced tag types support
spaces
inside Python generic/union expressions. A bare prose docstring or an untyped
Google
argument does not satisfy the parameter/type contract.
For generators, `Yields:` describes individual items and does not replace the
returned iterator's typed `Returns:`/`@return` contract.

PHP signatures require native parameter and return declarations. Constructor and
destructor return declarations are exempt because PHP forbids that syntax.
Python
requires parameter and return annotations, including `-> None`, without
importing
the scanned source or evaluating annotations. Python AST coverage includes
classes,
nested/async functions, positional-only and keyword-only arguments, `*args`,
`**kwargs`,
classmethods and staticmethods. Bound receivers are implicit; staticmethod
arguments
are explicit. Python lambdas are excluded because Python supplies no native
docstring
or annotation syntax for them. JavaScript has no native parameter type syntax,
so
its declaration type contract uses standard braced JSDoc types instead.

This gate checks declarations and documentation agreement; it does not prove
runtime
type correctness or documentation truthfulness. PHP primitive conflicts and
known
Python builtin/generic conflicts are detected conservatively. Aliases, imported
classes, subtyping and complex JavaScript syntax still require review. Missing
Python,
invalid Python source, unreadable Git history or unsupported changed source
formats
block coverage instead of passing silently. Discovery exclusions continue to
protect
installation configuration, runtime/generated data, vendor and agent state.
Current PHP syntax must parse successfully. Historical PHP is compared
lexically,
so fixing old syntax unsupported by the current PHP version does not block its
repair.

Complete value-free findings are in the audit's `source-documentation.json` and
`source-documentation-changed.json` artifacts. Hosted feature BASIC pins the
merge-base with `origin/main`, and protected integration binds FULL to the
observed develop parent of the prepared candidate. Release bootstrap pins the
previous stable release base. The relevant hosted owner uploads its reports
with the compact summary. An unavailable required base blocks coverage.

For diagnosis or an explicit whole-tree migration check:

```bash
php scripts/check_source_documentation.php --strict --json
php scripts/check_source_documentation.php --changed --base=HEAD^ --json
```

Normal agent verification remains the central audit. Its PHP regression
automatically
discovers `tests/source_type_documentation_test.php`, which exercises valid and
invalid
contracts, signatures, safe Python parsing, source non-execution,
documentation-only
regressions and CI parent-ref enforcement.

The `python-import-policy` suite runs in quick/full/release and in the required
shared source contracts job. It uses the Python AST for every admitted `.py`
and `.pyw` source, including unchanged files. The absolute
`python.future_annotations` rule covers aliases, combined imports and multiline
syntax without a debt exemption. Comments, docstrings and strings are inert.
Module-level conditional imports, `concurrent.futures` and other future
features follow the usual scope rules.

`python.function_local_import` covers both import statements under synchronous
functions, asynchronous functions, methods and their nested blocks. Every
occurrence fails the gate, including in unchanged files. Both rules emit
safe file and line locations in `python-import-policy.json` and ignore Git
history. Invalid source or unavailable Python blocks coverage. The central
PHP regression `tests/python_import_policy_test.php` exercises the actual
scanner without Git metadata. Python is a developer/CI audit dependency.

The central audit discovers `viewer_anti_automation_context_test.php` and its
isolated support fixture. They execute actual registration/resend controllers
and
ticket services with controlled identity, limiter, signing and mail seams:
cross-owner refusal, one-use consumption, exclusive expiry, retention, no-op
storage, challenge replacement and exception-safe publication. This does not
establish real HTTP session-handler concurrency or mail delivery.

`mobile_webdav_body_test.php` covers the actual controller/service staging path
with disposable files, stream faults and fake persistence. Late missing/unknown
schema retains staged bytes; ordinary failures clean up only the owned file.
`gallery_migration_temporary_files_test.php` checks request-owned transfer
release
and ZIP contents, requiring ZIP support. Neither test uses live gallery storage.

`gallery_report_policy_test.php` exercises integer query bounds and stable
output
ranking; the registered Node counterpart checks server-owned batch defaults and
browser retries. Run these through the central audit, not a separate test loop.

## Clipboard image uploads

Local upload UI acceptance covers the single Media management main tab, photo
preloading alongside usable media tools, legacy Images links, a single mixed
photo/PDF/audio picker, collapsed PDF conversion and plain help dismissal with
Escape/outside click. Check desktop and narrow layouts plus the top disk Save's
native gallery-settings form association. Uploads and photo ordering continue
saving through their existing owners; an unchanged browser URL and open drawer
must survive completion. This manual acceptance does not replace hosted FULL.

The central quick/full audit includes `admin_upload_clipboard_test.mjs` for
MIME/picker-policy filtering, optional-format capability hints, original names
and bytes, distinct generated screenshot names, multi-image extraction,
file-only exposure and non-image/null/empty inputs.
`admin_upload_queue_test.mjs` covers per-occurrence IDs, duplicate source
objects, input reconciliation, removal, reordering, clear and per-form
isolation. The full audit browser suite includes
`admin_upload_clipboard_browser_test.mjs`, using the confined
`admin_upload_clipboard.html` fixture. Real browser FileLists, cancelable paste
events and production upload handlers verify additive picker selection, native
multipart/required validation, focus routing, text-editor exclusion, dynamic
panel replacement, busy/disabled/hidden controls, unavailable FileList
assignment, target/CSRF preservation, canonical classic completion and
upload-limit failures. The disposable browser fixture also checks right-drawer
thumbnail counts, mixed picker/paste/drop selection, safe client-side warning
display, native FormData parity, removal and ordering, active-upload selection
safety, explicit discard handling, canonical success clear and failure retry
retention. These synthetic events do not prove OS clipboard delivery.

`admin_upload_thumbnail_test.mjs` is registered with the central Node suite. It
checks bounded PNG/JPEG/WebP headers, animation/unknown-format refusal,
dimensions/pixel/source/header ceilings, original-byte preservation, serialized
decode, queued and active cancellation, bitmap/canvas disposal, decoder failure,
unavailable bitmap support and the waiting-job cap. Its mocked codec proves
scheduler/resource contracts, not real browser codec compatibility.

The clipboard Chromium fixture also uses actual canvas-encoded sources and
production preview CSS at a 320-pixel drawer width. It instruments miniature URL
count and real decode concurrency for a 100-item selection, observes append
duration without a timing-dependent pass threshold, checks native reset,
pagehide/pageshow lifecycle, detachment during pending work, Escape/focus
recovery and unresolved classic retry protection. `admin_operation_keys.html`
adds repeated clipboard paste and explicit queue reordering to the existing real
Worker/ZIP pipeline; lost acknowledgments preserve the exact ZIP/session/batch
identity and do not duplicate previously committed images. Verify server
authorization in the target environment.

Measured URL/decode maxima are resource-accounting evidence, not a
browser-process memory measurement. Whole-process RSS, OS clipboard
permissions/delivery, actual bfcache restoration and Firefox/Safari device
behavior remain separate manual evidence. Do not mark those cells passed from
headless synthetic events.

The clipboard fixture also verifies that disabled inputs and disabled fieldsets
reject drops, repeated filenames remain distinct and their warnings disappear
after removal, and healthy sources coexist with empty, oversized-geometry,
unreadable, optional-codec and ZIP selections. It checks server-byte hints,
prepared/classic warning changes and filename escaping without dropping original
Files. The operation-key fixture exercises the same local drawer queue after
reordering, a committed second classic chunk with a lost reply, blocked
reset/removal, exact keyed replay and canonical success cleanup; its ledger is
synthetic, so this does not prove server-side deduplication on a live
installation.

Record browser/OS versions and actual results for the manual matrix below;
unexecuted cells remain pending. Use a disposable migrated installation and an
authenticated administrator. Repeat each case with browser preparation checked
and unchecked, on the direct upload page (existing and new gallery) and in the
existing-gallery/create-and-upload side panel.

| Platform | Browsers to check | Paste shortcut | Clipboard sources |
| --- | --- | --- | --- |
| Windows | Current Chrome, Edge, Firefox | Ctrl+V | Snipping Tool screenshot; copied raster image |
| Linux | Current Chromium/Chrome, Firefox | Ctrl+V | Desktop screenshot copied to clipboard; copied raster image |
| macOS | Current Safari, Chrome, Firefox | Cmd+V | Control+Shift+Cmd+4 screenshot; Preview/browser copied raster image |

1. Focus the upload area, paste a screenshot, and confirm it appears in the
   ordinary file selection. Select/drop an image first and paste twice; all
   images must remain selected. Test a named image and multiple supported image
   items where the OS/browser exposes them. Confirm retained names or distinct
   `clipboard-...` names with the correct extension.
2. On the direct page, focus each upload form and then its surrounding page;
   confirm only the intended form receives images. With a panel open, confirm
   its uploader receives them and the background page does not. Close/reopen or
   refresh the panel fragment and repeat paste.
3. Paste ordinary text, HTML, a URL, PDF and SVG. None may become an upload. In
   title/description/contenteditable fields, ordinary paste must keep editing
   text. Browsers that expose no image clipboard data must still allow
   chooser/drop uploads.
4. Submit to the selected gallery and confirm existing metadata/thumbnail
   processing, progress and final contents. During upload, paste again and
   confirm the captured selection stays unchanged. Force an ordinary
   upload-size/invalid-image failure and confirm existing error handling. For
   side-panel submission, the URL must remain unchanged, the panel stay open,
   and refreshed controls still accept paste.
5. With JavaScript disabled, confirm ordinary file selection and POST still
   work. Do not record unsupported multi-item OS clipboard exposure as a passed
   multi-image test; distinguish supported, unavailable and pending evidence.

For issue #118 Milestone 1, repeat the right-drawer scenario with one screenshot
pasted, a second pasted later, a third selected with the native chooser, and a
fourth dropped into the upload zone. Check that all four thumbnails appear
without a request or page refresh, and that FileList count/order match the queue
after moving and removing a middle item. Use the same workflow with browser
preparation enabled and disabled; verify the exact target gallery and the
canonical no-reload completion. Reopen a different gallery before submission and
confirm an explicit discard choice prevents accidental context carry-over. Fail
a request after it may have reached the server and confirm retry retains the
original files and operation identity; only a successful canonical
acknowledgement clears them.

For performance and accessibility, inspect 1, 10 and at least 100 queued images:
the grid must not overflow a narrow drawer, local images should remain usable
without loading all originals at once, and removed/evicted Blob URLs must be
revoked. Test keyboard Tab, focus restoration after Move/Remove, Clear, Escape,
and the discard confirmation. Include zero-byte, unsupported SVG, large-image,
ZIP with the browser checkbox off, and HEIC/DNG-without-browser-decoder
selections. Warnings are advisory and must never misrepresent a selected
original as already uploaded. Repeat on current Safari/Firefox/Chrome where
available; native mobile file picker/share-sheet fallback is the acceptance path
when mobile clipboard image pasting is unavailable.

## Browser upload oversized-single-image batching

For browser-assisted gallery uploads, treat the configured ZIP batch size (24 MB
by default) as a soft packing target. A prepared image package is atomic because
it contains the original plus all browser-generated thumbnail variants. If one
package alone exceeds the target, it must be emitted as a one-image ZIP batch
instead of failing. The client and server must still reject a prepared ZIP that
exceeds the detected effective PHP upload limit. Multi-image batches must
continue splitting at the configured target and maximum-images-per-batch
setting. Run `php scripts/check_admin_mutation_contracts.php`, PHP/JavaScript
syntax checks, and verify `app/core-manifest.json` after changes to this path.

## Browser large-original upload lifecycle

The full PHP suite discovers `browser_upload_large_file_service_test.php`. Its
generated 29,674,700-byte PDF crosses the former source limit and checks the
stored SHA-256, canonical receipt and storage accounting. Its short cases
exercise fragment and assembled digest failures, reservation refusal and
cancellation. The registered Chromium fixture `large_file_upload_browser_test.mjs`
uses a reduced request budget to exercise bounded retries on desktop and narrow
screens. The existing PDF workflow fixture covers selection at the exact
budget, one byte over it, and retry after HTTP 413.

The browser large-file owner must cover ordinary-versus-fragment transport
boundaries using the server-provided safe payload budget, including the 16 MiB
fragment ceiling and configured ZIP target. Exercise PDF and image logical
limits, mixed queues, exact source/destination SHA-256, independent fragment
retry and identical replay, conflicting replay refusal, missing-fragment
finalization refusal, lost finalization response, authorization changes,
expiration, cancellation, concurrent finalization and storage admission. Verify
that every request stays within the effective payload budget, PDF registration
occurs exactly once, and no fragment is exposed as gallery media. Preserve
existing complete-image ZIP, music, conversion, WinApp and SimBrief 25 MiB
coverage. Record browser reload/reselection recovery only when that behavior is
implemented and exercised; server session capability alone does not establish
it.

## Cooperative galleries foundations

The central audit discovers `cooperative_galleries_foundations_test.php` and
`cooperative_galleries_storage_test.php`. They cover unanimous A+B+C approval,
missing friendship edges, exact consent hashes, stale revisions,
generation-bound
trust, source-policy refusal and isolated credential persistence. Storage tests
use
in-memory SQLite and OpenSSL, with no production configuration or live
migration.
The audit registry reports missing extensions as BLOCKED. This coverage does not
claim real MySQL concurrency, networking or browser workflows.

`cooperative_pairing_workflow_test.php` adds two isolated SQLite installations
running
real domain services plus real Admin controller calls with fixture
authentication. It
covers reverse proof, no-consent imports, secret-free projections, lost replies,
retry
backoff, expiry, narrow schema revocation, simultaneous disconnects and fresh
pairing
without resetting credential generations. `outbound_http_transport_test.php`
supplies
controlled DNS/cURL responses to verify pinning, TLS options, no redirect/proxy
forwarding,
response bounds and safe errors without external networking. Their required
extensions
are explicit in the central audit registry. Real MySQL row-lock concurrency and
two
public HTTPS deployments remain deployment qualification; production deployment
interactions remain separate from isolated browser fixtures.

The cooperative workflow test now also exercises real UI fragments, secret
isolation,
HTML escaping and the ordinary POST fallback.
`admin_cooperative_galleries_browser_test.mjs`
is registered in the central browser suite and reuses the confined drawer
fixture runner.
It checks every friendship action, dynamic rerender, duplicate setup/submission,
preserved
URL/open drawer/input, refresh without lost request identity, and late-response
suppression
after close/reopen. It uses production browser modules and synthetic local
responses;
no live gallery credentials or remote installations participate.

`cooperative_album_sources_test.php` runs source selection, canonical public
export
policy, identity preparation and the read-only Admin endpoint on isolated
SQLite.
It checks inherited password/visibility/NSFW restrictions without session
bypasses,
changed or deleted source albums, invalid ancestry, scope normalization,
pagination,
safe projection, complete schema preflight and disabled/anonymous/method
refusal.
This is preparation coverage, not group approval or media-export qualification.

`cooperative_proposals_exchange_test.php` exercises initial proposal delivery
and
independently owned decisions on separate A/B/C SQLite nodes plus an unrelated
peer.
It covers missing direct friendship, immutable replay, lost acknowledgements,
forged
claims, source and credential changes, terminal decline, concurrent response
suppression,
explicitly unsupported expansion, expiry and Admin/CSRF/OFF/schema boundaries.
It asserts
that all observations still leave sharing inactive. Networking is substituted in
process;
live HTTPS deployments and MySQL concurrency require separate qualification.

`cooperative_activation_test.php` shares the independent-node fixture with the
proposal
suite. It covers fresh nonce-bound verification, missing proofs/edges, failed
retries,
partial activation, exact local metadata authority, expiry/renewal,
lost-finalization
retry, local and observed remote withdrawal, concurrent decisions, changed
friendship
generations, and feature/schema refusal. It also distinguishes initial proposal
expiry
from renewal of already active consent. No sleeps or live remote installations
are used.

`cooperative_maintenance_test.php` covers automatic single-step verification,
the
active-only scheduler pass, fresh-lease no-op behavior, renewal near expiry,
interrupted
round recovery, negative-consent backoff, expired evidence replacement and
concurrent
withdrawal. The production Admin controller retains its canonical mutation
response and
capability OFF refuses before storage. Additional cases cover concurrent
transport
polling, dropped replies, crash ownership expiry, durable retry cooldown and
stale
responses after a newer owner or concurrent decline. Run the central audit; no
live cron or peer server
is needed for these isolated regressions.

The cooperative proposal review contracts cover no-write/no-network reads
(including
empty installations), escaped local titles, visible participants and
permissions, exact
digest/revision forms, UI-specific canonical completion, stale submissions and
HTML
fallback. The registered Chromium fixture covers approve, decline, deliver,
refresh and
advance actions with dynamic form replacement, preserved drawer/URL, error
recovery and
late-response suppression. Both are run through the central audit.

The composition regression verifies that album locator codes never grant
consent, require
current direct friendships, reject unknown scopes/duplicate participants and
retain the
same immutable proposal on a repeated request ID. Browser coverage additionally
checks
reference and composition actions, retained codes/selection across picker
pagination,
preservation of a separate draft and reset only after successful creation.

The cooperative metadata regression uses only synthetic in-memory SQLite
installations.
It verifies exact exported fields, no raw row/credential leakage, current
public-source
restrictions, exact membership/revision binding, lease expiry, directed
credentials,
Unicode title bounds, unknown schema, revocation and no-write behavior.
Controller tests
cover method refusal, ignored query/form/cookie credentials and content type; no
external
server or production data is used. Run through the central audit.

The public cooperative workflow is covered by cooperative_content_test.php and
cooperative_completion_test.php, automatically discovered by the central audit.
Independent SQLite installations exercise A+B to A+B+C with missing A-C
friendship,
fresh unanimous decisions, fixed one-day email expiry, captured mail/cooldown,
direct withdrawal invalidation, photo pagination, hidden/NSFW/password
rejection,
unknown schema and stale media tickets. No production data or mail transport is
used.

`cooperative_content_admission_test.php` covers group-wide remote catalog
admission,
success spacing, failed/crashed retry bounds, concurrent readers, replacement
ownership
and concurrent withdrawal. `cooperative_derivative_bytes_test.php` checks real
JPEG/WebP
containers, EXIF/XMP/ICC/comment removal, progressive scans, malformed/oversized
inputs,
animation refusal and trailing bytes. `thumbnail_source_identity_test.php` uses
actual
path helpers to check extension/path collisions, legacy compatibility, cleanup
ownership,
metadata freshness and both permanent thumbnail renderers.
`thumbnail_identity_lookup_budget_test.php` exercises the real model against
10,000
unrelated rows, bounded candidate sets, restricted collisions, literal wildcard
filenames and Unicode case variants. `picture_manager_copy_test.php` verifies
that
copies preserve derivative bytes and select new names without image generation.
These regressions also cover shared legacy cache invalidation before
deletion/rename
and bounded refusal of changed, removed or oversized cooperative media files.

The full audit includes cooperative_gallery_browser_test.mjs for automatic
renewal,
attribution, isolated failure, pagination and explicit retry in Chromium. The
proposal panel fixture checks photo scope retention, email/expansion forms and
finite
automatic continuation across dynamic replacements. Both canonical thumbnail
renderer suites remain in the central audit; the new cooperative grid does not
change their rendering or lightbox contracts.

Deployment qualification still needs separate HTTPS installations, verified
migrations, generated derivatives and configured email delivery. These fixtures
do
not claim SMTP inbox delivery or cross-server MySQL/HTTPS coverage. Use the
central
audit rather than replacing it with focused-test loops.

### Headless installer dependency checks

The negative installed-dependency cases in
`winapp/tests/test_build_installer.py` use an import-only Tkinter stub. They
must verify unsupported/missing package refusal without requiring Tcl/Tk, a
display server or actual build packages on the audit host. Real installer builds
retain their GUI/runtime dependency preflight. These cases are registered
through the central WinApp regression suite; local results do not attest a
hosted GitHub Actions run.

### Responsive Admin navigation coverage

`admin_navigation_browser_test.mjs` is registered in the central `browser-map`
suite. Its PHP fixture renders the real sidebar and the complete stylesheet list
from `shared_layout_admin_stylesheet_files()`. Disposable Chromium scenarios
cover expanded defaults, the icon rail and released content width, preference
reload, denied storage, delegated replacement-sidebars, desktop/mobile state
separation, preserved groups, 44px targets and current-page markers. The narrow
panel must overlay content without moving it or overflowing the viewport.
Expanded desktop and icon-rail journeys scroll the document to the final link,
asserting its visible geometry and that the sidebar has neither internal
overflow
nor a separate scroll position.
Escape, outside click, focus leaving navigation and hash-link activation verify
dismissal and focus restoration. `legacy_upload_navigation_test.php` preserves
capability filtering, Theme/Widgets selection and the scriptless grouped markup.

Manual acceptance uses the authenticated installation on wide and narrow
screens: inspect the production cascade, toggle/reload, visit another Admin
route, scroll every mobile group, rotate the viewport and tab through the menu.
Check a previously used browser, two tabs, two installations on one origin,
blocked storage, JavaScript disabled, dark Theme tokens, forced colors and a
screen reader on a physical touch device. Isolated browser evidence does not
establish these live/device outcomes. Feature BASIC checks syntax and
declaration
docs only; the browser scenarios run with hosted FULL at integration.

### Compact Admin workspace coverage

The dashboard browser fixture also covers schedule autosave with coupled
checkbox/time/numeric fields, pending-form serialization, native validation,
canonical summary reconciliation and uncertain-result reload locking. All
writes use synthetic responses. BASIC does not execute this browser fixture;
the hosted FULL browser owner supplies its qualification. Live Media and cache
review covers available-width columns, expanded details and contextual help;
real-device and forced-color review remain separate manual coverage.

The central audit registers `tests/admin_settings_workspace_browser_test.mjs`
and `tests/admin_dashboard_workspace_browser_test.mjs` with isolated fixtures.
These cover lazy sections, save/revert, failure/retry and panel persistence. PHP
contracts cover Settings normalization/controller envelopes, deferred dashboard
fragment validation/session release and indexed Overview totals. Live
authenticated installation testing remains separate from these fixtures. The
dashboard fixture also checks structured help/timing, initial manual counters
outside details, held-request CSS busy state and refusal recovery, accessible
icon alignment, 2 px eligible/recorded owner shares including zero/unknown
pools, and Maintenance query, keyboard and history persistence. Live reload with
open details verifies anchor alignment separately.

`admin_settings_entry_runtime_test.php` executes the real owner resolver for
literal registry entries and constructs the real PDF DPI entry, including its
current/default resolvers. It converts PHP diagnostics into exceptions and
verifies every accepted DPI plus rejected values before persistence. The
lightweight test belongs to automatic FULL discovery; the bounded quick registry
remains unchanged. Source-string contracts, controller doubles and static
browser HTML do not execute the real registry; PHP syntax validation does not
detect undefined runtime variables. BASIC deliberately remains
syntax/documentation-only, so passing BASIC does not prove this regression test
ran. This focused runtime test does not replace full authenticated Settings-page
qualification.

`frontend_operational_policy_test.mjs` imports
`browser_module_link_scenarios.mjs` to link the production `gallery.js` static
import graph with real ES modules, without stripping imports or evaluating UI
code. This uses the inherited Node registry without changing BASIC authority
inputs. Missing named exports fail before any browser journey. It also requires
the PDF module to use the uploader's scoped Admin helper cache URL and keeps
static/on-demand PDF versions identical. Fresh CI assets cannot reproduce every
existing browser cache; verify Settings search in an already-used browser after
deployment. A stale PDF dependency can prevent the entire entry graph from
initializing, including unrelated Settings search handlers.

The production-markup Theme Layout browser fixture starts at
`#admin-gallery-count-badge` and verifies that both Layout and Cards & badges
open, the counter mode control is visible, and the precise hash is preserved.
Admin tab navigation resolves control anchors through their containing primary
panel and reveals nested panels; it retains direct-tab and unknown-hash
behavior.

The real sidebar rendering in `legacy_upload_navigation_test.php` checks that
ordinary Theme and the controller-prepared Widgets surface each select exactly
one matching link. Both share the `admin_theme` route, so route identity alone
is insufficient; the view consumes prepared surface state without reading
request globals.


## Administration and orientation live acceptance

The release profile registers
tree/features/password/creation/public-home/upload/Trash and Theme
Appearance/Custom CSS/Language/Layout/Media browser fixtures. PHP covers subtree
aggregation, plan snapshots/stale refusal, own-password/token retention,
confirmed-empty onboarding, coupled upload settings, mobile one-time credential
retention, CSS rollback, orientation replay and update/navdata budgets.

Theme advanced appearance and manual overrides use the same hosted central
browser/source qualification. The Appearance fixture awaits rendering frames
before asserting the production invalid-field focus, preserving its strict
focus and blocked-submit checks without a timer/frame race.
`theme_advanced_appearance_test.php` covers
unchanged upgrade defaults, corrupt-value fallback, bounds, batch normalization,
scoped header CSS and independent reset. `custom_css_preservation_test.php`
exercises the actual copied service in owned temporary storage: UTF-8 round
trips, empty state, digest versioning, stale saves, lock contention,
invalid/oversized payloads, staging/hash/permission/rename failures, missing
directories, preset/upload/reset coexistence and installation ownership.
`theme_css_override_transport_test.php` invokes the actual protected route with
disposable boundary adapters to prove Admin/CSRF ordering, malformed-request
refusal, stale HTTP responses, explicit clear confirmation, and explicit Replace
refusal for PHP `UPLOAD_ERR_NO_FILE` without changing saved CSS.
`theme_visual_background_workflow_test.php` submits a real multipart file
through the protected Theme form, checks CSS/background/cache responses and
owned persisted assets, then proves stale CSS and background revisions return
409 without changing either state; its real HTTP no-file Replace case requires
an actionable error and exact preservation of CSS, Theme settings, gallery
metadata and background files. Its serial barrier isolates shared Theme assets.
Rendering contracts cover HTML-looking CSS escaping and independent editor
form/CSRF ownership. Appearance Chromium exercises numeric controls, responsive
geometry, actual generated transparent-header CSS and restore behavior,
hero/navigation preservation, both public thumbnail renderers, scoped card rules
and final cascade precedence. Custom CSS Chromium covers explicit editor
transport, saved/unsaved feedback, cancelled navigation/clear, stale-save draft
retention, reload, isolated preview and desktop/mobile overflow. Browser
failures are handled through fresh candidate preparation; these fixtures do not
qualify a live installation. For live manual checks, use home, gallery, tag and
access-prompt pages at desktop/mobile widths, scroll the header, verify
logo/language/Admin click and focus targets against the chosen background,
save/reload from two tabs, and verify refreshed anonymous CSS URLs. PDFs and
Patch Notes are outside this feature batch.

The serial `theme_visual_background_workflow_test.php` also verifies the new
global Theme image operation contract: Keep/Replace/Remove is submitted only
through the existing explicit Save, and removal preserves Theme fallback mode,
per-gallery sources, and gallery cover assets.

### Live Visual CSS Editor (#127) coverage ownership

The stage contract and existing production owners are listed in
[`docs/LIVE_VISUAL_CSS_EDITOR.md`](docs/LIVE_VISUAL_CSS_EDITOR.md). Keep small
DOM-only browser fixtures for isolated HUD mechanics, CSS block parsing and
state transitions, but they are supplemental: final preview coverage must run
the real PHP public homepage and gallery renderer behind the existing owned
disposable MySQL workflow fixture. Launch through the server-prepared,
subdirectory-safe preview URL; exercise the `preview=visual` boundary, the
existing `view_as=anonymous` behavior, real CSS/Theme asset URLs, authorized
thumbnail/media requests and internal gallery navigation. Verify that the
top-level Admin URL never changes, scriptless-frame actions cannot submit or
follow links, the Admin HUD stays outside broad user CSS, and a preview visit
does not write Theme settings, public overrides, visitor/benchmark telemetry,
or persistent thumbnail repairs. Access coverage must include public,
unpublished, password/share-gated, and private galleries plus restricted media;
anonymous output must not inherit administrator or viewer-account access.

As stages add styling, resizing, width and backgrounds, extend the same real
route/browser journey to prove computed inspection is a no-op, deliberate edits
round-trip through one deterministic managed CSS block, bytes outside that
block survive unchanged, Apply never saves, Cancel restores the exact entry
draft, and only the existing explicit Save publishes. Verify allowed handle
axes, actual header/main/footer reflow, pending image staging and rollback,
audience/navigation history, stale revision conflicts and accessible keyboard
focus. Chrome/Edge Chromium CI does not establish Safari trackpad or mobile
touch coverage; report those manual runs only when observed. See
`docs/LIVE_VISUAL_CSS_EDITOR.md` for the full stage exit gates.

Live acceptance should stage nested/overlapping intentions, exercise voting/game
coupling and cancel/discard, and change a gallery from another tab between
review/apply. Check that rerendered controls remain intercepted and panel
URL/open state remain stable. Remove an own password with token/ancestor
protection and verify the retained access boundary.

Upgrade a backed-up catalog with explicit/inherited global/gallery/tag/Smart
layouts and Trash. Appearance must stay equivalent after migration; retry must
not swap again. Import old sidecars and restore old snapshots. Fresh setup must
use vertical/photo-above-text. Exercise all-tag no-JavaScript presentation and
both permanent renderers.

In Settings Uploads verify coupled limits, MB/byte mapping, disabled mobile
inventory, issue/revoke, retained one-time password after failed list reads and
legacy links. Test Theme pointer/keyboard resize, form-local language previews,
subtab selection and CSS keep/replace/reset/refusal/recovery.

Updates must synchronize labels/notes/API diagnostics, leave concurrent requests
usable, throttle auto checks and pause disabled jobs. Navdata must honor weekly
freshness/backoff and atomic import. Live storage, real-browser and
post-publication checks remain distinct from deterministic fixtures.

Route navigation-data coverage is part of the central audit.
`route_navdata_background_test.php` covers independent due imports, saved-route
completion, captured coordinate/OFP preservation, conditional model writes
against concurrent edits/deletions, schema refusal and busy/backoff behavior.
`admin_navigation_data_ui_test.php` checks authentication, CSRF, session release
and canonical affected gallery/parent contexts. The registered
`admin_update_jobs.html` browser fixture holds a navdata request open while Save
completes, checks the post-save pass, dynamic SimBrief controls, busy retries,
disabled capabilities and failure isolation; the URL and drawer must stay
unchanged.

SimBrief route preview coverage is part of the same central audit.
`tests/simbrief_description_model_test.php` checks complete endpoint routes,
runway-token identity, filed instructions, coordinate-name fallback and long
descriptions across all four languages. `tests/simbrief_route_preview_test.php`
exercises the production draft endpoint for both new and existing galleries, no
premature persistence, private OFP preservation and geometry retention during
attachment. The registered `gallery_creation.html` fixture delays an import
while route text changes, verifies every draft field remains untouched, then
imports and saves through consecutive dynamically replaced production editor
forms with an unchanged URL and open panel. For manual acceptance, import a long
route into a new and an existing gallery, confirm both airports and staged
status, edit the route during a delayed response, and save/reopen to verify
route text, original OFP geometry and repeated panel controls.

The registered `tests/simbrief_ofp_lightbox_browser_test.mjs` browser fixture
exercises the separate, authorized OFP PDF viewer. It asserts that a portrait A4
page opens fully inside a landscape scroll stage, with centered page bounds and
no overlap from the toolbar, then checks explicit fit-width scrolling, 100%
actual size, and mode state. It also checks per-page mixed orientations, manual
zoom/pan retention during ordinary resize, reset and width/page refitting after
manual pan gutters, automatic refitting after viewport rotation and fullscreen
change, all four supported labels, keyboard isolation from gallery photos,
original download URL, and cleanup. The fixture stubs PDF.js, so release
acceptance must additionally exercise a real multipage PDF on a configured host.
On failure, the required Chromium GitHub Actions job retains its per-fixture
diagnostic output in the `required-chromium` artifact (`browser-map.log`),
alongside the central audit summary.

The `tests/gallery_pdf_conversion_browser_scenarios.mjs` scenario module
exercises the new Admin PDF page converter against the real vendored PDF.js
runtime and worker. It serves a token-protected same-origin synthetic PDF route,
opens real 1-, 40-, 41-, 120- and 151-page documents, fully drains the 40-page
stream and renders the final page of longer documents to check resume. It
verifies ordered zero-padded names, PNG signatures and decoded corner/background
pixels, checks portrait/landscape dimensions at 96/150/200/300 DPI, and measures
one-page-at-a-time page acquisition/rendering, pull backpressure, cancellation
cleanup and unchanged photo-viewer state. This deterministic browser fixture
does not qualify the authenticated PDF attachment lifecycle, existing-gallery
append mode, private-child mode, or a deployed installation; keep those as
pending manual/hosted integration evidence until exercised on the exact
candidate.

OFP keyboard acceptance covers a single Left/Right press and native held-key
repeats in both directions on a long (100–150+ page) document. Repeats are paced
at a minimum 150 ms interval and admitted after the previous keyboard page
render finishes, with no independent repeat timer or queued page steps. Verify
first/last boundaries without wraparound or redundant rendering, counter/bitmap
agreement under delayed PDF acquisition/rendering, retained fit/manual zoom, and
stale-render cancellation during rapid discrete navigation. Release, blur,
hidden document, close, another focused dialog/editable control and fullscreen
transitions must end the held-key context. Text inputs, select controls, dialogs
and unrelated UI retain their arrows. The focusable PDF stage must have no
full-stage browser outline; actual buttons and links retain visible keyboard
focus and native Tab/Shift+Tab traversal in normal/fullscreen views and
different gallery themes. The registered Chromium fixture covers synthetic
repeats, delayed acquisition/rendering, release/blur/context/close cleanup,
boundaries, focus styling and cancellation; additionally check physical held
keys, real PDF.js, Tab traversal, desktop Chrome/Firefox/Safari where available
and mobile touch on a configured host.

OFP fullscreen/browser acceptance must assert that the Fullscreen API targets
the non-dialog document-and-HUD root, never `<dialog>` itself. It checks **F**
and the visible fullscreen control for native entry/exit, **Escape**
exit-before-close behavior, editable field and modified/repeated keyboard
isolation, Fullscreen API denial with CSS fallback, and native browser
fullscreen exit. Wheel tests must assert that **ordinary wheel** and both-axis
**two-finger trackpad scrolling** remain native PDF stage scrolling at any
fit/zoom level, even for large mouse-wheel deltas, without changing scale.
**Ctrl+wheel or trackpad pinch** zooms only PDF content around an off-center
pointer in both normal and fullscreen views; Command+wheel remains
browser-owned. Check zoom limits, CSS/native fullscreen, stable toolbar
scale/position, no lost pan after fit/page/resize transitions, active/disabled
mode affordances and WCAG AA text contrast under deliberately unreadable gallery
colors. HUD controls must fade after inactivity, reveal on pointer or keyboard
activity, remain clickable over the PDF, and avoid resizing or rerendering the
page when shown/hidden. For release acceptance additionally verify real PDF.js
output, real-device trackpad/touch pinch, different browser fullscreen
permissions, narrow mobile wrapping, and focus accessibility; the Chromium
fixture uses a mock PDF.js backend and synthetic fullscreen transitions.

### Saved OFP anonymous/public media delivery

The central PHP audit includes `tests/simbrief_ofp_public_http_test.php`: it
launches a disposable loopback
PHP server for the real PDF media controller and checks **zero-cookie anonymous
GET**, HEAD and download for
public, unpublished, access-listing-unlisted and legacy draft galleries, legacy
`media&ofp=1` links,
password/share/NSFW grants, admin vs anonymous-preview authority, inaccessible
private galleries,
generated private page galleries, invalid/missing PDFs and root/subdirectory
`index.php` URLs without rewriting. The separate public-media authorization
contract invokes the PDF access helper
against the actual gallery policy. These server-side tests do not replace hosted
browser acceptance.

On the deployed host, attach a real saved multipage SimBrief PDF to a
**published, public gallery** that has
no password/NSFW gate. In a fresh Chrome/Safari private window with no session
cookies, open the gallery and
activate View OFP, Download OFP and the native fallback separately. In DevTools,
confirm the same-origin
`?page=gallery_ofp_pdf&id=…` request returns 200, `application/pdf`, locally
saved PDF bytes and
`Content-Disposition: inline` or `attachment`; HEAD has metadata without a body.
Verify that neither
an Admin session nor a warm browser cache is required. Then repeat in a nested
gallery and a deployment
mounted below `/galerie/` without URL rewriting. A configured absolute
`base_url` on a different host
must never move the PDF fetch or its cookies to that host.

Repeat with an unpublished source gallery in a **fresh anonymous window**: View,
Download, HEAD and the old
`media&ofp=1` URL must work there exactly as for a published gallery. Next
repeat with a truly private
source gallery, a generated private OFP child, a password-protected
published/unpublished parent before and
after a visitor unlock, a share-token grant, an NSFW gate, and an absent or
invalid saved PDF.
An unauthorized request or guessed private ID must return an opaque uncached
`text/plain` 404,
not a theme-rendered HTML page or a response containing a server path, remote
SimBrief URL or token.
Authorized visitors retain inline and download access; verified Admin users may
inspect their private
originals outside anonymous preview. The old `?page=media&id=…&ofp=1` form must
still work.

Record the actual HTTP status, content type, request path and cookie context if
a hosted setup still reports
`PDF not found`. A synthetic fixture PASS is evidence of the repository logic,
not proof that a particular
shared-host configuration serves the route correctly.

The registered legacy-dispatch model test verifies that a reviewed cruise level
of `350` becomes the documented `fl=FL350`, including leading-zero
normalization, the FL600 bound and omission when blank. The drawer lifecycle
fixture waits up to two seconds for the current metadata-organizer completion
and actual form replacement instead of assuming completion after 150 ms; its
result-row, ownership, open-panel and unchanged-URL assertions remain mandatory.

For external historical-date acceptance, open the reviewed SimBrief redirect in
an authenticated provider session and inspect the departure date before
generating. An unsigned browser check on 2026-10-08 reached the login gate with
`date=03JUN26`; it did not establish whether the provider accepts or normalizes
that date. Record the actual date displayed after sign-in, without rewriting the
gallery date or describing a regenerated OFP as an original archive.

### General PDF document and conversion acceptance

`tests/gallery_pdf_documents_service_test.php` covers exact-byte storage,
stable-ID replacement, metadata digest updates, explicit replacement/deletion
confirmation, and reads/listing after deletion. Its support adapter runs real
schema inspection and policy for confirmed-missing optional projection schema,
and verifies unknown schema refuses writes before installation. The existing
`tests/simbrief_ofp_document_test.php` uses the same real schema inspection and
policy with confirmed-missing schema.
The PDF service fixture also exercises the real automatic attachment-usage
owner and 25-gallery batch through isolated settings, schema, and model
adapters. It covers durable ticketing before dispatch, live-lease suppression,
bounded continuation and resume, stale-ticket rejection, completion without a
repeat scan, busy-source backoff, failed terminal scans without a completion
receipt, and retirement after failed initial dispatch. This is adapter-backed
service coverage, not a real database or HTTP worker test.
The real gallery workflow seeds audio under the canonical persistent sidecar
lock because earlier public Smart Gallery reads may admit attachment
reconciliation. Setup accepts an absent sidecar or one containing only a
regular `.lock`; it holds that lock while verifying no payload/index exists and
writing fixture-owned tracks. Cleanup preserves the lock inode and rejects any
other remaining sidecar entry.
`tests/gallery_pdf_conversion_lifecycle_test.php` and
`tests/admin_pdf_conversion_stream_scenarios.mjs` cover conversion marker
ownership,
source identity, sequential PNG order, ordinary-upload batch acknowledgments,
resume and cancellation, and both destinations: a private child and append after
the final existing photo. Hosted central CI for the exact prepared candidate is
the required automated evidence. Real-device browser and deployment
authorization checks remain separate manual acceptance; fixture success alone
does not qualify them. At this documentation edit, final-candidate hosted and
manual results are pending.

The lifecycle fixture also verifies the publication guard: active and cancelled
children reject public, draft and unpublished visibility, complete children may
be published, append targets remain unaffected, and a missing owner marker
fails closed only for the exact reserved physical child path.

The conversion marker must remain in the source gallery's denied
`.gallery-pdf-conversions/` sidecar and include the target gallery ID for either
destination. Verify that the historical `simbrief_action=convert_pdf_pages`
browser request returns HTTP 409 with a reload prompt and never invokes the
server rasterizer; its PHP helper remains only for CLI/test compatibility.
General-document sidecars are not included by photo ZIP export or gallery
migration. A full filesystem backup test must confirm hidden sidecar directories
are retained; no document-specific import/restore flow is implemented. Those
final-candidate and backup-tool checks remain pending unless separately
recorded.

### OFP UI and real-device gesture acceptance

The description displays a compact View/Download row followed, for authorized
administrators only, by a separate
Create private OFP subgallery action. The explanatory question-mark is localized
in EN/CS/DE/SV, reveals on pointer
hover, keyboard focus or tap, and dismisses after click-away or Escape. Verify
unavailable conversion leaves the
read-only PDF controls operational and that submitting twice cannot create
duplicate galleries.

In Chromium/Edge, Firefox, macOS Safari and mobile Safari/Chrome, open the same
multipage PDF in normal lightbox
and fullscreen (native where supported, CSS fallback otherwise). Test both
portrait and landscape pages and
320px/375px/768px layouts with a high-contrast and an intentionally unreadable
user theme. Labels, 100%, Fit width,
Fit whole page, Actual size, download and close must remain legible, keyboard
reachable and within viewport. Check
that the PDF can scroll vertically and horizontally after zoom/fit-width while
the header/toolbar and page itself
remain at fixed UI scale.

With a physical mouse, ordinary wheel scrolls PDF, never zooms. With a MacBook
trackpad, two-finger scroll pans
the document; spreading/pinching fingers zooms it without any full-page/browser
zoom. Ctrl+mouse-wheel is an explicit
zoom fallback; Command+wheel is reserved for browser behavior. Repeat at scale
limits, over the toolbar and outside
the PDF stage. On iPhone/iPad Safari, iOS Chrome and Android Chrome, a single
finger pans the PDF and two fingers
pinch; lift one finger during a pinch and continue panning with the remaining
one, then cancel/retry the gesture.
No photo navigation, page scrolling behind the modal, accidental form activation
or detached HUD is acceptable.

These are **manual acceptance requirements**, not claims that synthetic headless
Chromium tests exercise genuine
trackpad, Safari, touchscreen or hosted Imagick behavior.

Windows output is `winapp/dist/<version>/PHPGalleryUploader-<version>-Setup.exe`
plus generated `winapp-update.json`. Build verification checks installed
dependencies, bundled SimConnect and copied-helper `--self-update-smoke`.
`PHP_GALLERY_NATIVE_UPDATE_SMOKE=1` enables the central audit's read-only native
version/process fixture. Installed update/UAC/restart and FS2020/FS2024 remain
target-PC acceptance.

Browser harnesses create a fresh owned blank tab, attach their private DevTools
session, activate that owned headless page's focus, and navigate the localhost
fixture exactly once. This avoids Windows Chromium command-line startup stalls
without reloading an authenticated workflow. Browser sandboxing, loopback
confinement, private profiles, required-mode failure and all assertions remain
enforced.

The DEV-dashboard browser fixture counts initiated media requests at its owned
loopback server. Its idle check retains the original observation interval and
fails on a new request, while completion of a transfer initiated before that
interval cannot create a false positive. The counter endpoint is fixture-only,
read-only and uncached.

The gallery-description layout compatibility fixture injects a first rename
refusal deterministically. It checks bounded Windows recovery, unchanged
non-Windows single-attempt refusal, refusal to overwrite an intervening edit,
read-only document preservation and owned staging cleanup, alongside its
existing replay and database rollback checks.

The gallery-tag fixture observes Escape dismissal during the trusted key event
itself, after the production handler. This checks immediate closing state,
collapsed ARIA state and summary focus without depending on a protocol response
arriving before the animation finishes; final close and geometry assertions
remain separate.


### Currently installed release pre-generation tiers (#101, #139, #140)

Until the #185 replacement is installed on main and verified by real hosted CI,
the current release workflow and its required checks remain authoritative. The
Stage A/B description below records that installed behavior. The target
described
above removes those source-preflight tiers and the full matrix on prepared B.

`Release qualification` runs Stage A (`release-preflight`,
source/syntax/policy/debt
contracts) and Stage B (`release-stage-b`, centrally owned MVC and mutation
contracts) before the Copilot, TinyTeX and PDF steps. Both stages must pass.
On Stage A/B failure, the workflow stores the `release-source-preflight`
artifact
with source SHA/comparison base, bounded structured reports, and relevant
failing
suite diagnostics. These checks do **not** supersede the mandatory full release
matrix against the exact generated candidate SHA. No additional agent-local full
audit is required by this tiering.

The first preparation for an absent target-version metadata entry uses an
immutable commit epoch (`RELEASE_INITIAL_EPOCH`) instead of the runner clock.
Repeated preparation preserves the existing validated `released_at`,
`released_label` and tag; invalid or missing new-release provenance fails.


### Guarded lifecycle and post-publication qualification (#101)

See [docs/RELEASE_LIFECYCLE.md](docs/RELEASE_LIFECYCLE.md) for the required
operator path and exact live GitHub protections. Tests
`tests/hosted_release_policy_test.mjs`, `tests/release_origin_test.mjs`,
`tests/release_reconciliation_test.mjs` and
`tests/release_retirement_test.mjs` are registered with the central audit.
The retirement owner also imports `release_draft_retirement_scenarios.mjs` for
current ready-draft cleanup: retained inventory, assembly/review, M/tag
ancestry,
pending/blocked draft refusal, missing/corrupt/duplicate/incomplete assets, open
PRs, active/unknown run inventory, changed refs, server lease races,
refused/lost
delete responses and idempotent retries without a release branch. Its real
disposable Git remote verifies main/develop/tag preservation. Workflow
assertions
bind cleanup to `DRAFT_READY`, successful completion and prior artifact
retention.
Live GitHub deletion permissions and a complete production release remain manual
acceptance; source fixtures do not certify those provider operations.
The hosted policy suite also starts a successor release from a tagged but
unpublished schema-3 predecessor. Shared in-memory ZIP fixtures feed the real
coverage loader and verify both the predecessor's FULL integration archive and
BASIC delta/report archive, rather than injecting already parsed payloads.
It covers an existing unpublished draft and rejects expired/foreign provider
metadata, corrupt or missing archives and red mandatory integration owners
before
initialization writes. Historical schema-2 real-Git lifecycle coverage remains.
They use inert server/Git fixtures to reject changed origin bytes, stale main,
missing owner review, incorrect release merge parents, non-linear
reconciliation,
wrong trees, lost released/parallel changes, red hosted checks, conflicts,
active
operations and moved cleanup refs. `tests/linear_release_graph_test.mjs` builds
a
real isolated two-release graph with annotated tags, schema v1 origins, absent
previous-main ancestry, deletion preservation and parallel replay.
Its FF case also rejects a release destination containing a new merge commit.
`tests/release_linear_sync_test.mjs` covers current schema-4 main-following FF:
exact prepared-tree preservation, develop = actual reviewed main SHA, retained
Q ancestry, no synchronization commit, successor history without another main
link, historical content-copy receipt compatibility and explicit policy
blockers.
Realistic Commit Status responses and adverse parent/tree/ancestry/publisher/
status/ref metadata retain idempotence and race checks. Functional FULL
qualifies
the implementation; release status represents real assembly and source ancestry.
`tests/start_new_release_test.mjs` verifies atomic origin/ref creation,
duplicate
tags, exact-source retries and raced refs through the same central registry. It
also introduces a target tag during object creation and after ref creation,
proving that initialization refuses creation or qualification handoff
respectively
without rewriting the origin. These tests do not certify that any
GitHub environment or ruleset is installed, that a human approved an actual
PR, or that a real release was published/reconciled. Hosted qualification binds
to the exact source SHA and supplies protected handoff evidence.

The registered `release_reconciliation_test.mjs` also exercises the actual
retained
historical qualification consumer: newest published binding/highest attempt,
newer red/pending/cancelled/skipped checks, missing aggregates, ambiguous
bindings,
foreign check isolation, exact 100/500-row boundaries, short/conflicting pages,
duplicate IDs/mandatory owners and run/check/job collection races. These inert
fixtures do not qualify a live develop origin or approve W/input policy. The
reader cannot discover newer workflow runs without published qualification
checks;
all full matrices and the separate independent-verifier requirement remain.

`tests/release_completion_handoff_test.mjs` is registered centrally and covers
limited/redacted API fields on both branches, exposed bypass and
effective-policy
drift, exact-Q dispatch through the registered filename, pagination of existing
observers, continuation while review is pending, safe non-null Auto-merge
metadata,
foreign/stale/red refusals, full-detail merged PR reuse and automatic
interrupted
tag retry with real Git merge/FF. Existing completion tests retain two
consecutive
versions, ordered parents, tree equality, immutable tag and parallel-develop
refusal.

Live `probe` and `probe-child` modes run only on feature/fix/codex branches.
They
record the actually selected workflow ref and dispatch one read-only child using
GITHUB_TOKEN. Neither job has contents write permission or performs protected
writes. Their artifacts prove branch dispatch and token-policy visibility, not
review, merge, tagging or reconciliation acceptance.

Required live acceptance remains separate: automatic exact-Q completion
dispatch,
one human PR approval with no workflow approval/form, exact required-check
eligibility,
ordered [P,Q] main parents with tree(Q), create-only tag on M, true develop FF
to Q,
parallel drift refusal, interruption recovery and a second release. Main ruleset
24808772 and develop ruleset 24808873 were observed active on 2026-10-10. No
server
settings are changed. The owner declined a test repository; this full E2E
remains
NOT RUN until the later maintainer acceptance. Source fixtures and green feature
CI do not prove protected release operations. No local manual PDF build is part
of feature verification.

PDF scenarios execute through the existing registered
`tests/simbrief_ofp_lightbox_browser_test.mjs` entrypoint. It runs converter,
upload-stream and delegated workflow scenarios before the viewer journey, then
actual PDF.js page rendering. The central registry and inherited 60-second child
timeout stay unchanged; scenario modules are not standalone audit children. Any
timeout or failed assertion fails that registered child. These cases now belong
to browser qualification; BASIC source checks and non-browser Node jobs do not
execute them.

The delegated PDF workflow scenarios also verify that ordinary uploads attach
the
exact selected original without opening a renderer or starting a conversion
lifecycle. An acknowledged attachment retry makes no duplicate request, and a
changed conversion choice is refused on the same retry owner. Conversion remains
an explicit upload choice inside the initially collapsed Advanced disclosure;
existing child and append conversion scenarios retain their assertions.

## Stage 3 Web component contracts (#519)

The central PHP regression owner runs `ui_component_ownership_test.php`.
It uses the shared component registry to check canonical appearance, token
ownership, generated Theme CSS expressions and bounded literal source patterns
in the migrated views and upload builder. Its probes must reject known CSS
competitors, wrong component markup, variants, states and inline appearance.
Basic source checks cover syntax and changed declarations. FULL runs the
component contract and the registered browser journeys.

The browser contract verifies the independent workflow selectors in actual
catalog, Settings, download, viewer and mounted upload fixtures. It checks
native markup, accessible names, state and visibility, then compares owned
computed properties against a canonical reference in the same Theme and state.
Feature layout and installation Custom CSS retain their own authority. Negative
probes inject bypassed components, broken structure and competing appearance.
The fixtures cover Chromium input, reduced motion, forced colors and translated
catalogs in English, Czech, German and Swedish. Physical Safari and assistive
technology behavior require separate evidence. See [the catalog](docs/UI_COMPONENT_CATALOG.md).

## Stage 5 Web component migration (#519)

The source contract discovers first-party production PHP and browser assets
using the application file policy. Its `--inventory` option emits stable JSON
for review. Pass `--inventory=/path/to/extracted/tree` to reproduce the census
for an immutable candidate or baseline. Counts describe source markers and
producers. Candidate markers without independently established semantics are
review findings. The source guard fails on verified ownership or markup
violations, including literal constructions in newly discovered files.

The existing catalog browser checks compare the native Settings and Viewer
surfaces with canonical references in their loaded documents. The Admin
navigation and Features fixtures check the real PHP renderers, responsive
links, local preference, current-page state, focus, help and native form
behavior. Compare the same Theme, locale, viewport and data across the source
checkpoint and the baseline. Use the existing exact-candidate BASIC and FULL
owners for qualification.

For Admin workspaces, keep the same Gallery, selection and supplied draft in
standalone and mounted captures. Compare the same Theme, locale and viewport.
Check native destination controls, posted field names, focus return and the
absence of unintended requests. Run the existing drawer, gallery tree, upload,
renamer, operational and widgets fixtures with disposable data. Keep the
Archive, Export and diagnostic execution owners independent of presentation.
The focused thumbnail test holds a synthetic request pending to verify an
indeterminate meter and checks that a refused request exposes error feedback.
The Gallery Consistency receipt test verifies that interrupted inspection does
not appear complete. Required database and Chromium owners still run in FULL.

## Cache lifecycle (#212)

The existing chain fixture also verifies stage/source attribution, safe nested
PDO codes, repeated-failure coalescing, failed-insert throttling and unchanged
worker checkpoints. The existing Admin log export fixture verifies that an older
response cannot overwrite a changed input during debounce or restore stale rows
after a newer empty result; PHP rendering explains context-only matches without
exposing unescaped diagnostic text. Real localhost diagnosis uses ordinary
visits and passive status, with no manual Scan cache action.


`tests/cache_lifecycle_test.php` uses a disposable root and deterministic clock
for preview-only scanning, stale identity rejection, producer leases, pins,
journal-tail recovery, contextual version/failed-job protection and actual
removed bytes. `tests/fixtures/admin_dashboard_workspace.html` adds explicit
inventory/approval, repeated dynamic fragments and unchanged URL/panel checks.
Transport fixtures exclude these explicit actions from implicit updater
advancement. Feature BASIC validates syntax/documentation only; the central FULL
integration must execute filesystem and browser regressions. The live internal
browser can verify non-destructive inventory without clicking cleanup.

`tests/cache_lifecycle_scheduler_test.php` exercises independent external bursts
on 120 disposable workspaces containing over 5,000 small payload files. It
checks
cleanup before scan completion, continued inventory while cleanup is pending,
bounded admissions, idle manual identity invalidation, scheduler outage,
concurrent invocation refusal, corrupt-state protection and recovery after
detachment before cursor commit. It creates no large production payload and
installs no scheduler. Production throughput, host limits and actual recurring
arrivals require deployment evidence; BASIC cannot substitute for runtime proof.
The ownership overlap fixture advances the expired scheduler by one slice and
finishes inventory before switching producer ownership. The queued child
remains pending for the race assertion regardless of filesystem enumeration order.

`tests/cache_lifecycle_visitor_test.php` covers a sparse 100 MiB few-file cache
in
one small attempt, >128 MiB and many-file small backlogs across visits,
thirty-second due
and zero-traffic resume with unchanged checkpoint identity, 40 ms fallback,
global
throttling, foreground/central contention, unknown ownership refusal and OFF.
`tests/support/cache_lifecycle_public_http_fixture.php` is hosted-only and runs
as a required child of the existing serial `cli_http_boundary_test.php`: fixed
loopback port 18812 and a random owned cache root exercise the real public
request
registration without Admin, cron, JavaScript or a response-finishing primitive,
including refusal to advance on HEAD, POST or denied responses.
The child must exit successfully and emit its explicit PASS before the parent
continues. Apache availability remains the parent's separate contextual SKIP.
This serial child runs both normally and with native `disk_free_space` disabled
in the parent and actual HTTP worker. A worker-written capability marker proves
the restriction, while ordinary public visits must complete expired-payload
deletion, preserve pinned unknown originals and respect explicit OFF. Scheduler
capacity fixtures retain known-zero/below-reserve refusal, the exact 16 MiB
boundary, and false/throwing observations without inventing free bytes.

`tests/cache_lifecycle_chain_test.php` exercises single-use timer tickets,
replay
refusal, thirty-second virtual timing, immediate eligible reclamation, preserved
originals, opt-out, honest dispatch failure and confirmed/coalesced Admin log
receipts. `tests/support/cache_lifecycle_chain_http_fixture.php` is another
required child of the existing serial HTTP owner, using the same exclusive port.
One successful public GET starts the real configured-origin POST/header
transport
and real token-protected controller. With no further public requests, actual
worker arrivals must reclaim a subsequently published expired workspace while
preserving pinned originals and a dense unregistered directory. Virtual wait
time belongs solely to the marker-owned fixture; runtime limits, production
intervals and worker budgets are not changed. Aggregate logging and OFF must
also pass before the parent can report its separate Apache-contextual SKIP.
Its receipts pass through the real Admin log service and model, using the same
isolated database receiver as `cache_cleanup_diagnostics_test.php`; no logger
declaration shadows the controller's production dependencies.
The chain child runs a real two-worker built-in server and reuses the audit
process owner's exact-subtree termination so forked workers cannot leak the
serial port. The ordinary public child explicitly runs one worker, requires the
safe timer-refusal reason and still completes visitor cleanup. Runtime policy
cases also cover Windows built-in servers and a normal FastCGI interface.
The BASIC audit runner and its registry remain inherited from develop. Native
audit-retention fixtures require the final JSON/Markdown publication and
preserve
owner-only runs, missing/truncated Markdown and custom in-subtree publications.
Local checks use the installed Codex browser at `http://localhost/Galerie`; no
local helper server is launched. Existing scheduler/lifecycle fixtures retain
crash/detachment/checkpoint, leases, pins, path ancestry, ZIP and recovery
proof.
The scheduler ownership-race fixture places its diagnostic producer after the
large workspace queue and requires its committed offset still to be pending
before changing parent proof. This makes the race precondition explicit rather
than depending on how much unrelated early cleanup a particular filesystem fits
into its first short opportunity.
The shared browser harness establishes an anonymous application session and
persists its CSRF token before serving either browser entry page. Subresource
requests therefore start with the same cookie instead of racing the login
GET/POST with competing first-session cookies. The widget journey requires this
harness precondition and still authenticates through the real login form; a
rejected CSRF token remains a failure, with no retry or security bypass.
The real installer fixture executes migration/replay/opt-out in its disposable
database. BASIC does not execute these regressions; exact prepared FULL is the
runtime qualification. Live payload deletion and provider incident acceptance
remain outside source verification.

## Picture manager HUD browser review

On an authenticated physical gallery, verify an empty manager is offscreen,
hovering the top edge reveals and opens it, leaving hides it, keyboard focus
reveals it, and photo/physical-gallery selection keeps it visible. Clearing the
last selection restores hiding when the pointer and keyboard focus leave.
Verify the collapsed count, expand/collapse,
Select all/Clear, individual and range selection, and photo-only versus mixed
selection action availability. Search a destination by keyboard and verify the
committed picker value enables Move/Copy for photos and Move for physical
subgalleries. Keep Move unavailable for mixed selections. Expand New gallery
from selection, verify the current parent and title-dependent Create state,
and keep actual filesystem mutations on disposable data only.

Open `?` using click and keyboard; dismiss by outside click and Escape. Check
that search results remain in the panel flow and the directory fallback appears
with empty or unavailable results. Request errors and completion feedback must
remain visible. Review desktop and narrow layouts,
long localized labels, Theme colors, visible focus and mobile 44px targets.
This presentation review complements the existing mixed-selection/copy
contracts; hosted BASIC alone does not qualify filesystem operations.

The lightbox quick-tag race fixture waits for native `fullscreenchange` and
committed layout before sending the trusted fullscreen tagging key. It injects a
one-pixel `visualViewport.width` for that open to reproduce transient native
fullscreen geometry, then restores the measured viewport before checking the
strict popup bounds. The production owner must use the layout viewport while
visual viewport dimensions cannot fit both edge insets; the actual fullscreen,
keyboard-lock and popup-bound assertions remain intact.

### Compact Appearance preference coverage

`tests/theme_appearance_rendering_test.php` covers all five subsection controls,
prepared factory metadata, native help and URL state hooks. The existing
`theme_appearance` browser fixture retains its native form/preview/resizer
matrix
before an enhanced phase that mocks only scoped switch POSTs: canonical success,
pending exclusion, authoritative refusal and response loss after persistence.
It also checks full-ID history compatibility, unrelated draft preservation and
narrow switch geometry. `tests/theme_appearance_switches_test.php` exercises the
real Theme authentication/CSRF dispatcher and Appearance adapter with disposable
storage and an observed layout delegation boundary. Existing layout-owner tests
retain capability/revision coverage; the advanced-owner regression verifies the
header's partial save and canonical defaults. Real installation visual checks
use only navigation, contextual help and preview/layout controls; persistent
preference writes belong to disposable hosted fixtures.
Viewport changes use the captured native harness transport and await two
rendering frames before checking the committed width and responsive layout.
This lets native resize delivery and ResizeObserver state settle without
relaxing separator visibility, disabled-state or overflow assertions.

## Unified maintenance and targeted browser generation

The real gallery HTTP workflow checks native Installation, System tools and
Gallery consistency destinations without starting a job on GET. Legacy
Overview maintenance queries redirect before preparing its model; existing
controller regressions retain authentication and isolated-data assertions.
`thumbnail_missing_browser_routing_test.mjs` drives the production delegated
click owner with held worker/transport seams. It verifies missing-only browser
and explicit server dispatch, duplicate exclusion, visible failures and no
silent browser-to-server fallback. It runs through the central Node registry.
Live desktop/narrow review uses 6.1-terra in Codex IAB; inspect nested tab
history, wrapping, focus and Theme actions without mutating real gallery data.

`translation_catalog_chunks_test.php` exercises canonical catalogs across the
production chunk boundary, Unicode/escaped and non-string JSON values,
last-duplicate-key behavior, malformed JSON, editable minified/multiline packs,
cache-version invalidation and the absent-JSON PHP compatibility reader.
Public route memory/latency budgets remain owned by the hosted runtime probes;
this fixture does not replace or relax them. Bulk browser dictionaries retain
their existing fallback/override regression coverage.

Names-only fixtures require zero source-catalog snapshots/reads and zero disk
observations, with exact before/after proposals for conflicting titles and
readable noncanonical folders. File mode retains missing-variant findings and
repair byte leases without pixel decoding. A batch-boundary vector requires
multiple source observations per HTTP step rather than one request per photo.
The real HTTP workflow retains original/valid-thumbnail hashes and explicit
repair postconditions. No end-to-end throughput figure is claimed for a live
40,000-photo collection; scope exclusions remain visible in each report.

The nested real HTTP vector seeds historical names in disposable folders, then
repairs only the child and requires the exact displayed path and unchanged
unselected parent. `gallery_consistency_proposals_test.mjs` drives the production
selected-ancestor preview across parent/child combinations, unrelated prefixes
and root-parent values. Old report presentation is a no-write snapshot copy.

The catalog fixture uses the complete actual service in a disposable app tree,
including real path normalization and the session adapter. Duplicate-key counts
also cover public pack discovery without materializing a full map. Health
warning contracts now follow the Overview Maintenance Center shortcut instead
of the removed Overview Maintenance tab; the System Health badge stays covered.
Failed nested HTTP receipts expose only safe exception provenance to CI output.

Metadata-only language reads also prove that unused packs are not retained for
the first real lookup. The nested legacy fixture updates both folder_path and
its derived folder_path_hash, preserving the actual catalog lookup invariant;
collision rejection remains strict. This separates historical naming repair
from deliberately corrupted ownership indexes.

WinApp updater controller regressions require helper preparation despite active
GamePresence, uploads, key revocation and dependency repair. Helper failure must
leave the app open; only acknowledged readiness calls the common close owner
with update intent. The controller fixture also injects worker construction
and pre-start failures, plus a start wrapper that raises after admission
(before and after operation completion). It checks that only a proven
non-start receives synthetic error/completion, that the prepared gate and
continuation follow ordinary cleanup, and that admitted work retains one
terminal result. A delayed refused target is invoked while a replacement
phase is active to prove it cannot modify that phase or publish a stale
terminal result. The admitted-start fixture uses real workers and Event
barriers rather than a synthetic thread identity.
Shutdown tests require termination of all app-owned child
processes and whole-process exit without thread joins, a tray prompt or updater
recursion, including an already-exited child. Normal Exit tests remain intact.

The linked transport and native Qt read-lane fixtures cover worker-entry
ownership independently of the return value of `Thread.start()`.
The transport cases hold a dispatched request, cancel its caller after an
admitted start exception, and verify that the physical slot and completion
witness remain owned until the request actually ends. A late target after a
refused start cannot dispatch; an already completed worker retains its exact
reply. Qt cases cover failed construction, refused delayed entry, held reads
and start exceptions after completion; they require one ordered terminal
result and reusable foreground admission. The existing pre-start and
cancellation regressions remain intact.

The Photos selection and focus restoration case holds a real catalogue read
at a fixture checkpoint and requests an ordinary tree refresh during that
read. It checks the busy notice, unchanged selection and title, absence
of a competing tree request, and completion of the original read. Once the
lane is idle, a tree-only refresh publishes a renamed gallery while preserving
photo selection and the existing renderer.

Consistency presentation fixtures render the real PHP result view, require
per-photo variant grouping, exact category totals, bounded examples, escaped
catalog filenames and hashed evidence only in technical disclosures. Unowned
files never gain a guessed source. Controller name reads are batched for the
same visible sample IDs and absent for names-only reports. The existing Node
fixture exercises delegated help on focus/hover, pinning, Escape/focus return,
outside dismissal and restoration before result replacement. Live IAB review
uses 6.1-terra on desktop/narrow views with the production CSS cascade and a
read-only copy of report findings; it never starts repairs for visual testing.

## Gallery registration-order coverage

`admin_gallery_images_deferred_test.php` exercises descending registration time,
the equal-time ID tie break, direct-gallery scope and transactional rollback.
The Display editor fixture renders the opt-in setting. Hosted integration must
also verify classic and browser uploads, WebDAV scanning, setting autosave,
one-time ordering, private photos, drawer persistence and narrow layouts.

### Admin gallery search and bulk actions

The gallery feature plan and browser fixtures cover single-gallery immediate
updates, the three map override states, voting/game coupling, stale snapshots,
fragment replacement and lost replies without automatic write replay. The real
installation still needs desktop and narrow-screen visual and interaction checks.

The existing gallery tree browser fixture covers partial and approximate names,
accent normalization, collapsed ancestors, status intersection, safe bulk
selection, restored collapse state, and the grouped action disclosure. The
dashboard workspace fixture covers retaining search across metadata refresh.
Manual review includes the production cascade on desktop and a narrow viewport,
keyboard dismissal, and real gallery data without submitting bulk mutations.

## Public app-linking discovery

The current version-1 flow requires readiness checks for the canonical
issuer, migration-owned linking secret, core schema and optional capability
owners. Cover verified HTTPS, direct localhost HTTP, exact authority and
mount, malformed settings, and precedence of explicit legacy overrides. Check
that HTTP refuses remote peers, proxy headers, and offline access and that
WinApp filters non-loopback resolutions of localhost. Fresh install
and update use the same key migration. Replay must preserve the installed key,
and discovery GET and HEAD must leave key and request state unchanged. Test
unavailable core readiness and unknown optional storage separately. Scope
fixtures distinguish the four basic rolling bundles from the four exact
presentation bundles, verify preserved upload and search, and reject reordered
or partial presentation authority. Discovery negotiation covers older servers
and temporary fallback when the native credential vault is unavailable.
For the browser handoff, cover the exact issuer/start URL, short-lived
non-authorizing handle, session storage and query stripping before login,
CSRF-protected binding, repeated consent in the same session, and refusal of
duplicate, mismatched, cross-account, expired and replayed handles. Verify that
only explicit Approve issues a one-use code, Cancel delivers a denial, and the
legacy `pgu_` path remains independent. The anonymous query guard admits only
the new handle parameter; raw syntax, session ownership and consent still
belong to the linking controller.

For manual acceptance, click **Connect website** in the main window. Verify that
Cancel closes the address dialog without starting a request. Paste the direct
localhost address and confirm **Connect website**. For a remote HTTP address,
verify the first network request uses HTTPS at the expected mount. Check that
the dialog shows progress while checking
the server and waiting for browser approval. A failed HTTPS connection leaves
an editable address and an error in the same dialog. Try with a fresh app
profile and with a saved API-key endpoint. Verify that the saved installation
address is suggested and that a failed browser launch can retry the same
handoff. Linking must use the address confirmed in its own dialog and leave the API-key
upload configuration intact. Exercise both a signed-in and a signed-out
ordinary Admin. Verify that sign-in returns to consent, Approve returns to
the app with the exact installation address and loaded gallery list, and
Cancel leaves the client disconnected. Check the browser return page for
the matching outcome. Open **Choose gallery…** beside the linked address.
Verify that **Use for uploads** stays next to the picker at narrow widths,
that the ellipsis reveals the advanced tools, and that successful
verification closes the picker and updates **Upload gallery** in Watcher and
Import, including on fresh Windows and macOS profiles with no API key.
Before linking, save a folder from **Watcher settings** and check that
**Start Watcher** explains an empty folder. After linking, start Watcher on a
disposable folder and verify the exact selected target. Reconnect and
reselect the same destination after restarting. Verify **Disconnect website**
returns to **Connect website** and disables access through that target while
leaving saved API-key settings intact. Review consent at desktop and narrow
widths. Verify Windows upload-target activation and saved credential storage
separately from the portable linking flow.

Verify Photos in the main window at normal and minimum width. With a live
listing link, the hierarchy and initial photo grid should load directly after
approval and when returning to Photos. With no live link, the pane's **Connect**
action should open the existing address and browser approval flow. Include
parents and children spanning server pages, individual and bulk expansion,
rapid selection changes, empty galleries, and a gallery refused by public
policy. Select a parent with folders and no direct photos. Verify the
default-on **Subgalleries** switch, folder covers and placeholders, and that
opening a card selects its child in the tree. Turning the switch off and on
should preserve the tree and selected album. Confirm selection changes replace
only the photo pane, including while Watcher has an upload target. Lightbox,
fullscreen and contextual controls should stay in the main window and restore
the grid and focus on dismissal. Exercise an album with more photos than a
legacy or extended server page. Scroll into unvisited rows and check the
network for viewport-driven thumbnails and bounded cursor reads. Switch
albums with requests pending. Check Left and Right across both album ends,
first-to-last before the complete metadata is loaded, and adjacent detail
prefetch. Start a slideshow with and without scoped server settings and
verify full-album looping. Use F and F11 to toggle fullscreen. Check that
the toolbar, edge arrows and location panel are hidden there and that Escape
restores windowed controls. Check
that a clean 21:9 frame retains both edges in the thumbnail, lightbox and
fullscreen. Include a dim scene with paired black side bars and a dark photo
without bars. Thumbnails should show the resulting scene at its aspect ratio.
Verify that the content-fit toggle removes and restores vertical and horizontal
black bars in both lightbox viewing modes. Drag the window through several grid
column breakpoints. Check for preview repaints during the drag and final image
quality when it ends.
Pass a 16-bit source through the native display path and record the rendered
mode. The current Pillow/Tk surface uses 8-bit RGB.
On macOS, launch from source with all `requirements.txt` dependencies in the
same interpreter. Verify the normal window opens and exits. Compare the
repaint after Close and Escape at normal and minimum widths. Include a loaded
photo and a failed photo read so the underlying tree and tiles both redraw.
Hover and focus a tile and an icon near a window edge. Verify that the themed
tooltip stays readable inside the main window and disappears when navigating.
Compare installed Segoe UI Variable Text and font fallback at normal and narrow
window widths. Check accented gallery titles, settings inputs, menus and logs.
Known icons must have smooth edges, preserve disabled/focus states and update
when Play changes to Pause or the recording pulse changes color. In the tree,
cache coverage, Keep preloaded and the recording marker must coexist without
changing selection or expanded branches. Repeat source startup without Pillow.
The display-bootstrap fixture preserves an already-aware manifest/host context,
requests native startup resolution for an unaware Windows process and keeps
native refusal/non-Windows launches usable. Real display scaling, different-DPI
monitor moves and ClearType appearance remain manual coverage.
Window-layout fixtures cover a separate view-state round trip, malformed and
offscreen rectangles, preserved unrelated preference fields and the Photos
divider. Resize and move the real window, adjust the tree width, quit the full
process and relaunch; also check maximized startup and closing to the tray.
Minimized, withdrawn and fullscreen rectangles must not replace the normal one.
Delay Photos mapping beyond the window-save debounce: geometry may save, but
the stored tree width must survive unchanged. Exercise a real sash press at
index zero, drag/release, tab hide/show and a new workspace backed by the same
preference. A temporary 210-pixel default must never replace a saved choice.
Viewer failures log a fixed fetch/apply phase and safe exception class, never
an exception message, media URL, gallery title, bearer or filesystem path.
Typed transport timeouts may also report one finite `transport_step` label
(`slot`, `dns`, `connect`, `tls`, `request`, `headers` or `body`). The value is
the observed operation at failure, not a remote-cause diagnosis. The focused
WinApp owners induce JSON, single-media and batch header timeouts plus a
single-media body timeout, and verify the safe labels and redaction; these
fake-transport cases do not establish deployed network behavior. No TeX manual
impact: this adds diagnostic detail and source assertions without changing
product behavior or operator procedures.
Transport admission regressions hold the only network slot behind an event,
then verify successful handoff after release, bounded deadline/cancellation and
no second transport thread or semaphore leak. A late DNS result still cannot
start a connection or restore authority after cancellation. On actual Windows,
switch between previously loaded albums and return without using Refresh.
Verify a stale or revoked link cannot publish gallery results, and confirm
that the logon `--startup` path still starts in the system tray.
On macOS and Windows, approve a continuing listing link, quit WinApp and
launch it again after the short access token expires. Check HTTPS and direct
localhost HTTP. Verify that Photos resumes after live identity verification
without a browser prompt. Exercise active requests across access-token rotation,
watcher and upload target continuity, and fresh approval after seven idle days,
explicit unlink or server revocation. After a definitive rolling refresh refusal,
verify passive startup and start fresh approval with the ordinary Link action.
An ambiguous reply must keep the refresh fenced. The database fixture advances
stored deadlines to exercise the seven-day extension on authenticated use and
rotation, expiry, refresh replay, and the legacy HTTPS refresh cap. With the
server temporarily unreachable before refresh, verify that a retry can reuse the
original valid grant. Inspect the profile for address-only history and
non-secret bindings. The rotating credential belongs in Keychain or Windows
Credential Manager. Check temporary-link fallback on an older server.
The WinApp source suites exercise a denied native read before renewal with
a synthetic site and saved profile. An explicit Link opens one temporary
browser approval for the selected address, including a localhost port and
mount. Startup does not open approval. Verify the original hint and
credential remain intact, and that a failure after fencing still blocks reuse.
Use the mounted loopback authority to exercise explicit Admin Photos edit
consent through the callback, one code exchange, identity verification and
catalogue load. Confirm the persisted scope matches the approval, the dialog
closes, and upload activation remains separately guarded.

Use a current listing grant and an identity-only grant against the native
photo endpoints. Listing must allow already-public photos, including from an
existing upload or search session. Identity-only, revoked and wrong-issuer
grants must fail. Check restricted ancestors, non-public/NSFW photos, and the
separate `presentation:read` requirement for settings and tracks. With the
smallest thumbnail missing, check the next existing rendition, then the
bounded public display file when all configured thumbnails are absent.
Request a detail whose source exceeds 16 MiB. Verify that an existing bounded
display rendition is returned, and that an absent or oversized rendition
produces the opaque unavailable response without generating files.

The optional thumbnail batch server capability is enabled by default for fresh
installations and upgrades without a saved administrator choice; Admin >
Features owns its persistent ON/OFF preference. The legacy environment value
is consulted only while that preference is absent. Its hosted thumbnail-batch profile composes the unchanged quick profile
with focused PHP fixtures for bounded request and framing contracts; it does
not qualify host FPM, proxy buffering, HTTPS termination, worker occupancy or
production acceptance. Discovery advertises the exact
`media:thumbnail-batch-v1` token only when the canonical effective preference
is ON. Core and adapter quick owners cover default-on, legacy-env fallback,
saved-value precedence, malformed-value fail-closed behavior and fresh
seeding. The B2 disposable HTTP owner checks the exact capability refusal when
saved OFF and successful negotiation when saved ON. The shared pure-Python
PGB1 codec and strict
production-profile parser live under
`winapp/uploader/thumbnail_batch_protocol.py` and
`winapp/tests/test_thumbnail_batch_protocol.py`. The low-level POST helper,
discovery capability propagation and focused fixtures live in
`winapp/uploader/app_linking.py`, `winapp/uploader/app_linking_ui.py`,
`winapp/tests/test_thumbnail_batch_protocol.py`, and
`winapp/tests/test_thumbnail_batch_transport.py`. The
`LinkingSession.media_thumbnails` API and viewer integration use negotiated
batch reads while retaining the original single-thumbnail route when discovery
does not advertise the capability. The per-item publication owner and
`test_thumbnail_batch_publication.py` cover public/private proof, cache writes
and transient results. These client fixtures do not establish target-host
acceptance.

The issue #362 workflows produced historical benchmark and qualification
evidence. The central audit still owns the `thumbnail-batch` profile and its
HTTP and WinApp diagnostic suites. New feature candidates use the shared
hosted preparation and integration workflow.

Before claiming the working checkout runnable, follow the
[runtime handoff rule](app/AGENTS.md#runnable-checkout-handoff): persist all three
canonical outputs and verify final-SHA re-preparation. CI-only regeneration
does not update localhost, even when the new route's capability is disabled.

`tests/app_linking_thumbnail_batch_stream_test.php` runs the real stream and
verified-file owners with disposable files and fake database/auth/policy
boundaries. It deletes the independent second file after the first complete
item boundary and checks ordered `ok`/`unavailable`/`ok` frames, exact readable
payload digests, the neutral empty missing item, terminal completion and handle
cleanup. This is a synthetic filesystem regression, not production race or FPM
acceptance. No TeX manual impact: this internal test changes no product
procedure, configuration or manual instructions.
`test_native_thumbnail_batch.py` exercises early streamed display in native Tk.
It also holds a second decoded frame in the real viewer queue across an
authoritative photo refresh, checking generation fencing, raster disposal and
that the fresh page starts only after the prior batch worker exits. Its cooldown
regressions keep transient local deferral distinct from HTTP 429, retain pending
rows, allow foreground detail work, wait for prior transport completion,
preserve a newer foreground throttle, and cancel stale resumes on close. These
native tests require hosted Windows Tk; they do not prove installed-host latency.
The separate Windows-only `thumbnail-batch-viewer` audit owns four real Tk
traversals against disposable loopback HTTP with actual discovery, session,
parser and cache. It compares cold single/batch and disk-warm, RAM-empty
returns over 120 direct photos, retaining exact-SHA numeric evidence without
request identities. This is not PHP/FPM, proxy, HTTPS or monitor-scanout proof.
Two setup-only connections compare the actual client connector against an
IPv4-only listener and the first supported localhost resolver family. Their
DNS, TCP and wall timings are reported separately; they send no HTTP requests.
Completed transport timings exclude any worker still active at the snapshot.
The four traversals and their existing watchdog remain unchanged. This internal
fixture diagnostic has no TeX manual impact or product behavior change.
The issue-scoped Windows `issue-362-c1-photos-workspace` suite mounts the real
`PhotosWorkspace` and Treeview with 10,000 flat synthetic rows through Tk's
scheduled mainloop. Its fake session replaces only remote tree/media reads; the
production catalogue cache performs a cold save and a Windows DPAPI-backed disk
load. The fresh tree is held while cached rows mount, then a changed 10,000-row
tree exercises live reconciliation. It records first-row and complete-display
times, per-callback p95/max, event-loop heartbeat gaps, and aggregate
`_ordered_index` count/time/max without machine-specific thresholds. A final
mid-mount disconnect checks cancellation and stale result-generation fences.
The report contains numeric diagnostics and fixed scope facts only. This does
not use PHP or MariaDB, and does not establish installed-machine responsiveness,
remote latency, or monitor scanout. The native regression fixture also checks
exact root/sibling order, local-tail appends, interleaved insertion fallback,
late-parent attachment, cycle reachability and refresh selection/order. The
post-change run for source SHA
`8c2418344e2e6bf241eec08b2ed6fc9e4322f3b8`
([hosted run 43111401537](https://github.com/klusik/PHP_gallery/actions/runs/43111401537))
measured cold and warm display at 4,222.154 ms and 3,823.707 ms, with zero
`_ordered_index` calls across the 10,000-row traversal. Cold/warm mount p95 was
4.432/4.146 ms. First-row timings were 222.955/124.360 ms versus the baseline
186.106/119.967 ms, so these measurements do not show a first-row improvement.
Changed-tree reconciliation was 3,160.253 ms versus 3,185.736 ms. They are
synthetic hosted observations, not installed-machine responsiveness, remote
latency or monitor scanout.
The separate batch physical window retains 300 seconds and at most 256
operations, counts attempts and bytes once, and reports tail timing as unknown
below 100 single-send samples. Aggregated multi-send TTFB is not a per-request
sample; dispatch groups remain distinct from four-item GUI delivery slices.
`test_thumbnail_batch_session.py` tests session-level behavior through the real
capability state, page proofs, serialized worker, strict parser
and caller publication callback using only owned fake HTTP responses. It covers
one-request accounting, warm-cache no-HTTP behavior, proof mismatch, exact
unsupported fallback, auth refusal, malformed-wire disablement, carried
throttling, cooldown after exhausted transient retries and callback deadline
fencing with both transport gates released. It distinguishes transient cooldown
from validated server Retry-After and preserves the prior transport completion
event for viewer resumption. It also queues real foreground
listing/identity and upload session routes while a first thumbnail publication
is held, checks dispatch order between two successive batch reads at the owned
HTTP connection, and cancels a batch ticket waiting behind an incumbent gate
owner without starting HTTP. These are in-process fairness/cancellation checks;
they do not model server worker scheduling. No TeX manual impact: this internal
regression adds no user procedure, configuration or manual instruction. Its
compatibility cases exercise
the real legacy thumbnail GET through an owned fake HTTP connection for prior
gallery-list, upload/media and Admin-media grant scopes when batch discovery is
absent; an unexpected HTML 404 after negotiation remains a fail-closed batch
error without a single-read fallback. The exact JSON unsupported-capability
response retains its explicit optional-route fallback behavior. These fakes
prove client route selection and response handling; the separate archived-source
HTTP cohort is described below.
The
issue-scoped workflows delegate the Linux full WinApp run to
`php scripts/audit.php --suite=winapp` and the Windows partitioned run to
`php scripts/audit.php --suite=winapp-partitioned`.
The issue-scoped `thumbnail-batch-http` audit suite provisions an owned
localhost PHP CLI server and disposable MariaDB with the A1 synthetic photos.
It checks discovery, live authorization, framed bytes, shared weighted rates,
and synthetic 120-photo single/group timings. The existing PHP cohorts retain
one observation each and have no PASS threshold.

The same B2 owner materializes the `winapp/uploader` source and `winapp/VERSION`
from immutable commit
`1c1e2e9145cd92cb2f0ee731da5655c900d4d3e1` inside its temporary fixture and
runs that archived 1.0.10 `LinkingSession` against the current loopback PHP and
MariaDB instance. It verifies discovery with the batch capability advertised,
identity, gallery and media pages, an original-route public thumbnail GET, a
public refusal for a temporarily private photo, and an Admin read of that
private photo. An observer delegates to the actual HTTP transport and records
only route names, methods and statuses; the report requires three thumbnail
GETs and zero batch POSTs. Expected SHA-256 values come from two actual B2
single-route reference reads immediately before the visibility change. The
archived client cache roots point inside the owned
temporary fixture. This proves source compatibility for
that immutable client against the current fixture server; it does not test an
installed 1.0.10 binary, an older server, or a deployment host. No TeX manual
impact: this is an internal disposable compatibility owner and changes no user
operation or manual procedure.

The reciprocal B2 owner extracts the required PHP source closure from that
same pinned commit into the parent fixture, checks the 1.0.10 core manifest,
and starts it through a separate `GalleryWorkflow\Fixture` database and
loopback server. Its archived seed uses the archived migrations and scanner.
The current uploader source then discovers that server without
`media:thumbnail-batch-v1`, calls `LinkingSession.media_thumbnails` for the
two seeded photos, and verifies each published MIME and SHA-256 against an
actual reference GET from the old server. Its delegated HTTP observer requires
two original thumbnail GETs and zero batch POSTs. The sanitized B2 report
records the current client SHA and archived server source commit. The paired
cohorts provide source-compatibility evidence for those revisions when both
pass; they do not qualify installed binaries, other versions, or a
target PHP/FPM/proxy/HTTPS deployment. No TeX manual impact: these are internal
fixture assertions and add no user or developer procedure.

The `tools/perf/issue_362_b3_connected.py` child uses actual discovery, identity,
current media pages, `media_photo` and `LinkingSession.media_thumbnails` through
the owned loopback server. Its feature profile passed in exact-SHA run
[43111401537](https://github.com/klusik/PHP_gallery/actions/runs/43111401537).
Each cohort binds the first 120 ordered authorized
descriptors, recording pages and observed rows without claiming the gallery's
total size. Five isolated cache cohorts compare one cold/warm
single-read profile with cold/warm group sizes 8, 16, 24 and 32. The child
compares per-photo SHA-256 and MIME in memory, requires warm phases to use zero
new HTTP requests, and emits sanitized counts, body bytes, first-frame/ready
times and per-request numeric samples plus min/median/max. It emits p95/p99 only
for a 120-request sample; smaller batch samples retain null tails. Strictly
parsed passive Server-Timing metrics are kept as optional per-response header
snapshots, or null if unavailable. Those snapshots end before the body stream
and are not total PHP runtime or worker-occupancy measures. Histograms preserve
actual request group sizes, including the shorter final group. Cold means the isolated
client disk cache starts empty; discovery and proof binding are excluded, and
server filesystem/opcode cache state is not controlled or reset. The PHP owner
asserts exact photo-budget deltas of 600 IP/global and 480 account charges,
preserving the existing rate rules. These are client observations, not GUI paint or a PASS
threshold, and do not establish real-host latency, FPM, HTTPS, proxy, worker
occupancy or staging acceptance. Credentials travel only in a temporary child
environment and never enter report files. Failure artifacts retain bounded
numeric progress plus fixed check codes or allowlisted response diagnosis;
raw response data and exception text are omitted. Failures suppress private
fixture data; account loss is covered by deleting the owned account, while no role
downgrade is claimed. No TeX manual impact: this is an internal disposable
qualification owner and changes no user-facing operation or manual procedure.

The central `issue-362-c1-tree-http` suite is a separate current-SHA owner for
the existing tree-v1 route, using an owned copied app, disposable MariaDB and
localhost HTTP. It records three full/unchanged pairs at 500, 2000 and 10000
rows, then proves title/parent/add/delete revision changes, visibility-only
unchanged proof, exact-scope revision binding, and live grant/issuer/account
refusal. Its connected 403 case retains the client's approved gallery-list
scope while downgrading only the current server grant, so the refusal crosses
HTTP instead of stopping at a local scope precheck. The 401 child requires the
specific terminal grant-rejection type, an expired session and a started
request; the paired PHP observation records the actual response status. The
403 child requires a typed response error with the exact status. It checks the
real 10001-row and four-byte UTF-8 over-4-MiB refusals,
then reads only the first two 50-row legacy pages. It does not claim a fresh
complete 201-page traversal. A real WinApp `LinkingSession` child checks current
discovery, full/unchanged parsing, optional 503 fallback, and that 401/403 do not
fall back. The child reports only sanitized booleans and counts.

The owner retains cURL TTFB, elapsed time, body bytes and strictly parsed
allowlisted A2 `Server-Timing` numbers; missing or malformed values remain
unknown. Those header samples end before the body transfer. SQL time overlaps
model/tree work and must not be summed or subtracted. Three observations do not
establish timing tails. A report `rows` value describes the fixture population
for full/unchanged/overflow requests; overflow rows are not rows returned, and
legacy page observations use zero because their 50-row count is recorded by the
client proof. The hosted command is
`php scripts/audit.php --suite=issue-362-c1-tree-http`; it prepares and checks
the candidate in a separate Linux job bound to the exact source SHA and
immutable main merge base. Source SHA
`8c2418344e2e6bf241eec08b2ed6fc9e4322f3b8` passed the C1 tree HTTP profile in
[feature run 43111401537](https://github.com/klusik/PHP_gallery/actions/runs/43111401537).
This diagnostic does not qualify provider FPM, HTTPS, proxy behavior or
installed PhotosWorkspace 10k mounting. No TeX manual impact: it adds no user
operation, configuration or manual procedure.

Send `X-PHP-Gallery-Photo-Cache: 1` on a photo or thumbnail read and verify the
private 60-second response and `Vary` on authorization and the opt-in header.
Verify an authorized 304 refreshes metadata without rewriting the file.
Check a matching entry older than 24 hours, warm reads, updated content and
revocation. Exercise legacy eight-photo responses and the exact 64-photo
opt-in. Send `X-PHP-Gallery-Track-Cache: 1` for a complete scoped track and
check private opt-in, matching hash reuse, changed hash replacement and
hidden or removed track refusal. Omit cache opt-ins and check that JSON,
audio range and refused media keep `no-store`.
With a two-track playlist, verify manual local playback, preparation of
exactly the next track, handoff while disconnected, Stop and album-close
cleanup. Use Windows audio output and the macOS source application. Confirm
the shared cache keeps earlier photo entries, uses one byte and entry budget,
and evicts by access when it reaches capacity.

For Admin Photos, compare the ordinary link and newly consented rolling
`media:admin` link against an unpublished or NSFW gallery and direct photo.
Check a closed or revoked grant and cross-gallery photo requests. Inspect
the restricted binary's no-store response and the absence of a persistent
cache entry. Try a photo visibility change with the previous value, then
with a stale value. Refresh the source after a conflict or uncertain reply.
Check root and child creation under the existing creation intent and receipt.
The native create regressions inspect empty, pending and completed local
journals without exposing operation keys to the UI. Exercise an old completed
result from another site: the new request must wait for explicit local
confirmation, retire only that exact result and revalidate its current account
and direct parent. The earlier gallery must not enter the current site's tree
or become an upload target. Repeating the same title and parent must check the
existing result without a second create request. Pending work may receive only
a same-site/account status query; unknown results and failed acknowledgements
retain the journal. Change the selected parent during preflight and during
confirmation, close the card, and change the live connection: stale steps must
not dispatch. Inspect the safe diagnostic phase and exception category for
refusals, without raw exception text, operation keys, gallery titles or paths.
Approve Admin Photos over an existing saved rolling listing link. Verify the
same issuer and account, immediate Photos inventory and creation actions, and
renewal after restart. Exercise vault publication failure and retain the old
link. Check root and child creation from their toolbar controls, gallery rows
and blank photo space. Review the inline music action at narrow width.

Use a photo with indexed geometry, capture settings and GPS for Admin
Information. Check the photo's own gallery, wrong-gallery refusal, no-store,
and the gallery's map setting. Verify that public-only scopes cannot obtain
the detail response. Compare short and long details in the anchored card and
click the tree, a photo, blank space or the navigation rail to dismiss it.

Check that the manual refresh and a changed Admin revision show newly indexed
photos while retaining the current scroll position and unchanged thumbnails.
Check first-probe reconciliation, delayed responses after switching albums, and
retry after a transient failure. Close and reopen the app to verify tree state
for the same Admin and isolation between sites and accounts. During capture
inspect the pulsing rail and the filled target and hollow collapsed-branch
markers at desktop and narrow widths.

The disposable `app_linking_gallery_detail_test.php` fixture checks that a
saved `media:admin` grant delegates a valid batch once, while public-only,
revoked, stale and cross-gallery authority fails before delegation. It also verifies
that an already-issued exact `media:delete` scope remains usable. It records
delegation. Filesystem mutation belongs to the web Admin deletion owner. In WinApp,
confirm one photo and a selection, cancel a confirmation, and inspect the album
after an interrupted response.

Start Watcher from the chosen Photos gallery and from the Watcher rail menu.
Queue a deferred gallery search during preparation and check that the Watcher
receives its start result first. Check the Watcher panel's refusal feedback.
Verify the displayed destination, configured folder, active REC indicator,
and successful upload with the exact capture key. Try a mismatched gallery,
grant, expired key, and stale close after replacement. The final write
admission must recheck the key. Finish a game without making reports and
finish a captured simulator flight after exiting the simulator. Verify the
queue drains, available flight reports are saved locally, and the capture
key is revoked while Photos can still use the site link. Exercise an
uncertain close and a retry against the same key generation.

Return to an earlier album with an expired disk thumbnail. A matching strong
validator from the current authorized metadata must let the grid use the
cached bytes without another binary request. Exercise a changed validator,
a missing validator on an older server, and a gallery that is no longer
public. Compare cloud, partial and downloaded cache indicators against
current catalogue and local-file coverage.

## Web lightbox HDR transition qualification

`tests/lightbox_race_browser_test.mjs` serves the test-only assets in
`tests/fixtures/lightbox-hdr/` through its isolated loopback server and renders
them with the production lightbox CSS and module. Its cold, warm and zero-speed
manual fullscreen journeys start from ordinary preview-first viewing. They
record incoming and live source URLs, decode dimensions, frame geometry,
opacity, blend mode, clipping and transform during presentation. The
original-first cases require the exact original for both the transition and
the committed image, even when a preview's decode finishes later. The
five-choice manual control is tested with slideshow disabled. The zero-speed
path commits without an animation cover.

The progressive journey requires a decoded preview to commit while the
original's HTTP response is held. Releasing it must install the exact HDR
source even when the preview and original have equal dimensions. Assertions
preserve stage geometry, zoom and pan, photo identity, and a single photo-open
event. A failed original retains the successful preview. The fixture also
switches between manual fullscreen and slideshow while the selected photo is
preparing, exits during download and decode, and verifies that a late result
cannot replace a reopened photo. While targets are held or fail, the
caption and source gallery stay tied to the last committed photo.

The high dynamic-range media query cases preserve the fade with either an
HDR or SDR original. The incoming image remains opaque with normal source-over
blending while the outgoing stage group fades. The same decoded node becomes
the live image. Browser resource entries report media request bytes and
durations. These are bounded source and compositing observations. Physical
HDR output requires independent display evidence.

The cropped/original screenshot owner pauses and captures the actual outgoing
stage opacity transition, then captures the incoming image with the outgoing
stage fully covered, and finally compares the live committed frame. Its raster
samples also retain mixed-aspect crop edges and the opaque fullscreen backing.
It observes the real prepared node and requires no extra clone decode. Headless
SDR pixels can diagnose SDR layer composition; they cannot establish HDR
headroom on a physical display.

Run the web browser owner in hosted Chromium. It can verify image identity,
load/decode readiness, CSS transition geometry, SDR screenshot pixels and close
cleanup. It must not describe a successful decode, `dynamic-range` media query,
or SDR screenshot as proof of HDR output.

## Issue #510 baseline browser observations

The before-change owner reproduction used Chromium 156 on Debian, headless SDR,
at a 1440×900 viewport, with the synthetic Ultra HDR gain-map JPEG and paired
SDR fixture. Cold manual navigation sampled the SDR full source underneath an
SDR preview transition at 6 ms, 60 ms and 110 ms. The preview remained alone at
176 ms; the full gain-map source was promoted at 327 ms. With the full target
already decoded in the browser cache, the transition still used the preview at
5–109 ms, displayed it alone at 142 ms, and promoted the full source at 275 ms.
Automatic presentation used the exact full JPEG URL at the transition samples
from 510 through 1,027 ms and retained it after commit at 1,176 ms. Each manual
or automatic probe recorded four media requests totaling 24,268 response bytes.

A same-byte, source-fixed compositor probe sampled 5×5 near-white screenshot
patches alone/mid-transition/after commit. In headless SDR, production
`plus-lighter` measured 246/245/246 per channel for both the gain-map JPEG and
the paired SDR base. Normal blending measured 246/186/246, showing midpoint
darkening in that specific test composition; removing figure isolation,
`will-change`, equivalent clipping, equivalent centering transform, and HUD
backdrop filters kept 246/245/246. Disabling opacity transition produced
246/246 without a midpoint. These SDR pixel values diagnose source/layer and
blend behavior only. They neither establish that the user's physical HDR
output was toned down nor prove which compositor stage caused a physical
brightness change. The before-change evidence supports the narrower finding
that manual fullscreen selected a preview for its transition and promoted the
full source later, while the slideshow already prepared the full source.

The outgoing-stage fade for issue #510 was measured separately with the same
bytes and source-fixed geometry. In headless SDR, the sampled gain-map and
paired SDR patches each remained 246/246/246 alone, mid-transition and after
commit. The incoming image remained opacity 1 with normal blending while the
outgoing stage group reached opacity 0.575. The Chromium run established SDR
layer ownership and pixel behavior. Physical HDR output and display headroom
require separate measurements.

For physical qualification, use the same test media and current production
build on a gain-map-capable HDR/EDR display. Record the OS, exact browser and
version, display model and HDR/headroom setting. In Safari/WebKit and Chromium,
compare the synthetic SDR source and the exact same full Ultra HDR JPEG rendered
alone, during manual fullscreen fade, and after commit; repeat with the
automatic presentation transition. Record observed image source, transition
duration, visible frame geometry, compositor/display mode, and whether the
highlight patches remain extended above SDR white. Compare the production
outgoing-stage fade with an atomic full-source presentation. The current path
keeps the incoming image opaque with normal blending and no `will-change` hint;
inspect the OS/browser compositor and HUD/backdrop filters without changing the
incoming image's source, opacity, blend mode, or DOM identity. Repeat on an SDR
display as a control. Headless results cannot replace this step; if the display
or browser is unavailable, report physical HDR output as **BLOCKED** or
**NOT RUN** and retain the exact blocker.

Open the native lightbox viewer with a compatible HDR source and an EDR display on macOS.
Check the same-window AppKit surface and extended image headroom before and
after fullscreen, zoom, pan and control reveal. Check SDR fallback with an
SDR source or display. Verify the wheel or trackpad zoom, 0 reset, movement
reveal and timed hide. Start a configured presentation from the grid and
verify fullscreen, automatic advance, automatic music and manual pause or
track changes. Compare contextual panels at desktop and narrow widths,
including an outside click, Escape, and macOS Control-click.
Deliver both a legacy wheel notch and a packed Tk TouchpadScroll event over
a thumbnail and in the photo overlay. Verify grid movement and zoom in both
lightbox modes. Check that unchecked cache coverage has a dotted-circle icon
and changes automatically as authorized photos are loaded or preloaded.
The native Tk fixture reclaims destroyed widget cycles on the Tk owner thread
between tests so finalizers cannot consume the cover worker's readiness deadline.

Drive at least 125 photo or thumbnail requests within the same rate window
and verify that the catalogue and media metadata still load. Include conditional
GETs. Separately exhaust the photo budget and check the 429 response, bounded
`Retry-After`, the photo viewer's rate-limit message and recovery through Retry.
Verify that anonymous or invalid photo requests still have bounded admission.

On MAMP with Apache `mod_fastcgi` and no `mod_rewrite`, check that approval
finishes code exchange and that the subsequent bearer requests verify identity
and load galleries. The gallery's `.htaccess` must pass the linking
`Authorization` header through the CGI environment without global Apache
changes. A similarly named client header cannot replace `Authorization`.

The focused disposable MySQL 8.0.44 HTTPS protocol run covered anonymous start,
login return, signed-in start, origin/CSRF, refreshed consent, duplicate
handle and decision, wrong state/PKCE, one-use exchange, identity, gallery
listing/cursor, denial and revocation. Certificate validation was scoped to
the test Python process. The actual consent view was also rendered in the
internal Codex browser at 1000 and 360 px, with no visible code field or
horizontal overflow and 44 px narrow approval/cancel targets. This was a
render fixture, which also observed the automatic same-origin POST with the
expected handle/CSRF fields and no referrer. The owner waived local browser
HTTPS after a trust refusal.
Installed Windows browser/GUI and deployed acceptance remain separate.

The existing disposable real-database HTTP workflow covers the discovery
envelope and assertions for anonymous GET, no-store/nosniff/content-type
headers, bodyless HEAD with matching representation headers, rejected POST,
and the same query
route under a simulated installation mount. It also compares the response
while an Admin session is active and exercises the existing upload API using
valid and invalid gallery-scoped API keys. Exact JSON equality excludes
additional identity, gallery or credential fields. It predates the M1 handoff
and does not cover request-handle session binding or approval. The mount is
simulated by the isolated router; it does not establish behavior for every web server or
rewrite configuration.

Existing linked target selection is enabled for admitted local Windows and
macOS profiles. The native macOS regression covers a first Watcher settings
save, activation, restart without a live token and refusal after loss of one
mode record. Created-receipt application has its own gate. The source fixtures in
`test_app_linking.py` exercise a refused profile before network verification,
fresh selection, explicit disabled branches, receipt retention and delayed
callback guards. Neither local mode checks nor the profile gate control older
incompatible processes.

Linked upload state validation covers the narrow live-success transition from
the exact write-ahead uncertain failure for the same positive attempt and
unchanged item identity/hash, with no prior receipt, one uploaded image, a
nonnegative scan count and server-validated fresh insertion identity. Other
state regressions remain refused; unknown/lost replies and hash or inventory
observations do not clear uncertainty. These source checks do not establish
installed-client prevalence, mixed-version behavior or exactly-once delivery.

The disposable M2 HTTPS protocol fixture exercised two manual Import items and
one Watcher item through the actual PHP/MySQL 8.0.44 upload pipeline. One
server-stored upload reply was lost; matching inventory did not confirm that
request, cause a resend or remove its source. The original source and ZIP were
retained. Explicit review defaults to No, preserves the unknown marker and
blocks the same path or bytes after restart. Import excluded a copy of those
bytes during a new preflight and confirmed one fresh original in the same
gallery. This is disposable fixture evidence; deployment and installed Windows
GUI acceptance are separate.

The WinApp manual-import FIFO regression uses the actual preflight owner and
`ManualUploadThread` consumer with the saved Watcher source-deletion preference
enabled and a successful upload boundary. It requires a confirmed terminal
item while the selected original bytes remain on disk and the shared saved
preference remains enabled. `test_flight_watch_drain.py` retains the separate
Watcher control for exact-snapshot deletion after a confirmed fresh upload and
source retention on inventory match. These source fixtures do not establish
installed-client prevalence or live-gallery behavior.

Tk Import uses cached FIFO health in its existing status poll. Its regression
checks a localized inventory reason and retry time, automatic clearing and
preservation of Pause without a job write. The Qt native timer test checks the
same status lifetime and preserves a later explicit Cancel. The shared consumer
test verifies that identical retry faults advance the durable deadline while
emitting one Activity warning, and that a changed fault remains visible.

The accepted Import state tests inject full-snapshot capacity and file-sync
refusals into initial admission, later job saves and the shared legacy Watcher
merge. They compare the previous bytes, verify binding-first ownership and
retry under the same evidence. The repeated history case runs the real store
and binding owners with large synthetic jobs and records the saved snapshot
sizes and cumulative bytes. This measures the ledger's writes. The separate
FIFO and restart fixtures exercise dispatch and physical owners.

The Tk and Qt updater regressions hold the actual preparation callback while
the native event loop progresses and the existing progress indicator uses
its indeterminate mode. The Tk path verifies failure cleanup. The Qt path
verifies that one successful handoff clears the indicator before exit.

The Windows-only mode fixture uses the real Credential Manager and a temporary
config: explicit linked selection, unchanged saved API key, refused switching
during work, disconnected restart, verified reactivation and explicit legacy
return. A unique synthetic refresh credential tests native storage and cleanup.
The local profile test admits a fixed local drive and refuses unsupported path
syntax and an actual junction ancestor. Process tests separately cover
contention and stale target leases. At `4fcdd4b5`, BASIC `42103334038` and
WinApp `42103333699` passed: 740 Windows and 727 Ubuntu tests, with 2 and 15
platform skips respectively; the native mode, vault and junction tests passed
on Windows.

The unintegrated `test_upload_mode.py` source uses in-memory vault and native
API doubles to exercise mode record validation, matching evidence, interrupted
publication, lexical profile binding and reviewed-generation comparisons.
The separate `test_mode_admission.py` source covers local parent and child
leases, stale views and uncertain transitions. Neither source repairs or tests
the current runtime fallback after restart. The fixed credential namespace is
not multi-profile safe; compare-and-publish requires cooperating metadata and
work-admission leases. Loss of both records cannot be distinguished from an
unmigrated profile, and matching rollback of both records cannot be detected.
Windows APIs and Windows tests have not been executed for this foundation.
Discovery refusals use an existing warning surface without displaying a
completed thumbnail progress bar. An isolated synthetic response was rendered
with local assets at desktop and 360 px widths; this did not exercise an
authenticated Admin request. Source fixtures describe the failure display.
Organizer fixture sources cover reservation refusal and retention of a new
destination after a failed or uncertain move; they do not prove a filesystem
fence after connection loss or against external writers.
An isolated synthetic organizer error was also rendered at desktop and 360 px
using local assets: its message and log remain visible without a completed
progress bar. This did not exercise an authenticated Admin request.
Trash-move fixture sources cover reservation refusal before sidecar, filesystem
or catalog changes, and the legacy-schema path; mixed deletion remains outside
this guard.
The unintegrated `test_linked_target_verification.py` source covers fresh
identity, exact scope and bounded gallery verification, including cancellation;
it does not activate an upload target or replace server authorization.
The `test_mode_coordinator.py` and ConfigStore integration sources
describe evidence comparisons, failed publication, admission and anchor
updates through the existing config owner. Their presence does not qualify
Windows storage behavior. The `--once` source fixture uses the actual ConfigStore
port and coordinator with a synthetic vault to check legacy admission, UNC
absence, linked/unknown/first-setup refusal, lease lifetime and cleanup. It
does not run Windows APIs or prove cross-process fencing; GUI workers still do
not use this mode guard. Source fixtures cover endpoint attempts and redirects,
including changed evidence and refused API-key redirect destinations. Actual
Windows qualification remains open.
The ConfigStore fixture also covers original `--config` spelling before `Path`,
path-owner substitution, dot and traversal aliases, and UNC legacy absence
without accessing a network share. `Path` callers cannot recover spelling lost
before construction. These checks do not establish Windows filesystem identity.

The AI heartbeat fixtures hold a synthetic request in flight while signaling
stop, check that the parent worker and background-work guard remain active,
then release and join it. A failed heartbeat start cleans up the owned temporary
directory without joining an unstarted thread. Stopping waits for the actual
heartbeat request; blocked HTTP or DNS can extend that wait beyond a socket
timeout. These source fixtures do not establish deployed network behavior.

Flight delivery source fixtures cover incomplete or duplicate-key status,
contradictory receipt size, changed PDF bytes and a 422 after possible server
publication. They require passive status reconciliation without resending the
PDF and retain the local file and unfinished plan when confirmation is absent.
The shared digest owner bounds streamed reads even when the file grows; fixture
sources also describe digest changes between capture, delivery and receipt.
An already recorded plan receipt is historical: its use does not recheck that
the document still exists on the server. A later explicit retry begins with a
status request. Source fixtures do not qualify Windows or deployed behavior.
The separate flight transport now accepts a caller-supplied admission check
before each request; source fixtures cover refusal before capability, status,
upload and reconciliation attempts. GUI flight workers supply a captured
configuration and mode lease for remote reports. Revocation is temporarily
refused while its asynchronous acknowledgement is not safely coordinated.
Synthetic macOS Tk views covered the refusal and disabled watcher deletion
control at wide and narrow widths; they did not exercise Windows APIs.
The experimental pgu journal and its source fixtures are unintegrated.
Crash-lock recovery, partial-history loss and exact sent-byte binding remain
unresolved; no restart or Windows qualification is claimed.

The `test_config_snapshot.py` source exercises an
immutable private configuration snapshot, missing versus unavailable input,
preservation of legacy and unknown values, stale identity or contents, and
staged-write failure. Unowned JSON values retain their exact source bytes,
including nested numeric representations. `test_redesign.py` also describes
the active ConfigStore migration, ordinary save, stale selection, first-run
and refusal of damaged configuration before GUI and command startup. Its
4 MiB bound, single-link policy and positive
device/inode requirement can reject existing configurations; prevalence is
unknown. Parent aliases, Windows reparse points, concurrent noncooperating
writers and power-loss durability require separate qualification. No tests have
been run merely by adding these source fixtures.

The workflow is functional coverage only when it actually runs against the
candidate's prepared runtime plan and disposable database. BASIC checks syntax
and changed declaration documentation; it does not run this workflow. A live
HTTPS deployment, actual subdirectory installation and end-to-end native client
remain separate qualification. Discovery always reports full linking
unavailable while the experimental authorization and consent flow is being
qualified. The separate `gallery:read` scope and detail response require
their own real database, HTTPS and Windows coverage; source assertions alone
do not establish those results.

The WinApp recovery-probe source fixtures cover one uncertain journal marker,
the user-supplied byte count, exact server envelopes, current identity and
lease checks, and unchanged upload history. A `present` observation is not
proof of the original transaction or database registration, and `unknown`
does not prove absence. These fixtures do not establish actual Windows, deployed
HTTPS, concurrent external filesystem or power-loss behavior.

The gallery-editor handoff fixtures bind the current Photos session and exact
installation, validate numeric gallery IDs and keep credentials out of browser
URLs. The browser drawer fixture covers subdirectory mounts, signed 64-bit
IDs, malformed/repeated navigation hints and preservation of the dashboard URL.
For desktop acceptance, invoke Edit gallery from the tree and a gallery card,
confirm the exact gallery's existing right editor panel, check desktop/narrow
layout and Escape, and verify an unauthenticated browser reaches normal Admin
login. An older server may show its ordinary full-page editor.

Gallery preload fixtures exercise ordered pagination, local-body reuse,
eligibility/no-store handling, cancellation, throttling and a final cache check.
Thumbnail-only fixtures cover 265/564 photos on valid 64-row and legacy 8-row
pages, current/warm/missing cache, blocked listing feedback, failed-write
receipts, foreground interruption and retry. File witnesses preserve exact
key/pool/identity/size/timestamp checks. Publication and verification both
capture mutation timestamps through opened descriptors: Windows path metadata
can expose a different creation/change-time field. The real-cache and receipt
fixtures require a positive unchanged witness before testing replacement or
same-size corruption. No-store and failed writes cannot claim
completion. Phase/counter benchmarks are synthetic, with no runner-speed
assertion or claim about deployed hosting. Cache operation fixtures compare
265 writes over small and multi-thousand preexisting pools using exact
scan/stat/hash/sort counts. Separate small and large benchmark classes retain
the complete 100-entry and 3,072-entry seed cohorts, each with its own full
265-write indexed batch and 265-write legacy scan/sort comparison. The
cohorts write independent `thumbnail-cache-measurement-small.json` and
`thumbnail-cache-measurement-large.json` artifacts, with no shared aggregate.
Recovery, replacement, shared quotas, pin/unpin and reparse refusal use
disposable directories. Actual no-follow path calls are counted separately
from index accounting and directory-entry observations, with a nonzero
instrumentation assertion;
`thumbnail-preload-measurement.json` records real session/cache paths with a
stubbed authorized transport. The latter cannot measure TCP/TLS or hosting
latency. Native Tk checks inspect the full
progress geometry/value/maximum on desktop/narrow layouts, activity during
waits, anchored storage settings, focus/Escape and independent inspector width
through hide/resize/restart. Windows screenshots use existing test artifacts
when desktop capture is available. Installed performance, hosting rendition,
transient motion artifacts and real Watcher concurrency remain agreed live tests.
The shared-header implementation additionally requires an installed narrow
layout check immediately left of Watcher status with ordinary and Keep preloaded
data present, visible foreground
contrast, an anchored card on every tab, and clear separate current-process RAM.
Exercise a recent album return while metadata transport is blocked: its session
snapshot should render first, then reconcile all server-returned rows without
rebuilding equal tiles. Refreshed proof times must replace old times. Observe
large JPEG fallback thumbnails before RGB conversion and retained reads without
an ordinary duplicate. Retained accounting must count legacy media honestly,
reuse unchanged directory totals and remain unknown on incomplete scans.
These later paths and macOS RSS have not received a fresh runtime qualification.
The user reported that two photos felt fast while the rest remained slow; this
is a symptom report, not a controlled performance result. macOS acceptance of
the downloaded-full-snapshot path remains open and must verify the same-account
metadata refresh and no-full-binary-request behavior before claiming benefit.
Admin preload reuse must exercise an actual authorized metadata page followed
by cached private-key thumbnail bytes, without a binary request while the exact
proof is current. Normal full HTTP/cache reads and explicit preload retain their
own 60-second body-age policy and authorized 200/304 revalidation. Separately,
the full viewer may explicitly request a downloaded snapshot: after a fresh
authenticated catalogue proof, verify the same issuer, account, gallery and
photo, saved full-media intent and the file's body digest, then prove that a
body older than 60 seconds displays without a full binary GET. When catalogue
proof expires, refresh the metadata page for the photo group without fetching
the full body. Missing or corrupt files return to the ordinary server read.
Do not change `stored_at` or HTTP freshness. Keep the snapshot option disabled
by default, off for thumbnails and off in the full-preload worker. Session
renewal, known rejection, local opt-out, wrong account, stale authorization,
absent capability and NSFW-ineligible rows must refuse the shortcut. A changed
thumbnail validator must still refuse ordinary thumbnail reuse; the saved full
version has its own body digest and may remain older until explicit Preload.
Native decoded keys and visible-priority keys must use the same private account,
validator, metadata time and row proof epoch. No stale private entry may fall
back to its raster storage timestamp. This uses the existing grant/API and adds
no offline access or web capability.
Cached return must not perform marker I/O on Tk. Compare cold requests with
the supplied 29-tile macOS snapshot's 58 requests; do not call the two duplicate
diagnostic reports independent before/after measurements.
Known catalogue 401/403/404 responses must clear both the prior gallery proof
and its recent-page snapshot. A new first page must not retain proof for rows
deleted from the refreshed listing.
Cold-view coverage must request the negotiated Admin binary representation
and persist ordinary account-bound thumbnails without granting full-media
intent. An unrelated gallery pin must not bypass the ordinary quota; no-store
responses and full images without opt-in must not be persisted. Validate binary
length/framing/validator/body refusal stages as fixed safe facts. A newer actual
ledger proof with the same strong validator must permit an older mounted
descriptor to use fresh full bytes; absent, changed or stale ledger data must
refuse reuse. Full preload must revalidate an existing stale detail rather than
treat physical existence as a current hit. Final physical coverage stays separate.
Selection must supersede active detail/prefetch work and queued refresh; adjacent
lightbox prefetch must lead remaining grid work after foreground/audio. Closing
or switching views must withdraw cancelled session-gate tickets while an active
request remains admitted. These follow-up cases have not been runtime-executed.
The thumbnail return-cache fixture must read persisted bodies through the new
cache reader and cover missing/corrupt bodies, revoked access, changed content
and account mismatch. The Windows dense 21:9 scroll fixture renews expired
proof, confirms no additional media reads, forces RAM eviction, then confirms
the same content is read from disk. Its retained JSON records actual writes,
binary requests, RAM/disk hits and return durations on the hosted Windows
runner. Synthetic media and temporary storage do not establish acceptance in
the user's installed runtime.
Cover matching active prefetch adoption with a single media request, repeated
selection of a live detail, and different-target cancellation. Full preload
must publish confirmed cached photos during transfer, with zero for bodies
whose publication was not confirmed. The storage worker must coalesce cache
events, publish ordinary totals early, preserve known retained totals through
partial results and keep its original idle cadence. Detail/prefetch diagnostics
separate disk, network, 304 reuse, encoded bytes, RAM hits and prefetch adoption.
Saved-key lifecycle fixtures separately assert Stop retains the key and explicit
Finish captures revoke authority, checks each network attempt and retains its
lease until exact operation/config-generation acknowledgement. Real ConfigStore
tests cover atomic sole-work handoff, stale events/new credentials, outstanding
peers/children and failed persistence. Server-confirmed revocation with uncertain
local cleanup remains an error; no live gallery key is revoked by these fixtures.
Admin preload coverage must include a real persisted private-body round trip,
the separate issuer/verified-account namespace and saved intent, conditional
revalidation before private display, expired/revoked links, ordinary no-store
browsing and old-server compatibility. Server cases retain the public validator
contract and refuse malformed preload headers, NSFW photos, NSFW ancestors,
missing ancestry, cycles and unverified schema. Retry-After coverage checks
bounded delay, retry exhaustion and cancellation without raising server limits.
Progress counts photos rather than their two stored renditions. A successful
download attempt does not imply full coverage after ordinary LRU eviction.
Cache fixtures pin one exact issuer/gallery across restart, pressure the
ordinary item/byte quota, reject unsafe paths and preserve retained originals
when an unpin copy fails. Retained files do not consume ordinary inventory work.
The Windows identity regression models a directory-entry stat with inode zero;
retained cleanup captures direct no-follow path identities and preserves the
same-file comparison against opened handles.
Native UI test test_storage_quota_applies_on_selection_without_save covers
immediate successful selection, save failure retaining the prior value with an
inline error, and the disabled serial selector. Native UI coverage must observe
icons without opening Information, preload
progress/cancel, persisted Keep preloaded, and returning an album to normal
cache policy. Use an existing test gallery and avoid unrelated cache deletion.

The WinApp destination-admission fixture exercises a complete local upload
snapshot above the former 16 MiB read-only ceiling. Within the shared 256 MiB
state envelope, an unfinished import retains its exact binding. The fixture
admits that binding and refuses another one. This portable regression does not
exercise the real Photos gesture, key issuance or the Watcher upload. For the
Windows desktop check, use an approved Admin upload link and a disposable
watched folder. Create a synthetic image after REC begins, confirm its exact
gallery and checksum, finish the capture, then confirm queue drain, key closure
and continued Photos access before selecting the next gallery.

Watcher preparation fixtures cover immediate busy feedback, background initial
folder capture and exclusion of preexisting screenshots. Exercise Stop and
interruption during preparation before claiming that recovery cannot admit
historical files. Startup failure coverage also distinguishes an error after the
worker became live, which must retain the linked target and Flight owner, from
a genuine pre-start failure, which releases the unstarted target and stops only
the newly opened Flight. The live-worker case publishes a sanitized status and
does not expose the wrapper exception. Finish progress must have a phase and
activity indicator on its first visible frame, including before pending-plan
refresh.

Windows source-deletion coverage must compare the source captured before the
send with the native opened file after acknowledgement. Verify successful
same-file deletion, explicit-off retention, replacement/change, hardlink/reparse
and native-open failure. An inventory skip or uncertain response must retain
the source. Use synthetic files in an owned folder for a desktop upload and
confirm both the server image and local disappearance. These checks do not
qualify manual-import/ZIP deletion or source deletion on other platforms.

The activity-writer fixture verifies ordering, bounded retained history,
background execution and a final flush while preserving upload and job
sections. Persistence failures produce a fixed message without source paths.
Desktop startup and Finish checks should include a substantial existing state
file, because repeated synchronous recent-event writes can otherwise hide the
new progress feedback behind the Windows unresponsive-window state.

The disposable HTTPS/MySQL protocol run created an unpublished child through
the native journal, withheld a completed reply, recovered the original receipt
with status after restart, and reissued the same key without a duplicate. The
freshly verified target accepted an actual image. A separate no-dispatch case
returned unknown status until explicit resume sent the same saved key. The
Windows fixture joins the real receipt lease to native config and mode storage;
its network calls are doubles. It refuses a forged receipt and observes a
disconnected restart with the original key and receipt intact.

The
`app_linking_gallery_create_owner_test.php` source is intended for the owned,
serial disposable database and filesystem fixture. It checks preservation of
existing gallery identities, URLs and revisions, refusal of collisions and
catalog drift, model guards after a transaction ends, unpublished and access
defaults with an empty schedule, stale receipt after a title or parent change, and a
rolled-back filesystem write with an unresolved operation claim. The narrow owner's
10,000-row catalog admission limit includes the proposed gallery; slug search
checks at most 128 candidates. These counts are not time bounds. The fixture
also exercises an occupied slug at a one-candidate boundary. Client regression
sources cover retained receipt acknowledgement, exclusive staged publication,
replaced or multiply linked staging, cleanup uncertainty, restart with the
same key, and fresh server status before created-target selection. The linked
create and UI fixtures also check that a stale receipt from an earlier intent
cannot acknowledge or select a later operation with identical gallery fields;
the local handle does not display the operation key. Target handoff rechecks
that binding under the local profile lease after the separate server status
request. The server can change after that response. Slow local filesystem
operations in this synchronous handoff can delay Tk. When target-change
notification fails, the internal target and gallery are restored, but an
already invalidated preflight or stale display may remain. The fixtures do not
prove exclusion of unrelated filesystem writers or qualify actual Windows,
hardlink behavior or directory durability after power loss. These source
assertions have not established a real deadlock,
concurrent revocation, deployed HTTPS, Windows recovery or power-loss result.
Exact-candidate hosted execution and platform-specific verification are still
required before relying on creation in a deployment.

The visibility scope is enabled on exact candidate `8de8e50a` after BASIC
`42107055888` and WinApp `42107055797` passed. Older servers do not advertise
the optional permission. Each change requires explicit approval and fresh
confirmation; stale revision and schedule conflicts refresh read-only and do
not replay the mutation. The linked-create policy and owned database fixture
cover exact revision advancement, scheduled-publication refusal, unchanged
gallery columns and sidecar preservation, plus refusal of ambiguous keys,
symlinks and truncated staging. The visibility recovery regression uses the
actual locked gallery row for its v2 marker fingerprint. It checks reviewed
pre-commit restoration, stale fingerprint and sidecar-drift refusal with bytes
retained, and post-commit repair from the private sidecar to the committed
target; both repairs retire the marker without changing the database revision.
A disposable HTTPS PHP/MySQL 8.0.44 run additionally covered public, private and
unpublished values, fresh GET verification, stale Admin revision and schedule
refusal, password/unlisted/NSFW preservation and interruption on both sides of
commit through exact-fingerprint CLI recovery. Installed GUI, MariaDB and
deployed behavior remain unqualified. See `docs/APP_LINKING_PHASE_0.md` for the
recovery boundary and remaining acceptance.

The earlier separate media reader used temporary `media:read` consent and
optional `presentation:read` consent. A browser render fixture passed at
desktop 1000 px and narrow 360 px for both permission descriptions and 44 px
narrow actions. The disposable HTTPS protocol fixture verified thumbnails,
paging, permission
denials, ETag and WAV bytes with an authorized range. In the first native Tk
run, the displayed image was correct but the test expected RGB instead of
RGBA; the test now checks every channel. The Windows audio fixture attempts
silent WAV playback and reports a specific skip if there is no output device.
The native Tk tests passed on Windows at `1844648a`, with the audio-output
fixture skipped because that runner had no device. The media gates are enabled.
The feature retains existing authorization and HTTPS policy, pages at
most eight direct public photos, limits each binary to 16 MiB, and exposes at
most 32 visible MP3/WAV tracks. See `docs/APP_LINKING_PHASE_0.md` for the
ancestor and visibility restrictions.

Current WinApp gallery and shell coverage runs through Qt in the complete
`winapp-partitioned` suite. Photos widget, media and lifecycle behavior is
covered by `winapp/tests/test_qt_backend.py` and `test_qt_hdr.py`; framework-
neutral linking, cache and preference behavior remains under its existing
test identities. The retired Tk widget and screenshot suites are not active
selectors or substitutes for the complete Qt run.

The database-only rename preview and journal regression uses real lightweight
SQLite model queries without an available gallery filesystem. It covers empty
initial filename/ID lists, 50-row details, 500-ID candidate pages, naming/no-op
semantics, session isolation, expiry, chunk integrity and reading a later page
without inspecting earlier chunks. The path-map model must preserve a caller's
open transaction and support its rollback. The linked edit fixture runs the real
physical mover on an owned directory with a child/photo and distinguishes a
confirmed rollback from post-commit sidecar uncertainty.
Its timestamp/slug helpers come from the actual owner; shared policy declarations
load once through their canonical dependency even in the copied report fixture.
Report reclamation is observed across separate unchanged bounded opportunities,
with unrelated files preserved. Writer guards pin both complete move signatures:
the unchanged public declaration and its explicit owned-only deferral default.
The linked edit fixture also uses the actual revision/writer services and models;
SQLite adapters replace only MySQL advisory SQL primitives and verify balanced
acquisition/release across terminal outcomes. Existing disposable MySQL owners
retain actual cross-connection locking qualification.
`admin_media_renamer_browser_test.mjs` renders production PHP views and executes
the production client in disposable Chromium. It checks lazy reads, bounded
pagination, retry, stale-response cancellation, explicit confirmation, unchanged
15-image batches, report replacement and exact server mutation/context retention.
Desktop/narrow screenshots are retained under `cache/test-audit/`.

The folder-cover native fixture writes through the real linking/cache pipeline
and creates a new shelf/session/cache object before proving disk reuse without
a second binary read. Another fixture blocks the first metadata refresh while
requiring all visible authorized cached covers to appear. The actual image
pixel rectangle must retain every selected ratio inside the folder frame.
Portable coverage tests legacy server negotiation and the real host bridge's
local per-gallery divider save across host reconstruction and identity changes.
These checks do not launch or qualify the user's installed app/server.

The native saved-flight fixture captures the direct PDF actions with Watcher
active, the narrow filtered catalog with Watcher off, and the multi-revision
picker under `cache/test-audit/saved-flight-reports/`. The portable recorder
and delivery fixtures replay missing zero-coordinate positions, stationary
preflight, explicit revision selection and retry of already retained PDFs.

The supported desktop uses Qt component and surface styles from
`winapp/uploader/qt_theme.py`. The complete Qt gallery suite covers responsive
layout, keyboard navigation, detail views, slideshow, cache behavior and
Watcher handoff. Transport and policy behavior remains covered by the
framework-neutral `test_app_linking.py` and related cache suites.

The storage quota fixture uses the application's padded outer surface,
header/status nesting and a separate Photos workspace. It keeps one storage
panel open through desktop, narrow and restored desktop layouts, with long
Czech values and content growth/shrinkage. It checks the panel's client-area
right alignment, every mapped descendant's right edge, final displayed values,
immediate quota persistence, Escape/focus return and outside-click dismissal.
Windows captures remain in the existing `photos-storage-compact-*.png`
diagnostic artifacts. These isolated Tk checks do not exercise an installed
application or the user's cache.

The native Photos owner drives root and child creation through the real
asynchronous context and invokes the actual gallery or Watcher-rail button
without acknowledgement or another catalogue request. A recovered receipt
reaches the same action. The ordinary failure form retains the draft and only
offers Create; desktop/narrow geometry and screenshots are retained in
`photos-create-retry-*.png`. Dismissal before admission cancels the captured
dispatch and repeated submission cannot replace an active gate.
Portable journal and manager fixtures retain unrelated legacy pending bytes,
isolate request paths by site/account/title/parent, recover a lost reply through
one original-key status read, and resume only the original exact request.
They also cover automatic consumption and local cleanup failure without
misreporting confirmed server success. Existing file-identity, stale receipt,
lease, authority and server-refusal tests remain required.
An equal descriptor replaced during catalogue renewal keeps its open action
usable; a descriptor whose values changed is refused. Negative cases cover
cached-only, removed and replaced rows, expired or changed sessions, lost upload
permission and an unavailable host callback. Refusals remain in the anchored
card; Windows desktop/narrow screenshots are retained. Late creation receipts
cannot publish rows or freshness into a different or expired session.
These cases use synthetic server responses and a captured host callback.
Hosted WinApp diagnostics execute them on Windows; BASIC checks only source
contracts. Installed-client capture and real server creation/upload remain
separate acceptance.
The same native owner checks that an immediate cache probe cancels its pending
delayed callback before clearing the timer reference. Closing the workspace must
leave no obsolete Tcl command scheduled on the surviving root.
Catalogue progress fixtures retain renamed/new rows together with previously
known unmounted children, round-trip that partial state through the real disk
cache, and preserve it after a later page failure. A controlled serialized
writer must finish its newest accepted snapshot after UI/session cancellation.
Creation during full-tree mounting must preserve unmounted confirmed titles
without restoring a row absent from that complete response.
The native tree refresh fixture holds an obsolete request across repeated
toolbar activation, injects a late queued result, then checks updated names,
changed parents, complete-pass removal, preserved selection/expansion and the
same photo viewer. Desktop and narrow toolbar screenshots are retained as
`photos-tree-refresh-1180.png` and `photos-tree-refresh-720.png` in the Windows
diagnostic artifact. Complete-tree metadata is retained before later Tk batches
mount. Shared tooltip fixtures check pointer departure before the delay, missed
Leave after display, focus-only refusal and pending-help cancellation on a
surface transition. Installed restart/window-switch acceptance remains manual.
Native capture uses the app's display bootstrap and theme, clamping target
windows to the runner's screen. A moved selected row must open its new parent
path. Detail fallback checks keep authorization/proof inputs equal while
asserting full-version intent only on the full rendition. The rapid-selection
fixture observes adjacent enqueue separately from its foreground transport;
the dedicated adjacent-prefetch test retains real neighbor-read coverage.
`winapp/tests/test_redesign.py` additionally invokes the production receipt,
Watcher-admission and cache-timer methods with mocked widget boundaries. These
portable regressions execute in the ordinary central WinApp owner on Linux as
well as Windows, including new/recovered root and child receipts, unchanged
renewal and refusal boundaries. Thus the creation-to-Watcher invariant does not
depend on the Windows-only Tk class being selected for an extra diagnostic run.

Thumbnail pipeline regressions use controlled transports, clocks and the
existing native Tk owner. They check completed thumbnail reads before a GUI
poll, bounded ready rasters and GUI attachment slices, decoded-memory reuse
during an active network read, foreground interruption, viewport repriority,
refresh identity, stale raster release, HTTP 429 and close. Scheduling/count
assertions are independent of runner speed; they do not measure installed FPS.
Post-response currentness regressions separately identify local cancellation,
session closure, operation deadline and grant expiry after a valid transport
response; these labels do not attribute an HTTP refusal or change rejection.
The passive media-timing fixtures distinguish a verified disk hit from session
gate wait, credential renewal and media transfer, including both attempts of
the narrow refused-304 retry. Rejection, cancellation and throttling retain
their existing authority and release the session gate.
For manual Windows comparison, keep the gallery, window geometry and runtime
fixed. Record separate cold and warm passes: scroll several rows, reverse,
jump farther, open a detail during loading, return and switch albums. Copy
Photos diagnostics before and after each pass and compare source counts,
phase totals and peak GUI work. Confirm selection, the information pane,
F/fullscreen and cache behavior. Record pending tiles and edge clipping
separately from actual stale pixels or corrupted drawing; a video sampling
rate is not the application's FPS. Running user WinApp/Watcher processes must
be left untouched until a live test is agreed with the user.

The issue #345 feature diagnostic also prepares runtime artifacts in an
ephemeral checkout and delegates PHP regression to the existing disposable
MariaDB owner with browser tests explicitly disabled. On Windows it uses the
repository installer builder with already installed build dependencies and
checks the produced hash and size. The build outputs stay on the runner.
Its Node job delegates the full registered JavaScript fixture set to
`scripts/audit.php --suite=node-full`, including gallery-editor navigation.
Browser-dependent fixtures are explicitly disabled there; actual Chromium
qualification remains with its required FULL owner.
These jobs prove only their exact-source diagnostics. They do not publish a
release, qualify a prepared integration SHA, or replace the required FULL
Chromium and installed GUI coverage.
The gallery profile has no narrowed legacy viewer selector: the complete Qt
suite is the supported Windows diagnostic. Exact command-help, Watcher and
SimBrief checks remain separate selected-ID diagnostics and cannot substitute
for complete WinApp coverage.

The issue-scoped benchmark workflow runs for explicit `[tk-measure]` feature
commit requests or manual workflow dispatch. This gate prevents an unchanged
baseline from replaying during ordinary source/functional checkpoints. BASIC
and the relevant functional workflow remain automatic.

The optional `watcher-tk-performance` audit suite delegates the versioned
Tkinter benchmark to isolated processes on the hosted Windows runner. Its
[protocol](docs/performance/issue_361_tk_canvas.md) defines baseline-first
sequencing, production callback workloads with synthetic offline data,
cold/warm cache separation, run-level statistics and balanced comparisons on
one VM. Raw JSON/CSV and environment metadata remain Actions artifacts. Tk
callback/update timing is not physical monitor presentation or proof that
flicker has disappeared. This opt-in experiment does not replace functional
WinApp qualification or authorize protected integration.

The [Phase 2 protocol](docs/performance/issue_434_tk_responsiveness.md) uses
the same central suite and paired statistics for Watcher, Import, Photos and
Lightbox. Its hosted Windows matrix records the exact production and harness
SHAs, private fixture dimensions, software feedback and resource usage.
The initial B0 evidence and comparisons use the same measured workload
definitions. Failed, truncated or missing children remain in the retained
matrix diagnostics.

The central WinApp regression owner checks retained Watcher monitor artwork,
contextual visibility transitions, an ordered Activity batch with one
footer publication and deferred Activity projection when the panel is
hidden. A focused diagnostic-tail regression checks ordered rotating-log
writes and a single bounded Tk insert on visibility. Hosted Phase 2
comparisons also record the number of observed Tk
mutations during stable idle and Watcher bursts.

The Import regressions cover saved revision ordering, concurrent dirty rows,
failed persistence, stale worker and history tickets, bounded list hydration,
and preservation of selected rows, focus and scroll. The paired Import
workloads use the same queue handoff and progress-text publication probes on
each source SHA. State reads and history listing remain attributed to the
thread that performed them.

Lightbox regressions cover bounded latest-wins requests, source ownership,
revocation, retained Canvas publication, loading and fullscreen controls,
and final raster equality with Pillow's original resampler. The Phase 2
comparisons measure Tk Canvas attachment separately for preview and final
quality. The mounted Windows gallery suite checks the integrated viewer.

The active primary matrix, narrowed by the owner on 2026-11-17, contains
100, 500 and 2000 photos: 12 pilot processes, 60 repeated baseline processes
and 120 paired-comparison processes. The 5000-photo/79-page case is a separate
stress test; a reported timeout does not block P1. A valid repeated primary
baseline is sufficient to start the actual Canvas prototype. Immediately after
the first functional prototype, run targeted hosted checks and an orientational
A/B observation, then optimize and complete statistical qualification. Earlier
16/80/160 counts below belong to the superseded four-extent calibration, not
the active blocking matrix. No invalid result is reclassified as PASS.

Issue 399 selects its protocol by the allowlisted
`PHP_GALLERY_TK_PERF_PROTOCOL` filename. Application baseline A is the optimized
PR 398 checkpoint (`ab245719ddf65ccba51a83ac10564a795a03dee9`); workflow and
harness SHAs are tracked separately. The pilot admits 100, 500, 2,000 and 5,000
catalog rows through real 64-item pages. It records Tk idle-proxy input latency,
not physical presentation. Initial geometry is 900×680 at origin; resize
scenarios use 640 and 960 client widths at origin, after screen/maxsize
qualification and before the unchanged strict-width check.

The full-16 pilot at workflow/harness SHA
`01379b6b78ca178d1b87d892c2a3ef27fb830d3f` (run
[44011416072](https://github.com/klusik/PHP_gallery/actions/runs/44011416072))
and targeted diagnostic at SHA `9d4ea91b0766032aef3153939da06892cce8d23b`
(run [44012529759](https://github.com/klusik/PHP_gallery/actions/runs/44012529759))
are invalid attempts, not accepted measurements. In the targeted run Windows
constrained the requested 1,100-pixel client width to 1028×680; the strict
root-width wait hung despite all 24 visible items being loaded, an empty event
queue and no active worker. The benchmark driver publishes the full generated `summary.md` and concise JSON
in the GitHub Actions job summary; issue comments remain compact. The later
repeated primary baseline and formal 120-process comparison are recorded in the
linked experiment; G4 remains a historical measured NO-GO for general performance qualification;
it is not a statistical PASS. On 2026-11-17, after the user's positive desktop
scrolling experience, the owner selected Canvas as the persisted default for
new profiles and legacy profiles missing the setting. Explicit saved False and
environment value 0 or an invalid present value retain native widgets. This
product decision does not establish screen-reader parity or general accessibility.
See
[the issue 399 protocol](docs/performance/issue_399_virtualized_canvas.md).
The Tk workflow requires `[tk-measure]`; issue 399 functional checks run only
for `[winapp-full]` or manual dispatch.

Issue 399 Photos metadata ordering uses a bounded current-session cache of
complete display metadata only (four galleries and 10,000 rows total). Its
60-second freshness starts when a complete fetch begins. A reopen may display
that cached order immediately while a full refresh runs; this does not reuse or
renew binary-media proof. Eligible RAM thumbnail hits remain usable during metadata refresh, but a RAM miss, including an evicted or expired entry needing proof, waits for catalogue reconciliation before disk or network fallback. Renewal, workspace close, and HTTP 401/403/404 clear
it; an interrupted refresh may keep an older unexpired complete snapshot. The
first newest-first open without that snapshot still requires a full ascending
API read because the server has no reverse cursor and the disk tree cache lacks
photo IDs/titles. Cold-open delay is not qualified as fixed. For a timeout while awaiting response headers on the read with phase `media` and route `app_linking_media`, with no HTTP status, the validated prefix and cursor are retained. One full refresh invocation permits at most one automatic retry, and only when the prior physical completion event is absent or set. If it is unset, the refresh returns the existing error without waiting or scheduling another attempt, preserving the safe cursor for manual Retry. The retry uses the existing per-request timeout; neither that limit nor metadata freshness is extended. Cancellation, authorization failure, or a malformed response discards partial state. HTTP 429 continues through its existing quota/Retry-After path. A cold open still requires the complete ordered scan.

The issue 399 scroll recorder separates setup from timed interaction. It counts
real Tk operations in both phases, aggregates setup callback timings as fixed
count/total/maximum values without per-callback raw events, and retains initial
mount, first-page admission, first viewport and full-catalogue preparation as
separate scalar timings. Measured cold/warm scroll events start after catalogue
admission; warm priming is excluded. The 20,000-event cap and 90-second child /
2,400-second driver deadlines remain unchanged; measured-event truncation still
fails.

The subsequent full pilot
[44014467364](https://github.com/klusik/PHP_gallery/actions/runs/44014467364),
at workflow/harness SHA `5d2bfd26139ded40488fb437bcfc8d6192e5392e`, completed
the 100/500 extents (8/16 cells). In the 2,000-photo cold/instrumentation-on
cell, all 50 input actions and three lifecycle transitions passed, then catalogue
preparation filled the 20,000-event cap and truncated another 20,265
observations before required interaction-feedback raw evidence existed. This full pilot and partial records
are invalid, not accepted baseline evidence.

The next harness revision packages the existing deterministic PNG/JPEG fixtures once per driver in a fixed-epoch `ZIP_STORED` archive. A manifest records the seed, fixture generator common-module SHA, Pillow version, and each body's length and SHA-256. Every independent child verifies the expected archive SHA and body hashes, recomputes its prefix dataset digest and checks the mounted gallery, then uses only its requested catalogue in its fresh process; its application profile/session/cache remain isolated. Fixture preparation and child `fixture_load_ms` are separate; `scenario_elapsed_ms` starts after verified loading and ends before lifecycle. The complete driver child interval includes loading, lifecycle and teardown. GUI startup scalars and the primary scroll CPU interval retain their existing boundaries. Bundle input is capped at 128 MiB, its manifest at 1 MiB and each member at 32 MiB; these shared writer/reader bounds preserve the fixed 5000-photo maximum. A diagnostic sidecar is limited to 16 KiB and updated every eight page reads/actions. Bundling is not evidence of application or rendering improvement.

The full 16-process pilot [44016215794](https://github.com/klusik/PHP_gallery/actions/runs/44016215794), at source SHA `612a38df0e7601874a1cc1da4db97459432e705b`, saved 12 rows and timed out at the unchanged outer 90-second limit during the first 5,000-photo cold/instrumentation-on child. Diagnostic comment [6938434856](https://github.com/klusik/PHP_gallery/issues/399#issuecomment-6938434856) reports a 398.6-second sum for 12 saved child intervals and 62.5–78.6-second intervals for saved 2,000-photo cells, but does not prove root cause. The attempt and partial records are invalid and were not pooled into the later accepted repeated baseline.



### Issue 399 decoded-thumbnail capacity comparison

A leading `[tk-cache]` commit on `feature/399-virtualized-canvas-gallery`
selects the separate `issue_399_tk_cache_protocol.json` profile in **Issue 361
Tk performance benchmark**. The central audit pairs 16 MiB / 256 decoded
entries with 256 MiB / 4,096 decoded entries from one exact application SHA.
Each Windows job fixes one renderer, extent and phase. The complete suite
covers native and Canvas at 100, 500 and 2,000 photos, with ten independent
AB/BA pairs on the same VM per regime. Each of the six sweep jobs runs 40
children (cold and warm). Each separate warm gallery-return job runs 20, for
360 children overall. All trials use the existing 21:9 card format to reach
the full extent in the native Windows grid.

The first cold sweep starts with an empty decoded cache. The warm case primes
the same full sweep outside the measurement and remounts the viewer using the
same cache owner. Both directions have to show real Tk images for all N
descriptors. A fresh return-phase child primes a complete sweep, opens another
gallery, then measures the full original-N load and traversal on return. This
keeps both phases inside unchanged deadlines without pooling their samples.
All mounting uses the actual Tk viewer and a deterministic offline fixture for
the supported public thumbnail batch path. The fixture exercises production
decode, asynchronous publication and cache admission without timing real HTTP.
The fixture's per-photo authority callbacks retain no mocking call history, so
the reported working set does not include a growing test-call ledger.
Only the decoded-cache capacity differs between paired treatments.

Each job retains raw samples and independent-process statistics for
hits, misses, evictions, decode attempts, PhotoImage publication p95/p99, CPU
and peak working set. Raw events cover the declared capacity metrics without
duplicating GUI and worker resize traces from the older scroll workload.
The 90-second child limit, 2,400-second driver limit and
20,000 measured-event cap remain in force. Missing, truncated or incomplete
trials fail qualification. Keep renderer and extent strata separate, and
retain every failure. The 5,000-photo case remains separate stress. The
[issue 399 experiment record](docs/performance/issue_399_virtualized_canvas.md)
keeps the original G4 NO-GO and its distinct scroll-only protocol.


The issue-scoped `issue-361-winapp-functional.yml` workflow runs the canonical
Windows `winapp-partitioned` suite and Linux `winapp` suite under Xvfb. macOS
uses the same complete partitioned suite after an observed whole-discovery
timeout; it remains advisory, with actual failures and skips reported. The workflow
publishes one exact-SHA aggregate checkpoint; advisory failures remain visible.

The optional `winapp-frozen-installer` suite runs the existing real Windows
builder from an owned temporary source copy and retains the installer, update
metadata and builder runtime/help/updater-helper smoke evidence. The separate
`.github/issue-361-validation.json` boolean `frozen_validation` gates this job;
it does not change the Tk measurement protocol. Building does not install,
launch an installed GUI, uninstall, publish or qualify the installed lifecycle.

Issue #445 uses the same suite in dedicated hosted modes. It installs the
common onedir setup, exercises real Settings restarts and missing Qt-library
repair, verifies upgrades from the authenticated public and earlier common
setups, and compares the published onefile, historical dual and current common
layouts. An exact-SHA Czech HTML report retains measurements and the original
compact JSON and CSV evidence. The report downloads each single Windows
Tk-only, installed UI, updater and packaging evidence artifact into its
own SHA-bound directory. These modes never publish a release asset.
The three installed qualification jobs consume the same SHA-bound candidate
setup in independent Windows VMs and keep distinct native outcomes.
The Qt fixture runs consecutive cohorts of up to 16 original test IDs on
macOS and eight on Windows. A 24-case macOS cohort hit the 35-second process
deadline during shutdown. Windows runs observed mismatched native hide-event
callbacks and access violations in longer cohorts. The 16-case Windows
cohort in run 46804171948 stopped at its eleventh scene. Fault handling is
enabled from interpreter startup. Each child owns one QApplication and must
exit and return its complete result. The 35-second process and 90-second parent partition limits
remain in effect. On macOS the monitor samples a child still alive two seconds
after its report appears.
The native Qt case releases its UI after the registered owner cleanups.
Only independent Python-owned widgets are sent to deferred deletion, and
their wrappers remain referenced until Qt handles it. Native parents retire
their own dialogs. macOS explicitly collects wrapper cycles following a
hosted Shiboken sample. Windows run 46810258640 instead crashed in this
manual collection after the close fixture. Run 46811774270 then observed a
failure during final interpreter collection after an explicit application
shutdown. The Windows fixture uses the ordinary Qt quit lifecycle and keeps
the single application alive through wrapper cleanup. It still has to return
its structured report and exit normally under the same deadline.
Each Qt wait retires its own timer connection before the test releases its
window. The native close path disconnects its final deferred-close observer
after the normal owner checks. Both scopes retain the real native process
exit requirement.

The issue #362 Windows feature job selects `winapp-partitioned`, which still
discovers the canonical complete `test_*.py` inventory. Based on hosted timeout
evidence, the coordinator places all classes discovered from
`test_native_gallery_viewer.py` into one child, the small and large cohort
benchmark classes `ThumbnailCacheSmallBenchmarkTests` and
`ThumbnailCacheLargeBenchmarkTests` into separate children,
`GalleryPreloadWorkerTests` into a fourth, and the unchanged durable dense-return
case in `NativeGalleryDenseReturnTests` into a fifth. The six-child Windows
run 43969245636 placed 1,270 tests in its last child, which reached 90.03
seconds with no structured report after starting
`FlightDeliveryCoordinationTests.test_legacy_duplicate_or_unproven_zip_is_not_removed`.
That START record identifies the case active at the deadline; without its END
record it does not distinguish a case-specific stall from accumulated remainder
work. Pre-optimization Windows run 43957959829 completed its entire 1,420-test
inventory; the current candidate discovers 1,427 tests.
The initial seven-child split later exhausted its remainder deadline on
Windows runs 45645021519, 45646864051 and 45648688561. The coordinator
splits only the exact remaining inventory into three
deterministic least-loaded, class-preserving shards; test order within each shard
follows canonical discovery. Issue #445 run 45751719204 reached the last
remainder deadline after several costly native and FIFO classes ran together.
The comparator uses measured class weights for those owners and test counts
for the rest. Windows Tk-only run 45932615592 recorded 17.48 seconds across
16 recovery cases, 12.88 seconds in queue tests, and 18.88 seconds in native
localization. Those costs inform remainder placement alongside the longest
observed retry progress case and the native Qt cohorts. Each child runs
serially in a separate Python process under the existing 90-second cap;
the coordinator retains its 480-second outer bound for child execution plus
inventory and report handling. It retains each original schema-1 child report
and log. Selected-ID children flush
each test's START, END, status and duration to the retained log so a timeout
identifies the active case. The END record is followed immediately by the full
FAIL/ERROR traceback, preserving its reason if a later child timeout prevents
JSON report serialization.
`test_audit_reporting.py` suppresses unittest's trailing traceback summary to
verify this progress evidence itself.
Report verbosity, schema, child limits and selection remain unchanged. The
coordinator checks runtime identity and report
counts, and requires the exact disjoint test-ID union across all children
before merging the real outcomes. Missing, timed-out, malformed, duplicate,
incomplete or unsuccessful child evidence fails. The ordinary `winapp` suite
and its 90-second full-process behavior remain unchanged; earlier full-process
and two-, three- and four-partition timeouts remain failed historical runs and
are not converted into passes by partitioned execution.

The audit owner installs both WinApp source and test import roots explicitly;
selected children cannot depend on another module alphabetically bootstrapping
`uploader` imports. The dense-return class shares the native viewer setup and
retains its cache, transport and measurement assertions.
The 480-second whole-run cap was also retained when the coordinator first used
eight bounded children. The complete suite now uses fourteen serial children.
Windows runs `46875760768` and `46877731130` each reached the existing
90-second limit in different final cases of the 140-ID native viewer child.
Two consecutive slices retain normal selected-child discovery and fixtures.
Both report under the same child deadline and exact full-inventory proof.
Run `46882130908` completed both viewer slices and exceeded the unchanged
child limit in a separate remainder group after 650 of 726 IDs. The other
two remainder children took 70.2 and 78.3 seconds. A fourth whole-class
remainder bucket distributes this work while leaving the exact inventory,
normal fixtures and deadlines in force.
The two attempts of Windows run `46786222307` reached the unchanged 90-second
limit in the same child during a native Watcher restart. Isolation reduced the
aggregate cost. In Windows run `46889997728`, the isolated restart class still
hit its original limit after finishing Tk late recovery, lost reply and retry
in 27.191, 20.005 and 19.297 seconds. Tk tray exit was in progress and the
three Qt identities were environment skips. One native restart child now owns
late recovery and Tk tray exit. The other owns ordinary retry and ambiguous
upload recovery. Both use the same fixtures, assertions and individual limits.
The four remainder shards still preserve classes. The exact canonical proof
binds both restart subgroups and every other identity. The thirteen-child
nonvisual suite delegates only the existing visual class.

The issue #361 functional workflow also runs the existing central `php-fast`
suite in a separate required Linux job. That registered suite includes
`tests/audit_runner_test.php`; the Python partition report fixtures remain in
the complete WinApp inventory. The workflow retains both native audit reports
and publishes the actual coordinator-contract job result.

Only the coordinator performs complete canonical discovery. An explicitly
selected child discovers the exact local `test_` modules represented in its ID
file, then verifies that every requested ID exists and executes only that set.
It retains normal module/class fixture handling and the selected-subset report
marker. Empty, duplicate, unsafe and absent identities refuse execution.
This avoids importing/instantiating the unrelated inventory in every bounded
child; the parent's complete disjoint ID proof and the existing 90/480-second
limits remain authoritative. Portable fixtures cover scoped loading, refusal
cases and real selected-child report publication without a second full scan.

The focused Watcher liveness profile uses canonical selected test IDs.
The focused Windows Actions workflow gives paced native restarts, two slices
of Qt widget tests, and the remaining tests separate runners. Each focused
Qt widget opens a fresh interpreter, QApplication and wrapper graph. Hosted
run 46805848233 recorded an access violation in a QWidget constructor after two
earlier close scenes in the same child. All four jobs retain the 150-second
per-job audit deadline and require complete selected-ID reports for the same
source SHA and base. The audit-runner fixture verifies their disjoint union
against the complete registry. A pinned baseline replay still uses the
original indivisible registry on its pinned runtime.
The audit parent validates the full ordered allowlist and passes a selected-ID
file to the native Qt child; the child filters the discovered class by those
exact identities while retaining strict child report validation. The
`test_qt_start_rebinds_retained_capture_and_excludes_initial_files` fixture checks
that Qt starts a fresh `WatcherThread` over an existing source scope, preserves
the old journal and excludes its source from new admission. Tk held-startup cancellation and durable
startup-receipt cancellation have separate selected cases. These scoped
fixtures do not establish the full startup, close/restart, provider-stall or
cross-backend interaction matrix.

The gallery writer fixture executes the real copy, Trash and restore wrappers
against an injected linked-creation reservation refusal. It requires each guard
to run after lease acquisition and before any delegated write, and checks that
the same exception propagates and the lease is released on refusal.

The existing gallery edit fixture exercises the private, disabled filesystem
fence prototype for reentrancy, contention, redirected or multiply linked
locks, replacement identity and unchanged lock contents. Public admission is
fixed off. Same-process fixture evidence is not proof of cross-host locking,
protection against external writers, crash safety, or a complete writer order.

Admin folder-discovery jobs retain candidate rows and image counts in the
caller-owned checkpoint. Those counts are preview observations, not proof that
the folder is still importable. A marker can appear after a completed job was
cached. The import path must recheck the current candidate and its ancestors
under the existing writer lease immediately before the authoritative insert;
an observed marker or an unverifiable observation must refuse the import.
Existing saved job rows must not be treated as a current marker check.

Before relying on marker-aware discovery previews, add a bounded, paginated
revalidation phase with explicit progress and continuation. It must limit both
candidate work and directory entries per request, recheck candidate and ancestor
identity, and omit or refuse any marker or uncertain observation. Directory
changes during observation must fail closed. A completed batch is still a
snapshot, so each returned page needs current verification and the final import
must independently recheck its targets under the writer lease. This requires a
compatible controller and browser protocol: the current completed-job response
returns one entire cached candidate list and cannot safely express paginated
revalidation. Do not add an unbounded scan to every status poll or silently
truncate large jobs. Measure wide directories, deep trees and repeated polls;
cover a marker appearing after the checkpoint, catalog failures, interrupted
continuations and marker insertion before final import. No such paginated
preview or its hosted qualification is established by the current source.

A separately disabled discovery checkpoint phase reuses step polling and limits
each step to the existing candidate batch and 4096 directory entries, including
dot entries. It refuses unknown markers and budget exhaustion, withholds partial
rows and does not restart completed validation on repeated status. A single
wider directory cannot yet continue across requests. Counts and completed
results remain snapshots, not import authorization; the final import fence is
inactive and visibility stays disabled. Source fixtures are unqualified; hosted
tests and real interruption, concurrency and filesystem evidence are required.

The linked-access regression cases cover day-v1 access sliding across more than
a week of simulated regular API use without refresh rotation, failure not
extending authority, old-server conservative behavior, uncertain renewal
closing readiness, expired-link local unlink, direct Connect cleanup followed
by browser approval, and idle Watcher empty-inventory key maintenance. The real
MySQL linking fixture verifies sliding access/family/key deadlines and keeps
expired/revoked/wrong-key refusal assertions. Native information-card coverage
checks effective Listed off for private galleries and the public hide override.

The issue 361 functional workflow scopes concurrency and obsolete-run cleanup
to its dedicated feature branch. Failed Windows summaries retain compact
partition coverage/exit/timeout fields and tails of audit-owned child logs;
incomplete reports remain failures even if their observed tests passed.

The issue #361 Windows seven-partition run 43973205610 completed all 1,427
canonical identities. Its only error came from the new history fixture's
negative synthetic Unix timestamp, rejected by Windows `time.localtime`.
The shared synthetic job factory now uses offsets from 2000-01-01 UTC,
retaining ordering, row-cap, selection and recovery assertions on all platforms.
No application timestamp handling or execution deadline changes.
No TeX manual impact: this is a portable test-data correction only.

The first gated frozen attempt in run 43974284723 was BLOCKED before build
execution: its adapter treated the central Git resolver's nullable executable
path as an argument list. The adapter now accepts the existing non-empty string
contract and constructs the explicit `rev-parse HEAD` argument vector. Exact
event-SHA and audit-source identity checks remain required. Failed frozen
summaries retain at most 12,000 terminal diagnostic characters from the central
report, for compiler, dependency or smoke failure diagnosis on the hosted runner.
No TeX manual impact: build adapter and failure reporting only.

The next frozen preflight (run 43975529379) exposed Windows PHP `tempnam`
prefix truncation, documented in [the PHP manual source](https://github.com/php/doc-en/blob/master/reference/filesystem/functions/tempnam.xml).
Windows keeps three prefix characters. The adapter retains the exact name
created by `tempnam` and requires both the resolved immediate parent to equal
the system temp root and the resolved basename to equal that reserved name.
The existing containment check remains; build/copy/recursive cleanup cannot
proceed from a differently resolved path. No TeX manual impact: private build
workspace ownership proof only.

The first issue #361 paired experiment (run 43979228202, source
`2f92c60503d2690a47fdbb83ae912866b4f55e03`) reached the unchanged 2,400-second
outer deadline. Its incomplete report and rejected publication remain FAIL;
partial artifact 14284287759 is diagnostic evidence only. The authenticated
artifact reader's `benchmark` kind summarizes completed child reports, partial
combined report validity, recorded process wall time and retained CSV sizes
without executing a workload or qualifying the current inspection candidate.
No TeX manual impact: inspection of a failed hosted experiment only.

The issue #361 controller now checkpoints each newly completed process by
appending its raw CSV rows and compact `progress.jsonl` metadata. Individual
child JSON/stdout/stderr remain retained; canonical combined JSON/CSV exports
and final status validation remain the authoritative output on completion or a
caught failure. This removes repeated all-history serialization between child
processes without changing workload, metric/statistical code or deadlines.
Any changed driver hash requires a fresh full pilot and original-control
numerical baseline before another paired comparison. Progress alone cannot
qualify the experiment. No TeX manual impact: internal persistence only; the
existing user-facing benchmark procedure and application controls are unchanged.

The linear-persistence checkpoint fixtures use the existing dashboard report
factory, which emits the three required drift/callback/feedback probe rows.
The first new assertion incorrectly expected four, the image-publication row
used only by Photos/lightbox. The fixture expectation now matches all three
actual dashboard rows, retaining full identity/content, header and duplication
checks. The driver, workload and statistical bytes are unchanged by this test
correction. No TeX manual impact: regression fixture cardinality only.


## Focused gallery request qualification and exact-source measurements

The central `gallery-request` suite selects existing PHP regressions only
from `scripts/audit_php_registry.php`: thumbnail identity/lookup budget/format
metadata/markup/rendering, public media rewrite/settings and actual updater
writer invalidation/safety/recovery/resumable behavior, Smart Gallery
rules/public contracts and source-map hardening, telemetry observer/populated
compaction, Admin test-run reports, sessions, access/NSFW schema policy and
runtime dependencies/module plan/split paths, plus disposable workflow safety,
central audit evidence and feature-policy core/adapters. The authenticated
disposable workflow child also proves a legacy upload commit followed by a
deliberately lost HTTP reply, with exact database/file readback and passive
inventory recovery without replay.
FULL retains ordinary discovery and unchanged owners. The
reused generic pool preserves serial barriers, extension requirements and child
logs. Every selected child must have unambiguous PASS, zero exit and no timeout;
SKIP, missing, duplicate or malformed child evidence cannot qualify the suite.
The actual-route contention fixture exercises Smart HTML against its migrated
clone. It checks that the first anonymous render persists its presentation CSRF
token, preserves the token and source authorization after a lock-releasing
revisit, and keeps explicit language and authenticated HTML sessions writable.
The Smart map scaling child reuses the migrated fixture and inserts metadata
in an isolated rollback-only transaction. It compares exact and first-match GPS
reads and checks source counts, inherited tags, filename filtering and canonical
pagination at 120, 500, 2,000 and 10,000 photos. Its five-execution medians are
SQL-model observations with no test timing threshold. They exclude HTTP,
full-page PHP rendering and physical thumbnails.

`gallery_workflow_ci.php --gallery-request` reuses the existing disposable
service hostname, restricted schema-local runner and root-password scrubbing,
then calls `gallery_workflow_run.php --audit-gallery-request`. The validated
Fixture owns the private migrated database, isolated HTTP server and teardown;
`GALLERY_WORKFLOW_REQUIRED=1` makes unavailable database coverage fail visibly.
Existing modes keep their original required-child checks. This is correctness
coverage, not load testing or external-provider network probing.

`.github/workflows/gallery-request-performance.yml` runs automatically only on
`feature/performance-audit-local-prototypes` pushes; manual dispatch supports
`feature/*` branches. Two independent native jobs use PHP 8.1/MariaDB 10.11 and
PHP 8.5/MySQL 8.4, pin exact event SHA and freeze the observed main merge-base.
They check source leases before/after execution, retain no checkout credentials,
hold only `contents: read`, prepare/check canonical metadata and never publish
refs/statuses. There is no one-commit admission, protected integration, squash
or history rewrite.

`gallery-request-prepared-<source-sha>-php-<version>` retains complete original
`app/runtime/modules.php`, `app/production-files.json`, `app/core-manifest.json`,
input SHA/tree/base and byte digests. `gallery-request-evidence-<source-sha>-php-
<version>` retains central JSON/Markdown, source-failure evidence when emitted
and complete child logs, including failed runs. Compare both matrix outcomes and
generated outputs before persisting only the three generated paths on the
authorized feature branch. Failed preparation artifacts are not freshness proof.
The resulting new SHA requires fresh BASIC and this workflow's own hosted
re-preparation/check; compare persisted bytes with those new exact-SHA outputs.
Earlier-SHA evidence cannot qualify a later source. Feature history is preserved.

BASIC checks changed syntax/declarations, focused coverage checks its explicit
correctness scope, and FULL still requires the complete protected matrix and
separate integration authorization. None proves installed-server performance or
browser acceptance. `scripts/gallery_http_compare.py` independently compares
exact clean ancestral baseline/candidate commits through pinned localhost in
five alternating blocks and thirty waves per arm with C1/C2/C4/C8. It records
response timing/markup hashes without user cookies and restores the original
feature checkout without reset/force. Run it outside the sandbox and follow
`docs/performance/gallery-http-comparison.md`; checkout provenance does not
independently establish server/OPcache reload. Experimental timings do not
replace hosted qualification.

Any comparison containing a `same` session case must supply
`--session-cookie-name` with the installation's explicitly configured PHP
session cookie **name**, never a cookie value. Start the synthetic session with
a warmup request containing no cookies; admission requires a matching
`Set-Cookie` response before measured requests reuse that session. Do not import
browser cookies or persist session values in evidence. Missing or mismatched
admission invalidates the entire same-session cohort. Earlier runner evidence
that assumed `PHPSESSID` without verifying the configured cookie name does not
qualify same-session behavior; fresh no-cookie cohorts remain independently
assessable.

## Photo description overlay regressions

The existing Admin and public Chromium owners render the production views
with their stylesheet sets. The editor fixture checks one-row basic fields
on wide panels, wrapping on narrow panels inside a desktop viewport, and
stacking on mobile. It checks all three gallery switch values in the form
and verifies that resetting photo overrides restores the inherited preview.

The public fixture checks caption geometry against the visible photograph,
exact photo identity, and a photo with only fullscreen enabled. It covers
HUD dismissal, slideshow precedence, return to lightbox, and access to the
complete description through Help even when the overlay is off. Captures
remain in the existing `photo-description-overlays` evidence directory.

For #522 P2-B the public overlay fixture renders one shared defaults object and
checks which photos actually need overrides. The PHP contract checks explicit
false and zero, null inheritance, malformed stored documents and all three
overlay modes. The disposable HTTP gallery workflow verifies the physical HTML,
native photo links, corresponding lightbox window and Smart Gallery source scope
across EN, CS, DE and SV. It records compact markers and keeps the existing
protected source and Admin preview assertions. The map browser owner checks
coordinate-only photo markers, their popup navigation and map reuse on reopen.
The lightbox quality and preload owners retain exact source and dimension
checks for preview selection, zoom, full-resolution playback and HDR readiness.

Run the authoring profile, PHP and Node regressions, and the required
`browser-map` suite as described in the [agent execution rule](#agent-execution-rule).
Use the existing disposable gallery workflow for HTTP and database coverage.

### Comparing public viewer payloads

Use the disposable gallery fixture and the same synthetic source files and
preferences at both revisions. The P2-B measurement used baseline develop
`146772b4b4bf43c8c0b28b574116c8943d84b299`, a physical gallery with 18 photos,
five PDF attachments and one local music track, GPS on each photo, and the
built-in disabled overlay defaults. It used the progressive renderer with
unbuilt preview variants. The separate responsive and warmed-variant behavior
has functional coverage in the existing thumbnail test owners.

Use the route-probe observer in `tests/support/gallery_workflow_router.php`
for the PHP wall time, query count and request peak memory. Send the fixture's
owner token and a per-request nonce through the fixture's probe headers, then
read the matching row in `route-probe-metrics.jsonl`. Count elements, attributes
and decoded field bytes from the actual response. Record raw response bytes,
HTTP encoded body size and a local gzip level-six comparison separately. The
PHP loopback server used identity transfer encoding for this measurement.
Record first and second requests with separate anonymous and Admin cookie jars.
The repeated request uses the same jar and the same application instance.

Use `tests/support/headless_browser_fixture.mjs` for desktop and narrow browser
journeys. Start with a fresh browser profile, record same-origin Navigation and
Resource Timing, open the first photo and wait for its decoded identity, then
navigate to the next photo and open a map. Repeat in the same profile to measure
warm client caching. Capture LCP with a buffered observer before interaction.
Browser timing is a bounded loopback sample and varies with process scheduling.
The network-confined journey observes the gallery-map response. The separate
map regression exercises markers and navigation at the Leaflet boundary.

The paired run on PHP 8.4.27, MariaDB 10.11 and Chromium 156 gave these cold
HTML results. The HTTP response body used identity encoding in both runs.

| Metric | Anonymous before | Anonymous after | Admin before | Admin after |
| --- | ---: | ---: | ---: | ---: |
| Raw HTML and HTTP body bytes | 118,482 | 88,686 | 297,936 | 268,914 |
| Local gzip bytes | 14,866 | 13,604 | 24,319 | 23,080 |
| Elements | 738 | 720 | 2,234 | 2,234 |
| Attributes | 2,400 | 2,275 | 7,321 | 7,214 |
| Observed database queries | 149 | 149 | 133 | 133 |
| PHP peak allocation, bytes | 27,262,976 | 27,262,976 | 31,457,280 | 31,457,280 |

The warm documents kept the same raw sizes and counts. Their query counts were
149 for anonymous requests and 132 for Admin requests on both revisions. The
anonymous sample had one unique default overlay serialized 18 times before
the change. The candidate omitted all 18 objects and needed no overlay override
for this fixture. Decoded map fields fell from 8,086 to 482 bytes and quality
fields fell from 2,221 to 322 bytes. At the final map checkpoint the first
paired Chromium run reported the same request-entry counts and a reduction of
about 24.5 kB in same-origin transfer bytes in each viewport and cache cohort.
That journey used no lightbox metadata request for these already visible cards
and one gallery-map request when the map opened. These bounds describe the
fixture. TTFB, LCP and time to decoded photo vary between runs and across cache
cohorts.

#### Localization and initialization sample (#522 P2-C)

The baseline was `d04cf24b21491c54aea7ec61b6cc54a15e66c0f4`. Use
`GalleryWorkflow\Fixture` from `tests/support/gallery_workflow_fixture.php` and
the fixture's Seed gallery. Copy its second JPEG to reach 18 photos, rescan,
and seed fixed GPS coordinates, five stored PDF attachments and one PCM WAV
track using the sidecar formats exercised by `gallery_workflow_integration_test.php`.
Keep those inputs and preferences identical on both revisions. The sample used
PHP 8.4.27, MariaDB 10.11 and Chromium 156 on loopback.

The installed catalog set kept ten JSON and four PHP files. The four maintained
JSON catalogs have 8,903 keys each, up from 8,900. Total JSON bytes changed
from 3,433,874 to 3,434,317. PHP fallback bytes changed from 919,049 to
909,354 with the same fallback membership. The 9,164 definitions maintained
in both formats became 9,167 generated entries after the three previously
PHP-only Czech keys gained JSON equivalents in the maintained languages.

For each locale and role, use a fresh cookie jar and the route probe described
above. Fetch the catalog URL from the actual document `<script src>` on the
first gallery request and again on the repeat in that jar. The first request
is cold for the client cohort. The Admin jar has already logged in. The
cohorts share server and operating-system caches. The HTTP response uses
identity encoding. The table gives bytes in the first response pair.

| Locale and viewer | HTML before → after | Catalog before → after | Both responses with HTTP headers before → after |
| --- | ---: | ---: | ---: |
| EN visitor | 83,852 → 83,458 | 3,648 → 3,701 | 89,062 → 88,721 |
| CS visitor | 100,892 → 100,229 | 4,057 → 4,170 | 106,511 → 105,961 |
| DE visitor | 100,098 → 99,627 | 4,127 → 4,183 | 105,787 → 105,372 |
| SV visitor | 99,357 → 98,861 | 3,869 → 3,938 | 104,788 → 104,361 |
| EN Admin | 264,777 → 264,767 | 744,648 → 223,472 | 1,010,777 → 489,591 |
| CS Admin | 285,289 → 285,270 | 813,536 → 242,519 | 1,100,177 → 529,141 |
| DE Admin | 284,829 → 284,813 | 843,113 → 252,053 | 1,129,294 → 538,218 |
| SV Admin | 281,377 → 281,364 | 798,811 → 237,730 | 1,081,540 → 520,446 |

Each fixture document requested one catalog. The visitor gallery used 64 → 65
catalog keys because playback and history messages moved out of its HTML. A
Home response with Visit Progress alone uses its ten keys. The inline Admin
gallery used 8,902 → 2,641 keys. The warm English response pairs used
89,978 → 89,637 bytes for the visitor and 1,010,777 → 489,591 bytes for Admin.
The other warm pairs kept the same raw body sizes as their first samples.

Both revisions executed 145 queries for the English visitor document and 129
for each other visitor locale. English Admin executed 129 on the first request
and 128 on the repeat. The other Admin documents executed 112. Catalogs
executed 19 visitor queries or 20 Admin queries. Peak PHP document allocations
matched at 26 MiB for visitors and 30 MiB for Admin. Catalog peaks matched by
cohort and ranged from 18 to 26 MiB. Median first-request document TTFB across
the four locales was 209 → 308 ms for visitors and 234 → 273 ms for Admin.
Warm medians were 206 → 362 ms and 225 → 315 ms. These loopback timings include
executor scheduling and represent one paired sample per locale and cohort.

In the paired English desktop Chromium journeys, reload in the same profile
for the warm sample. Observe same-origin Navigation and Resource Timing before
opening the native direct photo URL. The journeys verified Visit Progress
mounting for the visitor and a decoded photo after the direct-link launch in
both roles. Read the transfer totals alongside request-entry counts, as image
loads scheduled before the checkpoint can vary between profiles.

| Viewer and cohort | Request entries before → after | Transfer bytes before → after | DOMContentLoaded before → after |
| --- | ---: | ---: | ---: |
| Visitor first | 49 → 47 | 662,464 → 660,006 | 2,068 → 1,786 ms |
| Visitor repeat | 58 → 58 | 832,846 → 834,295 | 951 → 913 ms |
| Admin first | 202 → 202 | 6,516,224 → 5,995,815 | 5,729 → 4,645 ms |
| Admin repeat | 202 → 201 | 6,509,018 → 4,913,412 | 827 → 871 ms |

The first English visitor sample recorded the Visit Progress module response
ending at 1,182 → 937 ms. Its 263-byte JSON config preserved the access-scoped
graph and storage identity. The catalog carries the removed browser messages.
The public asset model, visit controller and browser owners, and the disposable
visual-preview HTTP workflow check the corresponding contracts. The HTTP owner
checks four locales, forged scopes, role isolation, logout and cache validators.

#### Public frontend assets (#522 P2-D)

Use the same migrated synthetic fixture at baseline
`978caf33cb7d989b78a5268da7efe14775caa70c` and the candidate. Keep 18 photos,
five PDFs, one WAV, representative tags and GPS points in Seed. Include a
Smart Gallery over Seed, a password-protected child, a direct photo link and
the authorized Admin overlay. The sample used PHP 8.4.27, MariaDB 10.11.20
and Chromium 156 on loopback.

Collect the document and same-origin resource entries from a fresh browser
profile. Reload in the same profile for the warm observation. Count stylesheet
links and record the actual module requests separately. The table gives raw
and gzip-level-six bytes for the CSS and JavaScript resources observed on
anonymous Home. The JavaScript column covers static module files. The browser
localization response is included in total transfer. The CLI server sent
identity encoding. The gzip columns compare compression of the observed
bodies separately.

| Anonymous Home | Before | After |
| --- | ---: | ---: |
| CSS files | 23 | 22 |
| CSS raw / gzip bytes | 415,658 / 86,480 | 413,481 / 85,601 |
| JavaScript files | 10 | 9 |
| JavaScript raw / gzip bytes | 195,002 / 52,375 | 156,360 / 42,236 |
| Cold request entries / transfer bytes | 41 / 647,431 | 39 / 603,912 |
| Warm request entries / transfer bytes | 40 / 631,460 | 38 / 587,967 |

Home, tag results and the password prompt skipped the eager player module in
the browser sample. Physical and Smart Galleries with a playlist kept it.
The anonymous stylesheet plan also dropped one stylesheet on direct photo,
search and mounted documents. An authorized Admin gallery kept 61 stylesheet
links and its editable media tables. The ordinary language selector markup
removed 929 bytes of inline properties from each sampled document. Those
properties are served by the already linked Theme stylesheet.

| HTTP document | Raw before → after | Gzip before → after | Queries at both revisions |
| --- | ---: | ---: | ---: |
| Anonymous Home | 15,118 → 14,019 | 3,466 → 3,183 | 65 |
| Anonymous Seed | 87,440 → 85,585 | 12,975 → 12,737 | 146 |
| Authorized Admin Seed | 284,722 → 280,460 | 23,161 → 22,992 | 115 |

Peak PHP allocation for these three requests matched by cohort at 22, 26
and 30 MiB. In the Home cold pair, TTFB was 166 → 172 ms and LCP was
456 → 532 ms. The decoded first image in the paired desktop Seed interaction
took 344 → 263 ms. These timings describe one loopback sample and vary with
image scheduling and executor load.

Five visitor PDF rows had five View drawings and five Download drawings
before the change. The two panel symbols now supply the same shapes to those
ten controls without another request. The parsed panel serialized to
10,480 → 9,644 raw bytes and 1,185 → 1,252 gzip bytes. Its stylesheet grew
by 220 raw bytes and 66 gzip bytes and is shared across documents. This
preserves a raw transfer saving on the identity fixture. The isolated panel
costs 67 additional gzip bytes, while the combined public document and
stylesheet plan uses fewer compressed bytes.

At matched viewports compare computed selector spacing, tag scroll height
and SVG bounds, fill and stroke. The desktop gallery screenshot matched
pixel for pixel before opening the media panel. The paired open-panel view
preserved the PDF glyphs and differed in the asynchronous music row label.
Existing appearance, music, HDR and drawer fixtures cover narrow layouts,
Theme variations, playback and refresh. The real HTTP fixture checks the
Theme URL changes with the saved selector preset and preserves installed
Custom CSS precedence. The real browser workflow checks that anonymous Home
loads the deferred viewer without the music player or Admin table stylesheet.

#### Generated HTML source (#522 P2-E)

Use the disposable gallery fixture and the route probe described above. The
baseline is `e8cbf103880d877333a1989a7bf39ca4c1515fcf`. Expand Seed to 14
photos with copies of its synthetic JPEG, rescan, and use four pagination rows
so all photos render. Attach one PDF with a Unicode title through the existing
upload fixture and create a Smart Gallery over Seed. Use the same database,
origins and warmed thumbnail variants at both revisions. Sample the physical
gallery in EN, CS, DE and SV, Home, Smart Gallery, direct photo, password gate,
and authorized Admin views and panel fragments.

The paired sample used PHP 8.4.27, MariaDB 10.11.20 and Chromium 156.
Loopback served the response with identity encoding. The gzip column gives
the size of each response compressed locally at level six. Line lengths count
Unicode characters. For the structural width, omit indivisible attribute and
JSON string values longer than 120 characters from the count. The width
measurements are advisory.

| Warm HTTP metric | EN Seed before | EN Seed after |
| --- | ---: | ---: |
| Raw HTML bytes | 66,513 | 89,771 |
| Gzip bytes | 10,694 | 11,993 |
| Source lines | 25 | 976 |
| Longest line, characters | 62,398 | 654 |
| Longest structural line, characters | 57,268 | 654 |
| Median PHP request wall time, ms | 82.29 | 75.57 |
| Peak PHP allocation, MiB | 4 | 6 |
| Database queries | 116 | 116 |

Wall time summarizes ten requests at each revision in two alternating passes.
Peak allocation reports the allocator's measured peak for the paired
responses. The formatting added 1,299 bytes to the locally compressed Seed
response. Home reached 179 lines and the Smart Gallery reached 787 lines.
The authorized Admin overlay on Seed went from a 185,143-character longest
line to 5,518 characters. Dedicated Admin editors retain their own view
renderers inside the shared document shell.

Compare parsed elements, ordered attributes and retained text nodes. Permit
the generated indentation between structural siblings and account for
fixture session tokens, generated form identities and asset revisions.
Compare decoded JSON and JSON-LD, and preserve inline text, script and style
payloads, and native links. At matched browser viewports check gallery and
Admin geometry, native photo links with scripting disabled, PDF disclosure,
and decoded Lightbox navigation. The existing HTTP workflow checks source
boundaries alongside authorized image selection and configuration in all four
locales. The thumbnail and Visit Progress owners check their emitted markup
and data.

No TeX manual impact. This change concerns View Source and developer checks.

#### HTML section comments and SEO qualification (#522 P2-E through P2-G)

The paired source baseline is protected develop
`5506aedabc1e23303f18e5b427977f9e04cb7085` (PR #533). Use the disposable
`GalleryWorkflow\Fixture` and the existing route probe. Recreate the 18-photo
sample from Seed. Keep the two original fixture photos, add one 1440 × 960
JPEG, and copy the second original for the other 15 cards. Rescan, assign
GPS, warm the supported thumbnail sizes, and use three columns and six rows
with pagination enabled. Reuse the PDF and PCM fixtures for five public
documents and one track. Give Seed a rich Unicode description with a link.
Reconcile the PDF and music summaries before taking either sample.
Make the same Smart Gallery over Seed on both checkouts. Include the
password gate, an empty gallery, a one-photo gallery and page two of a
72-photo gallery. Use the same data and settings on both revisions.

Check localized descriptions, the native direct-photo URL and canonical
link, and decoded JSON-LD with the existing content-language HTTP owner.
Fetch the crawler image and compare its observed MIME and dimensions with
the metadata. Repeat with WebP-only and legacy thumbnail policy. Exercise
the mounted front controller and the supported trusted HTTPS forwarding
policy. Treat the fixture's HTTP origin and its synthetic hosts as separate
from the public installation.

Compare comment counts with the DOM elements in their rendered groups. The
physical and Smart Gallery owners use the current photo page and the media
owner uses the authorized document list. Parse machine-readable fields and
functional markup structurally. Keep whitespace and indentation assertions in
the View Source checks. The browser widget fixture waits for the destination
iframe document element before reading its locale during a reload.

Use long values as indivisible width exceptions and count UTF-8 characters.
Compare raw body bytes, HTTP body transfer bytes, and local level-six gzip
separately. Compute comment overhead by measuring the same payload with
standalone source comments and their adjacent spacing removed. Gzip deltas
for different removals are separate observations because compression uses
the whole document as context. For request timing, use ten alternating warm
requests per revision and viewer after the other suites finish. Measure the
visitor journey on cold and repeat Chromium loads at matched desktop and
narrow viewports. Count same-origin navigation and resource entries and
measure Lightbox readiness after the selected image decodes.

The local pair used PHP 8.5.13 and MariaDB 10.11.20. Both viewers had one
first document request and ten alternating repeat requests per revision.
The Admin cookie jar had completed login. Both arms share operating-system
and database caches. Byte and structure counts below use a representative
repeat response. HTTP body bytes exclude response headers.

| Metric | Visitor baseline → candidate | Admin baseline → candidate |
| --- | ---: | ---: |
| HTML and HTTP identity body, B | 145,394 → 147,732 | 337,043 → 339,505 |
| Local gzip level six, B | 15,246 → 15,718 | 25,041 → 25,492 |
| Actual loopback HTTP gzip body, B | 15,221 → 15,700 | 24,768 → 25,224 |
| Lines | 1,388 → 1,446 | 1,797 → 1,853 |
| Longest line, characters | 2,141 → 2,149 | 5,529 → 5,529 |
| Longest structural line, characters | 2,141 → 2,149 | 5,529 → 5,529 |
| Line length p95, characters | 363 → 371 | 475 → 464 |
| Blank / 1–80 / 81–120 / 121+ character lines | 7 / 815 / 216 / 350 → 36 / 818 / 245 / 347 | 7 / 967 / 351 / 472 → 35 / 968 / 381 / 469 |
| Section comments | 7 → 35 | 7 → 34 |
| Standalone comments with spacing, B | 253 → 1,626 | 253 → 1,570 |
| Comment and spacing cost in local gzip, B | 95 → 591 | 94 → 588 |
| Elements / attributes | 707 / 2,333 → 704 / 2,327 | 2,239 / 7,205 → 2,236 / 7,199 |
| Stylesheet links | 22 → 22 | 61 → 61 |
| SQL queries, first / repeat | 130 / 130 → 130 / 130 | 114 / 113 → 114 / 113 |
| Peak PHP allocation, first / repeat, MiB | 6 / 4 → 6 / 4 | 6 / 6 → 6 / 6 |
| PHP wall time, first, ms | 201.79 → 183.54 | 131.96 → 129.24 |
| PHP wall time, repeat median, ms | 155.26 → 139.12 | 122.47 → 142.17 |
| HTTP TTFB, first / repeat median, ms | 199.77 / 151.50 → 181.18 / 147.48 | 128.10 / 116.68 → 127.58 / 138.38 |

For the warm visitor HTML, the comments contribute 1,373 additional bytes
including their spacing. The three removed meta elements occupied 388
bytes in the baseline. Their isolated removal there saves 22 bytes with
local gzip. The three missing DOM elements account for the difference in
element count. The other changes include indentation and different text in
the retained description fields. The PHP wall time samples range from
121–350 to 134–302 ms for visitors and from 94–159 to 113–245 ms for Admin.
These bounded loopback timings vary with scheduling.

The candidate visitor sample yielded 22,609 B on Home, 139,567 B on the
18-card Smart Gallery, and 147,901 B on the direct photo URL. The empty
and password-gated pages had zero rendered photo cards. The smaller
fixture had one card and the second page of the larger one had 18. The
CS, EN, DE and SV physical pages each rendered 18 cards.

The 1440 × 960 fixture original selected a 1280 × 853 rendition. The
HTTP media checks read 1280 × 853 from the JPEG preview in legacy mode
and from the WebP preview in modern mode. The structured WebP
`contentUrl` served the same dimensions recorded in JSON-LD.

The installation matrix exercised an HTTP root, an HTTPS subdomain and
an HTTPS subdirectory through a configured loopback reverse proxy. The
gallery used a 217-character public path and a long Unicode title. Each
canonical and Open Graph URL kept the expected installation prefix.
Each advertised image route returned readable media through the fixture.

Chromium 156 exercised the anonymous gallery with fresh and reused
profiles at 1280 × 900 and 390 × 844. Geometry matched for the header,
hero, PDF panel, grid and first card. The narrow screenshot matched pixel
for pixel. The desktop captures sampled different moments in the
asynchronous soundtrack duration display. Both revisions opened and
decoded the requested Lightbox photo and its next neighbor.
With JavaScript disabled, Chromium followed the candidate's native photo
link to a new document with the selected photo and a closed Lightbox.

| Viewport and profile | Document request entries / transfer B before → after | TTFB / LCP ms before → after | First / next decoded photo ms before → after |
| --- | ---: | ---: | ---: |
| Desktop, first | 64 / 1,016,765 → 61 / 982,237 | 379 / 1,020 → 255 / 664 | 417 / 43 → 525 / 49 |
| Desktop, repeat | 68 / 2,347,295 → 68 / 2,349,633 | 197 / 664 → 188 / 680 | 214 / 48 → 268 / 35 |
| Narrow, first | 60 / 1,014,491 → 60 / 1,017,064 | 524 / 1,064 → 259 / 584 | 456 / 39 → 669 / 176 |
| Narrow, repeat | 67 / 2,347,295 → 67 / 2,349,633 | 261 / 1,148 → 312 / 1,304 | 158 / 44 → 270 / 27 |

Through the second photo, cold desktop transfer was 4,123,577 → 4,125,979 B
over 85 → 86 same-origin entries. Cold narrow transfer was
4,121,876 → 5,205,025 B over 83 → 88 entries. The repeated journeys used
about 4.08 MB at both revisions. The checkpoints include work scheduled
before the click or decode completes. The browser rows describe individual
loopback journeys. The authenticated pair above covers HTTP and PHP.

On 2026-12-16 the public showcase gallery returned HTTP/2 200 and 284,751
body bytes for `Accept-Encoding: identity`. A separate request returned
HTTP/2 200, `Content-Encoding: gzip` and 34,623 body bytes. The gzip body
decoded to 284,751 bytes. Both responses advertised `Vary: Accept-Encoding`.
This is a live hosting observation for the deployed public gallery.
[Public showcase gallery](https://galerie.klusik.cz/gallery/game-screens/flight-simulators/)

The older production snapshot, the 18-photo P2-B payload comparison, the
P2-C catalog comparison, the P2-D Home transfer sample and P2-E's 14-photo
source fixture have different comparison revisions or inputs. Compare
within each published pair.

No TeX manual impact. The changes concern generated source, crawler
metadata and maintainer qualification.

## Owned browser fixture reliability

All repository headless Chromium owners share
`tests/support/headless_browser_fixture.mjs`, including the Admin drawer and
standalone title-matching benchmark. It discovers DevTools only from the exact
new profile's `DevToolsActivePort`, checks `/json/version` on that owned loopback
port, and bounds endpoint discovery, socket open, protocol requests, navigation,
fixture result, graceful close, exact process-tree escalation and private-profile
removal. Browser assertions and native input stay with their existing owners.
The static website owner allows up to 30 seconds for its first endpoint startup
because the two confirmed 2026-12-03 failures each ran 17.17 and 22.55 seconds
before reporting an unavailable endpoint; a shared 165-second page/viewport
budget leaves 15 seconds beneath its 180-second audit child. These durations do
not identify the exact endpoint-file failure cause. Chromium stderr announcing
`DevTools listening` remains diagnostic only and does not establish that the
profile endpoint file or WebSocket is usable.

The WinApp-linking browser owner records independent desktop Chromium, narrow
Chromium and optional Firefox journeys. Its 240-second child budget composes two
15-second PHP renders, 30-second per-profile Chromium startup, both 15-second
fixture result windows and cleanup, optional Firefox version/startup/result,
GeckoDriver tree termination and report overhead. Firefox remains exercised
only where the hosted prerequisite is present and must be reported accurately.
Its per-journey records retain exact same-origin POST Origin, root-only Referer,
Sec-Fetch-Site, session cookie and form/CSRF payload checks, absent callback
Referer, ordered requests, observed legacy probe, successful device removal and
viewport overflow assertions. Each callback uses a unique journey identity so
late requests cannot be charged to the next viewport. A loopback callback is a
transport fixture; it is not a live installed WinApp authorization test.

The opt-in **WinApp diagnostics** workflow profile `browser-linking-diagnostics`
runs only the registered linking owner ten times serially on its exact workflow
SHA. Each attempt log and a cumulative summary are uploaded even when a later
attempt fails; this profile is independent of required FULL owners and does not
retry away a failed result.

`tests/headless_browser_fixture_lifecycle_test.mjs` fault-injects an owned
process tree whose parent and child ignore normal termination, then a completed
fixture whose `Browser.close` hangs. It verifies the captured PID identities,
forced escalation, child settlement and teardown classification. Existing
browser owners retain real Chromium protocol/navigation/application assertions;
finite hosted repeats are evidence, not proof that future infrastructure
failures are impossible. The linking workflow preserves per-stage records in
`cache/test-audit/`; website artifacts upload the same helper checkpoints.
