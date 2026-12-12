# Browser lifecycle ownership

## Photo description overlay lifecycle

The shared lightbox renders the existing photo description as a transparent,
non-interactive text layer. Empty descriptions produce no layer. Text is
inserted through safe text APIs and keeps meaningful line breaks. The overlay
stays within the visible part of the photograph during zoom and pan. It
remains visible when the fullscreen controls hide, and pointer input passes
through it to the viewer. Style values come from bounded configuration and
use allowlisted classes and CSS variables.

The viewer's `?` control exposes the complete current photo description in
the Controls panel in every mode. While that panel is open, it holds the HUD
visible and temporarily hides the overlay to avoid duplicate captions.
Closing Help restores any enabled overlay. While the caption is on the
photo, the viewer exposes the full text as the stage's accessible description.

Gallery presentation can opt in independently for slideshow, manual fullscreen,
and ordinary lightbox; all are disabled by default. When modes overlap,
slideshow wins, followed by manual fullscreen, then ordinary lightbox. The
shared viewer resolves this against the current mode on each transition. An
ordinary mobile lightbox uses the lightbox setting in its automatic viewport
shell. Each field uses an explicit photo override, then the active presentation
gallery setting, then the safe default. A sparse photo document preserves
inheritance and explicit false values. The overlay follows the current image
identity/generation and existing transition lifecycle, so stale descriptions do
not appear during navigation, quality promotion, close/reopen, or asynchronous
metadata updates. It adds no image request or slideshow timer.

Authorized administrators can edit the current photo description from the
viewer without leaving normal lightbox or manual fullscreen. The compact pencil
editor is opened from the toolbar/HUD and contains only the description, Save,
and Cancel. It is unavailable during slideshow. The native dialog is a
descendant of [data-lightbox] and uses the existing modal and native Escape
owners, so manual fullscreen remains active. While it is open, viewer shortcuts,
arrows, and close are inert; Escape leaves a dirty edit open and announces its
status, while explicit Cancel discards the draft. Opening the editor preserves
the current photo, zoom, and pan. It uses the active photo's physical source
identity, including in Smart Galleries. Saving updates the existing source
description through the authorized mutation path and reconciles the affected
card, editor, overlay, and cached viewer metadata in the current administrator
view without a document reload or media request. An empty source description
removes an enabled overlay; existing visibility and style inheritance remain
unchanged. A locale-translated overlay remains unchanged until its translation
is edited. The edit follows the current photo identity and generation so
navigation or a late response cannot display a different photo's description.
Errors retain the draft for a safe retry.

The photo settings editor also exposes Save beside the description. This action
uses the same full-form submit owner as the original bottom Save control, so validation
and other dirty settings are committed together. In gallery context, confirmed
edits reconcile the affected card and metadata without resetting scroll,
selection, filter, sort, page, or unrelated viewer state. The ordinary form
submission remains available when JavaScript is unavailable.

## Lightbox navigation transaction

Active-image content detection is synchronous and bounded inside the guarded
decoded-image presentation path, before canonical geometry and fade covers
commit. It neither schedules background analysis nor starts image requests.
The 64-entry cache is keyed by photo/authorized source URLs/indexed dimensions
and detector version; quality upgrades reuse normalized bounds only for the
same aspect (2% rounding tolerance). Resize, zoom and fullscreen never resample.
The session original-frame override resets zoom and updates both existing HUD
groups; a fade retains its captured mode until its target is committed.
Teardown removes injected controls and clears the rectangle cache.
Detection resolves edges independently: a dim natural side gradient cannot
discard a proven horizontal matte pair. Matched opposite bands can support
sustained darker transitions on both edges. One independently qualifying edge
may corroborate a sharp mean brightness step beside an opposite flat or sparsely
lit edge. The step must persist from the boundary; it cannot borrow a ramp or
another unqualified mean step. Unmatched dim edges, uniform dark fades and
gradual boundaries remain intact. If an axis remains incomplete, a stricter
black-pixel scan probes a symmetric pair before near-black content can be
absorbed into a band. Both measured cuts need immediate sustained mean steps;
one also needs sustained spatial variation. Symmetry never creates an unmeasured
opposite cut. If the stricter pair fails, a shared cut may retry at the larger
measured width, within the existing two-pixel tolerance. Both ordinary band
scans must admit every additional line as opaque black/noise, and immediate
step/texture proof starts again at that cut. This handles compressed boundary
mixing without borrowing an inward ramp or widening the sampling budget.
Unproven boundary pixels remain inside the returned content rectangle.
Preparation returns target crop/stage metrics without publishing them. Its
temporary normal-stage measurement is restored in the same task, and incoming
pixels are first painted with their crop already applied. Navigation retains
the outgoing DOM geometry until a guarded decoded replacement commits.
An overlay-level cover avoids outgoing-stage clipping and global image maxima.
Incoming and outgoing opacities share the fade duration, including when their
visible rectangles differ. Stale-cover removal cannot clear a newer fade;
current completion restores the live surface only after its replacement has
survived the paint boundaries. Resize/fullscreen/map changes refit the cover.

`public/assets/gallery-modules/lightbox-navigation-lifecycle.js` owns the
canonical target index, image ID, generation, phase, and signal for one active
lightbox intent. `lightbox.js` creates one owner per setup and reads its
`index`, `imageId`, `generation`, and `snapshot()` accessors; it keeps no second
mutable current-index or generation copy. DEV diagnostics render a copied owner
snapshot rather than maintaining another navigation state machine.

`begin(index, imageId)` aborts the prior logical signal, advances the
generation,
and returns a frozen transaction token. Sparse-card navigation begins before the
shared metadata-window request; `bindImageId(index, generation, imageId)` binds
the server-provided ID once the card arrives without changing the generation.
Callbacks retain the established `(index, generation)` projections and ask
`isCurrent()` before they can update the image, loading/error UI, quality
progress, transition, or telemetry. `setPhase()` owns the current diagnostic
phase; `settle()` records displayed/failed while leaving the displayed
generation
current so same-photo quality work remains valid.

The navigation signal retires logical callbacks when a newer intent starts or
the viewer closes. It does not cancel shared metadata-range requests, reusable
neighbor-preview work, the separately owned map-popup selection, slideshow
preparation, or quality requests. Those owners keep their own cancellation
scopes. Close invalidates the generation and retains the last selected index;
setup teardown calls terminal `dispose()`. The independent transition token
continues to guard cross-fade and zoom presentation work.

`tests/lightbox_navigation_lifecycle_test.mjs` executes the owner directly. It
covers target identity, sparse-ID binding, phase settlement, stale completion,
close/reopen, and terminal disposal.
`tests/lightbox_navigation_transaction_liveness_test.php`
continues to protect coordinator integration and the no-shadow-state contract.

## Public modal focus and compact browsing

`public-modal-lifecycle.js` owns focus and background isolation for the existing
lightbox shell and its body-level map. Deferred activation acquires the same
owner while the initial loader is visible. Each layer retains its opener;
covered branches keep their previous `inert` state, including dynamically added
background nodes. Tab and Shift+Tab wrap in the active layer. Escape dismisses
the map before the lightbox, and closing returns focus to the opener. Native
dialogs retain their browser top-layer focus ownership. Viewer teardown releases
both layers without focusing detached controls; unloaded documents cannot
acquire a new modal layer. When an existing editor moves from covered background
into the viewer, the same owner restores its original inert state and reconciles
focus into the visible nested dialog. This preserves late quick-tag setup and
its trusted keyboard flow without changing media or gesture ownership.

`lightbox.js` retains navigation, map rendering and gestures. Help and split-map
dismissal precede fullscreen/viewer dismissal. Header language links and the
localized login return destination follow photo entry, exit and history events.
Language, anonymous preview and visual-preview context survive photo transitions.
Unavailable map buttons are hidden and disabled together; all interactive
Leaflet markers carry purpose-specific title/alt names and retain keyboard
popup activation.

The 760px/coarse-pointer CSS owner also fits narrow mouse/keyboard viewports.
Normal-stage inline reserve is 12rem on desktop and 1rem on compact layouts;
arrows overlay the compact stage rather than consuming separate grid columns.
Touch-device detection, one-finger swipe at 100%, zoom pan and two-finger pinch
continue through their existing listeners. Tag results share the home/subgallery
single-column breakpoint. Public component text follows Theme foreground/panel
tokens; accents decorate controls without becoming low-contrast small text.

Floating widgets use the existing geometry solver, now also excluding primary
gallery/photo previews. Unreachable placements retain the in-flow fallback and
saved coordinates. Compact Top/Down controls appear while browsing the listing
and yield to focused inputs and open popovers.

`public_ux_browser_test.mjs` serves the real CSS/viewer at 320/390px and rotated
landscape in isolated frames. It covers focus restoration, map availability,
route context and the browser's combined PointerEvent/TouchEvent gesture paths.
`lightbox_map_browser_test.mjs` retains map/navigation coverage and checks marker
names and standalone-map Escape. Real phones and other browser engines remain
manual coverage.

## Lightbox nearby-preview queue

`public/assets/gallery-modules/lightbox-preload-lifecycle.js` owns one bounded
responsibility: scheduling and cancelling the nearby-preview queue for one
`setupGalleryLightbox()` instance. `lightbox.js` creates it through
`createLightboxPreloadLifecycle()` after validating the viewer markup. Importing
the module starts no work; construction registers one abort listener and starts
no timer or request.

The lifecycle module owns the queue, queued-source deduplication, generation,
active slot count, scheduled drain handle, and preload abort controller. The
viewer supplies authorized sources, decoding, connection policy, and optional
diagnostics. The preload queue does not own foreground navigation generation;
that state belongs to the transaction owner above. There is no second queue
generation or event bus in the viewer.
The decoded cache and detached media work belong to the resource owner below;
metadata requests, slideshow-original preparation, quality promotion, DOM
listeners, and viewer presentation remain in `lightbox.js`.

### API and integration contract

The factory takes the setup owner's `signal`, a `preload(src, {signal}, reason)`
callback, a `concurrency()` callback, optional `onError(error, src)`
diagnostics,
and a scheduler (the viewer passes `window`). The preload callback must return
its completion promise and honor cancellation. The existing detached loader
removes its source and settles on abort; the queue does not claim to cancel
arbitrary promises itself. Concurrency policy returns one or two slots, as
before: one for mobile/touch, 3G, Save-Data, or slower connections; two
otherwise.

| API | Ownership and effect |
| --- | --- |
| `enqueue(src, reason, generation)` | Deduplicates queued URLs and schedules FIFO work. Empty sources, obsolete generations, and disposed instances are ignored. Omitted generation means the current one. |
| `reset({abortActive: false})` | Advances the generation, clears queued work and its scheduled callback, and preserves already running requests and their signal. |
| `reset()` | Also aborts active nearby/immediate preview work and creates a fresh signal for reopening. It does not reset the active count early: old promises release their own slots when they settle. |
| `dispose()` | Terminal, idempotent cancellation. Removes the setup abort listener, clears queued work/timers, aborts the signal, and refuses later work. Setup owner abort calls it automatically. |
| `generation`, `signal` | Read-only access to the single queue generation and current cancellation signal. Immediate current-preview warming shares this signal without occupying a queued slot. |
| `snapshot()` | Returns copied scalar diagnostics; queue containers and counters cannot be mutated by the viewer. |

Idle scheduling retains a 350 ms timeout and uses an 80 ms `setTimeout`
fallback.
At most one drain is scheduled at a time. The callback checks its captured queue
generation, so a callback dispatched before cancellation cannot drain a reopened
queue or clear that queue's handle. Successful or rejected preload promises each
release one slot. Synchronous decoder or diagnostic errors cannot strand the
remaining queue. Rejected background promises are consumed after releasing their
slot; foreground presentation keeps its existing error path.

| Viewer event | Queue action |
| --- | --- |
| Ordinary next/previous navigation | `reset({abortActive: false})`; active previews stay reusable. |
| Close or backgrounding an open viewer | `reset()`; obsolete neighbors and active preview work are cancelled. Reopen uses the same owner with a fresh signal. |
| Public fragment replacement / setup teardown | The setup controller aborts, permanently disposing the old queue. The replacement setup creates its own owner. |

## Lightbox decoded-resource lifecycle

`public/assets/gallery-modules/lightbox-resource-lifecycle.js` owns one setup's
decoded exact-URL cache, detached image nodes, tracked Fetch readers, idle/size
eviction, hidden cleanup timer, and cache-result association. The coordinator
passes already-authorized URLs and keeps active quality tokens, progress UI,
visible DOM images, metadata windows, and nearby queue scheduling in their
existing owners. Navigation signals never cancel shared foreground decode or
metadata work; the queue has its own cancellation scope, while active quality
Fetch work uses its dedicated request signal.

The reusable cache retains a 12-entry desktop limit, a 6-entry mobile limit,
pending-promise reuse, foreground retry of failed/null entries, and a 60-second
idle age measured from settlement or the most recent touch. Pending entries are
never evicted. Hidden viewers reset nearby previews immediately and let the
resource owner release settled entries after the same bounded idle interval.
`clear()` cancels work and empties a reusable owner on close; `dispose()` is
terminal on setup teardown. Eviction only drops a cache reference, so a decoded
node already handed to the visible image is unaffected.

`snapshot()` exposes copied scalar counts for detached image loads, tracked
quality loads, and Fetch transfers. Performance diagnostics must report these
categories separately; tracked Fetch work is not a detached `Image` load.
`tests/lightbox_resource_lifecycle_test.mjs` covers pending reuse, retry,
bounded eviction, hidden cleanup, settlement races, signal isolation, and
clear/dispose behavior.

`resetLightboxPreloadQueue()` remains the viewer adapter that clears
`preloadedSources` diagnostic bookkeeping and delegates reset options.
`queueDecodedLightboxPreload()` retains immediate decoded-cache reuse and
delegates uncached sources. Close calls the reusable resource owner's `clear()`;
setup teardown calls terminal `dispose()`. The viewer separately cancels
metadata, quality, slideshow, transition, and map work through their existing
owners. Settling promises may briefly retain a retired instance until their
completion microtasks run; epoch and entry checks prevent cache reinsertion.

### Public behavior boundaries

Both permanent thumbnail renderers (`progressive` and `responsive`) feed the
same card-source adapter. Nearby warming still selects only a provided preview;
metadata-only cards cannot substitute an original for a missing preview.
Neighbor full-source radius remains zero. Existing authorized card URLs are
passed through unchanged; this module introduces no media endpoint or fetch.

The single viewer, centered 100% geometry, 100-400% zoom range, pan/fullscreen
controls, and synchronous assignment of the active original on deliberate zoom
stay in the existing viewer. A current live-image error restores its protected
preview immediately and cancels the matching tracked request; stale errors
cannot restore over a newer navigation. Slideshow-only full-image preparation
and the no-JavaScript navigation fallback also retain their existing paths.

### Verification and central integration

`tests/lightbox_preload_lifecycle_test.mjs` executes the actual lifecycle module
with controlled scheduling and promises. It covers FIFO/deduplication, both
timer
APIs (including handle zero), dynamic concurrency, soft/hard reset, stale
callback
suppression, synchronous throws, rejected promises, diagnostic failure, terminal
disposal, pre-aborted setup, and 30 repeated close/reopen/fragment-owner
replacement
cycles. It also executes the production viewer factory, resource owner, and
source-selection/reset adapters with both renderer labels to check preview-only
warming, actual cache reuse, shared cancellation, and mobile/connection policy.
These are runtime seam tests, not a full DOM/browser rendering simulation or
server authorization test.

The focused fixture passed 12/12 cases on 2026-10-06 using Node v24.18.1.
A central PASS is not inferred from these focused results.

`lightbox_preload_lifecycle_test.mjs` is registered in the `node_tests` map in
`scripts/audit_registry.php`. No browser fixture or special arguments are
needed.
The three existing PHP contracts below now read the moved queue code from its
owner while continuing to check the viewer adapters; their unrelated assertions
remain in place:

- `tests/lightbox_resource_lifecycle_test.php`
- `tests/lightbox_navigation_loading_regression_test.php`
- `tests/lightbox_cache_eviction_liveness_test.php`

The central audit remains responsible for these contracts, the zoom and
slideshow
contracts, JavaScript syntax, and other registered suites. The measurement
helper
below is an explicit reporting command, not another runtime test registration.

### Asset revisions and deployment integration

The viewer imports the new module with
`?v=20260920-lightbox-preload-lifecycle-v1`. Both public entrypoints and the
Admin side panel import the deferred loader at that revision. The side-panel
change propagates through the Admin operations re-export and entrypoint.
The new lifecycle asset participates in both `$scriptVersionPaths` arrays in
`app/views/layout.php` beside `lightbox.js`.
Future lifecycle-module edits must also bump the versioned import in
`lightbox.js`.

`lightbox-deferred.js` already propagates `data-gallery-asset-revision`, falling
back to its own import revision, into the dynamic `lightbox.js` URL. Its loader
implementation needs no change. Regenerate and check `app/core-manifest.json`
after final
source edits and before deployment/handoff packaging.

## Source and compression measurements

Baseline: Git commit `1b823be89095415b3e0991acb9f0a5b3002df024`. The initial
viewer
was unmodified relative to this baseline. Measurement uses UTF-8 source with LF
line endings on both sides, gzip level 9 and Brotli quality 11, compressing each
asset independently before summing. This removes checkout CRLF differences and
models separate compressed bodies without claiming actual HTTP transfer sizes.
Runtime: Node v24.18.1, zlib 1.3.1-e00f703, Brotli 1.2.0. Measured 2026-09-20.

| Asset / revision | Lines | Source bytes | gzip bytes | Brotli bytes |
| --- | ---: | ---: | ---: | ---: |
| Baseline `lightbox.js` | 7,792 | 352,983 | 67,564 | 53,837 |
| After `lightbox.js` | 7,709 | 349,249 | 66,919 | 53,370 |
| New lifecycle module | 174 | 7,313 | 2,108 | 1,751 |
| After, combined | 7,883 | 356,562 | 69,027 | 55,121 |
| Combined change | +91 | +3,579 | +1,463 | +1,284 |

Reproduce from the repository root:

```text
node tests/support/lightbox_lifecycle_size.mjs 1b823be89095415b3e0991acb9f0a5b3002df024
```

The helper prints per-asset SHA-256 fingerprints as well as totals, compression
versions, and deltas. It reads the baseline directly from Git and the after
files
from the working tree. Other imports and assets are excluded from this slice's
totals; the new module adds one static dependency to the deferred viewer graph.
The parent file shrank by 83 lines and 3,734 bytes, but the combined compressed
payload grew. The measured benefit is a separately testable lifecycle owner,
not a demonstrated startup or navigation speed improvement.

## Operational measurement gap

### Navigation and resource extraction measured on 2026-10-06

The campaign baseline is `1ea39b1f4755788e3649c091e1703b7460147e98`.
The same LF/UTF-8, gzip level 9, and Brotli quality 11 method above now includes
all four ownership assets. The existing nearby-preview owner was present in the
baseline; the navigation and resource owners were absent. Runtime versions are
Node v24.18.1, zlib 1.3.1-e00f703, and Brotli 1.2.0.

| Asset / revision | Lines | Source bytes | gzip bytes | Brotli bytes |
| --- | ---: | ---: | ---: | ---: |
| Baseline viewer and preload owner | 7,781 | 354,865 | 69,656 | 55,493 |
| Current `lightbox.js` | 7,383 | 339,704 | 66,295 | 52,639 |
| Current preload owner | 177 | 7,482 | 2,143 | 1,785 |
| Navigation owner | 280 | 10,323 | 2,729 | 2,321 |
| Resource owner | 808 | 33,168 | 7,666 | 6,660 |
| Current combined | 8,648 | 390,677 | 78,833 | 63,405 |
| Combined change | +867 | +35,812 | +9,177 | +7,912 |

```text
node tests/support/lightbox_lifecycle_size.mjs 1ea39b1f4755788e3649c091e1703b7460147e98 --owners
```

The coordinator shrank by 221 lines and 7,679 source bytes. The combined assets
grew, including typed API documentation and independently testable state owners.
This is ownership and regression evidence; browser startup, transfer, and
navigation performance improvements have not been demonstrated.

Real-phone browser benchmarking is unavailable for this slice. Representative
desktop/phone compressed HTTP transfer, parse/evaluation, initialization timing,
rendering, decoded-memory behavior, and long-session interaction measurements
have not been collected. Node fixture durations are not browser speed evidence.
No additional lazy-loading change is justified by these size results alone.

Before claiming a loading improvement, compare the same gallery and device under
anonymous, logged-in, and Admin sessions, with cold and warm caches and both
thumbnail renderers. Record server compression and Resource Timing transfer
sizes separately from source compression, and browser parse/evaluation/setup
timing separately from image decoding and network latency. Repeat open/close,
rapid navigation, background/foreground, and public fragment replacement while
checking retained listeners and requests. Complete the existing zoom/fullscreen,
mobile swipe, maps, voting, strip/carousel, slideshow, protected-media, and
no-JavaScript browser matrix in `TESTING.md`. These operational checks remain
open even when central deterministic contracts pass.
