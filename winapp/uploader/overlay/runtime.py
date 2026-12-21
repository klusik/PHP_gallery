# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/overlay/runtime.py
# Module Type: Optional overlay composition and lifecycle
# Purpose: Join the canonical flight view, publication store and local listener.
# Responsibilities: Own opt-in disclosure, preview capabilities, synthetic
#   isolation, the passive projection worker and restart recovery.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

from copy import deepcopy
from dataclasses import dataclass
from datetime import datetime, timezone
import json
import logging
from pathlib import Path
import secrets
import threading
import time
import traceback
from typing import Callable
from urllib.parse import urlencode
from uuid import uuid4

from ..models import JsonValue
from .input import OverlayInput
from .profiles import OverlayProfileStore
from .profile_schema import MAX_TCP_PORT, asset_references
from .projection import STATE_VERSION, OverlayProjection
from .scenarios import SCENARIOS, TEST_FLIGHT, synthetic_state
from .transport import DEFAULT_PORT, LOOPBACK, STATE_PATH, OverlayTransport, page_selector

# Project at the transport cadence from the shared acquisition cache.
# Type: float. Units: seconds. Scope: one enabled overlay runtime.
# Consumers: OverlayRuntime._project. Rationale: update up to five times per
# second while keeping all work off the recorder and UI threads.
PROJECTION_INTERVAL = 0.2
# Bound the editor capability set and use a high-entropy private identifier.
# Type: int. Units: open previews and random bytes, respectively.
# Scope: one running application. Consumers: OverlayRuntime.new_preview.
# Rationale: retain only the small number of open editor projections.
MAX_PREVIEWS = 8
PREVIEW_TOKEN_BYTES = 24
# Limit synthetic state to the same cadence as the shared renderer.
# Type: int. Units: ticks per second. Scope: one synthetic scenario.
# Consumers: OverlayRuntime._snapshot. Rationale: align parallel test sources.
SCENARIO_HZ = 5

ASSETS = {
    "/": ("index.html", "text/html; charset=utf-8"),
    "/overlay.css": ("overlay.css", "text/css; charset=utf-8"),
    "/overlay.js": ("overlay.js", "text/javascript; charset=utf-8"),
}
Document = dict[str, JsonValue]
ReadCapture = Callable[[], OverlayInput]


@dataclass(frozen=True)
class _Preview:
    """Keep immutable renderer configuration and raster access for one draft."""

    profile: Document | None
    phase: str | None
    widget_id: str | None
    assets: frozenset[str]
    follow_test: bool = False


@dataclass(frozen=True)
class _Scenario:
    """Identify the synthetic clock shared by the explicitly opted-in sources."""

    name: str
    started: float
    session_id: str


@dataclass(frozen=True)
class SourceAvailability:
    """Describe the verified source or the reason it cannot currently be used."""

    reason: str
    status: int | None = None

    @property
    def ready(self) -> bool:
        """Report whether the renderer route, context and assets were verified.

        Returns:
            bool: True only for a usable OBS source.
        """
        return self.reason == "ready"


class OverlayRendererError(OSError):
    """Report that the packaged Browser Source renderer could not be loaded."""


class OverlayPortError(OSError):
    """Report a failure to activate the exact configured local listener."""

    def __init__(self, port: int) -> None:
        """Hold the affected port for the native diagnostic.

        Args:
            port (int): Requested TCP port that could not be opened.
        Returns:
            None: Carries the port and a credential-free exception message.
        """
        super().__init__(f"Could not listen on {LOOPBACK}:{port}.")
        self.port = port


class OverlayRuntime:
    """Own public, draft and test output for one WinApp profile."""

    def __init__(
        self, root: Path, language: str = "en", version: str = "unknown", *,
        live_demand: Callable[[bool], None] | None = None,
        acquisition_status: Callable[[], dict[str, object]] | None = None,
    ) -> None:
        """Create an inactive owner without reading files or opening sockets.

        Args:
            root (Path): Dedicated profile directory for overlay documents.
            language (str): Current WinApp locale used for renderer labels.
            version (str): Running WinApp version used in source diagnostics.
            live_demand (Callable[[bool], None] | None): Change this profile's
                native flight demand when its published source changes state.
            acquisition_status (Callable[[], dict[str, object]] | None): Read safe
                native demand, freshness and recent transition metadata.
        Returns:
            None: Defers store and transport setup until explicit use or restore.
        """
        self.root = root
        self.language = language
        self.version = version
        self._lifecycle = threading.RLock()
        self._state_lock = threading.Lock()
        self._store: OverlayProfileStore | None = None
        self._transport: OverlayTransport | None = None
        self._port = DEFAULT_PORT
        self._enabled = False
        self._closed = False
        self._source: ReadCapture | None = None
        self._live_demand = live_demand
        self._acquisition_status = acquisition_status
        self._projector_thread: threading.Thread | None = None
        self._projector_stop = threading.Event()
        self._empty = OverlayProjection().update(None, None, None, None, None)
        self._live = self._empty
        self._summary: Document | None = None
        self._summary_visible = False
        self._previews: dict[str, _Preview] = {}
        self._preview_listening = False
        self._scenario: _Scenario | None = None
        self._packaged: dict[str, tuple[bytes, str]] = {}
        self._fault_port: int | None = None
        self._projection_status = "disabled"
        self._projection_error: str | None = None
        self._last_projection: str | None = None
        self._sequence = 0
        self._published: Document | None = None
        self._generation = uuid4().hex

    @property
    def store(self) -> OverlayProfileStore:
        """Return the single profile owner, opening it on first use.

        Returns:
            OverlayProfileStore: Local owner of atomic profile generations.
        """
        with self._lifecycle:
            if self._store is None:
                self._store = OverlayProfileStore(self.root)
            return self._store

    @property
    def base_url(self) -> str:
        """Return the reusable address of this profile's listener.

        Returns:
            str: HTTP loopback origin containing the configured port.
        """
        with self._lifecycle:
            port = self._port if self._transport is not None else self.store.settings()["port"]
            return f"http://{LOOPBACK}:{port}"

    @property
    def status(self) -> str:
        """Describe the observed listener state for native controls.

        Returns:
            str: Current live, disabled or port-unavailable description.
        """
        with self._state_lock:
            if self._fault_port is not None:
                return f"Port {self._fault_port} unavailable"
            return "Live" if self._enabled else "Disabled"

    @property
    def fault_port(self) -> int | None:
        """Return the last unavailable TCP port.

        Returns:
            int | None: Port at the last failed bind, or None without a fault.
        """
        with self._state_lock:
            return self._fault_port

    def settings(self) -> Document:
        """Read the persistent consent and port rather than a draft.

        Returns:
            Document: Verified enabled flag and configured TCP port.
        """
        return self.store.settings()

    def has_saved_library(self) -> bool:
        """Check whether startup has a local overlay generation to recover.

        Returns:
            bool: Whether current or previous profile bytes are present.
        """
        return (self.root / "profiles.json").is_file() or (self.root / "profiles.previous.json").is_file()

    @property
    def has_flight_data(self) -> bool:
        """Observe flight freshness separately from HTTP availability.

        Returns:
            bool: Whether current live measurements are available.
        """
        with self._state_lock:
            return self._live["freshness"] == "live"

    @property
    def flight_status(self) -> str:
        """Describe acquisition status for the OBS setup controls.

        Returns:
            str: Stable native acquisition state, or an unavailable status.
        """
        status = self._acquisition_status
        return str(status().get("state", "unavailable")) if status is not None else "unavailable"

    def diagnostics(self) -> dict[str, object]:
        """Describe the causal stages of the visible live source for support.

        Returns:
            dict[str, object]: Safe runtime identity, listener, acquisition,
                projection, published profile and actual renderer evidence.
        """
        transport = self._transport
        acquisition = self._acquisition_status
        with self._state_lock:
            snapshot = {
                "generation": self._generation, "enabled": self._enabled,
                "port": self._port, "port_fault": self._fault_port,
                "assets_ready": bool(self._packaged), "profile": self._published,
                "sequence": self._sequence, "projection": self._projection_status,
                "projection_error": self._projection_error, "last_projection_utc": self._last_projection,
                "phase": self._live.get("phase"), "freshness": self._live.get("freshness"),
            }
        snapshot["acquisition"] = acquisition() if acquisition is not None else {"state": "unavailable"}
        delivery = transport.diagnostics() if transport is not None else {}
        snapshot["transport"] = delivery
        if not delivery.get("renderer"):
            snapshot["renderer_evidence"] = "no acknowledgement from the main OBS page"
        return snapshot

    def check_source(self, path: str) -> SourceAvailability:
        """Verify an OBS source on this runtime's actual listener and port.

        Args:
            path (str): Stable, pinned profile or widget, or synthetic OBS route.
        Returns:
            SourceAvailability: HTTP verification outcome without exposing
                private preview capabilities or telemetry.
        """
        selector = page_selector(path)
        if selector is None or "preview" in selector:
            return SourceAvailability("composition")
        simulated = "test" in selector
        with self._lifecycle:
            settings = self.settings()
            transport, port = self._transport, int(settings["port"])
            with self._state_lock:
                enabled = self._enabled
                fault = self._fault_port
                scenario = self._scenario
            expected = self._snapshot(selector)
        if simulated and scenario is None:
            return SourceAvailability("test_stopped")
        if not simulated and not enabled:
            if fault == port:
                return SourceAvailability("port")
            return SourceAvailability("listener" if settings["enabled"] else "disabled")
        if transport is None or not transport.serves_port(port):
            result = SourceAvailability("listener")
        else:
            try:
                result = self._verify_source(transport, port, path, selector, expected)
            except OSError:
                result = SourceAvailability("listener")
        if not result.ready:
            profile = expected.get("profile") if expected is not None else None
            profile_id = profile["id"] if isinstance(profile, dict) else selector.get("profile")
            logging.warning(
                "Overlay source check failed: output=%s profile=%s widget=%s "
                "enabled=%s published=%s port=%s http=%s reason=%s version=%s",
                "test" if simulated else "flight", profile_id, selector.get("widget"),
                enabled, profile is not None, port, result.status, result.reason, self.version,
            )
        return result

    def _verify_source(
        self, transport: OverlayTransport, port: int, path: str,
        selector: dict[str, str], expected: Document | None,
    ) -> SourceAvailability:
        """Confirm the shipped shell, state and static assets through HTTP.

        Args:
            transport (OverlayTransport): Current listener owned by this runtime.
            port (int): Exact configured port.
            path (str): OBS page admitted by the transport route table.
            selector (dict[str, str]): Matching public JSON state selector.
            expected (Document | None): Expected profile, widget and data source.
        Returns:
            SourceAvailability: Verification outcome with the observed HTTP status.
        """
        status, mime, content = transport.read_response(port, path)
        if expected is None:
            return SourceAvailability("composition", status)
        if status != 200 or (content, mime) != self._packaged["/"]:
            return SourceAvailability("renderer", status)
        query = urlencode(selector)
        url = f"{STATE_PATH}?{query}" if query else STATE_PATH
        status, mime, content = transport.read_response(port, url)
        if status != 200 or not mime.startswith("application/json"):
            return SourceAvailability("state", status)
        try:
            state = json.loads(content)
        except ValueError:
            return SourceAvailability("state", status)
        if (
            not isinstance(state, dict) or type(state.get("version")) is not int
            or state["version"] != STATE_VERSION
            or state.get("synthetic") is not ("test" in selector)
        ):
            return SourceAvailability("context", status)
        if state.get("profile") != expected.get("profile") or state.get("widget_id") != expected.get("widget_id"):
            # A publication or selection can change between the shell and state reads.
            current = self._snapshot(selector)
            if (
                current is None or state.get("profile") != current.get("profile")
                or state.get("widget_id") != current.get("widget_id")
            ):
                return SourceAvailability("context", status)
        for asset_path, asset in self._packaged.items():
            if asset_path == "/":
                continue
            status, mime, content = transport.read_response(port, asset_path)
            if status != 200 or (content, mime) != asset:
                return SourceAvailability("renderer", status)
        if not transport.serves_port(port):
            return SourceAvailability("listener")
        return SourceAvailability("ready", status)

    def set_source(self, source: ReadCapture | None) -> None:
        """Bind the profile's passive independent telemetry view.

        Args:
            source (ReadCapture | None): Live observation reader, or None without a source.
        Returns:
            None: The next projection reads the newly attached owner.
        """
        with self._state_lock:
            self._source = source

    def restore(self) -> None:
        """Restore explicitly saved enablement and the exact port on startup.

        Returns:
            None: Starts eligible live output or retains an actionable port fault.
        """
        with self._lifecycle:
            if self._closed or not self.has_saved_library():
                return
            settings = self.settings()
            if settings["enabled"] is True:
                try:
                    self.configure(True, int(settings["port"]))
                except OverlayPortError:
                    return

    def configure(self, enabled: bool, port: int) -> None:
        """Save consent and an exact port with recoverable bind failure.

        Args:
            enabled (bool): Explicit consent for published flight output.
            port (int): Requested loopback TCP port.
        Returns:
            None: Commits the setting and updates running output coherently.
        Raises:
            OverlayPortError: The requested port cannot be reserved.
            ValueError: Port or configuration is invalid.
            OSError: Profile preferences could not be saved.
        """
        if not isinstance(enabled, bool) or type(port) is not int or not 1 <= port <= MAX_TCP_PORT:
            raise ValueError("Invalid overlay port or enablement.")
        with self._lifecycle:
            if self._closed:
                raise RuntimeError("The overlay has closed.")
            previous, old_port = self._transport, self._port
            with self._state_lock:
                self._fault_port = None
                needs_listener = enabled or self._preview_listening or self._scenario is not None
            replacement = None
            if needs_listener and (previous is None or old_port != port):
                replacement = self._bind(port)
            try:
                self.store.set_settings(enabled, port)
            except (OSError, ValueError):
                if replacement is not None:
                    replacement.stop()
                raise
            self._set_live(enabled)
            if replacement is not None:
                self._transport, self._port = replacement, port
            elif not needs_listener:
                self._transport, self._port = None, port
            if previous is not None and previous is not self._transport:
                previous.stop()

    def _bind(self, port: int) -> OverlayTransport:
        """Reserve a listener and read the bundled renderer once.

        Args:
            port (int): Configured loopback TCP port.
        Returns:
            OverlayTransport: Running transport for this exact port.
        Raises:
            OverlayPortError: The port cannot be bound.
            OverlayRendererError: A required packaged resource is unreadable.
        """
        if not self._packaged:
            resource = Path(__file__).parent.parent / "resources" / "overlay"
            try:
                self._packaged = {
                    path: ((resource / filename).read_bytes(), mime)
                    for path, (filename, mime) in ASSETS.items()
                }
            except OSError as error:
                raise OverlayRendererError("Could not load the overlay renderer.") from error
        transport = OverlayTransport(self._snapshot, self._assets, port=port)
        try:
            transport.start()
        except OSError as error:
            with self._state_lock:
                self._fault_port = port
            logging.warning(
                "Overlay could not bind: port=%s errno=%s version=%s", port, error.errno, self.version,
            )
            raise OverlayPortError(port) from error
        return transport

    def _listen(self, port: int) -> None:
        """Start the one listener for explicit preview, synthetic or saved live use.

        Args:
            port (int): Requested TCP port.
        Returns:
            None: Listener is ready on the exact address.
        """
        if self._transport is None:
            self._transport = self._bind(port)
            self._port = port

    def _set_live(self, enabled: bool) -> None:
        """Start or stop the passive projection of the canonical recorder cache.

        Args:
            enabled (bool): Verified persisted opt-in flag.
        Returns:
            None: Publishes the consent boundary before starting or retiring work.
        """
        with self._state_lock:
            if enabled == self._enabled:
                return
            self._enabled = enabled
            self._fault_port = None
            self._live = self._empty
            self._summary = None
            self._summary_visible = False
            self._projection_status = "waiting" if enabled else "disabled"
            self._projection_error = None
            self._last_projection = None
            self._published = None
        if self._live_demand is not None:
            self._live_demand(enabled)
        if enabled:
            self._projector_stop = threading.Event()
            self._projector_thread = threading.Thread(
                target=self._project,
                args=(self._projector_stop,),
                name="FlightOverlayProjection",
                daemon=True,
            )
            self._projector_thread.start()
        elif self._projector_thread is not None:
            self._projector_stop.set()
            self._projector_thread.join(PROJECTION_INTERVAL)
            self._projector_thread = None

    def _project(self, stop: threading.Event) -> None:
        """Project latest immutable canonical observations without queuing work.

        Args:
            stop (threading.Event): Cancellation token for this exact projection.
        Returns:
            None: Exits on disable or application shutdown.
        """
        projector = OverlayProjection()
        last_good_summary = None
        last_session = None
        previous: tuple[object, ...] | None = None
        while not stop.is_set():
            with self._state_lock:
                source = self._source
            failure = None
            try:
                view = source() if source is not None else OverlayInput()
                if not isinstance(view, OverlayInput):
                    view = OverlayInput()
                if view.session_id != last_session:
                    last_good_summary = None
                state = projector.update(
                    view.session_id, view.sample, view.received_at,
                    view.aircraft, view.dispatch, phase=view.phase,
                )
                if view.session_id is not None:
                    last_good_summary = projector.summary()
            except Exception as error:
                trace = traceback.extract_tb(error.__traceback__)
                site = trace[-1] if trace else None
                source_name = Path(site.filename).name if site is not None else "unknown"
                owner = source_name if source_name in {"runtime.py", "projection.py", "flight_telemetry.py"} else "dependency"
                failure = f"{type(error).__name__} {owner}:{site.lineno if site is not None else 0}"
                state, view, last_good_summary = self._empty, OverlayInput(), None
            projection = "failed" if failure else str(state.get("freshness", "unavailable"))
            transition = (projection, state.get("phase"), view.session_id, view.dispatch is not None, failure)
            with self._state_lock:
                if stop.is_set() or not self._enabled:
                    return
                if view.session_id != last_session:
                    self._summary_visible = False
                    last_session = view.session_id
                if self._live != state:
                    self._sequence += 1
                self._live, self._summary = state, last_good_summary
                self._projection_status, self._projection_error = projection, failure
                if projection == "live" and view.sample is not None:
                    self._last_projection = datetime.now(timezone.utc).isoformat(timespec="seconds")
                if source is not self._source:
                    self._live, self._summary = self._empty, None
                    last_good_summary = None
                    last_session = None
            if transition != previous:
                previous = transition
                try:
                    logging.log(
                        logging.WARNING if failure else logging.INFO,
                        "[overlay] state=%s phase=%s session=%s plan=%s failure=%s",
                        *transition,
                    )
                except Exception:
                    pass
            stop.wait(PROJECTION_INTERVAL)

    def show_summary(self, visible: bool) -> bool:
        """Select measured statistics through an explicit native action.

        Args:
            visible (bool): Whether to show the current or just finished summary.
        Returns:
            bool: True if the runtime can currently display a measured summary.
        """
        with self._state_lock:
            self._summary_visible = visible and self._summary is not None and self._enabled
            return self._summary_visible

    def new_preview(
        self, profile: Document | None = None, *, widget_id: str | None = None,
    ) -> str:
        """Create one private editor capability without starting the listener.

        Args:
            profile (Document | None): Initial validated draft profile.
            widget_id (str | None): Optional standalone instance in the profile.
        Returns:
            str: Random preview identity valid for this application lifetime.
        """
        token = secrets.token_urlsafe(PREVIEW_TOKEN_BYTES)
        copy = deepcopy(profile)
        assets = frozenset(asset_references(copy)) if copy is not None else frozenset()
        with self._state_lock:
            if self._closed or len(self._previews) >= MAX_PREVIEWS:
                raise ValueError("Too many overlay previews are open.")
            self._previews[token] = _Preview(copy, None, widget_id, assets)
        return token

    def set_preview(
        self, token: str, profile: Document | None, phase: str | None = None,
        *, follow_test: bool = False,
    ) -> None:
        """Replace a private draft and its choice of phase preview behavior.

        Args:
            token (str): Capability issued to the local designer.
            profile (Document | None): Complete isolated editor configuration.
            phase (str | None): Edited phase to preview when the test flight
                is idle or bypassed, or None to preview live telemetry.
            follow_test (bool): Use the running synthetic flight when active.
        Returns:
            None: The renderer receives the next coherent draft state.
        """
        copy = deepcopy(profile)
        assets = frozenset(asset_references(copy)) if copy is not None else frozenset()
        with self._state_lock:
            previous = self._previews.get(token)
            if previous is not None:
                self._previews[token] = _Preview(copy, phase, previous.widget_id, assets, follow_test)

    def preview_url(self, token: str) -> str:
        """Start local rendering for a live editor capability.

        Args:
            token (str): Private capability assigned to the open designer.
        Returns:
            str: Exact local URL used by the shared renderer.
        Raises:
            ValueError: The preview was closed.
            OverlayPortError: The configured local port is unavailable.
        """
        with self._lifecycle:
            if self._closed:
                raise ValueError("The overlay has closed.")
            with self._state_lock:
                if token not in self._previews:
                    raise ValueError("This overlay preview has closed.")
            self._listen(int(self.settings()["port"]))
            with self._state_lock:
                self._preview_listening = True
            return f"{self.base_url}/preview/{token}"

    def remove_preview(self, token: str) -> None:
        """Withdraw a draft capability and retire a preview-only listener.

        Args:
            token (str): Exact capability owned by the closing editor.
        Returns:
            None: Its state and URL are withdrawn.
        """
        with self._lifecycle:
            with self._state_lock:
                self._previews.pop(token, None)
                if not self._previews:
                    self._preview_listening = False
            self._stop_if_idle()

    @property
    def scenario(self) -> str | None:
        """Read the selected test scenario for native controls.

        Returns:
            str | None: Active scenario name, or None with the test stopped.
        """
        with self._state_lock:
            return self._scenario.name if self._scenario is not None else None

    def set_scenario(self, phase: str | None) -> None:
        """Explicitly activate, replace or exit the dedicated synthetic output.

        Args:
            phase (str | None): A fixed scenario, TEST_FLIGHT for the complete
                scripted flight, or None to stop synthetic output.
        Returns:
            None: Leaves the live projector and published state independent.
        Raises:
            ValueError: No scenario with this identifier exists.
            OverlayPortError: The configured local port cannot start.
        """
        if phase is not None and phase != TEST_FLIGHT and phase not in SCENARIOS:
            raise ValueError("Unknown overlay scenario.")
        with self._lifecycle:
            if self._closed:
                raise ValueError("The overlay has closed.")
            if phase is not None:
                self.store.ensure_selection()
                self._listen(int(self.settings()["port"]))
            with self._state_lock:
                self._scenario = (
                    None if phase is None
                    else _Scenario(phase, time.monotonic(), f"test-{uuid4().hex}")
                )
            self._stop_if_idle()

    def test_url(self) -> str:
        """Return the separate synthetic source address.

        Returns:
            str: URL available to OBS while the user has selected a test scenario.
        """
        return f"{self.base_url}/test"

    def _stop_if_idle(self) -> None:
        """Release preview and test listeners when their last use has ended.

        Returns:
            None: Retains an enabled published listener.
        """
        with self._state_lock:
            idle = not (self._enabled or self._preview_listening or self._scenario)
        if idle and self._transport is not None:
            self._transport.stop()
            self._transport = None

    def _synthetic_snapshot(self, scenario: _Scenario) -> Document:
        """Sample the shared synthetic clock at the transport cadence.

        Args:
            scenario (_Scenario): Immutable scenario, start clock and session.
        Returns:
            Document: Canonical synthetic flight readings with session identity.
        """
        elapsed = int((time.monotonic() - scenario.started) * SCENARIO_HZ) / SCENARIO_HZ
        return {**synthetic_state(scenario.name, elapsed), "session_id": scenario.session_id}

    def _snapshot(self, selector: dict[str, str]) -> Document | None:
        """Resolve a single admitted output without accessing capture or disk.

        Args:
            selector (dict[str, str]): Validated HTTP selection. A draft token
                resolves privately. A profile or widget UUID can opt into test data.
        Returns:
            Document | None: Complete versioned state and its configuration,
                or None if this output is disabled or absent.
        """
        store = self._store
        if store is None:
            return None
        with self._state_lock:
            enabled, live, scenario = self._enabled, self._live, self._scenario
            sequence = self._sequence
            preview = self._previews.get(selector.get("preview", ""))
            summary = self._summary if self._summary_visible else None
        widget_id = selector.get("widget")
        if "preview" in selector:
            if preview is None:
                return None
            profile, phase, widget_id = preview.profile, preview.phase, preview.widget_id
            if profile is None:
                # The editor can select another profile without losing its URL.
                return {"version": self._empty["version"], "profile": None, "language": self.language}
            state = live if enabled else self._empty
            if preview.follow_test and scenario is not None:
                state = self._synthetic_snapshot(scenario)
            elif phase is not None:
                state = synthetic_state(phase, 0.0) if phase in SCENARIOS else self._empty
                state = {**state, "phase": phase, "phase_preview": True}
        else:
            if "test" in selector:
                if scenario is None:
                    return None
                state = self._synthetic_snapshot(scenario)
            elif enabled:
                state = {**live, "statistics": summary} if summary is not None else live
            else:
                return None
            if widget_id is not None:
                match = store.published_widget(widget_id)
                if match is None:
                    return None
                profile, _widget = match
            else:
                profile = store.published(selector.get("profile"))
            if profile is None:
                return None
            if not selector:
                with self._state_lock:
                    self._published = {
                        key: profile[key] for key in ("id", "revision", "width", "height")
                    }
                state = {**state, "diagnostic_sequence": sequence}
        return {
            **state, "profile": profile, "widget_id": widget_id,
            "language": self.language,
        }

    def _assets(self, path: str) -> tuple[bytes, str] | None:
        """Resolve packaged resources or sanitized content-addressed PNG data.

        Args:
            path (str): Asset route already confined by transport.
        Returns:
            tuple[bytes, str] | None: Resource and media type, or missing asset.
        """
        if path in self._packaged:
            return self._packaged[path]
        store = self._store
        if store is None:
            return None
        digest = path.removeprefix("/assets/")
        if digest == path:
            return None
        with self._state_lock:
            preview_asset = any(digest in preview.assets for preview in self._previews.values())
            public_assets = self._enabled or self._scenario is not None
        if not preview_asset and not (public_assets and store.asset_published(digest)):
            return None
        try:
            content = store.asset_bytes(digest)
        except (OSError, ValueError):
            return None
        return None if content is None else (content, "image/png")

    def close(self) -> None:
        """Release application-owned output without changing saved preferences.

        Returns:
            None: Cleans up listener, streams, preview capabilities and worker.
        """
        with self._lifecycle:
            if self._closed:
                return
            self._closed = True
            self._set_live(False)
            with self._state_lock:
                self._source = None
                self._scenario = None
                self._previews.clear()
                self._preview_listening = False
            self._stop_if_idle()
