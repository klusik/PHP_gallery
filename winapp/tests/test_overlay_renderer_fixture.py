# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_overlay_renderer_fixture.py
# Module Type: Browser test transport fixture
# Purpose: Exercise packaged assets through the production loopback transport.
# Responsibilities: Provide bounded deterministic inputs and private test controls.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

import base64
import hashlib
import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory
import threading

from test_overlay_runtime import ProfileFlightClient, REQUEST_TIMEOUT, choose_port
from uploader.flight_recorder import FlightRecorder
from uploader.flight_simbrief import DispatchPlan
from uploader.flight_telemetry import FlightTelemetry
from uploader.models import JsonValue
from uploader.overlay.profile_templates import DEFAULT_STARTER_TEMPLATE, starter_profile
from uploader.overlay.runtime import OverlayRuntime
from uploader.overlay.scenarios import synthetic_state

RESOURCES = Path(__file__).resolve().parents[1] / "uploader" / "resources" / "overlay"
PROFILE_ID = "30000000-0000-4000-8000-000000000001"
ALTITUDE_ID = "30000000-0000-4000-8000-000000000002"
METRIC_ID = "30000000-0000-4000-8000-000000000003"
TEXT_ID = "30000000-0000-4000-8000-000000000004"
ROUTE_MAP_ID = "30000000-0000-4000-8000-000000000005"
FOLLOW_MAP_ID = "30000000-0000-4000-8000-000000000006"
IMAGE_ID = "30000000-0000-4000-8000-000000000007"
LANDING_ID = "30000000-0000-4000-8000-000000000008"
STATISTICS_ID = "30000000-0000-4000-8000-000000000009"
GROUP_ID = "30000000-0000-4000-8000-000000000010"
PREVIEW_TOKEN = "private_overlay_preview_fixture"
RASTER = base64.b64decode(
    "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4Hy/RAAA"
    "FzgH3yc769wAAAABJRU5ErkJggg=="
)
RASTER_ID = hashlib.sha256(RASTER).hexdigest()


def widget(
    identity: str, kind: str, x: int, y: int, width: int, height: int,
    *, settings: dict[str, JsonValue] | None = None,
    style: dict[str, JsonValue] | None = None,
    group: str | None = None,
) -> dict[str, JsonValue]:
    """Build one identified library fixture item.

    Args:
        identity (str): Stable widget UUID.
        kind (str): Widget library type.
        x (int): Left coordinate in the parent-local canvas.
        y (int): Top coordinate in the parent-local canvas.
        width (int): Configured widget width.
        height (int): Configured widget height.
        settings (dict[str, JsonValue] | None): Rendering options for this widget.
        style (dict[str, JsonValue] | None): Per-widget theme overrides.
        group (str | None): Optional parent layout group UUID.
    Returns:
        dict[str, JsonValue]: Geometry, style and settings for one widget.
    """
    return {
        "id": identity, "kind": kind, "x": x, "y": y, "width": width,
        "height": height, "visible": True, "group_id": group,
        "style": style or {}, "settings": settings or {},
    }


def assets(path: str) -> tuple[bytes, str] | None:
    """Serve the actual resource bytes and one known raster.

    Args:
        path (str): Route admitted by the production HTTP owner.
    Returns:
        tuple[bytes, str] | None: Content bytes and content type, when known.
    """
    files = {
        "/": ("index.html", "text/html; charset=utf-8"),
        "/overlay.js": ("overlay.js", "text/javascript; charset=utf-8"),
        "/overlay.css": ("overlay.css", "text/css; charset=utf-8"),
    }
    if path == "/assets/" + RASTER_ID:
        return RASTER, "image/png"
    if path in files:
        filename, mime = files[path]
        return (RESOURCES / filename).read_bytes(), mime
    return None


class BrowserFixture:
    """Own mutable fixture inputs independently of the read-only server."""

    def __init__(self) -> None:
        """Create a preflight fixture before accepting connections.

        Returns:
            None: One bounded snapshot and private lock are ready.
        """
        self._lock = threading.Lock()
        self._input = {"phase": "preflight", "altitude": 3048, "freshness": "live"}
        self._starter = starter_profile(DEFAULT_STARTER_TEMPLATE, DEFAULT_STARTER_TEMPLATE, None)

    def publish(self, update: dict[str, JsonValue]) -> None:
        """Apply an explicit test-only input change outside the HTTP API.

        Args:
            update (dict[str, JsonValue]): Fixture scalar changes for phase,
                altitude, freshness, landing, statistics or asset admission.
                The test source can also select a factory scenario.
        Returns:
            None: Subsequent snapshots see the new input coherently.
        """
        with self._lock:
            self._input.update(update)

    def snapshot(self, selector: dict[str, str]) -> dict[str, JsonValue] | None:
        """Build one bounded envelope with separate profile and draft selection.

        Args:
            selector (dict[str, str]): Validated Browser Source target selector.
        Returns:
            dict[str, JsonValue] | None: Own test profile, telemetry, route and
                optional landing/statistics, or None for a withdrawn source.
        """
        with self._lock:
            state = self._input.copy()
        if state.get("withdraw") or selector.get("profile", PROFILE_ID) != PROFILE_ID:
            return None
        if selector.get("preview", PREVIEW_TOKEN) != PREVIEW_TOKEN:
            return None
        if selector.get("widget", ALTITUDE_ID) != ALTITUDE_ID:
            return None
        if "test" in selector and state.get("starter"):
            scenario = synthetic_state(str(state["scenario"]), 0.0)
            if state.get("recent_contact"):
                scenario["landing"] = synthetic_state("landing", 0.0)["landing"]
            return {**scenario, "profile": self._starter, "language": "en"}
        draft = "preview" in selector
        literal = "Unpublished edit" if draft else "<strong>Airborne & safe</strong>"
        asset = "https://example.invalid/never-load.png" if state.get("invalid_asset") else RASTER_ID
        widgets = [
            widget(ALTITUDE_ID, "altitude", 20, 12, 208, 64, group=GROUP_ID),
            widget(METRIC_ID, "altitude", 262, 24, 195, 64, style={"units": "metric"}),
            widget(TEXT_ID, "text", 20, 103, 440, 42, settings={"text": literal}),
            widget(ROUTE_MAP_ID, "map", 20, 165, 438, 245),
            widget(FOLLOW_MAP_ID, "map", 472, 165, 437, 245, settings={
                "framing": "follow", "zoom_mode": "fixed", "zoom": 1.5, "orientation": "track",
            }),
            widget(IMAGE_ID, "image", 484, 24, 58, 64, settings={"asset": asset}),
            widget(LANDING_ID, "landing", 20, 426, 420, 108, settings={
                "duration": 1.25, "hide_unavailable": True,
            }),
            widget(STATISTICS_ID, "statistics", 472, 426, 437, 108),
        ]
        cruise = {ALTITUDE_ID: {"x": 85}, GROUP_ID: {"y": 21}}
        profile: dict[str, JsonValue] = {
            "id": PROFILE_ID, "width": 960, "height": 540, "revision": 1,
            "theme": {"background": "#162437e8", "border_color": "#a7bfd661",
                      "border_width": 1, "radius": 8},
            "widgets": widgets,
            "groups": [{"id": GROUP_ID, "x": 12, "y": 10, "style": {"color": "#a3f0ff"}}],
            "overrides": {
                "climb": cruise, "cruise": cruise,
                "descent": {ALTITUDE_ID: {"x": 390, "width": 226}},
                "approach": {ALTITUDE_ID: {"x": 35, "width": 205}},
                "parked": {GROUP_ID: {"visible": False}},
            },
            "transitions": {"fade_in_ms": 180, "fade_out_ms": 180, "move_ms": 790,
                            "easing": "spring", "overshoot": 0.06},
        }
        flight: dict[str, JsonValue] = {
            "aircraft": "Airbus A330", "flight_number": "PG521", "origin": "PANC",
            "destination": "RJAA", "elapsed_seconds": 3650, "progress": 0.62,
        }
        telemetry: dict[str, JsonValue] = {
            "altitude_m": state["altitude"], "latitude_deg": 51.4, "longitude_deg": -179.9,
            "track_deg": 288, "heading_deg": 275, "ground_speed_mps": 228,
            "indicated_airspeed_mps": 141,
        }
        landing: dict[str, JsonValue] | None = None
        if state.get("landing"):
            landing = {
                "id": "test-contact", "age_seconds": 0, "indicated_airspeed_mps": 65,
                "ground_speed_mps": 67, "pitch_deg": 5.2, "bank_deg": -1.5,
                "approach_descent_fpm": -235,
                "trace": [[-3, -3.4], [-2, -2.6], [-1, -1.8], [0, -0.5]],
            }
        statistics: dict[str, JsonValue] | None = None
        if state.get("completed"):
            statistics = {
                "distance_nm": 3005, "airborne_seconds": 25640, "block_seconds": 27230,
                "maximum_altitude_m": 11340,
                "altitude_profile": [[0, 0], [300, 2400], [3300, 11340], [6500, 0]],
            }
        route: dict[str, JsonValue] = {
            "planned": [] if state.get("no_plan") else [[55, -160], [51.7, -179.2], [51.4, 178.5], [42.7, 147]],
            "flown_segments": [[[55.1, -160], [52.3, -177], [51.4, -179.9]]],
        }
        return {
            "version": 1, "language": "en", "session_id": "test-browser-session",
            "phase": state["phase"], "freshness": state["freshness"],
            "synthetic": bool(selector.get("test")), "profile": profile,
            "widget_id": selector.get("widget"), "telemetry": telemetry,
            "flight": flight, "route": route, "landing": landing,
            "statistics": statistics,
        }


class ProfileContextFixture(OverlayRuntime):
    """Run the fixed renderer vectors and production composition on one listener."""

    def __init__(self, root: Path) -> None:
        """Publish two different profiles in an isolated library.

        Args:
            root (Path): Temporary overlay profile directory for this renderer run.
        Returns:
            None: Provides a live master and a private draft browser address.
        """
        super().__init__(root)
        client = ProfileFlightClient()
        self.telemetry = FlightTelemetry(
            lambda: "", supported=True, present=lambda: True, factory=lambda _path, _emit: client,
        )
        self.recorder: FlightRecorder | None = None
        self._vectors: BrowserFixture | None = BrowserFixture()
        store = self.store
        first = store.create_profile("Two-card flight")
        second = store.create_profile("Six-card flight")
        self.first = store.publish(first["id"], {
            **first, "width": 960, "height": 540,
            "widgets": [
                widget(ALTITUDE_ID, "altitude", 16, 20, 200, 64),
                widget(TEXT_ID, "text", 440, 350, 240, 50, settings={"text": "First profile"}),
            ],
        })
        self.second = store.publish(second["id"], {
            **second, "width": 960, "height": 540,
            "widgets": [
                widget(METRIC_ID, "altitude", 260, 24, 195, 64),
                widget(ROUTE_MAP_ID, "map", 500, 140, 400, 260),
                widget(FOLLOW_MAP_ID, "heading", 50, 180, 195, 64),
                widget(IMAGE_ID, "aircraft", 95, 55, 180, 55),
                widget(STATISTICS_ID, "phase", 210, 220, 180, 50),
                {**widget(GROUP_ID, "ias", 230, 380, 210, 70), "visible": False},
            ],
            "overrides": {"approach": {METRIC_ID: {"x": 330, "width": 214}, GROUP_ID: {"visible": True}}},
        })
        store.select_profile(first["id"])
        self.configure(True, choose_port())
        self.token = self.new_preview(self.first)
        self.preview = self.preview_url(self.token)

    def _snapshot(self, selector: dict[str, str]) -> dict[str, JsonValue] | None:
        """Resolve selections against the current browser test stage.

        Args:
            selector (dict[str, str]): Admitted master, profile, widget, test or preview.
        Returns:
            dict[str, JsonValue] | None: Fixed vector or actual runtime output.
        """
        vectors = self._vectors
        return vectors.snapshot(selector) if vectors is not None else super()._snapshot(selector)

    def _assets(self, path: str) -> tuple[bytes, str] | None:
        """Serve the fixture raster during the renderer vectors.

        Args:
            path (str): Asset path admitted by the loopback transport.
        Returns:
            tuple[bytes, str] | None: Resource bytes and MIME type, if available.
        """
        return assets(path) if self._vectors is not None else super()._assets(path)

    def publish(self, update: dict[str, JsonValue]) -> None:
        """Apply one context command through the production preview and test APIs.

        Args:
            update (dict[str, JsonValue]): Fixture telemetry or an A/B context
                with optional scenario, static phase, geometry edit and widget.
        Returns:
            None: Keeps the same private token through all switching and edits.
        """
        if isinstance(update.get("native"), str):
            self._publish_native(str(update["native"]))
            return
        if "context" not in update and self._vectors is not None:
            self._vectors.publish(update)
            return
        if "scenario" in update:
            scenario = update["scenario"]
            self.set_scenario(scenario if isinstance(scenario, str) else None)
        profile = self.first if update["context"] == "a" else self.second
        widgets = list(profile["widgets"])
        if update.get("geometry"):
            widgets[0] = {**widgets[0], "x": 76, "width": 288}
        if update.get("add"):
            widgets.append(widget(
                LANDING_ID, "text", 390, 40, 350, 65, settings={"text": "Draft change"},
            ))
        phase = update.get("static_phase")
        self.set_preview(
            self.token, {**profile, "widgets": widgets},
            phase if isinstance(phase, str) else None, follow_test=phase is None,
        )
        self._vectors = None

    def _publish_native(self, action: str) -> None:
        """Exercise the shared native owner through the same production URL.

        Args:
            action (str): Standalone, recording, dispatch or hidden-layout fixture step.
        Returns:
            None: Keeps the browser's main page and transport alive.
        """
        if action == "standalone":
            self._vectors = None
            profile = self.store.create_from_template(DEFAULT_STARTER_TEMPLATE)
            self.store.select_profile(profile["id"])
            self.set_source(self.telemetry.overlay_input)
            self.telemetry.set_overlay(True)
        elif action == "recording":
            self.recorder = FlightRecorder(self.root / "flights", "fixture", "", lambda _l, _m: None)
            self.recorder.bind_telemetry(self.telemetry)
            self.recorder.start()
        elif action == "stop_recording":
            self._stop_recording()
        elif action in {"load", "replace"}:
            destination = "ESSA" if action == "load" else "EDDF"
            plan = DispatchPlan("LKPR", destination, "", "", "", "", "", "", "")
            self.telemetry.finish_dispatch(self.telemetry.begin_dispatch(), plan)
        elif action == "clear":
            self.telemetry.clear_dispatch()
        elif action == "hidden":
            profile = self.store.published()
            if profile is not None:
                self.store.publish(profile["id"], {
                    **profile, "overrides": {},
                    "widgets": [{**widget, "visible": False} for widget in profile["widgets"]],
                })
        elif action == "diagnostic":
            print(json.dumps({
                "transport": self.diagnostics().get("transport", {}),
                "acquisition": self.telemetry.diagnostics(),
            }), flush=True)

    def _stop_recording(self) -> None:
        """Seal and verify the fixture recorder while native Overlay demand remains.

        Returns:
            None: Removes the fixture's recording worker after its cutoff.
        Raises:
            RuntimeError: The fixture did not produce a verified final checkpoint.
        """
        if self.recorder is not None:
            self.recorder.stop()
            self.recorder.join(REQUEST_TIMEOUT)
            if not self.recorder.verify_terminal_checkpoint():
                raise RuntimeError("Fixture recorder did not stop safely.")
            self.recorder = None

    def close(self) -> None:
        """Close both the fixture's recording sink and real HTTP listener.

        Returns:
            None: Releases the native stand-in and the test's bound port.
        """
        try:
            self._stop_recording()
        finally:
            self.telemetry.close(REQUEST_TIMEOUT)
            super().close()


def serve() -> None:
    """Run the actual local transport until the test-owned stdin closes.

    Returns:
        None: Reports its bound port and accepts fixture state through stdin.
    """
    with TemporaryDirectory() as working:
        context = ProfileContextFixture(Path(working))
        try:
            print(json.dumps({
                "port": context.settings()["port"], "preview": context.preview,
                "second": context.second["id"],
            }), flush=True)
            for command in sys.stdin:
                context.publish(json.loads(command))
        finally:
            context.close()


if __name__ == "__main__":
    serve()
