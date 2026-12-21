# WinApp flight overlay

## Desktop flight acquisition

One `FlightTelemetry` owner per desktop profile opens the existing read-only
`SimConnectFlightClient` when the saved Overlay is enabled or an admitted
recorder accepts samples. It waits for MSFS 2020/2024 and samples at the existing
20 Hz target. The Overlay reads its latest observation at up to 5 Hz. The
recorder consumes ordered frames with its own clock, session UUID and storage
policy. Its mailbox tolerates five seconds of backlog at 20 Hz. An exhausted
mailbox fences new writes and leaves an incomplete recording for recovery.

A simulator load, aircraft replacement, incompatible clock reset or new
native connection starts another live session. A pause or temporary lapse in
valid frames hides measurements while keeping the session. App restarts create
a new live identity. Recorder resume retains its exact durable session and
target. The last consumer's departure retains the native object until
SimConnect confirms release.

An explicit SimBrief load stages one plan for the upcoming session or attaches
it to the current session. A later selection or flight generation invalidates
pending responses. A recorder admitted during that flight saves the selected
plan to its own session. Archived OFPs stay bound to the selected saved flight.
UTC synchronization, camera metadata and simulator presence have separate owners.

## Support diagnostics

Open **Help → Support diagnostics…** and save the local report. The OBS section
shows the listener, native acquisition, projection, delivery and latest browser
acknowledgement. An example sequence is `overlay_acquired` → `waiting_for_msfs`
→ `connected` → `live_session_started` → `live`. Use the frame age and
projection outcome to distinguish stale input from a projection error. A
delivered snapshot with an acknowledgement showing zero visible widgets points
to the reported visibility counts. Without an acknowledgement, inspect the
Browser Source and confirm OBS is using the main `/overlay` URL.

On Windows, verify with both MSFS 2020 and 2024 and the installed OBS Browser
Source. Start with Watcher idle and no SimBrief plan. Check eligible readings
on the ground and airborne, then start, pause and stop recording during the
same flight. Check the same URL after restarting WinApp. Load and clear a plan
without refreshing OBS. Compare an actual confirmed landing and the saved
recording, and keep the exported support report with the result. Linux
Chromium and fake native streams exercise the renderer and ownership contract.

In a short Linux CPython 3.14.10 fixture with fake native input, both versions
opened one handle with the recorder and overlay active and zero while idle.
The baseline and shared owner acquired 100 and 99 frames over five seconds
with p95 intervals of 50.19 and 50.24 ms. Process CPU time over that window
was 24.8 and 44.7 ms. Over two idle seconds it was 0.29 and 1.96 ms. Peak RSS
was 41.8 and 40.0 MiB. The shared writer's mailbox peaked at one frame. These
process-level samples do not measure OBS or hardware performance.

## Historical source audit

The source audit for [issue #521](https://github.com/klusik/PHP_gallery/issues/521)
used develop commit
[ad2f231b](https://github.com/klusik/PHP_gallery/commit/ad2f231bf50927d6df5556885d54916312c6be04).

| Owner | Evidence and integration boundary |
| --- | --- |
| SimConnect and flight recording | The Watcher capture owner starts or resumes one `FlightRecorder` per admitted session. Its thread owns the recorder's native SimConnect handle, probes at the existing acquisition cadence and persists detail around approach and rollout. Recorder and Watcher lifetimes include pause, interruption, checkpoint, Finish, recovery and restart. |
| Live data | The recorder already caches the latest acquired frame for the Watcher display. Airframe title, geographic position, altitude, height AGL, airspeeds, vertical speed, true heading, pitch, bank and on-ground state originate with SimConnect. Optional wind, load factor, pressure altitude and parking-brake switch values expire independently. Current altitude is the simulator's plane-altitude field. |
| Signals needing evidence | Track needs measured movement or a dedicated SimVar. The baseline does not provide ambient temperature, Mach, reliable standard-pressure selection, a validated runway/airport, verified ground-normal touchdown speed or a final post-flight parking event. A parking brake observation is a switch state. Pressure altitude is a separate measurement from STD selection. |
| SimBrief | The capture owner already holds planned route and metadata in memory, and binds a plan to the admitted session. Scheduled times, planned points and observed telemetry retain their distinct meanings. |
| Flight use cases | `flight_data.py` analyzes stored samples into report segments and landing evidence. The recorder also projects coarse activity changes. Neither drives overlay layout transitions. Watcher queue, finish, upload, recent Activity and review have their own durable owners. |
| GUI and settings | PySide6 Essentials provides the only supported desktop interface. Settings and the Watcher flight actions are the natural entry points. The existing game presence observer supplies the same contextual flight availability as SimBrief. |
| Maps and packaging | The report owner has static map composition and optional tile retrieval. OBS route maps can draw local vector geometry with no provider key or tile requests. The existing PyInstaller spec already collects `uploader/resources`. |

On Linux, Python 3.12.14 and the project's pinned Qt 6.10.3 ran 168 flight tests
and 68 SimConnect tests successfully. The offscreen Qt baseline ran 166 tests
with one skip and two existing failures,
`test_photos_load_simbrief_is_independent_of_gallery_menu_context` and
`test_wide_21_9_viewport_fills_all_visible_cards`. These tests use fixtures.
Actual simulator hardware, Windows packaging and OBS require their respective
runtimes.

## Local transport

The reusable listener binds IPv4 loopback at `127.0.0.1` on port `18765` by
default. Port conflicts surface at startup. Listener admission reserves normal
HTTP capacity separately from streaming clients. Each stream has one current
snapshot and polls for changed state at most five times per second. A reconnect
starts with a full snapshot. Idle streams send heartbeats. Shutdown closes open
sockets, joins handlers and releases the configured port.

| Route | Selection |
| --- | --- |
| `/overlay` | Selected published composition |
| `/overlay/profile/{uuid}` | One published composition |
| `/overlay/widget/{uuid}` | One stable published widget instance |
| `/preview/{token}` | The current designer draft or one pinned draft widget |
| `/test` | The selected published composition with synthetic telemetry |
| `/test/profile/{uuid}`, `/test/widget/{uuid}` | A pinned published composition or widget with synthetic telemetry |
| `/api/v1/state` | Current versioned JSON snapshot |
| `/api/v1/events` | Server-Sent Events with complete JSON snapshots |
| `POST /api/v1/renderer-status` | Same-origin acknowledgement from the main live page |
| `/health` | Listener liveness |

The two data endpoints accept one optional composition selector named `profile`,
`widget` or `preview`. Use `test=1` with the selected publication or with one
explicit `profile` or `widget` selector. The renderer shell and its static resources come from
the application. Content-addressed raster assets use `/assets/{sha256}`. The
transport validates Host, Origin and fetch metadata and sets restrictive content
security and cross-origin policies. The renderer acknowledgement accepts a
bounded snapshot sequence, outcome and widget counts for local support metadata.

## Setup and editing

Open **OBS setup** from the **Flight overlay** card in Settings or from
the Designer. Choose the **OBS profile** and **Canvas size**, then turn on
**Enable Overlay**. WinApp starts the local listener and checks that its page,
layout data and renderer files are available. When setup shows **Ready**, copy
the URL into an OBS Browser Source, enter the displayed width and height, and
place the source above the simulator capture.

The address is `http://127.0.0.1:18765/overlay` with the default port. WinApp
restores the selected profile, port and enabled output at startup. The same
Browser Source follows profile changes while the listener is running.
Start MSFS 2020 or 2024. The overlay attaches with Watcher idle and needs no
gallery connection. **Ready** confirms the browser source works. A separate
status shows flight data availability. Use **Load SimBrief plan…** or
**Clear SimBrief plan** to change optional route and ETA information while the
Browser Source stays open. For a port conflict, choose a port under **Advanced**.

Choose a preset or enter a custom size. The canvas usually matches the OBS
Base Canvas. Enter the same dimensions in the Browser Source. **Fit layout
proportionally** centers the layout, scales its geometry uniformly and
preserves the phase-specific overrides. **Keep pixel positions and sizes**
leaves the geometry at its current pixel values. WinApp shows potential
clipping before saving. Setup offers **Undo** for the most recent resize until
the layout changes again. The Designer edits the same canvas through the
profile properties and uses its regular Undo and Redo actions.

A new library starts with **Full Flight**. **New profile** makes an independent
starter copy. Select that copy in OBS setup to show its saved layout. The
existing explicit Browser Source routes remain available to configurations
that use them. Profile and widget identities survive renames and folder moves.
A standalone widget uses its base dimensions and follows its phase visibility
and appearance. [OBS Browser Source documentation](https://obsproject.com/kb/browser-source)

| Starter | Composition |
| --- | --- |
| Full Flight | Stable aircraft and phase header, planned and cruise maps, compact approach instruments and a contact card. |
| Minimal | Aircraft and flight identity with a few relevant readings, route progress and a contact card. |
| IFR Airliner | Route overview, cruise estimates, and arrival distance, wind and height AGL during approach. |
| VFR General Aviation | Planned overview before departure, a track-up moving map en route, and heading and altitude during flight. |
| Landing Only | A single contact card during the applicable ground phases when confirmed evidence is available. |
| Empty | A blank canvas for a custom composition. |

Edits are recoverable and appear immediately in the Designer's private
**Preview**. **Save changes** publishes a complete layout and updates OBS if
the profile is selected. **Discard changes** restores the last saved layout.
The profile actions menu contains **Advanced → Publish each edit** and
**Published history**. Continuous geometry gestures commit at release. Undo
and Redo retain editor actions, and the history retains ten prior publications
per profile. Open a historical layout in the Designer to inspect it before saving.

Drag the Designer splitters to adjust the canvas, layers and properties.
The canvas edits virtual pixels with independent grid visibility, grid
snapping, smart-guide visibility and object snapping. The private preview and
OBS use the same local browser renderer. The Designer uses Qt Essentials and
opens the preview in the default browser.

**Preview** follows the selected private layout through profile changes and
completed edits. **Preview widget** opens one widget. **Test flight** in the
Designer feeds the private preview with synthetic data. Pick **Automatic
flight**, a phase, missing data or stale data in the scenario selector.
**Preview phase** uses a fixed sample for the editor's current phase.
Use **Preview** again to follow the running flight. The preview title shows
the profile, data source and phase.

**Test flight** in OBS setup opens a browser preview of the selected OBS
profile using labeled test data. **Stop test** ends it. The address copied to
OBS continues to show actual flight data. If OBS was opened while WinApp was
offline, refresh its Browser Source once the app is running.

## Data, layouts and persistence

The shared flight acquisition feeds the operational phase engine once per
canonical observation, at the same target 20 Hz used for recording. The
projection worker reads the latest committed phase independently of Watcher,
recording, and connected OBS clients. Its publication cadence and HTTP/SSE
consumers do not determine confirmation timing. A simulator pause, invalid
clock or interrupted connection withdraws live readings. Pausing Watcher leaves
an enabled overlay active. The editor and synthetic source have independent
state. Browser fades take 500 ms and only restart when effective properties
change.

Preflight emphasizes aircraft and route planning. The shared Taxi layout shows
ground speed and can display a recent contact during taxi-in. Takeoff presents
indicated airspeed and departure context where available. Climb and Descent
prioritize vertical motion. Cruise emphasizes route progress and valid
estimates. Approach uses a small instrument cluster through flare. The Landing
layout starts after confirmed contact and continues through rollout. Parked is
available in synthetic scenarios, and the real session summary can be shown
from OBS setup when measured totals are available.

### Operational phase evidence

The engine keeps measured flight data, inferred vertical motion, standard AP
intent and the committed phase distinct. Native acquisition retains the
original SI measurements. The level interval uses a 24 m geometric altitude
range, while the independent six-second drift window averages three
observations at each end and requires no more than 0.35 m/s net drift for
capture. Samples in that drift window are spaced at least 0.1 s apart and
the window requires at least four host seconds. A direction needs a
signed altitude displacement as well as a sustained observed vertical rate.
The inherited vertical rate entry thresholds are +1 m/s and −1.5 m/s.
Ordinary motion needs five host seconds and 9 m of displacement; a
climb-to-descent reversal outside a low pattern needs 30 m. Directional
evidence can bridge two seconds of neutral observations. Departure from
cruise needs 12 seconds and 60 m, with a 35 m exit margin around a recent
observed reference. These gates prevent corrections and the initial sign
reversal during capture from appearing as a new layout.

The first unplanned capture from climb takes 40 seconds. An already-level
airborne join takes 10 seconds after corroborating flight. A later unplanned
step capture takes 25 seconds. A compatible plan match, or a matching selected
altitude with level intent after established cruise, can shorten capture to
15 seconds. The observed cruise reference is the final endpoint average of
the geometric altitude window. A later confirmed step capture replaces that
reference. An OFP stays fixed and can be loaded, replaced or removed at any
point without resetting physical evidence.

The plan band ranges from about ±500 ft beyond 80 NM to about ±50 ft
within 25 NM of a distinct destination when coordinates are resolved.
Explicit flight levels, or planned feet above the supplied transition
altitude, use pressure altitude. Planned feet below transition use indicated
altitude. With an unknown transition altitude, a numeric plan can support
capture only when indicated and pressure altitude agree within 50 m.
Geometric altitude is used for physical trend, and AGL for proximity to
terrain. Neither is used in place of pressure altitude or indicated altitude.
Changing a selected altitude alone never commits a phase.

A local approach uses low AGL (450 m) and an observed descent. Above that
height, descent history, active glideslope, or terminal context can support
approach up to 1,000 m AGL, with a 1,200 m exit margin. Terminal context uses
a distinct destination within 25 NM, destination elevation and a rough
97 m/NM descent geometry capped at 1,800 m above the destination.
A uniquely named TOD fix within 15 NM can reduce the cruise departure dwell
to 10 seconds for an AP-supported descent with the same 60 m loss requirement. The engine does not infer a TOD or clearance from
elapsed schedule time, an ambiguous location, or a plan that starts and ends
at the same airport. Without plan context, terrain-relative height and
observed phase history supply the fallback. Level restrictions during descent
and approach take 120 and 240 seconds respectively to become level cruise.
A terminal descent uses the longer confirmation. Very long holds, diversions
or intermediate level-offs may remain ambiguous until new physical evidence
arrives.

Takeoff requires ground history, movement and corroborated airborne evidence.
Confirmed contact commits immediately when the shared contact rule fires.
It retains the existing timestamp and metrics path. A climb away after
approach or contact can promptly return to Climb using the existing 0.75 s
and 5 m go-around thresholds. Rebound height gates that decision after contact.
Taxi remains stable during short stops, and the same public layout serves
taxi-out and taxi-in. Parked is never inferred from zero speed or the brake.

Host monotonic receipt time governs confirmation, freshness and gap detection
(2.5 seconds between accepted frames). The short drift calculation uses
simulator elapsed time when the sample endpoints carry it, with host-time
fallback for legacy observations. Rate changes, stalled clocks and physical
discontinuities invalidate provisional evidence. Reconnects, aircraft changes
and flight loads start a new acquisition generation. Reports keep their
retrospective phase/event analysis and existing recorded sample ordering.

#### SimConnect and diagnostics

The existing isolated optional definitions supply `INDICATED ALTITUDE` (m),
`PRESSURE ALTITUDE` (m), `AUTOPILOT MASTER`, `AUTOPILOT ALTITUDE LOCK`,
`AUTOPILOT ALTITUDE LOCK VAR` (m), `AUTOPILOT VERTICAL HOLD`,
`AUTOPILOT VERTICAL HOLD VAR` (ft/min converted to m/s),
`AUTOPILOT FLIGHT LEVEL CHANGE`, and `AUTOPILOT GLIDESLOPE ACTIVE`.
The selected values use the reported `AUTOPILOT ALTITUDE SLOT INDEX`
and `AUTOPILOT VS SLOT INDEX` (SDK slots 0–3, with 0 the default). An
unavailable slot index leaves the selection unknown. The variables are
documented in the [2020 SDK](https://docs.flightsimulator.com/html/Programming_Tools/SimVars/Aircraft_SimVars/Aircraft_AutopilotAssistant_Variables.htm)
and [2024 SDK](https://docs.flightsimulator.com/msfs2024/retail/programming-apis/simvars/aircraft-simvars/aircraft-autopilot-and-assistant-variables/).
AP switches
use bool. Inactive, expired, missing and contradictory modes are treated
conservatively. An armed approach or flight-plan final leg alone is insufficient.
An adapter for a verified vendor FMA should normalize its active mode into the
same optional intent, retaining the shared physical-evidence requirements.

Support diagnostics expose committed and candidate phase, reason, confidence,
vertical motion and intent. Transitions occupy the existing bounded
acquisition event history. OFP, positions and raw samples are excluded.

#### Offline replay and native verification

From the repository root run

```sh
PYTHONPATH=winapp python -m uploader.overlay.replay PATH_TO_TELEMETRY.jsonl
```

The input can be a recorder JSON Lines stream or a synthetic trace with
`{"type":"sample","sample":{...}}` envelopes. Add `received_at` for relative
host receipt time when available, `session_id` for a new generation,
`expected_phase` for the label at each annotated sample, or an explicit
`{"type":"gap"}` row to separate evidence. Supply an existing exported OFP
with `--ofp PATH`. The output is JSON Lines with candidate and committed
changes, reason codes, capture delay, observed wrong-phase seconds and false
transitions against annotations. A recorder trace may contain fewer samples
than the live acquisition. Replay uses that trace's timing and granularity.

For native MSFS/OBS qualification, start with the Citation X level-off near
15,000 ft, then test a short manual GA circuit and an airliner descent with
level restrictions and a missed approach. Run planned and unplanned profiles
and vary standard AP modes. Record simulator version, aircraft/add-on, WinApp
build, plan and recording status. Align time-coded OBS labels and phase
diagnostics at liftoff or touchdown. Use explicitly shared recorder traces
where available, and identify their cadence separately from live evidence.
Compare touchdown timestamp, metrics, and layout against the prior build.
Repeat pause, reconnect and Watcher/recording demand changes with the OBS
source open.

Each profile stores one base layout with sparse overrides keyed by phase and
element UUID. A widget uses profile defaults, then ancestor-group style, then
its own style, including each element's applicable overrides. Effective
visibility requires visibility along the whole group path. Group movement
offsets descendant positions while retaining their local coordinates. A
locked group protects descendant geometry from direct editing. Grid lines and
guides appear only in the designer.

The profile directory uses atomic JSON generations with a versioned schema,
previous verified state and recovery of unreadable files into separately
retained copies. Profile, group, folder and widget identifiers are stable.
Copying a subtree uses its published layouts, regenerates identities and
rewrites references. Drafts stay with the original profiles. Import and
backup archives carry sanitized, content-addressed PNG assets. Restore
preserves identities and published history while the local machine retains its
own port and explicit opt-in. Factory profiles are copied into independent
editable layouts. Built-in data cards hide when their inputs are unavailable.
Aircraft identity and available live readings still work without a SimBrief
plan. The map can use the measured track alone, and stale positions lose the
live aircraft marker.

## Route, contact and final statistics

The map uses offline vector geometry without a map tile provider or external
retrieval. Full route and follow-aircraft views share bounded planned and
observed paths. Their presentation settings determine framing, zoom and
North Up or Track Up independently. Discontinuities break displayed track
segments. When an unambiguous resolved plan segment matches the observed
motion, route progress reflects geometric position along that plan. It can
change after shortcuts and diversions. ETA uses current forward ground speed
and simulator time. An ambiguous route position, reverse course or absent
plan withdraws the estimate. A planned SimBrief ETA is identified separately
where available.

Contact requires sustained airborne evidence and a nearby ground transition.
The analysis displays sampled IAS, ground speed, attitude and wind when
available. Its pre-contact vertical trend is an estimate based on sampled
motion. Verified touchdown rate, impact load, runway deviation and related
measurements stay unavailable unless the input establishes their semantics.
The default display lasts 45 seconds. Repeated samples and bounces retain the
same event identity and timer. Confirmed renewed flight ends the live contact
display. The last confirmed event remains available for an explicit session
summary until the next session takes over.

When measured session totals are available, **Show flight statistics** in OBS
setup reveals the configured statistics widgets. The duration, distance,
altitude profile and track derive from observed evidence. Automatic final
parking waits for validation in both MSFS 2020 and 2024. The overlay labels
geometric altitude and omits automatic flight-level formatting pending
reliable standard-pressure mode evidence. Live Mach and ambient temperature
remain unavailable through the current recorder inputs.

## Measured local budgets

The Linux source comparison used Qt 6.10.3, Python 3.12.14 and seven fresh
profile startups at each revision. Baseline was the integrated transport with
no native overlay controls. The median time to show the first Qt frame was
804.2 ms before the controls and 804.8 ms with the feature disabled. Median
process RSS was 154.4 MiB and 155.9 MiB. The disabled runtime opened no socket
or projection worker.

Over six seconds of deterministic fixture data, the Python owner used 0.7 ms
CPU disabled, 49 ms with enabled output and no clients, and 120 ms with four
simultaneous SSE clients. Process RSS remained below 28 MiB in that isolated
runtime process. Three Chromium views each used under 0.11 seconds of browser
task time across 50 telemetry updates in 10.52 seconds. The widget DOM was
retained across the updates. A 72,000-frame synthetic projection kept a
bounded 451-point route and added approximately 15.4 microseconds CPU per
frame while preserving the complete measured airborne duration.

A recorder fixture wrote all 120 dense samples in each pass. The median
acquisition gap was 50.15 ms at baseline, 50.13 ms with the overlay off and
50.12 ms with four connected sources. The corresponding 95th-percentile gaps
were 50.56, 50.52 and 50.26 ms.

The Qt editor fixture kept a 22.1 ms 95th-percentile heartbeat while publishing
16 successive revisions. A complete geometry edit plus Apply took 11.2 ms at
the median on the local profile filesystem.

Use 25 ms startup, 3 MiB startup RSS, 0.1 ms projection CPU per frame and 3%
short-run Chromium task time per view as initial investigation thresholds for
these same fixtures. These observations are Linux and synthetic evidence.
Actual simulator capture latency and OBS CPU/RSS require native runtime
measurements. With the qualified x64 CPython 3.14.10 and PyInstaller 6.22.3,
the local Linux collection grew from 266.364 MiB to 266.699 MiB. It included
the shared renderer and localization catalogs. The frozen executable reported
version 2.3.2 and passed the packaged interpreter check.
