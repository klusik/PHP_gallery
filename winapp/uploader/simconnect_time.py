# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/simconnect_time.py
# Module Type: Windows Tooling
# Purpose: Maintain opt-in simulator UTC while the folder watcher is active.
# Responsibilities:
#   - Read full simulator UTC, guard flight state and verify clock corrections.
#   - Own cancellable connections independently of photo-location acquisition.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Common MSFS 2020/2024 UTC watchdog using the existing native transport."""

import ctypes
from _thread import LockType
from dataclasses import dataclass
from datetime import datetime, timedelta, timezone
import math
import os
import threading
import time
from typing import Callable, Optional

from uploader.windows_game_processes import msfs_running
from uploader.localization import gettext
from uploader.simconnect_location import (
    SimConnectLocationClient,
    _SimConnectRecv,
    _SimConnectRecvException,
    SIMCONNECT_RECV_ID_EXCEPTION,
    SIMCONNECT_RECV_ID_OPEN,
    SIMCONNECT_RECV_ID_QUIT,
    SIMCONNECT_RECV_ID_SIMOBJECT_DATA,
    simconnect_hresult_failed,
)
from uploader.diagnostics import redact_text


def utc_status_caption(status: str) -> str:
    """Present simulator clock state without changing its native diagnostics.

    Args:
        status (str): Stable UTC synchronization status or an empty caption.
    Returns:
        str: Localized clock state, optionally with the connected simulator name.
    """
    if status.startswith("UTC sync connected: "):
        return gettext("UTC sync connected: {simulator}").format(
            simulator=status.removeprefix("UTC sync connected: "),
        )
    if status.startswith(("UTC sync awaiting simulator:", "awaiting simulator")):
        return gettext("Waiting for the simulator for UTC sync")
    if status.startswith("UTC sync unsupported"):
        return gettext("UTC sync is unavailable for this simulator")
    if status.startswith(("UTC sync suspended:", "UTC readback deferred:")):
        return gettext("UTC sync paused by the simulator state")
    if status.startswith("UTC correction verified;"):
        return gettext("UTC time synchronized")
    if status.startswith("UTC correction unverified "):
        return gettext("UTC correction could not be verified. Retrying…")
    captions = {
        "UTC sync stopped": gettext("UTC sync stopped"),
        "UTC sync draining": gettext("UTC sync is stopping"),
        "UTC sync starting": gettext("UTC sync is starting"),
        "UTC sync start retry pending": gettext(
            "UTC sync will retry after a startup failure"
        ),
        "awaiting fresh simulator UTC": gettext("Waiting for the simulator UTC time"),
        "UTC aligned; monitoring every 10 s": gettext("UTC time aligned"),
        "UTC connection cleanup failed": gettext("Could not close the UTC connection"),
    }
    return captions.get(status, status)

# Type: float; Units: seconds; Scope: UTC worker; Consumers: poll scheduling.
# Rationale: 10 seconds catches a new-flight mismatch without continuous writes.
UTC_CHECK_INTERVAL_SECONDS = 10.0
# Type: float; Units: seconds; Scope: UTC policy; Consumers: compare/readback.
# Rationale: 60 seconds accommodates setters that retain simulator seconds.
UTC_TOLERANCE_SECONDS = 60.0
# Type: float; Units: seconds; Scope: flight state; Consumers: write admission.
# Rationale: 5 seconds rejects temporary SimStart/SimStop pairs during loading.
UTC_SETTLE_SECONDS = 5.0
# Type: float; Units: seconds; Scope: native requests; Consumers: bounded pump.
# Rationale: 2 seconds bounds handshake/data waits without blocking Tk/uploads.
UTC_RESPONSE_SECONDS = 2.0
# Type: float; Units: seconds; Scope: native worker; Consumers: dispatch waits.
# Rationale: 0.05 seconds keeps cancellation prompt without busy polling.
UTC_DISPATCH_SECONDS = 0.05
# Type: float; Units: seconds; Scope: correction; Consumers: fresh readback.
# Rationale: 0.5 seconds lets the simulator apply the queued time events.
UTC_READBACK_SECONDS = 0.5
# Type: float; Units: seconds; Scope: correction; Consumers: retry scheduling.
# Rationale: 30 seconds prevents fighting a build that ignores time setters.
UTC_RETRY_SECONDS = 30.0
# Type: int; Units: attempts; Scope: connected session; Consumers: capability.
# Rationale: 3 failed corrections suspend writes until the next connection.
UTC_MAX_ATTEMPTS = 3
# Type: float; Units: seconds; Scope: shutdown; Consumers: manager join.
# Rationale: 3 seconds exceeds cancellable request waits but bounds shutdown.
UTC_SHUTDOWN_SECONDS = 3.0
# Type: int; Units: sends; Scope: connection; Consumers: exception correlation.
# Rationale: 128 recent operations bound memory while retaining pending sends.
UTC_SEND_HISTORY = 128
# Type: int; Units: packets; Scope: dispatch; Consumers: pending-state drain.
# Rationale: 64 queued packets bound each drain; saturation refuses stale writes.
UTC_DRAIN_PACKETS = 64
# Type: int; Units: characters; Scope: activity; Consumers: failure reporting.
# Rationale: 240 characters retain useful errors without unbounded native text.
UTC_DIAGNOSTIC_CHARACTERS = 240

UTC_EPOCH = datetime(1, 1, 1, tzinfo=timezone.utc)
# SDK wire enum/flag values and per-handle IDs, not adjustable timing policies.
UTC_DEFINITION_ID = 20
UTC_SIM_EVENT = 21
UTC_START_EVENT = 22
UTC_STOP_EVENT = 23
UTC_FLIGHT_EVENT = 24
UTC_PAUSE_EVENT = 25
UTC_FLIGHT_REQUEST = 26
UTC_FIRST_REQUEST = 100
UTC_FIRST_SET_EVENT = 200
RECV_EVENT = 4
RECV_EVENT_FILENAME = 6
RECV_SYSTEM_STATE = 15
EVENT_PRIORITY_HIGHEST = 1
EVENT_FLAG_GROUPID_IS_PRIORITY = 16
# SDK camera states 2..10 and 19 are flight views. Waiting, maps, hangars,
# menu/in-game cinematics and replay are deliberately excluded, on both SDKs.
UTC_FLIGHT_CAMERAS = frozenset((*range(2, 11), 19))
UTC_SET_EVENTS = (
    b"ZULU_YEAR_SET",
    b"ZULU_DAY_SET",
    b"ZULU_HOURS_SET",
    b"ZULU_MINUTES_SET",
)


class _TimeData(ctypes.Structure):
    """Packed SDK data header followed by three untagged FLOAT64 values."""

    _pack_ = 1
    _fields_ = _SimConnectRecv._fields_ + [
        (name, ctypes.c_uint32) for name in (
            "dwRequestID", "dwObjectID", "dwDefineID", "dwFlags",
            "dwentrynumber", "dwoutof", "dwDefineCount",
        )
    ] + [(name, ctypes.c_double) for name in ("absolute", "rate", "camera")]


class _SystemEvent(ctypes.Structure):
    """SDK event identity and value, including Pause_EX1's pause bitmask."""

    _pack_ = 1
    _fields_ = _SimConnectRecv._fields_ + [
        (name, ctypes.c_uint32) for name in ("uGroupID", "uEventID", "dwData")
    ]


class _FilenameEvent(ctypes.Structure):
    """Full FlightLoaded event; the SDK filename is an inline MAX_PATH buffer."""

    _pack_ = 1
    _fields_ = _SystemEvent._fields_ + [
        ("szFileName", ctypes.c_char * 260),
        ("dwFlags", ctypes.c_uint32),
    ]


class _SystemState(ctypes.Structure):
    """Initial FlightLoaded state for attaching to an already running flight."""

    _pack_ = 1
    _fields_ = _SimConnectRecv._fields_ + [
        ("dwRequestID", ctypes.c_uint32),
        ("dwInteger", ctypes.c_uint32),
        ("fFloat", ctypes.c_float),
        ("szString", ctypes.c_char * 260),
    ]


@dataclass(frozen=True)
class UtcSample:
    """One fresh absolute UTC/rate/camera response in a flight-state revision."""

    utc: datetime
    rate: float
    camera: int
    revision: int


def absolute_time_utc(seconds: float) -> datetime:
    """Decode SimConnect's year-1 epoch without using the Unix/local epoch.

    Args:
        seconds (float): Finite seconds since 0001-01-01 00:00:00 UTC.

    Returns:
        datetime: Aware simulator UTC date and time.

    Raises:
        ValueError: Timestamp is nonfinite or outside Python's date range.
    """
    if not math.isfinite(seconds) or seconds < 0:
        raise ValueError("Invalid simulator absolute UTC timestamp.")
    try:
        return UTC_EPOCH + timedelta(seconds=seconds)
    except OverflowError as exc:
        raise ValueError("Simulator UTC timestamp is out of range.") from exc


def utc_event_values(utc: datetime) -> tuple[int, int, int, int]:
    """Build year, ordinal day, hour and minute for the common Zulu events.

    ZULU_DAY_SET takes the one-based ordinal day, unlike the zero-based
    ZULU DAY OF YEAR SimVar. Fresh absolute-time readback verifies the result;
    accepted native return codes alone never establish runtime support.

    Args:
        utc (datetime): Aware target date/time, converted to UTC.

    Returns:
        tuple[int, int, int, int]: Year, day 1..366, hour 0..23, minute 0..59.

    Raises:
        ValueError: The input has no timezone.
    """
    if utc.utcoffset() is None:
        raise ValueError("UTC synchronization requires an aware host clock.")
    target = utc.astimezone(timezone.utc)
    return target.year, target.timetuple().tm_yday, target.hour, target.minute


class SimConnectTimeClient(SimConnectLocationClient):
    """Reuse DLL discovery, native signatures, OPEN and exception transport.

    This separate instance owns its handle on the UTC worker thread only. It
    never invokes coordinate acquisition or shares the per-photo connection.
    Both identified generations use the same documented time events.
    """

    def __init__(
        self,
        dll_path: str,
        cancelled: threading.Event,
        allowed: Callable[[], bool],
        write_lock: LockType,
        monotonic: Callable[[], float] = time.monotonic,
    ) -> None:
        """Initialize an independent, cancellable native clock connection.

        Args:
            dll_path (str): Existing optional DLL override; empty discovers it.
            cancelled (threading.Event): Stop signal shared with the UTC
                worker.
            allowed (Callable[[], bool]): Whether this watcher still admits
                work.
            write_lock (LockType): Serialize cancellation and native writes.
            monotonic (Callable[[], float]): Clock for state/request deadlines.

        Returns:
            None: Initializes state without loading a DLL or connecting.
        """
        super().__init__(dll_path, timeout_seconds=UTC_RESPONSE_SECONDS)
        self.cancelled = cancelled
        self.allowed = allowed
        self.write_lock = write_lock
        self.monotonic = monotonic
        self.dll = None
        self.callback = None
        self.running: Optional[bool] = None
        self.paused: Optional[bool] = None
        self.flight_loaded = False
        self.revision = 0
        self.changed_at = monotonic()
        self.request_id = UTC_FIRST_REQUEST
        self.request_revision = 0
        self.sample: Optional[UtcSample] = None
        self.received = 0
        self.setter_error = ""
        self.capability_error = False
        self.connection_lost = False
        self.phase = "utc"

    def _call(self, name: str, *arguments: int | float | bytes) -> None:
        """Submit one native operation and retain bounded send correlation.

        Args:
            name (str): SimConnect export suffix.
            arguments (int|float|bytes): Ordered SDK IDs, values or ASCII
                names.

        Returns:
            None: Records successful sends for asynchronous exceptions.

        Raises:
            OSError: The native operation reports a failed HRESULT.
        """
        result = getattr(self.dll, "SimConnect_" + name)(
            self.handle, *arguments
        )
        if simconnect_hresult_failed(result):
            self.capability_error = name not in (
                "RequestDataOnSimObject", "TransmitClientEvent"
            )
            raise OSError(f"{name} failed: HRESULT {int(result)}")
        self._sent(self.dll, name)
        while len(self.send_ids) > UTC_SEND_HISTORY:
            del self.send_ids[next(iter(self.send_ids))]

    def open(self) -> None:
        """Connect, identify the simulator and subscribe to guarded state.

        Returns:
            None: Establishes a connection; never changes simulator state.

        Raises:
            OSError: DLL, handshake or required native capability is missing.
        """
        if os.name != "nt":
            raise OSError("UTC synchronization requires Windows.")
        path, _tried = self.resolve_dll_path()
        if path is None:
            raise OSError("SimConnect.dll unavailable; awaiting simulator.")
        self.dll = ctypes.WinDLL(str(path))
        callback_type = getattr(ctypes, "WINFUNCTYPE", ctypes.CFUNCTYPE)(
            None, ctypes.POINTER(_SimConnectRecv), ctypes.c_uint32,
            ctypes.c_void_p,
        )
        self.configure_functions(self.dll, callback_type)
        signatures = {
            "SubscribeToSystemEvent": [ctypes.c_uint32, ctypes.c_char_p],
            "RequestSystemState": [ctypes.c_uint32, ctypes.c_char_p],
            "MapClientEventToSimEvent": [ctypes.c_uint32, ctypes.c_char_p],
            "TransmitClientEvent": [ctypes.c_uint32] * 5,
        }
        for name, parameters in signatures.items():
            function = getattr(self.dll, "SimConnect_" + name)
            function.argtypes = [ctypes.c_void_p] + parameters
            function.restype = ctypes.c_long
        self.callback = callback_type(self._dispatch_safe)
        result = self.dll.SimConnect_Open(
            ctypes.byref(self.handle), b"PHP Gallery UTC watchdog",
            None, 0, None, 0,
        )
        if simconnect_hresult_failed(result) or not self.handle.value:
            raise OSError("SimConnect disconnected; awaiting simulator.")
        self.pump(UTC_RESPONSE_SECONDS, lambda: self.open_received)
        if not self.open_received:
            raise OSError("Simulator identity handshake unavailable.")
        for event_id, name in (
            (UTC_SIM_EVENT, b"Sim"),
            (UTC_START_EVENT, b"SimStart"),
            (UTC_STOP_EVENT, b"SimStop"),
            (UTC_FLIGHT_EVENT, b"FlightLoaded"),
            (UTC_PAUSE_EVENT, b"Pause_EX1"),
        ):
            self._call("SubscribeToSystemEvent", event_id, name)
        self._call("RequestSystemState", UTC_FLIGHT_REQUEST, b"FlightLoaded")
        for variable, units in (
            (b"ABSOLUTE TIME", b"seconds"),
            (b"SIMULATION RATE", b"number"),
            (b"CAMERA STATE", b"enum"),
        ):
            # FLOAT64=4, epsilon=0 and UNUSED datum ID are SDK wire literals.
            self._call(
                "AddToDataDefinition", UTC_DEFINITION_ID, variable, units,
                4, 0.0, 0xFFFFFFFF,
            )
        for index, name in enumerate(UTC_SET_EVENTS):
            self._call(
                "MapClientEventToSimEvent", UTC_FIRST_SET_EVENT + index, name
            )

    def pump(
        self, seconds: float, complete: Optional[Callable[[], bool]] = None
    ) -> None:
        """Dispatch on the owning thread with bounded, interruptible waits.

        Args:
            seconds (float): Maximum monotonic response budget in seconds.
            complete (Optional[Callable[[], bool]]): Optional completion
                predicate.

        Returns:
            None: Stops on completion, cancellation or deadline.

        Raises:
            OSError: Dispatch, packet validation or server failure occurs.
        """
        deadline = self.monotonic() + seconds
        while not self.cancelled.is_set() and self.allowed():
            # Drain queued transitions before admitting any write. A single
            # CallDispatch may deliver only one of several waiting events.
            for _index in range(UTC_DRAIN_PACKETS):
                previous = self.received
                result = self.dll.SimConnect_CallDispatch(
                    self.handle, self.callback, None
                )
                if simconnect_hresult_failed(result):
                    self.connection_lost = True
                    raise OSError("SimConnect dispatch failed.")
                if self.error_message:
                    raise OSError(self.error_message)
                if self.received == previous:
                    break
            else:
                raise OSError("UTC state queue did not settle.")
            if (complete is not None and complete()) or seconds == 0:
                return
            remaining = deadline - self.monotonic()
            if remaining <= 0:
                return
            self.cancelled.wait(min(UTC_DISPATCH_SECONDS, remaining))

    def dispatch(
        self,
        data: ctypes.POINTER(_SimConnectRecv),
        size: int,
        _context: ctypes.c_void_p,
    ) -> None:
        """Validate native payloads and reject stale request/state revisions.

        Args:
            data (ctypes.POINTER(_SimConnectRecv)): Native common-header
                pointer.
            size (int): Available callback bytes, independently size-checked.
            _context (ctypes.c_void_p): Unused native callback context.

        Returns:
            None: Updates only this connection's state or pending sample.
        """
        if not data or size < ctypes.sizeof(_SimConnectRecv):
            self.error_message = "Truncated UTC receive header."
            return
        header = data.contents
        self.received += 1
        if not ctypes.sizeof(_SimConnectRecv) <= header.dwSize <= size:
            self.error_message = "Invalid UTC receive size."
            return
        if header.dwID in (
            SIMCONNECT_RECV_ID_OPEN, SIMCONNECT_RECV_ID_QUIT,
            SIMCONNECT_RECV_ID_EXCEPTION,
        ):
            # The existing transport owns identity, safe OPEN/EXCEPTION sizes,
            # send-ID attribution and disconnection; no camera API is invoked.
            super().dispatch(data, size, _context)
            if header.dwID == SIMCONNECT_RECV_ID_QUIT:
                self.connection_lost = True
            if (
                header.dwID == SIMCONNECT_RECV_ID_EXCEPTION
                and header.dwSize >= ctypes.sizeof(_SimConnectRecvException)
            ):
                packet = ctypes.cast(
                    data, ctypes.POINTER(_SimConnectRecvException)
                ).contents
                if self.send_ids.get(packet.dwSendID) == "TransmitClientEvent":
                    self.setter_error = self.error_message
                    self.error_message = ""
                else:
                    self.capability_error = self.send_ids.get(
                        packet.dwSendID
                    ) in (
                        "SubscribeToSystemEvent", "RequestSystemState",
                        "AddToDataDefinition", "MapClientEventToSimEvent",
                    )
            return
        packet_type = {
            RECV_EVENT: _SystemEvent,
            RECV_EVENT_FILENAME: _FilenameEvent,
            RECV_SYSTEM_STATE: _SystemState,
            SIMCONNECT_RECV_ID_SIMOBJECT_DATA: _TimeData,
        }.get(int(header.dwID))
        if packet_type is None:
            return
        if header.dwSize < ctypes.sizeof(packet_type):
            self.error_message = "Truncated UTC response payload."
            return
        packet = ctypes.cast(data, ctypes.POINTER(packet_type)).contents
        changed = False
        if header.dwID == RECV_EVENT:
            if packet.uEventID in (UTC_SIM_EVENT, UTC_START_EVENT, UTC_STOP_EVENT):
                running = (
                    bool(packet.dwData) if packet.uEventID == UTC_SIM_EVENT
                    else packet.uEventID == UTC_START_EVENT
                )
                changed = (
                    running != self.running or packet.uEventID != UTC_SIM_EVENT
                )
                self.running = running
            elif packet.uEventID == UTC_PAUSE_EVENT:
                changed = bool(packet.dwData) != self.paused
                self.paused = bool(packet.dwData)
        elif header.dwID == RECV_EVENT_FILENAME:
            if packet.uEventID == UTC_FLIGHT_EVENT:
                self.flight_loaded = bool(packet.szFileName)
                changed = True
        elif header.dwID == RECV_SYSTEM_STATE:
            if packet.dwRequestID == UTC_FLIGHT_REQUEST:
                self.flight_loaded = bool(packet.szString)
                changed = True
        elif header.dwID == SIMCONNECT_RECV_ID_SIMOBJECT_DATA:
            if (
                packet.dwRequestID != self.request_id
                or packet.dwDefineID != UTC_DEFINITION_ID
                or self.request_revision != self.revision
            ):
                return
            if (
                packet.dwFlags != 0 or packet.dwDefineCount != 3
                or packet.dwentrynumber != 1 or packet.dwoutof != 1
            ):
                self.error_message = "Invalid UTC data response shape."
                return
            if (
                not math.isfinite(packet.rate)
                or not math.isfinite(packet.camera)
                or not packet.camera.is_integer()
            ):
                self.error_message = "Invalid UTC flight-state values."
                return
            self.sample = UtcSample(
                absolute_time_utc(packet.absolute), packet.rate,
                int(packet.camera), self.revision,
            )
        if changed:
            self.revision += 1
            self.changed_at = self.monotonic()
            self.sample = None

    def read(self) -> Optional[UtcSample]:
        """Request a new one-shot clock sample, never a cached prior response.

        Returns:
            Optional[UtcSample]: Fresh sample, or None on transition/timeout.

        Raises:
            OSError: A native/protocol failure invalidates the connection.
        """
        self.sample = None
        self.request_id += 1
        self.request_revision = self.revision
        self._call(
            "RequestDataOnSimObject", self.request_id, UTC_DEFINITION_ID,
            0, 1, 0, 0, 0, 0,
        )
        self.pump(UTC_RESPONSE_SECONDS, lambda: self.sample is not None)
        return self.sample

    def suspension(self, sample: UtcSample) -> str:
        """Explain why a sample cannot authorize a simulator write.

        Args:
            sample (UtcSample): Fresh clock/rate/camera and captured revision.

        Returns:
            str: Empty when safe, otherwise a concise nonfatal reason.
        """
        if self.cancelled.is_set() or not self.allowed():
            return "stopped"
        return self._local_suspension(sample)

    def correct(self, sample: UtcSample, target: datetime) -> bool:
        """Send the full UTC date/time only while the sampled flight stays safe.

        Args:
            sample (UtcSample): Pre-write state whose revision must stay
                current.
            target (datetime): Aware host UTC date/time for Zulu event values.

        Returns:
            bool: True if all events were sent; False if admission changed.

        Raises:
            OSError: A send/dispatch or correlated exception fails.
        """
        for index, value in enumerate(utc_event_values(target)):
            self.pump(0)
            if self.setter_error:
                raise OSError(self.setter_error)
            if self.cancelled.is_set() or not self.allowed():
                return False
            with self.write_lock:
                if self.cancelled.is_set() or self._local_suspension(sample):
                    return False
            self._call(
                "TransmitClientEvent", 0, UTC_FIRST_SET_EVENT + index,
                value, EVENT_PRIORITY_HIGHEST,
                EVENT_FLAG_GROUPID_IS_PRIORITY,
            )
        return True

    def _local_suspension(self, sample: UtcSample) -> str:
        """Check only this connection's already-dispatched flight facts.

        Args:
            sample (UtcSample): Sample revision to compare with local state.

        Returns:
            str: A reason to refuse the write, or an empty string.
        """
        if self.running is not True or not self.flight_loaded:
            return "awaiting loaded flight"
        if self.paused is not False:
            return "paused or pause state unavailable"
        if sample.camera not in UTC_FLIGHT_CAMERAS:
            return "menu, loading or non-flight view"
        if sample.rate != 1.0:
            return f"simulation rate is {sample.rate:g}x"
        if (
            sample.revision != self.revision
            or self.monotonic() - self.changed_at < UTC_SETTLE_SECONDS
        ):
            return "flight state settling"
        return ""

    def close(self) -> None:
        """Release this worker's handle even after cancellation or soft failure.

        Returns:
            None: Closes only this instance's native connection.
        """
        try:
            if self.dll is not None and self.handle.value:
                self.dll.SimConnect_Close(self.handle)
        finally:
            self.handle = ctypes.c_void_p()


class UtcSyncWorker(threading.Thread):
    """Cancellable UTC policy loop; native calls stay on this thread only."""

    def __init__(
        self,
        dll_path: str,
        allowed: Callable[[], bool],
        emit: Callable[[str, str], None],
        utc_now: Callable[[], datetime] = lambda: datetime.now(timezone.utc),
        monotonic: Callable[[], float] = time.monotonic,
        entry_admitted: Optional[Callable[[], bool]] = None,
    ) -> None:
        """Capture watcher admission and injectable UTC/monotonic clocks.

        Args:
            dll_path (str): Saved/active watcher DLL discovery override.
            allowed (Callable[[], bool]): Active, non-stopping watcher
                predicate.
            emit (Callable[[str, str], None]): Level/message activity queue
                sink.
            utc_now (Callable[[], datetime]): Aware Windows system UTC clock.
            monotonic (Callable[[], float]): Scheduling and backoff clock.
            entry_admitted (Optional[Callable[[], bool]]): Lifecycle fence
                checked before any process or native work begins.

        Returns:
            None: Initializes an unstarted daemon and cancellation barrier.
        """
        super().__init__(daemon=True, name="SimConnect UTC sync")
        self.cancelled = threading.Event()
        self.write_lock = threading.Lock()
        self.dll_path = dll_path
        self.allowed = allowed
        self.emit = emit
        self.utc_now = utc_now
        self.monotonic = monotonic
        self.entry_admitted = entry_admitted
        self.status = "awaiting simulator"
        self.simulator = "not connected"
        self.failures = 0
        self.retry_at = 0.0
        self.unsupported = False

    def stop(self) -> None:
        """Revoke write admission before returning, including draining workers.

        Returns:
            None: Signals cancellation without joining or calling native APIs.
        """
        with self.write_lock:
            self.cancelled.set()

    def report(self, message: str, level: str = "info") -> None:
        """Publish state changes only, suppressing cancelled worker callbacks.

        Args:
            message (str): Concise status without credentials or local paths.
            level (str): Existing activity level, normally info or warning.

        Returns:
            None: Emits at most once for an unchanged state.
        """
        if message != self.status and not self.cancelled.is_set():
            self.status = message
            self.emit(level, "[simconnect][time] " + message)

    def check(self, client: SimConnectTimeClient) -> None:
        """Compare UTC and verify corrections with a separately requested sample.

        Args:
            client (SimConnectTimeClient): Connected provider owned by this
                thread.

        Returns:
            None: Applies at most one bounded correction attempt per check.

        Raises:
            OSError: Connection or clock-read failure requires reconnecting.
        """
        if self.unsupported:
            return
        if client.setter_error:
            self.correction_failed(client.setter_error)
            client.setter_error = ""
            return
        sample = client.read()
        if sample is None:
            self.report("awaiting fresh simulator UTC")
            return
        reason = client.suspension(sample)
        if reason:
            self.report("UTC sync suspended: " + reason)
            return
        target = self.utc_now()
        utc_event_values(target)
        delta = (sample.utc - target).total_seconds()
        if abs(delta) <= UTC_TOLERANCE_SECONDS:
            self.failures = 0
            self.report("UTC aligned; monitoring every 10 s")
            return
        if self.monotonic() < self.retry_at:
            return
        try:
            if not client.correct(sample, target):
                self.report("UTC sync suspended: flight state changed")
                return
            client.pump(UTC_READBACK_SECONDS)
            readback = client.read()
            if client.setter_error:
                raise OSError(client.setter_error)
            if (
                (readback is not None and client.suspension(readback))
                or (readback is None and client.revision != sample.revision)
            ):
                self.report("UTC readback deferred: flight state changed")
                return
            verified = (
                (readback.utc - self.utc_now()).total_seconds()
                if readback is not None else math.inf
            )
            if abs(verified) <= UTC_TOLERANCE_SECONDS:
                self.failures = 0
                self.report(
                    f"UTC correction verified; delta={verified:+.0f} s "
                    f"(was {delta:+.0f} s); "
                    f"target={target.isoformat(timespec='minutes')}"
                )
                return
            failure = "time setters did not reach UTC tolerance"
        except OSError as exc:
            # An exception from a time setter is a capability failure for this
            # connection. A QUIT/dispatch failure still reconnects below.
            if client.error_message:
                raise
            failure = str(exc)
            client.setter_error = ""
        self.correction_failed(failure)

    def correction_failed(self, failure: str) -> None:
        """Bound retries for an ignored/rejected setter on this connection.

        Args:
            failure (str): Native exception or readback failure reason.

        Returns:
            None: Schedules backoff or suspends this connection's capability.
        """
        self.failures += 1
        self.retry_at = self.monotonic() + UTC_RETRY_SECONDS
        self.unsupported = self.failures >= UTC_MAX_ATTEMPTS
        if self.unsupported:
            self.report(
                "UTC sync unsupported for this connection: " + failure,
                "warning",
            )
        else:
            self.report(
                f"UTC correction unverified ({self.failures}/"
                f"{UTC_MAX_ATTEMPTS}); retry in 30 s: {failure}", "warning",
            )

    def run(self) -> None:
        """Connect only with MSFS 2020/2024 running, independently of uploads.

        Returns:
            None: Exits after cancellation/watcher stop and closes its handle.
        """
        if self.entry_admitted is not None and not self.entry_admitted():
            return
        while not self.cancelled.is_set() and self.allowed():
            if not msfs_running():
                self.cancelled.wait(UTC_CHECK_INTERVAL_SECONDS)
                continue
            client = SimConnectTimeClient(
                self.dll_path, self.cancelled, self.allowed, self.write_lock,
                self.monotonic,
            )
            ready = False
            try:
                client.open()
                ready = True
                self.simulator = (
                    f"{client.simulator_info.display_name} "
                    f"({client.simulator_info.app_version})"
                )
                self.failures = 0
                self.retry_at = 0.0
                self.unsupported = client.simulator_info.generation not in (
                    2020, 2024
                )
                self.report(
                    "UTC sync unsupported: unidentified simulator" if
                    self.unsupported else "UTC sync connected: " + self.simulator
                )
                next_check = self.monotonic()
                while not self.cancelled.is_set() and self.allowed():
                    client.pump(UTC_DISPATCH_SECONDS)
                    if self.monotonic() >= next_check:
                        next_check = self.monotonic() + UTC_CHECK_INTERVAL_SECONDS
                        self.check(client)
            except (OSError, ValueError, AttributeError) as exc:
                # Do not expose DLL/local paths through routine activity status.
                reason = redact_text(str(exc), redact_paths=True)
                reason = reason[:UTC_DIAGNOSTIC_CHARACTERS]
                if (
                    client.open_received and not client.connection_lost
                    and (client.capability_error or not ready)
                    and not self.cancelled.is_set()
                ):
                    self.report(
                        "UTC sync unsupported for this connection: " + reason,
                        "warning",
                    )
                    # A setup/capability rejection is scoped to this handle.
                    # Stay subscribed for QUIT, then probe a new connection.
                    client.error_message = ""
                    while not self.cancelled.is_set() and self.allowed():
                        try:
                            client.pump(UTC_DISPATCH_SECONDS)
                        except OSError:
                            if client.connection_lost:
                                break
                            client.error_message = ""
                            self.cancelled.wait(UTC_DISPATCH_SECONDS)
                else:
                    self.report("UTC sync awaiting simulator: " + reason)
            finally:
                try:
                    client.close()
                except OSError:
                    self.report("UTC connection cleanup failed", "warning")
            self.cancelled.wait(UTC_CHECK_INTERVAL_SECONDS)


@dataclass(frozen=True)
class _UtcDemand:
    """Latest requested capture identity, DLL path and eligibility predicate."""

    dll_path: str
    allowed: Callable[[], bool]
    owner: threading.Thread
    epoch: int


@dataclass
class _UtcOwnerRecord:
    """One physical owner or a reservation that can still admit its target."""

    epoch: int
    worker: Optional[UtcSyncWorker] = None
    state: str = "reserved"
    admitted: bool = False
    start_call_done: bool = False


class UtcSyncManager:
    """Serialize latest UTC demand and one physical native owner."""

    def __init__(self, emit: Callable[[str, str], None]) -> None:
        """Attach the existing thread-safe activity receiver.

        Args:
            emit (Callable[[str, str], None]): Level/message activity queue
                sink.

        Returns:
            None: Initializes an idle manager with no native work.
        """
        self.emit = emit
        self.lock = threading.RLock()
        self.lifecycle = threading.Condition(self.lock)
        self.epoch = 0
        self.demand_generation = 0
        self.demand: Optional[_UtcDemand] = None
        self.owner_record: Optional[_UtcOwnerRecord] = None
        self.retry_at = 0.0
        self.retry_pending = False

    def start(
        self, dll_path: str, allowed: Callable[[], bool], *,
        owner: threading.Thread,
    ) -> None:
        """Request the exact capture's UTC connection and reconcile it.

        Args:
            dll_path (str): Active watcher's saved DLL override.
            allowed (Callable[[], bool]): Active watcher admission predicate.
            owner (threading.Thread): Exact Watcher thread that owns demand.

        Returns:
            None: Publishes only the latest non-stale eligible demand.
        """
        with self.lock:
            self.epoch += 1
            self.demand_generation += 1
            intent = self.epoch
        try:
            eligible = allowed()
        except Exception:
            eligible = False
        with self.lifecycle:
            if self.epoch != intent or not eligible:
                return
            existing = self.demand
            if (existing is None or existing.owner is not owner
                    or existing.dll_path != dll_path):
                self.demand = _UtcDemand(dll_path, allowed, owner, intent)
                self.retry_at = 0.0
                self.retry_pending = False
                self._revoke_owner_locked()
        self.reconcile()

    def reconcile(self) -> None:
        """Retire ended owners and admit one still-valid latest demand.

        Returns:
            None: Performs at most one bounded startup attempt.
        """
        with self.lock:
            record = self.owner_record
            demand = self.demand
            if (record is not None and record.start_call_done
                    and record.worker is not None and not record.worker.is_alive()):
                self.owner_record = None
                if demand is not None and demand.epoch == record.epoch:
                    self.retry_pending = True
                    self.retry_at = time.monotonic() + UTC_RETRY_SECONDS
        if demand is None:
            return
        try:
            eligible = demand.allowed()
        except Exception:
            eligible = False
        with self.lifecycle:
            if self.demand is not demand:
                return
            if not eligible:
                self.demand = None
                self.retry_at = 0.0
                self.retry_pending = False
                self._revoke_owner_locked()
                return
            if self.owner_record is not None or time.monotonic() < self.retry_at:
                return
            record = _UtcOwnerRecord(demand.epoch)
            self.owner_record = record
            self.lifecycle.notify_all()
        try:
            worker = UtcSyncWorker(
                demand.dll_path, demand.allowed,
                lambda level, message: self._deliver(record, level, message),
                entry_admitted=lambda: self._enter(record),
            )
            with self.lock:
                if self.owner_record is not record or self.demand is not demand:
                    worker.stop()
                    return
                record.worker = worker
                record.state = "starting"
                self.lifecycle.notify_all()
            try:
                worker.start()
                with self.lock:
                    if self.owner_record is record:
                        record.start_call_done = True
                        if (
                            self.demand is not None
                            and self.demand.epoch == record.epoch
                            and not worker.cancelled.is_set()
                        ):
                            record.state = (
                                "running" if record.admitted else "starting"
                            )
                        else:
                            record.state = "draining"
                        self.retry_pending = False
                        self.lifecycle.notify_all()
            except Exception:
                with self.lock:
                    if self.owner_record is record:
                        record.start_call_done = True
                        if record.admitted:
                            if (
                                self.demand is not None
                                and self.demand.epoch == record.epoch
                                and not worker.cancelled.is_set()
                            ):
                                record.state = "running"
                            else:
                                record.state = "draining"
                        else:
                            worker.cancelled.set()
                            self.owner_record = None
                            if (
                                self.demand is not None
                                and self.demand.epoch == record.epoch
                            ):
                                self.retry_pending = True
                                self.retry_at = (
                                    time.monotonic() + UTC_RETRY_SECONDS
                                )
                        self.lifecycle.notify_all()
        except Exception:
            with self.lock:
                if self.owner_record is record:
                    self.owner_record = None
                    self.retry_pending = True
                    self.retry_at = time.monotonic() + UTC_RETRY_SECONDS
                    self.lifecycle.notify_all()
        finally:
            with self.lifecycle:
                self.lifecycle.notify_all()

    def _enter(self, record: _UtcOwnerRecord) -> bool:
        """Fence worker target entry against stop and superseding intent.

        Args:
            record (_UtcOwnerRecord): Exact reservation whose target is entering.

        Returns:
            bool: True only while this reservation still owns current demand.
        """
        with self.lock:
            if self.owner_record is not record or self.demand is None:
                return False
            if self.demand.epoch != record.epoch:
                return False
            if record.worker is None or record.worker.cancelled.is_set():
                return False
            record.admitted = True
            record.state = "running"
            return True

    def _deliver(
        self, record: _UtcOwnerRecord, level: str, message: str,
    ) -> None:
        """Drop result callbacks after their exact owner has been retired.

        Args:
            record (_UtcOwnerRecord): Exact reservation owning the result.
            level (str): Activity severity.
            message (str): Stable internal status message.

        Returns:
            None: Emits only while the result owner remains current.
        """
        with self.lock:
            deliver = (
                self.owner_record is record and self.demand is not None
                and self.demand.epoch == record.epoch
                and record.worker is not None
                and not record.worker.cancelled.is_set()
            )
        if deliver:
            self.emit(level, message)

    def stop(self) -> None:
        """Clear all demand and revoke native admission without joining.

        Returns:
            None: Retains an admitted physical owner until its real exit.
        """
        with self.lifecycle:
            self.epoch += 1
            self.demand = None
            self.retry_at = 0.0
            self.retry_pending = False
            self._revoke_owner_locked()

    def _revoke_owner_locked(self) -> None:
        """Revoke native admission while the manager condition is locked.

        Returns:
            None: Removes a bare reservation or marks a thread as draining.
        """
        record = self.owner_record
        if record is not None:
            if record.worker is None:
                self.owner_record = None
            else:
                record.state = "draining"
                # The worker's setter lock never calls back into the manager.
                record.worker.stop()
        self.lifecycle.notify_all()

    def is_alive(self) -> bool:
        """Include startup reservations and physical draining in lifetime.

        Returns:
            bool: True while the record can still admit or owns a thread.
        """
        with self.lock:
            record = self.owner_record
            if record is None:
                return False
            return not record.start_call_done or (
                record.worker is not None and record.worker.is_alive()
            )

    def ownership_snapshot(self) -> tuple[int, int, bool]:
        """Return exact UTC demand and physical-owner identities without joining.

        Returns:
            tuple[int, int, bool]: Current demand generation, exact reservation
                generation or zero, and whether that reservation can still own
                or enter a physical UTC thread.
        """
        with self.lock:
            record = self.owner_record
            worker = record.worker if record is not None else None
            alive = bool(
                record is not None and (
                    not record.start_call_done
                    or worker is not None and worker.is_alive()
                )
            )
            return (
                self.demand_generation,
                record.epoch if record is not None else 0,
                alive,
            )

    def join(self, timeout: float = UTC_SHUTDOWN_SECONDS) -> None:
        """Wait within one shared deadline, never joining an unstarted thread.

        Args:
            timeout (float): Total allowed shutdown wait in seconds.

        Returns:
            None: Returns when the owner drains or the deadline expires.
        """
        deadline = time.monotonic() + timeout
        with self.lifecycle:
            record = self.owner_record
            while record is not None and (
                not record.start_call_done
            ):
                remaining = deadline - time.monotonic()
                if remaining <= 0:
                    return
                self.lifecycle.wait(remaining)
                record = self.owner_record
            worker = None if record is None else record.worker
        if worker is not None and worker.ident is not None:
            worker.join(timeout=max(0.0, deadline - time.monotonic()))

    def status(self) -> str:
        """Expose only passive facts from the current owner record.

        Returns:
            str: Current status, starting, draining, retrying or stopped.
        """
        with self.lock:
            record = self.owner_record
            if record is not None:
                worker = record.worker
                worker_alive = worker is not None and worker.is_alive()
                if record.state == "draining" and (
                    worker_alive or not record.start_call_done
                ):
                    return "UTC sync draining"
                if not record.start_call_done or record.state == "reserved":
                    return "UTC sync starting"
                if worker is not None and worker_alive:
                    if not record.admitted:
                        return "UTC sync starting"
                    return worker.status
            if self.demand is not None:
                if self.retry_pending:
                    return "UTC sync start retry pending"
                return "awaiting simulator"
            return "UTC sync stopped"
