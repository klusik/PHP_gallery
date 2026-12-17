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
| `/preview/{token}` | One editor-owned preview |
| `/test` | The explicit synthetic source |
| `/api/v1/state` | Current versioned JSON snapshot |
| `/api/v1/events` | Server-Sent Events with complete JSON snapshots |
| `/health` | Listener liveness |

The two data endpoints accept one optional selector named `profile`, `widget`,
`preview`, or `test=1`. The renderer shell and its static resources come from
the application. Content-addressed raster assets use `/assets/{sha256}`. The
transport validates Host, Origin and fetch metadata and sets restrictive content
security and cross-origin policies. All admitted operations are read-only.

The HTTP listener has no active WinApp entry point at the transport stage.
No TeX manual impact.
