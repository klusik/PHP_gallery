# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/flight_telemetry.py
# Module Type: Shared flight runtime
# Purpose: Own the profile's sole continuous SimConnect flight subscription.
# Responsibilities: Arbitrate demand, publish live observations and fence recording admission.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

from collections import deque
from collections.abc import Callable
from dataclasses import dataclass, field, replace
from datetime import datetime, timezone
import os
import threading
import time
import uuid

from .flight_data import FlightSample
from .flight_simbrief import DispatchPlan
from .overlay.input import OverlayInput
from .overlay.phase import PhaseTracker
from .simconnect_flight import SimConnectFlightClient
from .windows_game_processes import msfs_running


# Type: float. Units: seconds. Scope: continuous flight acquisition.
# Consumers: FlightTelemetry. Rationale: preserve dense approach and rollout evidence.
FLIGHT_SAMPLE_INTERVAL_SECONDS = 0.05
# Type: float. Units: seconds. Scope: initial presence and connection retries.
# Consumers: FlightTelemetry. Rationale: wait quietly for a supported simulator.
FLIGHT_RECONNECT_INITIAL_SECONDS = 2.0
# Type: float. Units: seconds. Scope: repeated connection failures.
# Consumers: FlightTelemetry. Rationale: bound recovery latency without busy polling.
FLIGHT_RECONNECT_MAX_SECONDS = 30.0
# Type: float. Units: seconds. Scope: first native close retry.
# Consumers: FlightTelemetry. Rationale: preserve ownership when native close fails.
FLIGHT_NATIVE_CLOSE_RETRY_INITIAL_SECONDS = 1.0
# Type: float. Units: seconds. Scope: repeated native close failures.
# Consumers: FlightTelemetry. Rationale: retry quietly while retaining the exact handle.
FLIGHT_NATIVE_CLOSE_RETRY_MAX_SECONDS = 30.0
# Type: float. Units: seconds. Scope: latest live frame.
# Consumers: FlightTelemetry and FlightRecorder. Rationale: hide stale instruments.
LIVE_TELEMETRY_MAX_AGE_SECONDS = 3.0
# Type: int. Units: frames. Scope: one recording subscription.
# Consumers: FlightTelemetry. Rationale: tolerate five seconds of writer lag at 20 Hz.
RECORDING_BUFFER_FRAMES = 100
# Type: int. Units: transitions. Scope: one profile's flight acquisition statistics.
# Consumers: FlightTelemetry.diagnostics. Rationale: retain recent events with bounded memory.
FLIGHT_DIAGNOSTIC_EVENTS = 24

NEW_FLIGHT_SIGNALS = frozenset({
    "flight loaded", "aircraft loaded", "SimConnect reconnect", "simulator disconnected",
    "absolute simulator clock moved backwards",
    "absolute simulator clock jumped",
})


@dataclass(frozen=True)
class FlightFrame:
    """Keep raw telemetry and native identity coherent across both consumers.

    The private sample is owned by this frame. Consumers get separate copies
    with their own elapsed clock and their own mutable lights mapping.
    """

    _sample: FlightSample
    received_at: float
    simulator: str | None
    simulator_build: str | None
    aircraft: str | None
    discontinuity: str | None
    live: bool

    def sample(self, elapsed: float, gap: str | None = None) -> FlightSample:
        """Create an owned sample using the consumer's session clock.

        Args:
            elapsed (float): Seconds relative to the consumer's session.
            gap (str | None): A consumer-specific continuity break, if any.
        Returns:
            FlightSample: Independent observation for projection or storage.
        """
        return replace(
            self._sample, session_elapsed_seconds=elapsed, lights=dict(self._sample.lights),
            discontinuity_before=gap or self.discontinuity,
        )


@dataclass
class RecordingFeed:
    """Hold one writer's ordered mailbox under the acquisition condition lock."""

    active: bool
    session_id: str | None = None
    closed: bool = False
    failed: bool = False
    received: bool = False
    resumed: bool = False
    initial_plan: DispatchPlan | None = None
    frames: deque[tuple[FlightFrame, str | None]] = field(default_factory=deque)


class FlightTelemetry:
    """Own one demand-driven native flight worker for a desktop profile."""

    def __init__(
        self, dll_path: Callable[[], str], *, supported: bool = os.name == "nt",
        present: Callable[[], bool] = msfs_running,
        factory: Callable[[str, Callable[[str, str], None]], SimConnectFlightClient] =
            SimConnectFlightClient,
        native_log: Callable[[str, str], None] | None = None,
        reconnect: tuple[float, float] = (
            FLIGHT_RECONNECT_INITIAL_SECONDS, FLIGHT_RECONNECT_MAX_SECONDS,
        ),
        close_retry: tuple[float, float] = (
            FLIGHT_NATIVE_CLOSE_RETRY_INITIAL_SECONDS, FLIGHT_NATIVE_CLOSE_RETRY_MAX_SECONDS,
        ),
    ) -> None:
        """Create an idle owner without loading a DLL or starting a worker.

        Args:
            dll_path (Callable[[], str]): Read the configured DLL path off the GUI thread.
            supported (bool): Whether the platform supports native flight acquisition.
            present (Callable[[], bool]): Observe whether a supported simulator is running.
            factory (Callable[[str, Callable[[str, str], None]], SimConnectFlightClient]): Native client constructor.
            native_log (Callable[[str, str], None] | None): Optional standalone recorder sink.
            reconnect (tuple[float, float]): Initial and maximum reconnection delays in seconds.
            close_retry (tuple[float, float]): Initial and maximum native close retry delays in seconds.
        Returns:
            None: Initializes profile state and independent consumer demands.
        """
        self._dll_path = dll_path
        self._supported = supported
        self._present = present
        self._factory = factory
        self._native_log = native_log
        self._reconnect = reconnect
        self._close_retry = close_retry
        self._condition = threading.Condition()
        self._thread: threading.Thread | None = None
        self._closed = False
        self._overlay = False
        self._feed: RecordingFeed | None = None
        self._state = "idle"
        self._events: deque[tuple[str, str]] = deque(maxlen=FLIGHT_DIAGNOSTIC_EVENTS)
        self._session: str | None = None
        self._latest: FlightFrame | None = None
        self._first = 0.0
        self._phase = PhaseTracker()
        self._last_frame: float | None = None
        self._sequence = 0
        self._connection = 0
        self._aircraft: str | None = None
        self._simulator: str | None = None
        self._dispatch: DispatchPlan | None = None
        self._staged: DispatchPlan | None = None
        self._revision = 0
        self._peak_pending = 0

    def set_overlay(self, enabled: bool) -> None:
        """Change live Overlay demand independently of the recording writer.

        Args:
            enabled (bool): Whether the persisted live source is enabled.
        Returns:
            None: Starts acquisition only when there is eligible demand.
        """
        with self._condition:
            if self._closed or self._overlay == enabled:
                return
            self._overlay = enabled
            self._event("overlay_acquired" if enabled else "overlay_released")
            self._wake()

    def attach_recording(self, active: bool, session_id: str | None = None) -> RecordingFeed:
        """Admit an exclusive writer after its durable session is established.

        Args:
            active (bool): Whether recording is allowed to accept samples now.
            session_id (str | None): Non-secret durable recording identity for diagnostics.
        Returns:
            RecordingFeed: Empty subscription with no pre-admission history.
        Raises:
            RuntimeError: Another recording owns the slot or the profile is closing.
        """
        with self._condition:
            if self._closed or self._feed is not None:
                raise RuntimeError("Flight telemetry already has a recording owner or is closing.")
            feed = RecordingFeed(active, session_id)
            self._feed = feed
            self._event("recording_attached")
            self._wake()
            return feed

    def set_recording(self, feed: RecordingFeed, active: bool) -> None:
        """Change recording demand without discarding already admitted samples.

        Args:
            feed (RecordingFeed): Exact current subscription.
            active (bool): Whether new frames may enter the writer's queue.
        Returns:
            None: A resumed subscriber marks a discontinuity on its next frame.
        """
        with self._condition:
            if self._feed is feed and not feed.closed and feed.active != active:
                feed.active, feed.resumed = active, active
                self._event("recording_resumed" if active else "recording_paused")
                self._wake()

    def detach_recording(self, feed: RecordingFeed) -> None:
        """Seal exactly the writer's admission boundary.

        Args:
            feed (RecordingFeed): Subscription whose remaining admitted frames can drain.
        Returns:
            None: Wakes the writer and withdraws its native demand.
        """
        with self._condition:
            if self._feed is feed:
                feed.closed = True
                self._feed = None
                self._event("recording_detached")
                self._wake()

    def read_recording(self, feed: RecordingFeed) -> tuple[FlightFrame, str | None] | None:
        """Wait for the next frame admitted to this exact recording.

        Args:
            feed (RecordingFeed): One writer's ordered mailbox.
        Returns:
            tuple[FlightFrame, str | None] | None: Next frame and subscriber gap,
                or None after its cutoff drains.
        """
        with self._condition:
            self._condition.wait_for(lambda: bool(feed.frames) or feed.closed)
            return feed.frames.popleft() if feed.frames else None

    def wait_for_unowned_release(self) -> None:
        """Wait for native close unless another authorized consumer owns demand.

        Returns:
            None: Allows the durable writer to finalize after release or handoff.
        """
        with self._condition:
            self._condition.wait_for(lambda: self._thread is None or self._demanded())

    def close(self, timeout: float) -> bool:
        """Fence all future requests and wait for confirmation of native close.

        Args:
            timeout (float): Maximum host seconds to wait in this call.
        Returns:
            bool: True if the worker has released its handle.
        """
        with self._condition:
            self._closed = True
            self._overlay = False
            if self._feed is not None:
                self.detach_recording(self._feed)
            self._condition.notify_all()
            return self._condition.wait_for(lambda: self._thread is None, timeout)

    def overlay_input(self) -> OverlayInput:
        """Read a coherent, fresh, independently owned live frame.

        Returns:
            OverlayInput: Current generation, optional plan and owned sample.
        """
        with self._condition:
            frame, first = self._latest, self._first
            session, plan = self._session, self._dispatch
            aircraft, phase = self._aircraft, self._phase.phase
        if frame is None or time.monotonic() - frame.received_at > LIVE_TELEMETRY_MAX_AGE_SECONDS:
            return OverlayInput(session, dispatch=plan, phase=phase if session is not None else None)
        return OverlayInput(
            session, frame.sample(frame.received_at - first), frame.received_at, aircraft, plan, phase,
        )

    def begin_dispatch(self) -> tuple[int, str | None]:
        """Fence a provider response to the selected live or staged generation.

        Returns:
            tuple[int, str | None]: Request revision and current live session ID.
        Raises:
            RuntimeError: Profile shutdown has withdrawn live operations.
        """
        with self._condition:
            if self._closed:
                raise RuntimeError("The live flight source is closing.")
            self._revision += 1
            self._event("dispatch_requested")
            return self._revision, self._session

    def finish_dispatch(self, request: tuple[int, str | None], plan: DispatchPlan) -> None:
        """Attach one completed explicit lookup to its exact intended generation.

        Args:
            request (tuple[int, str | None]): Revision and live session at submission.
            plan (DispatchPlan): Parsed OFP from the established provider owner.
        Returns:
            None: Updates current or staged in-memory enrichment.
        Raises:
            ValueError: Another action or flight superseded this request.
        """
        with self._condition:
            if self._closed or request != (self._revision, self._session):
                self._event("dispatch_superseded")
                raise ValueError("The live flight changed while SimBrief was loading.")
            if self._session is None:
                self._staged = plan
                self._event("dispatch_staged")
            else:
                self._dispatch = plan
                self._event("dispatch_attached")

    def clear_dispatch(self) -> None:
        """Clear live and staged plans and invalidate outstanding lookups.

        Returns:
            None: Removes only in-memory enrichment from the profile.
        """
        with self._condition:
            self._revision += 1
            self._dispatch = self._staged = None
            self._event("dispatch_cleared")

    def fail_dispatch(self, request: tuple[int, str | None]) -> None:
        """Record an unsuccessful provider request without logging its inputs.

        Args:
            request (tuple[int, str | None]): Revision and live session at submission.
        Returns:
            None: Records failure only while the request still owns the selection.
        """
        with self._condition:
            if request == (self._revision, self._session):
                self._event("dispatch_failed")

    def recording_dispatch(self) -> DispatchPlan | None:
        """Read the plan explicitly selected for this live or upcoming flight.

        Returns:
            DispatchPlan | None: Plan that an admitted recorder may persist.
        """
        with self._condition:
            return self._dispatch if self._session is not None else self._staged

    def diagnostics(self) -> dict[str, object]:
        """Read credential-free acquisition counters and recent transitions.

        Returns:
            dict[str, object]: Demand, state, generation, frame age in seconds,
                sequence, bounded writer backlog and UTC transition pairs.
        """
        with self._condition:
            age = None if self._last_frame is None else time.monotonic() - self._last_frame
            state = "stale" if self._state == "live" and age is not None and (
                age > LIVE_TELEMETRY_MAX_AGE_SECONDS
            ) else self._state
            return {
                "state": state, "overlay": self._overlay, "recording": bool(self._feed and self._feed.active),
                "recording_session": self._feed.session_id if self._feed is not None else None,
                "session": self._session, "connection": self._connection, "sequence": self._sequence,
                "age_seconds": None if age is None else round(age, 3), "peak_writer_frames": self._peak_pending,
                "plan": "current" if self._dispatch else "staged" if self._staged else "absent",
                "events": tuple(self._events),
                "operational_phase": self._phase.phase if self._session is not None else None,
                "phase_candidate": self._phase.candidate,
                "phase_reason": self._phase.reason,
                "phase_confidence": self._phase.confidence if state == "live" else "unknown",
                "vertical_motion": self._phase.motion if state == "live" else "unknown",
                "vertical_intent": self._phase.intent if state == "live" else "unknown",
            }

    def _demanded(self) -> bool:
        """Evaluate native demand while holding the condition lock.

        Returns:
            bool: Whether some eligible consumer still needs the subscription.
        """
        return not self._closed and (self._overlay or bool(
            self._feed and self._feed.active and not self._feed.closed,
        ))

    def _event(self, code: str) -> None:
        """Record a bounded diagnostic transition under the condition lock.

        Args:
            code (str): Stable internal event identifier without payload data.
        Returns:
            None: Appends one UTC timestamp and event code.
        """
        self._events.append((datetime.now(timezone.utc).isoformat(timespec="seconds"), code))

    def _set_state(self, state: str) -> None:
        """Publish an observed connection or freshness transition.

        Args:
            state (str): Internal acquisition status code.
        Returns:
            None: Clears invalid live output and records meaningful changes.
        """
        with self._condition:
            if state != "live":
                self._latest = None
                self._phase.suspend()
            if state != self._state:
                self._state = state
                self._event(state)

    def _wake(self) -> None:
        """Start at most one worker and signal it under the condition lock.

        Returns:
            None: Leaves a closing worker in charge until its exact release.
        """
        if self._demanded() and self._thread is None:
            if self._supported:
                self._thread = threading.Thread(target=self._run, name="FlightTelemetry", daemon=True)
                try:
                    self._thread.start()
                except RuntimeError:
                    self._thread = None
                    self._set_state("unavailable")
                    if self._feed is not None:
                        self._feed.failed = self._feed.closed = True
            else:
                self._set_state("unsupported")
        self._condition.notify_all()

    def _publish(self, frame: FlightFrame, connected: bool) -> None:
        """Publish a native observation and admit it to a bounded recording queue.

        Args:
            frame (FlightFrame): Coherent native frame and identity captured together.
            connected (bool): Whether this is the first valid frame on a connection.
        Returns:
            None: Updates both consumers without waiting on persistence.
        """
        with self._condition:
            if not self._demanded():
                return
            if connected:
                self._connection += 1
                self._event("connected")
            identity_changed = bool(
                (self._aircraft and frame.aircraft and self._aircraft != frame.aircraft)
                or (self._simulator and frame.simulator and self._simulator != frame.simulator)
            )
            if self._session is None or connected or identity_changed or frame.discontinuity in NEW_FLIGHT_SIGNALS:
                self._session = uuid.uuid4().hex
                self._first = frame.received_at
                self._phase = PhaseTracker()
                self._dispatch, self._staged = self._staged, None
                self._aircraft = None
                self._event("live_session_started")
            self._aircraft = frame.aircraft or self._aircraft
            self._simulator = frame.simulator or self._simulator
            self._last_frame = frame.received_at
            self._sequence += 1
            self._set_state("live" if frame.live else "paused")
            self._latest = frame if frame.live else None
            if frame.live:
                previous_phase = self._phase.phase
                phase = self._phase.update(
                    frame.sample(frame.received_at - self._first), frame.received_at,
                    dispatch=self._dispatch,
                )
                if phase != previous_phase:
                    self._event(f"phase:{previous_phase}:{phase}:{self._phase.reason}")
            feed = self._feed
            if feed is not None and feed.active and not feed.closed:
                if len(feed.frames) >= RECORDING_BUFFER_FRAMES:
                    feed.failed = feed.closed = True
                    self._event("recording_backlog_exceeded")
                else:
                    gap = "recorder resumed after pause" if feed.resumed else None
                    if not feed.received:
                        feed.initial_plan = self._dispatch
                    feed.frames.append((frame, gap))
                    feed.received = True
                    feed.resumed = False
                    self._peak_pending = max(self._peak_pending, len(feed.frames))
                self._condition.notify_all()

    def _native_message(self, level: str, message: str) -> None:
        """Deliver a legacy recorder diagnostic without exposing the shared worker.

        Args:
            level (str): Native diagnostic severity.
            message (str): Existing native diagnostic message.
        Returns:
            None: A failed callback cannot interrupt native cleanup.
        """
        if self._native_log is not None:
            try:
                self._native_log(level, message)
            except Exception:
                with self._condition:
                    self._event("diagnostic_sink_failed")

    def _run(self) -> None:
        """Keep the physical owner until close succeeds, then recheck demand.

        Returns:
            None: Signals native release before permitting worker replacement.
        """
        while True:
            try:
                client = self._factory(self._dll_path(), self._native_message)
                try:
                    self._acquire(client)
                finally:
                    self._release(client)
            except Exception:
                self._set_state("unavailable")
                with self._condition:
                    self._condition.wait_for(lambda: not self._demanded(), self._reconnect[1])
            with self._condition:
                self._session, self._dispatch, self._aircraft, self._simulator = None, None, None, None
                if not self._demanded():
                    self._set_state("idle")
                    self._thread = None
                    self._condition.notify_all()
                    return

    def _acquire(self, client: SimConnectFlightClient) -> None:
        """Run the simulator presence and native sampling loop for both consumers.

        Args:
            client (SimConnectFlightClient): Current native owner instantiated on this thread.
        Returns:
            None: Hands control to native release after the final demand leaves.
        """
        retry, maximum = self._reconnect
        connection: int | None = None
        while True:
            with self._condition:
                if not self._demanded():
                    return
            tick = time.monotonic()
            delay = FLIGHT_SAMPLE_INTERVAL_SECONDS
            try:
                if not client.handle.value and not self._present():
                    self._set_state("waiting_for_msfs")
                    connection = None
                    delay = self._reconnect[0]
                else:
                    observation = client.sample()
                    if observation is None:
                        if not client.handle.value:
                            reason = "dll_unavailable" if client.last_error.startswith(
                                "SimConnect.dll unavailable",
                            ) else "waiting_for_simconnect"
                            self._set_state(reason)
                            connection = None
                            delay, retry = retry, min(maximum, retry * 2.0)
                        elif client.running is False or client.pause_flags not in (None, 0):
                            self._set_state("paused")
                        else:
                            with self._condition:
                                if self._latest is None:
                                    self._set_state("waiting_for_frame")
                    else:
                        sample, identity = observation
                        generation = getattr(client, "connection_generation", client.handle.value)
                        self._publish(FlightFrame(
                            replace(sample, lights=dict(sample.lights)), time.monotonic(),
                            identity.get("simulator"), identity.get("simulator_build"), identity.get("aircraft"),
                            identity.get("discontinuity") or sample.discontinuity_before,
                            client.running is not False and client.pause_flags in (None, 0),
                        ), connection != generation)
                        connection, retry = generation, self._reconnect[0]
            except Exception:
                self._set_state("sample_failed")
                delay, retry = retry, min(maximum, retry * 2.0)
            with self._condition:
                self._condition.wait_for(
                    lambda: not self._demanded(), max(0.0, delay - (time.monotonic() - tick)),
                )

    def _release(self, client: SimConnectFlightClient) -> None:
        """Retry close on the original native object until it confirms release.

        Args:
            client (SimConnectFlightClient): Exact client whose handle may remain open.
        Returns:
            None: Confirms that this client cannot still own a native subscription.
        """
        delay, maximum = self._close_retry
        self._set_state("closing")
        warned = False
        while True:
            try:
                client.stop()
                return
            except Exception:
                self._set_state("close_pending")
                if not warned:
                    warned = True
                    self._native_message("warning", "Waiting for SimConnect to release the flight recorder.")
                time.sleep(delay)
                delay = min(maximum, delay * 2.0)
