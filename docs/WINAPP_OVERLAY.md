# WinApp flight overlay

## Source audit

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
| `/health` | Listener liveness |

The two data endpoints accept one optional composition selector named `profile`,
`widget` or `preview`. Use `test=1` with the selected publication or with one
explicit `profile` or `widget` selector. The renderer shell and its static resources come from
the application. Content-addressed raster assets use `/assets/{sha256}`. The
transport validates Host, Origin and fetch metadata and sets restrictive content
security and cross-origin policies. All admitted operations are read-only.

## Setup and editing

Open **Overlay designer** from the **Flight overlay** card at the top of
Settings or **Overlay** beside SimBrief in a detected flight. **OBS setup** from
Settings opens the active published composition. Open it from the designer
toolbar for the selected profile or from the layer actions for one widget.
In **Setup**, save the live-output settings, then copy the displayed Browser
Source URL and enter its dimensions in OBS. **Open source** uses that same
address. Place the source above the simulator capture in the scene. **Source types**
explains each destination. **Troubleshooting** covers an empty source, a
restart or scene change and a port conflict.

The composed source follows the profile marked **Use for OBS**. A profile URL remains
pinned through renames and folder moves. A standalone URL uses the widget's
base dimensions and follows its phase visibility and appearance. To use
phase-specific position or size, place the widget in a composed source. Update
the dimensions in OBS after changing the respective base canvas or widget
dimensions. [OBS Browser Source documentation](https://obsproject.com/kb/browser-source)

Choose **New profile** and **Full Flight** for a general-purpose composition.
New libraries start with this profile selected. To switch the composed source
to a new copy, select **Use for OBS**, or copy its pinned profile URL. With the
Watcher recording, the published source follows the confirmed flight phase.
Existing profiles retain their saved layouts, IDs and private drafts. To use
updated factory layouts, create an independent copy from **New profile**.

| Starter | Composition |
| --- | --- |
| Full Flight | Stable aircraft and phase header, planned and cruise maps, compact approach instruments and a contact card. |
| Minimal | Aircraft and flight identity with a few relevant readings, route progress and a contact card. |
| IFR Airliner | Route overview, cruise estimates, and arrival distance, wind and height AGL during approach. |
| VFR General Aviation | Planned overview before departure, a track-up moving map en route, and heading and altitude during flight. |
| Landing Only | A single contact card during the applicable ground phases when confirmed evidence is available. |
| Empty | A blank canvas for a custom composition. |

**Draft** is the initial edit mode. Drafts are recovered locally and remain
private until **Apply** publishes a complete revision. **Discard draft**
recovers the published generation. **Live** publishes each completed edit as
one revision. Continuous geometry gestures commit at release. Undo and redo
track editor actions, and the published history retains ten prior revisions
per profile. A historical layout opens as a draft for inspection and can be
published through the same controls.

The designer allocates the most workspace to the canvas. Drag the splitters
to adjust the space for profiles, layers or properties. Its canvas edits
virtual pixels, with independent grid visibility, grid snapping, smart-guide
visibility and object snapping. The same browser renderer backs the private
preview and the OBS output. Qt Essentials has no embedded QtWebEngine. The
PySide6 6.10.3 Addons wheels add downloads of about 165 MB on Windows x64 and
171 MB on Linux x64. The browser preview uses the existing local browser so
the installer retains its Qt Essentials dependency set and avoids introducing
a second HTML renderer.

**Browser preview** follows the selected draft through profile changes and
completed edits. **Preview widget** in the layer actions opens a preview
pinned to that widget. **Test flight** feeds the open draft preview with
synthetic telemetry. **Automatic flight** runs the existing phase examples
in order. Pick an individual phase, missing data or stale data in the
scenario selector to inspect it directly. **Preview phase** uses a fixed
sample for the layout selected in the editor. Use **Browser preview** to
follow the running test again. The preview tab title shows the profile,
draft, data source and rendered phase.

In OBS setup, **Test flight** offers **Test source** URLs for the active
selection, including pinned profiles and individual widgets. These sources
use published revisions and display a synthetic label. Use **Live source**
for actual telemetry. **Stop test** withdraws the test addresses. If a source
started while WinApp was offline, refresh the current page from its OBS
properties after the listener starts.

## Data, layouts and persistence

The optional projection worker reads the recorder cache up to five times per
second. A recording pause, invalid simulator clock or interrupted connection
withdraws live readings. The passive projection uses the recorder's current
session identity and the matched, cached SimBrief plan. It uses no extra
simulator connection or planning request. The transport delivers the same
committed presentation phase and configuration revision to all sources.
Live telemetry is available while the existing Watcher flight recorder has a
fresh acquisition. The editor and the synthetic source work while it is idle.

Flight phases combine ground state, airborne height and motion, sustained net
altitude changes, confirmation windows and a level-capture interval. Genuine
ground contact is handled on its own evidence. The deterministic turbulence
cases use 3, 20 and 1,000 fluctuations as inputs. Their Cruise layout remains
steady. The default motion and fades take 500 ms. Browser transitions update
only when the effective properties change, starting an interrupted transition
from its current rendered state.

Preflight emphasizes aircraft and route planning. The shared Taxi layout shows
ground speed and can display a recent contact during taxi-in. Takeoff presents
indicated airspeed and departure context where available. Climb and Descent
prioritize vertical motion. Cruise emphasizes route progress and valid
estimates. Approach uses a small instrument cluster through flare. The Landing
layout starts after confirmed contact and continues through rollout. Parked is
available in synthetic scenarios, and the real session summary can be shown
from OBS setup when measured totals are available.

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
