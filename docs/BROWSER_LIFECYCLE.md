# Browser lifecycle ownership

## Owned Chromium test fixtures

`tests/support/headless_browser_fixture.mjs` owns the spawned Chromium process,
its DevTools descriptors, the attached target, phase deadlines and finalization.
Website, linking, Gallery, Admin, Theme, Lightbox and MariaDB application
journeys supply their existing loopback fixtures, interaction and assertions.
They own their HTTP servers. Linking owns GeckoDriver separately and uses the
shared exact-process escalation helper. The audit registry owns workload
admission and the PHP orchestrator owns the outer watchdog.

Chromium's `--remote-debugging-pipe` takes inherited descriptors 3 (commands)
and 4 (responses). Node maps the private streams into the child at spawn,
including CRT descriptors on Windows. The required hosted Chromium owners
run on Linux. Use a direct Chromium-family executable or an exec-based
launcher that preserves these descriptors. The ASCIIZ decoder handles split
and coalesced frames, separates events from request responses, and terminates
pending commands on EOF, malformed data or a write failure. A complete valid
response is admissible strictly before the monotonic command deadline. At the
deadline instant the command expires in either callback order, including for
a CDP error response. Stderr is separate.
The fixture retains its Chromium sandbox, disposable profile, restricted
resolver and loopback HTTP origin. It needs no listening DevTools port.

A bounded `Browser.getVersion` response proves protocol readiness. A separate
readiness window keeps target attachment and document observation viable after
late startup. The main-frame origin and interactive state guard entry to the
journey. The state machine records the fixture result before entering one
shared shutdown. Absolute monotonic deadlines cap phases and preserve time
for process and profile cleanup. A timed-out or malformed transport can't
supply new commands to a closed fixture.

Graceful shutdown verifies direct exit and live process identities independently
of the `Browser.close` reply, EOF and child stdio closure. Chromium stays in
the audit worker's process group. The fixture tracks process identities by
PID and creation time, including captured descendants after direct exit.
Linux recovers reparented descendants through the exact inherited fixture
marker or disposable profile arguments. Escalation signals only verified identities.
The helper releases local streams and removes the profile once process
settlement is verified. It records a retained profile on unresolved cleanup. A genuine
assertion failure remains primary if cleanup also fails. Graceful success
requires a clean browser exit and process settlement even when a late or lost
protocol reply races exit. A required signal or incomplete cleanup fails.

On Linux the fixture arms a dedicated cleanup observer over private Node IPC
before Chromium starts. The observer sits outside the audit child's process
group and never launches a browser. Normal finalization releases the IPC lease.
If the owner disappears, the observer finds same-UID Linux processes carrying the
fixture's exact random inherited marker, verifies PID and creation identity
before signaling, and checks settlement. It removes only the original profile
directory identity. Recovery has its own hard stop and writes a separate
`browser-fixture-*-watchdog.json` checkpoint. The outer audit still reports the
fixture timeout. A matching profile argument alone does not grant the observer
permission to signal a process.

The fixture writes atomic, bounded progress to the existing
`cache/test-audit/browser-fixture-*.json` evidence. The checkpoint includes the
latest phase, UTC correlation time, monotonic budget, browser and Node versions,
process state, result and cleanup. The central inventory retains typed child
failures and the outer watchdog's last observed phase. The registered Node
lifecycle regression uses disposable processes and the real harness pipe.
The website's independent preview and publication gate retains its real browser
assertions and screenshot evidence.

### Chromium performance evidence

The existing checkpoint includes a versioned `performance` object on
successful and failed fixtures. The collector uses the same owned page
session and its existing deadlines. Setup and the first sample are queued
without delaying navigation or assertions. Final metadata collection can
spend up to 100 ms of unused active time after the terminal outcome. Mode
selection does not affect the ordinary fixture outcome. Transport failures still belong to the lifecycle.

The JSON retains the exact checkout SHA when verified, fixture and optional
named scenario, platform, architecture, hosted run ID, runtime and browser
versions, requested and observed viewport, UTC checkpoint timestamp and
monotonic elapsed times. Phase samples cover spawn, CDP and target readiness,
navigation, interaction, result, teardown and profile cleanup. The scenario
registry marks the existing Gallery visit, Admin panel and Lightbox map
journeys from navigation to the observed result. A `null` sample or phase
means unavailable or incomplete. The adjacent `browser-fixture-*.md` is a
compact terminal summary.

`Performance.getMetrics` retains first and final values for script and task
duration, layout and style recalculation times and counts. CDP duration units
are seconds. The collector records the Chromium clock domain and prefers
renderer thread ticks for CPU duration. The first sample follows interactive
document readiness. A difference is emitted only when both readings exist
in the same committed document generation and the second is at least the
first. Navigation during or between the asynchronous samples leaves differences unavailable. DOM counters
and JavaScript used and allocated heap bytes are instantaneous gauges.
Available Navigation Timing, first paint, first contentful paint and resource
entry count are read as fixed numeric fields. Navigation and paint offsets
are milliseconds relative to the document time origin.

Network aggregation counts request hops, redirects, failures, open requests,
encoded bytes, observed cache and disk cache hits, and service worker
responses. Counts describe the observed owned page session. Excess in-flight
identities increment `untracked`; encoded bytes describe observed completions
and redirects. No network request identifiers, original URLs, headers, bodies
or cookies appear in performance evidence. `foreground_sampling_ms` measures the final awaited metadata window.
`background_sampling_ms` sums the independent setup and baseline windows.
These observations do not measure Chromium execution costs, optional
profiling, notification processing or artifact upload.
Compare natural runs under #476 at matched environment, fixture and viewport.

Explicit on-demand selection on Linux uses a single canonical browser-map
case, one mode and a private, single-use lease. Admission validates the
live audit parent, the explicit diagnostic inventory and the actual checkout. Ordinary BASIC, FULL, integration and release
qualification never grant a profiling lease. A fixture with several Chromium
sessions profiles its first matching session. The independent capture modes
retain only sanitized evidence:

| Mode | Output beside the fixture checkpoint | Recorded evidence |
| --- | --- | --- |
| `trace` | `.trace.json` | Perfetto-compatible Chrome trace with allowlisted timeline event names and numeric microsecond timestamps and process identities |
| `render` | `.render.trace.json` | Selected rendering, layout, paint and V8 garbage collection timeline events |
| `cpu` | `.cpuprofile` | CDP CPU stack topology, script IDs, numeric source positions and microsecond sample time deltas |
| `network` | `.waterfall.json` | Bounded request-hop timing, status, resource kind, fixture locality, cache and byte counts |
| `heap` | `.heapprofile.json` | Sampled allocation sizes and stack positions with numeric parent identities |

The recorder requests stop after five seconds or at fixture completion. Stop
and output are bounded by the active lifecycle budget. It permits up to
2 MiB per artifact. Trace bodies and arguments, arbitrary script and function
names, URL paths and raw heap strings are excluded. The summary records
availability, truncation, duration, artifact filename and byte count. A
failed or truncated diagnostic does not change the fixture assertions or
the teardown reserve.

CPU profiles retain their original microsecond start and end times. Every
retained stack sample keeps its original timestamp. When a node or sample
limit removes attribution, the timeline uses an `(unattributed samples)`
root child for the missing spans, including a bounded suffix through the
original end of the capture. The `phpGalleryCoverage` field identifies
partial profiles and reports retained samples, omitted samples and omitted
nodes. Frame totals describe the captured stacks only. Viewers may include
the unattributed time in overall totals and may extrapolate the last sample.

No TeX manual impact. This changes test infrastructure and maintainer evidence.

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

Detect content synchronously on the guarded decoded image before crop/stage/fade
commit, without new requests or background analysis. Cache 64 entries by photo,
authorized source URLs, indexed dimensions and detector version. Reuse
normalized bounds across quality upgrades only at the same aspect (2% rounding
tolerance). Resize, zoom and fullscreen do not resample. Original-frame mode
resets zoom and updates both HUD groups. An in-flight fade retains its captured
mode. Teardown removes injected controls and crop cache.

Each axis is independent. A dim gradient on one side cannot discard proven matte
bands on the other axis. Opposite bands require sustained dark transitions.
One qualifying edge may corroborate an immediate brightness step next to an
opposite flat or sparsely lit edge. Never borrow a ramp or unproved step. When
an axis remains incomplete, a stricter symmetric black-pixel scan needs two
measured cuts with immediate sustained mean steps and sustained spatial
variation on at least one. On failure it may retry a shared cut at the larger
width within two pixels, only after both ordinary scans admit the added lines
as opaque black/noise. Reprove step and texture at the new cut. Never invent
opposite measurements or exclude unproven content.

`lightbox-navigation-lifecycle.js` owns one pending index/ID/generation/phase/
signal per setup. A separate committed card/index/live node remains the owner
for map, zoom, captions, votes and editor controls. Telemetry follows committed
paint or initial presentation reveal. Diagnostics distinguish requested from
displayed index.

| Stage | Contract |
| --- | --- |
| Begin and bind | `begin(index, imageId)` aborts the old signal and returns a frozen generation token before any sparse-card metadata fetch. `bindImageId(index, generation, imageId)` binds the returned ID without a new generation. `lightbox.js` reads owner accessors; callbacks keep `(index, generation)` and check `isCurrent()` for image/progress/transition. `setPhase()` records diagnostic phase and `settle()` records displayed/failed outcome. |
| Decode and select | Fullscreen and a windowed viewer reporting `dynamic-range: high` prefer the original. Manual navigation uses an already decoded original directly. If only the preview is ready, present it while the same generation prepares the original through the exact-URL resource owner. Promote the visible preview within that generation and preserve its photo context. If neither source is ready, keep the prior photo until the requested source or authorized fallback can be presented. A terminal original failure retains the target preview. Slideshow keeps its original-only preparation and stops on a failed original. Use the only authorized source when just one exists. Ordinary SDR browsing keeps its viewport preview and explicit zoom path. |
| Geometry and commit | Preparation returns crop/stage metrics without publishing; temporary normal-stage measurement is restored in the same task. Incoming first paint uses target crop over unchanged outgoing geometry. An overlay cover avoids stage clipping and global image maxima. Fullscreen keeps incoming opaque; the outgoing stage/matte cover incoming-only areas before fading, including mixed crops. Windowed fitted stages use complementary opacity over the translucent overlay. Map remains separate. Move the same node into canonical zoom surface and commit source, cover cleanup, crop and opacity together. Refit covers on resize/fullscreen/map change. |
| Same-photo promotion | Recheck authorized URL, displayed photo, source gallery, catalog and generation. Fullscreen may upgrade a retained Smart photo outside refreshed order. Keep zoom/pan/crop/URL/context and one open event/transition; failure retains preview. Catalog revision cancels pending work before reconciling authorized order. Captured zoom and other displayed-photo actions retain their own guard. |
| Playback | Prepare next original while the current photo is stable; advance only after decode and the interval since original commit or first reveal. A delayed decode keeps prior photo and hides loading visuals while retaining diagnostic/accessible pending state. Movement/tap/keyboard reveal controls; idle hides HUD/cursor but keeps configured captions. A failed next source stops autoplay with recovery message and current photo retained. Next may bypass the target; restarting retries. Consent and soundtrack retain existing owners. |
| Cancel and close | Retire logical callbacks and the foreground decode consumer. Other owners may retain shared resource work. Metadata, map and explicit zoom keep independent scopes. Close invalidates generation and keeps selected index. Teardown calls terminal `dispose()`. |

`lightbox-transition-policy.js` owns session-only manual fullscreen motion.
The Medium default is 500 ms, with Off/80/1000/2000 ms available. Automatic playback keeps its independent interval and fade.
Manual navigation between two previews uses a direct swap. A new selection
retires the preceding fade and can swap directly to a ready preview when it
interrupts a fade to a preview. Other variant pairs use the configured fade.
Reduced motion and Off use a direct swap. An explicitly zoomed preview keeps
its in-place quality handoff geometry. A committed swipe joins the same
navigation policy on release. Fullscreen keeps the incoming layer opaque.
The HDR-capable windowed viewer uses the same opaque incoming layer for
transitions involving an original where the stage has ordinary figure geometry.
The existing 3D carousel transition keeps its viewport-relative host.
In manual fullscreen, an original ready before the first painted preview wins
the existing presentation boundary. If the original decodes during the
preview fade, it replaces the incoming cover within the same outgoing opacity
animation. An installed preview still promotes with its own fade. Direct
original fades leave the transfer meter out of the fading stage, matching
slideshow. Neighbor preparation and its accessible status continue, and
visible progress returns after the fade.
First presentation reveals an
opaque photo by fading the black cover away. Use the [HDR fixture and physical
output protocol](../TESTING.md#web-lightbox-hdr-transition-qualification); HDR
source bytes alone provide no physical output evidence.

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

The window contains up to four previews per direction. Manual fullscreen and
the HDR-capable windowed viewer queue one original per direction. Immediate
fullscreen previews lead the window, followed by originals and then farther
previews. Originals start after the foreground settles. The latest navigation
direction ranks its original first. The queue permits one active speculative
original. Save-Data and slow connections suppress speculative transfers while
eligible already decoded originals stay reusable for reversal. Mobile keeps
the smaller resource budget. Automatic playback retains its one-step lookahead
and reuses the same source cache. Missing metadata uses the existing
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
Explicit zoom starts or joins the tracked original in the input task and
retains the decoded preview until installation. An owned error leaves the
authorized preview visible and clears foreground loading. Fullscreen entry can adopt a
tracked same-photo load within the shared 12-second wait budget. A terminal
manual promotion keeps the existing frame. A terminal slideshow preparation
exits playback and displays the owned recovery status.

Tracked loads pass the fetched bytes unchanged to native image decode through
an object URL. The exact authorized URL remains the resource identity, and a
reusable node keeps a working object URL until the cache owner retires it. This
uses the original gain map and avoids a second native request when HTTP cache
admission fails, including large images in Chromium's in-memory cache.
When decoded pixels exceed the available budget, a bounded slot can retain a
fresh cacheable adjacent original's encoded body. Foreground can join the
transfer, receive its current byte sample, or decode the completed body.
HTTP warming requires a fresh cacheable response, an admissible identity
Content-Length, and a matching completed body. The transfer indicator
distinguishes bytes from a reusable decoded node.

Initial source cards and sparse windows carry rotation-aware quality geometry
and an optional byte count from the indexed browser-served original. The
original Media route can serve a DNG display master or a legacy derivative.
DNG masters have no indexed byte count in this contract. The response and
observed image dimensions take precedence over a stale original manifest entry.
Budgeting uses the authorized sources already present in the current window.

One working-set estimate covers up to 12 desktop or six mobile entries, their
encoded bodies and active transfer buffers, pending decoded sources, and live
composition layers. Decoded estimates use eight bytes per Full/HDR pixel and
four per preview pixel. Each actual presentation layer accounts for four
additional bytes per pixel. Transfer admission reserves room for a possible
second copy when creating a Blob. A finished body moves from transfer buffers
to the encoded cache or a response-backed image URL under the same owner.

The requested budget sums the bounded workload, allowance for two composition
layers and space to assemble its largest known encoded body. It rounds in
32 MiB increments, with a 64 MiB minimum for known workloads. Retention uses
the ranked preload window and measured runtime occupancy. A one-increment
drop preserves the prior allowance to reduce churn on adjacent steps. Missing
geometry reserves 24 MiB for a preview and defers speculative original decode.
Unknown encoded sizes retain a 24 MiB per-response speculative limit. A window
without viable planning metadata uses the existing device-specific base budget.

The adaptive ceiling is 128 MiB at at most 1 GiB reported device memory,
192 MiB for other mobile and low-memory clients, 768 MiB for mid-tier desktop,
1 GiB for desktop with no valid hint, and 2 GiB for desktop reporting at least
8 GiB. Budgets authorize capacity without allocating it. A selected image may
exceed the device-specific budget as speculation yields. Application buffer and
decode admission enforce the absolute ceiling using declared and observed
inputs. If a blend cannot fit, the viewer can replace the old stage directly
when reclaiming its unleased sources makes room for the incoming layer. An
inadmissible original follows the existing preview or error recovery. Browser caches,
RSS and GPU memory are outside that measurement.

The queue releases unpinned originals outside its current window. A manual
fullscreen navigation borrows a matching pending resource through the owner
handoff and preempts competing speculative Fetch work when it needs network
capacity. One fresh adjacent response may finish encoded if its remaining bytes
are at most 768 KiB and its projected completion fits the shared budget. The
queue suppresses a preempted speculative restart for that selection. Fetch
priority hints apply at request start and native-image promotion remains separate.
Close, context replacement and teardown revoke cache ownership. Hidden and idle
expiry release unpinned settled entries through the resource owner.

The fullscreen progress surface remains visible while foreground or adjacent
original work is queued, transferring, decoding or installing. When it
settles, the surface hides after a short readability delay independently of
HUD activity. On narrow fullscreen stages, reserve the measured caption
height independently of HUD visibility. New work cancels the hide deadline
and reveals progress. Fullscreen exit and viewer teardown clear the timer.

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
The opt-in `network:scenario:lightbox-resource-budget` profile records camera-sized
gain-map images, held transfers, immediate reversal and close. Its JPEG comment
segments vary encoded size while preserving the original decoded raster.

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

<a id="source-and-compression-measurements"></a>
<a id="operational-measurement-gap"></a>
<a id="navigation-and-resource-extraction-measured-on-2026-10-06"></a>

## Independent performance evidence

Use `tests/support/lightbox_lifecycle_size.mjs` to compare a pinned baseline
and candidate per asset. Report fingerprints, source bytes, gzip and Brotli
separately. Compression estimates and Node time cannot establish HTTP or
device behavior.

Before claiming an improvement, compare the same gallery and device with
anonymous, signed-in and Admin sessions, cold/warm caches and both renderers.
Separate HTTP transfer, Resource Timing, module parse/evaluation/init and
image decoding. Repeat open/close, rapid navigation, background/foreground
and fragment replacement while checking retained listeners and requests.
Cover zoom/fullscreen, swipe, map, voting, strip/carousel, slideshow, protected
media and no-JavaScript fallback. Central deterministic tests do not establish
physical device performance or close manual acceptance.

## Browser evidence and fixture observation

- Run registered Chromium with production CSS, real route and owned input where required. Keep page-level geometry, painted pixels, and native fullscreen controls distinct from physical monitor output. [The shared fixture](../tests/support/headless_browser_fixture.mjs) discovers only its own profile's `DevToolsActivePort`, verifies loopback `/json/version`, bounds lifetime and reaps exact process trees and profiles. [Lifecycle fault tests](../tests/headless_browser_fixture_lifecycle_test.mjs) cover parent/child refusal and hung close. Browser stderr does not prove endpoint readiness. Keep the static site's 30 s first endpoint and 165 s page/viewport budgets inside the 180 s child. [Earlier startup observations](https://github.com/klusik/PHP_gallery/blob/f9bcbcc8/TESTING.md#owned-browser-fixture-reliability) retain exact timings and unknown cause.
- After replacement, inspect the current owned image node and verify source/identity before decode or geometry. Await the final load listener when it sets bounds. Register it synchronously when the lazily mounted overlay opens. A navigation counter can precede commit; await the target decode. Emit actual bounds and stable owner evidence on failure.
- Only a passive read may survive reload: verify same surviving page target and loopback origin under original deadline and terminal outcome. Without a target URL require matching committed frame URL and security origin. Never repeat mutating input, swallow unrelated protocol/application errors or trust empty/malformed URLs.
- Use [authoring guidance](AGENT_AUTHORING.md#implementation-checks-learned-from-hosted-ci) for holding passive refresh separately from mutation completion and keeping harness controls outside product mocks. Apply [live filter lifecycle](ADMIN_DESIGN.md#live-filter-request-lifecycle) to old responses during debounce and JSON bodies finishing out of order.

## Native browser and device acceptance for Lightbox

Use hosted [Lightbox browser owner](../tests/lightbox_race_browser_test.mjs) at 1440 × 900 and 390 × 844 plus the registered PHP/Node zoom owners. BASIC cannot substitute. Match real CSS, active image dimensions/identity, thumbnail/crop refusal and override, asynchronous progress and cancellation, cached resource lifetime and no-JS path. The frozen [original case and historical sample index](https://github.com/klusik/PHP_gallery/blob/f9bcbcc8/TESTING.md#public-lightbox-zoom-verification) locates exact corpora and feature reproductions; retain JPEG and lossy WebP cases and use private inputs only in authorized diagnosis.

- Exercise crop/aspect/manual and automatic handoff, mixed axes and captions, true native/CSS fullscreen and touch, Smart/physical metadata, 320/390 px and rotating mobile. The screenshot fixture pauses real decode acknowledgment, verifies actual outgoing/incoming geometry outside both photo boxes with equal raster scaling, compares flat 5×5 patches within one 8-bit channel value and keeps per-frame opacity/paint evidence plus failure PNG/geometry/RGB. Preserve same transparent isolated figure and `#050505` backing. Smart source link unchanged does not mutate DOM; update destination/name in place when changed. Isolated styles do not prove authenticated Theme/Safari/GPU/device behavior.
- Review current Chromium/Edge, Firefox, Safari/WebKit where available and actual iPhone Safari/Chrome and Android Chrome. Exercise 100%/400% bounds, 125/200/400% hit targets, pointer alignment through repeated 120 ms zoom, drag/pinch, independent Command+wheel, Ctrl+physical pinch, Safari GestureEvents, outside-stage activity and cancelled/two-to-one finger handoff. Preserve one-finger swipe only at fitted mode and map/view focus returns. Use public/Admin, password/share and direct/paginated routes; narrow controls keep 44px and never cover keyboard/hit targets.
- Compare deliberate zoom and manual fullscreen navigation with controlled streaming. For an identity-encoded response with a valid length, the stage indicator shows received bytes as a percentage. Encoded responses and missing lengths remain indeterminate until completion. Keep 100% visible through native decode and installation. An adjacent slot turns green only while its exact decoded original remains reusable. Check both tracks after navigation and eviction with the HUD hidden. A ready target preview publishes its own URL and caption while its original is held. The original preserves that context and photo-open event. Measure server transfers and bytes, including cache-disabled or non-cacheable responses. Use `presentation=1&presentation_music=0` for image-only observation and separately exercise music-enabled navigation.
- A fullscreen split reserves a presentation generation before waiting for gallery data, Leaflet or layout. The map toggle also closes pending presentations. Photo commits supersede pending work unless popup navigation retains the split. Shared payload requests stay available to other consumers. Unavailable state and teardown invalidate stale callbacks, and map and observer disposal detach ownership before releasing resources.
- Exercise current/off-page markers, fallback canonical photo-page URL with scripting off, repeated loaded marker without a new target request, held lookup and rapid switch/close. Split map remains mounted for fullscreen photo changes and hides on first exit to normal Lightbox; later Escape closes, restores opener and M remains scoped. Verify header/footer/Theme with real cascade and device/assistive gaps reported. On a parent gallery with no capable photos, two side-panel create/delete cycles must update in place without early-return hidden-cleanup errors. No fixture or CSS-only approval closes installed, Safari physical gestures or broader GPU evidence.

### Physical HDR evidence

The [HDR corpus](../tests/fixtures/lightbox-hdr/) and registered Chromium browser owner qualify prepared/committed original identity, dimensions, opacity and blend/crop geometry. Verify cold, encoded-ready, decoded-ready and zero-speed manual transitions and the automatic stable hold. Hold responses and decode continuations while checking that the current caption and photograph stay together. The same opaque incoming node uses normal blend, then moves into the live stage after the outgoing layer fades. On manual interruption the new intent carries both native layers at their sampled opacity. Reversal animates from that opacity. When a third source is ready, a short proportional fade lowers the upper layer before the ready node replaces it and fades in over the retained backing. Both legs belong to the latest intent. The viewer keeps two presentation surfaces and publishes the new photo metadata when its node enters the stage. Headless results measure source, composition and SDR pixels. Physical HDR requires a display measurement.

Compare manual native fullscreen and automatic playback with the same two
gain-map originals. When both originals are ready, both modes use the same
opaque incoming layer and outgoing-stage fade, with transfer meters excluded
from the fading stage. In manual fullscreen, a cold target can still go
through its authorized preview. Transfer completion alone does not establish
decoded readiness.

On a gain-map-capable display, use the same SDR control and exact full Ultra HDR JPEG in current production Safari/WebKit and Chromium: standalone, during manual fullscreen fade and committed, then automatic presentation. Compare atomic full-source against outgoing-stage fade, including effects of HUD/backdrop without altering incoming node/source, opacity or blend. Record OS, browser/version, display model, HDR/headroom, compositor mode, source/geometry/duration and highlight above SDR white. Keep opaque incoming image without `will-change`. Repeat on SDR. Record **BLOCKED** or **NOT RUN** with exact blocker if missing equipment.

For a reproducible device check, use a ready neighbor, an encoded-only neighbor
and a cold target with matching gallery contents and HDR settings. Repeat
forward, reverse, rapid steps, and first opening with the same viewport. Record
the per-frame highlights with a display measurement or a verified HDR capture
path. Compare the standalone original and the SDR control to identify SDR white.
`dynamic-range` reports capability. `HTMLImageElement.decode()` establishes
native image readiness, with browser eviction permitted under memory pressure.
Neither interface specifies the emitted gain-map luminance.
[Media Queries 5](https://drafts.csswg.org/mediaqueries-5/#dynamic-range) ·
[HTML image decoding](https://html.spec.whatwg.org/multipage/embedded-content.html#dom-img-decode) ·
[WebKit transition defect](https://bugs.webkit.org/show_bug.cgi?id=305407)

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
candidate for a large or high-DPI stage. Deliberate zoom above 100% starts
or joins the active card's authorized `data-full-src` transfer in the input
task. It preserves current geometry, cancels preview cross-fades, and keeps
the decoded preview until the token-owned replacement can be installed.
Zoom alone does not admit adjacent originals.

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
