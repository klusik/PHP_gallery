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
Fullscreen keeps the incoming photo fully opaque beneath the outgoing stage.
The outgoing opacity fades over the prepared photograph. Its opaque matte
covers incoming-only areas before the fade, including mixed crop rectangles.
The map uses a separate pane. Windowed browsing retains complementary opacity
for its fitted stages and translucent gallery overlay. The same incoming image
node moves into the canonical zoom surface. Its source, cover style cleanup,
crop and live opacity commit together. Cancellation releases the retired
navigation's callbacks. Resize, fullscreen and map changes refit the cover.

`public/assets/gallery-modules/lightbox-navigation-lifecycle.js` owns the
canonical target index, image ID, generation, phase, and signal for one active
lightbox intent. `lightbox.js` creates one owner per setup and reads its
`index`, `imageId`, `generation`, and `snapshot()` accessors. The committed
record separately owns the live node's card and index. Maps, zoom, captions,
voting and editor controls use that record while a different target is pending.
Photo-open telemetry is emitted after commit and paint, or after the first
presentation reveal. Diagnostics can report both requested and displayed
indices without inferring one from the other.

`begin(index, imageId)` aborts the prior logical signal, advances the generation,
and returns a frozen transaction token. Sparse-card navigation begins before the
shared metadata-window request. `bindImageId(index, generation, imageId)` binds
the server-provided ID once the card arrives without changing the generation.
Callbacks retain the established `(index, generation)` projections and ask
`isCurrent()` before committing the image, reporting request progress or
changing transition state. `setPhase()` owns the diagnostic phase and
`settle()` records whether the requested image displayed or failed. Explicit
zoom and other actions captured on the displayed photo keep their own
identity guard.

The navigation signal retires logical callbacks and the foreground consumer of a
shared decode when a newer intent starts or the viewer closes. Other consumers
can retain the underlying resource work. Shared metadata, map selection and
explicit zoom keep their own scopes. Close invalidates the generation and
retains the last selected index. Setup teardown calls terminal `dispose()`.

Manual fullscreen and slideshow use `prepareLightboxTarget()` to acquire a
decoded source before the guarded geometry, presentation, and metadata commit.
Manual fullscreen uses a ready authorized original directly. A ready exact
preview can commit the requested photo while its original is still preparing.
For a cold, isolated selection, both authorized representations can prepare
concurrently. The first decoded result can present, with priority for an
original that is already ready. A new original waits through the 150 ms
coalescing window when a preview is ready or when rapid input or constrained
preloading makes early cancellation likely. Existing ready and pending work,
including an existing retry allowance, can be acquired immediately. A photo
with a single authorized source uses that source. The previous valid photo
remains visible until the chosen representation is ready to present. The
ordinary mobile viewport shell and other windowed navigation stay preview-first.

The mode preparation can replace a preview with its decoded original inside
the existing zoom surface. This uses the currently authorized URL and checks
the displayed photo, source gallery, catalog, and navigation generation.
Entering fullscreen can upgrade the photo already displayed in ordinary
lightbox, including a retained Smart Gallery photo outside a refreshed order.
The same-photo swap preserves the current zoom, pan, crop, URL and photo
context, with one photo-open event and one navigation transition. A failed
original leaves the successfully displayed preview available. A gallery catalog
revision invalidates pending work before reconciling the visible photo with
the new authorized order.

Automatic playback starts the next original's preparation while the current
photo is stable. The transition begins after both the stable interval and the
next original's decode are complete. The interval starts after the original
commits or the first-photo reveal completes. If preparation runs past the
interval, the previous photo stays on screen and the loading visuals stay
hidden. The pending state, accessibility announcements, and diagnostics remain
available to their owners. Movement, a tap or keyboard navigation can reveal
the controls. Inactivity hides the HUD and cursor while configured photo
captions remain visible. If the next source fails, autoplay stops and shows
the existing recovery message with the retained photo. Next can move beyond
the failed target. Starting the slideshow again retries it. Consent and
soundtrack remain under their existing owners.

`lightbox-transition-policy.js` owns the independent session-only fullscreen
selector and motion policy. The 80 ms default, Off, 500 ms, 1000 ms, and 2000 ms
options affect only manual fullscreen steps. Automatic timing retains its own
controls. Reduced motion, Off and rapid navigation use an immediate swap. The
fullscreen reveal has no blend mode or opacity animation on the incoming photo.
Presentation launch fades a black cover away from the already opaque first
photo. HDR source bytes and physical output are separate evidence. See the
fixture and HDR verification steps in [TESTING.md](../TESTING.md).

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

## Lightbox nearby preload queue

`public/assets/gallery-modules/lightbox-preload-lifecycle.js` schedules the
ordered, authorized preload window for one viewer setup. `rebase(items)`
retains applicable in-flight items and cancels obsolete interests by URL.
Closure and backgrounding call `reset()` to release speculative work. Setup
abort calls terminal `dispose()`. The queue owns its scheduled drain and active
slots. Canceled slots remain active until their promises settle. Neither queue
cancellation nor a new foreground generation can cancel a shared decode while
another current consumer still owns it.

The window contains up to four previews per direction. On eligible desktop
connections, fullscreen queues the two immediate previews first, then the
original in the latest navigation direction, farther previews and the
opposite original. Reversing direction reorders that same window. The queue
limits speculative originals to one active slot, leaving capacity for
previews. Save-Data, slow connections and mobile viewport policy reduce the
preview window and suppress speculative originals. Foreground navigation can
still acquire its requested original. Missing metadata uses the existing
authorized range endpoint, deduplicated by range. Preview speculation uses
separately authorized preview URLs. Both public thumbnail renderers feed
this same card-source adapter.

Idle scheduling uses the existing 350 ms idle timeout and 80 ms timer fallback.
The viewer supplies one or two active slots according to device and connection
policy. A superseded drain cannot consume a new window. A throwing callback or
rejected preload still releases its slot.
The visible picture strip owns its native preview elements. Replacement and
dismissal clear their image sources and cancel the strip animation timer.

## Lightbox decoded-resource lifecycle

`public/assets/gallery-modules/lightbox-resource-lifecycle.js` owns the decoded
exact-URL cache, per-consumer cancellation, detached images, and tracked zoom
Fetch. Active fullscreen navigation and slideshow join an existing ready or
pending exact-source result when available. A current navigation raises the
request priority hint without restarting a pending transfer. The first shared
attempt has an eight-second load/decode deadline, with at most one four-second
foreground retry. A preparation lease protects a required resource through
cache settlement and presentation handoff, including the automatic lookahead
hold. The live and fading layers account for the separate compositor reserve.
Explicit zoom still assigns the displayed original in the input task and
forgets the old cache key before mutating the live node. An owned error restores
the authorized preview and clears progress. Fullscreen entry can adopt a
tracked same-photo load within the shared 12-second wait budget. A terminal
manual promotion keeps the existing frame. A terminal slideshow preparation
exits playback and displays the owned recovery status.

The cache uses 12 desktop and six mobile reusable entries. Its estimated byte
budget is 256 MiB by default, 384 MiB on desktops reporting at least 8 GiB of
device memory, and 128 MiB on mobile or devices reporting up to 2 GiB.
Estimates use eight bytes per original pixel, four per derivative pixel and four
extra bytes per pixel for each actual presentation layer. Three 3840 × 2160
originals and one visible surface use about 221 MiB. Three 5120 × 2160
originals and two active surfaces use about 338 MiB. Unknown preview
dimensions reserve 24 MiB. The queue defers unknown original sizes until
foreground demand or reliable dimensions. These estimates model budget pressure.
Foreground can exceed the budget while speculation yields. The queue keeps
relevant neighbors and releases unpinned originals outside its current window.
Close, context replacement and teardown revoke cache ownership. Hidden and idle
expiry release unpinned settled entries through the resource owner.

A retired detached load releases its listeners, source and application-owned
node references even when native decode is still pending. The resource owner
also runs the DOM removal lifecycle for a retired parentless image in a
disconnected document fragment. An isolated Chromium 156 replay identified a
viewport listener that retains these wrappers after `src` removal alone. The
fragment releases it without painting or transferring additional media. Keep
this compatibility path until supported engines release this listener on
source removal alone.

The existing diagnostic snapshot reports pending/ready reuse, peak estimated
bytes and active work. It keeps detached image loads, tracked Fetch requests and
body transfers identifiable. The browser test HTTP fixture measures encoded
request counts/bytes separately from the decoded memory estimate.

### Verification and central integration

`tests/lightbox_preload_lifecycle_test.mjs` and
`tests/lightbox_resource_lifecycle_test.mjs` cover the owned scheduling,
cancellation, reuse and eviction contracts. The registered lightbox browser
owner loads production CSS for navigation, zoom, source identity, crop and
mixed-aspect composition. The central audit owns those regressions and the
server authorization checks. Headless results establish source and SDR
compositing behavior. Physical HDR requires the display and browser procedure
in [TESTING.md](../TESTING.md).

### Asset revisions and deployment integration

The viewer, deferred loader consumers and the Admin re-export chain advance in
concert with revisioned dependencies. Both `$scriptVersionPaths` arrays in
`app/views/layout.php` include the transition policy beside the other lightbox
owners. The deferred loader propagates `data-gallery-asset-revision` through
the dynamic `lightbox.js` URL. Hosted candidate preparation owns generated
inventory and manifest updates.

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

## Lightbox zoom and media ownership
Always exercise shared-link query flags through the anonymous request guard.
For native fullscreen refusal, use the production CSS in a browser and assert
decoded photographs have a nonzero stage on desktop and narrow viewports.

The public lightbox zoom is a single-viewer feature. Keep `data-lightbox-stage`,
`.lightbox-zoom-surface`, and
`data-lightbox-img` as one coordinated presentation path rather than adding a
parallel fullscreen viewer or a second
media authorization route. Scale is bounded to 100-400%. The fitted 100%
photograph is explicitly centered; the zoom
surface owns the real enlarged CSS width/height and grows around that center,
while translation-only transform moves the
surface for pan. Do not restore compositor `scale()` zoom on the image itself or
a fixed 100% clipping frame, because both
regress full-quality repaint and cursor geometry.

Pointer/pinch anchoring must be calculated from canonical fitted image
dimensions, current scale, and current translation.
Do not feed an in-flight animated `getBoundingClientRect()` back into the next
zoom step. Repeated off-center zoom must
keep the same fractional photograph point under the cursor/midpoint without
accumulating top-left or bottom-right drift.
Fullscreen must preserve both X and Y pan range and keep close/HUD controls
above the transformed media layer for hit
testing.

At exactly 100%, passive quality selection may choose a larger authorized
candidate for a large or high-DPI stage. Any
deliberate zoom above 100% must synchronously assign the already-authorized
active card `data-full-src` to the live
`data-lightbox-img` in that same input task. It must not wait for fullscreen,
resize, a debounce, detached decode,
`requestAnimationFrame`, or another mode transition. Cancel pending preview
cross-fades first, keep navigation/quality
tokens scoped to the current image, restore the protected preview on failure,
and never prefetch neighboring originals
merely because the active photo is zoomed.

After changing zoom markup, geometry, quality promotion, fullscreen CSS, or
event routing, run the seven PHP
`lightbox_zoom_*` contracts plus `node tests/lightbox_zoom_model_test.mjs`,
JavaScript syntax checks, and the manual
browser matrix in [TESTING.md](../TESTING.md). Preserve the scoped gesture split: ordinary
mouse-wheel and two-finger trackpad scrolling pan a photo only above 100%, while
Ctrl+wheel (including Chromium trackpad pinch) zooms only the photograph. Safari
GestureEvents are the fallback for trackpad pinch; Command+wheel stays
browser-owned. At 100% keep one-finger mobile swipe navigation; above 100% allow
one-finger pan and two-finger pinch, including swipe-to-pinch and pinch-to-pan
handoff. Keep the OFP viewer independent: unmodified wheel scrolls only the
document, Ctrl+wheel/trackpad pinch zooms at the PDF cursor, touch pan/pinch
works within the document stage, and HUD colors/scale are independent of gallery
themes. Preserve maps, voting, strip/carousel controls, slideshow reset
behavior, authorized media access, and the no-JavaScript fallback.
