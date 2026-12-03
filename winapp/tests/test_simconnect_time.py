# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_simconnect_time.py
# Module Type: Regression Test
# Purpose: Verify guarded UTC synchronization without a simulator or uploads.
# Responsibilities:
#   - Exercise both native handshakes, date events, readback and cancellation.
#   - Cover saved opt-in, watcher admission and serialized owner draining.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Native-wire and lifecycle regressions; live simulator behavior stays unverified."""

import ctypes
from datetime import datetime, timedelta, timezone
import os
import threading
import sys
import tempfile
import tkinter as tk
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest import mock

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from uploader import simconnect_time as UTC
from uploader import simconnect_location as SIM
from uploader.watcher import utc_preference
from uploader.watcher.utc_preference import UtcPreference
from test_simconnect import FakeSimConnectDLL, NativeFunction, packet_header
from test_redesign import MAIN

# Purpose: Bound release barriers and joins around held native UTC calls.
# Type: float; Units: seconds; Scope: UTC native fixture; Consumers: barriers.
# Rationale: Five seconds bounds a broken fake-native barrier without using sleeps.
UTC_FIXTURE_BARRIER_SECONDS = 5.0
# Purpose: Exercise repeated operator demand while the native owner is held.
# Type: int. Units: toggle pairs. Scope: one complete UTC lifecycle fixture.
# Consumers: UTC manager tests using held ownership and admission doubles.
# Rationale: Issue #458 requires one hundred start/stop requests.
UTC_FIXTURE_TOGGLE_COUNT = 100


def create_utc_preference(
    testcase: unittest.TestCase, enabled: bool,
) -> UtcPreference:
    """Create an asynchronous preference owner for a lifecycle fixture.

    Args:
        testcase (unittest.TestCase): Fixture registering workspace cleanup.
        enabled (bool): Legacy opt-in used before a sidecar exists.
    Returns:
        UtcPreference: Runtime owner with an isolated preference workspace.
    """
    temporary = tempfile.TemporaryDirectory()
    testcase.addCleanup(temporary.cleanup)
    environment = mock.patch.dict(os.environ)
    environment.start()
    testcase.addCleanup(environment.stop)
    preference = UtcPreference(
        Path(temporary.name), enabled, lambda _level, _message: None,
    )
    writer_patch = mock.patch.object(preference, 'poll')
    writer_patch.start()
    testcase.addCleanup(writer_patch.stop)
    return preference


class UtcLifecycleAppMock(mock.Mock):
    """Provide Watcher class-dispatch helpers for UTC lifecycle fixtures."""

    def _saved_watcher_config(self) -> MAIN.WatcherConfig:
        """Delegate to the real saved-Watcher configuration reader.

        Returns:
            MAIN.WatcherConfig: Effective settings for the shared Watcher.
        """
        return MAIN.WatcherApp._saved_watcher_config(self)

    def watcher_reset_blocked(self) -> bool:
        """Use the production reset fence for UTC lifecycle decisions.

        Returns:
            bool: Whether a Watcher reset is still pending or invalid.
        """
        return MAIN.WatcherApp.watcher_reset_blocked(self)

class FakeClock:
    """Injectable monotonic clock; native waits advance without real sleeping."""

    def __init__(self) -> None:
        """Start at zero so exact settling/backoff boundaries are reproducible.

        Returns:
            None: Creates the fixture clock.
        """
        self.value = 0.0

    def now(self) -> float:
        """Read the current fixture monotonic timestamp.

        Returns:
            float: Seconds advanced by fixture waits.
        """
        return self.value

    def wait(self, seconds: float) -> bool:
        """Advance a requested wait without sleeping the test runner.

        Args:
            seconds (float): Requested bounded wait in seconds.

        Returns:
            bool: False; this clock does not trigger cancellation itself.
        """
        self.value += seconds
        return False


class FakeTimeDLL(FakeSimConnectDLL):
    """Reuse the existing native double, adding full UTC/state/event packets."""

    def __init__(self, generation: int = 2024, apply: bool = True) -> None:
        """Choose simulator identity and whether time events actually take effect.

        Args:
            generation (int): Supported OPEN identity, 2020 or 2024.
            apply (bool): False models accepted HRESULTs with ignored setters.

        Returns:
            None: Creates deterministic state and assignable native exports.
        """
        super().__init__(generation=generation, camera_exports=False)
        self.host = datetime(2026, 10, 16, 20, 40, tzinfo=timezone.utc)
        # A four-hour error crosses UTC midnight, matching the reported defect.
        self.utc = self.host + timedelta(hours=4)
        self.apply = apply
        self.rate = 1.0
        self.view = 2.0  # SDK cockpit enum; this is a structural test vector.
        self.sent_values: list[tuple[int, int]] = []
        self.parts = list(UTC.utc_event_values(self.utc))
        self.setter_exception = False
        self.mapping_exception = False
        self.foreign_reply = False
        self.truncated = False
        self.abs_override: float | None = None
        self.read_count = 0
        for name, function in {
            "SubscribeToSystemEvent": self.subscribe,
            "RequestSystemState": self.system_state,
            "MapClientEventToSimEvent": self.map_event,
            "TransmitClientEvent": self.transmit,
        }.items():
            setattr(self, "SimConnect_" + name, NativeFunction(function))

    def event(self, event_id: int, value: int) -> None:
        """Queue an actual packed Sim/Start/Stop/Pause_EX1 packet.

        Args:
            event_id (int): UTC client's subscribed event ID.
            value (int): Running bit or pause flags.

        Returns:
            None: Appends one complete native event response.
        """
        packet = packet_header(UTC._SystemEvent(), UTC.RECV_EVENT)
        packet.uEventID = event_id
        packet.dwData = value
        self.packets.append((packet, ctypes.sizeof(packet)))

    def subscribe(
        self, _handle: ctypes.c_void_p, event_id: int, name: bytes
    ) -> int:
        """Supply the SDK's immediate Sim and Pause_EX1 state notifications.

        Args:
            _handle (ctypes.c_void_p): Unused native connection handle.
            event_id (int): Client's requested event ID.
            name (bytes): ASCII system-event name.

        Returns:
            int: Successful HRESULT; initial state remains in the queue.
        """
        self.send("subscribe", (event_id, name))
        if name in (b"Sim", b"Pause_EX1"):
            self.event(event_id, int(name == b"Sim"))
        return 0

    def system_state(
        self, _handle: ctypes.c_void_p, request_id: int, name: bytes
    ) -> int:
        """Model joining a flight after its FlightLoaded notification has passed.

        Args:
            _handle (ctypes.c_void_p): Unused native connection handle.
            request_id (int): Correlated initial FlightLoaded request.
            name (bytes): Requested system-state name.

        Returns:
            int: Successful HRESULT with a full system-state response queued.
        """
        self.send("system_state", (request_id, name))
        packet = packet_header(UTC._SystemState(), UTC.RECV_SYSTEM_STATE)
        packet.dwRequestID = request_id
        packet.szString = b"synthetic-flight.FLT"
        self.packets.append((packet, ctypes.sizeof(packet)))
        return 0

    def map_event(
        self, _handle: ctypes.c_void_p, event_id: int, name: bytes
    ) -> int:
        """Record common event mapping and optionally reject it asynchronously.

        Args:
            _handle (ctypes.c_void_p): Unused native connection handle.
            event_id (int): Client's mapped setter ID.
            name (bytes): ASCII Zulu setter name.

        Returns:
            int: Successful HRESULT, including asynchronous rejection cases.
        """
        self.send("map", (event_id, name))
        if self.mapping_exception:
            packet = self.exception_packet(self.last_send, exception=3)
            self.packets.append((packet, ctypes.sizeof(packet)))
        return 0

    def transmit(self, *arguments: int | ctypes.c_void_p) -> int:
        """Apply date/time only after all four ordered Zulu events arrive.

        Args:
            arguments (int|ctypes.c_void_p): Handle, object, event, value,
                priority and flags in native call order.

        Returns:
            int: Successful HRESULT; exceptions/ignored writes remain possible.
        """
        self.send("transmit", arguments)
        event_id, value = int(arguments[2]), int(arguments[3])
        self.sent_values.append((event_id, value))
        if self.setter_exception:
            packet = self.exception_packet(self.last_send, exception=3)
            self.packets.append((packet, ctypes.sizeof(packet)))
            return 0
        index = event_id - UTC.UTC_FIRST_SET_EVENT
        self.parts[index] = value
        if index == len(UTC.UTC_SET_EVENTS) - 1 and self.apply:
            year, ordinal, hour, minute = self.parts
            self.utc = datetime(year, 1, 1, tzinfo=timezone.utc) + timedelta(
                days=ordinal - 1, hours=hour, minutes=minute
            )
        return 0

    def request_aircraft(self, *arguments: int | ctypes.c_void_p) -> int:
        """Return three clock/state FLOAT64s, preserving actual request identity.

        Args:
            arguments (int|ctypes.c_void_p): Native data request parameters.

        Returns:
            int: Successful HRESULT with an independent packed wire response.
        """
        self.send("time_read", arguments)
        self.read_count += 1
        packet = packet_header(UTC._TimeData(), SIM.SIMCONNECT_RECV_ID_SIMOBJECT_DATA)
        packet.dwRequestID = int(arguments[1]) + int(self.foreign_reply)
        packet.dwDefineID = int(arguments[2])
        # USER is a request selector; the returned actual object may be nonzero.
        packet.dwObjectID = 7
        packet.dwentrynumber = 1
        packet.dwoutof = 1
        packet.dwDefineCount = 3
        packet.absolute = (
            (self.utc - UTC.UTC_EPOCH).total_seconds()
            if self.abs_override is None else self.abs_override
        )
        packet.rate = self.rate
        packet.camera = self.view
        size = ctypes.sizeof(packet) - int(self.truncated)
        self.packets.append((packet, size))
        return 0


class UtcTransportTests(unittest.TestCase):
    """Guard UTC writes with real callback packets and both SDK identities."""

    def connected(
        self, dll: FakeTimeDLL
    ) -> tuple[UTC.SimConnectTimeClient, UTC.UtcSyncWorker, FakeClock]:
        """Create a settled real transport over a fake DLL, with cleanup registered.

        Scope Windows emulation to the transport so host path/profile lookup
        retains the actual platform during diagnostics.

        Args:
            dll (FakeTimeDLL): Native fixture providing OPEN, state and data.

        Returns:
            tuple[SimConnectTimeClient, UtcSyncWorker, FakeClock]: Connected
                client, policy worker and injected clock; no real native APIs
                run.
        """
        clock = FakeClock()
        worker = UTC.UtcSyncWorker(
            "", lambda: True, lambda _level, _message: None,
            utc_now=lambda: dll.host, monotonic=clock.now,
        )
        worker.cancelled.wait = clock.wait
        client = UTC.SimConnectTimeClient(
            "", worker.cancelled, worker.allowed, worker.write_lock, clock.now
        )
        path = WINAPP_DIR / "SimConnect.dll"
        with (
            mock.patch.object(UTC, "os", SimpleNamespace(name="nt")),
            mock.patch.object(client, "resolve_dll_path", return_value=(path, [])),
            mock.patch.object(ctypes, "WinDLL", return_value=dll, create=True),
        ):
            client.open()
        self.addCleanup(client.close)
        client.pump(0)
        clock.value += UTC.UTC_SETTLE_SECONDS
        return client, worker, clock

    def test_both_handshakes_correct_full_date_and_fresh_readback(self) -> None:
        """Correct the reported midnight mismatch for both simulator identities.

        Returns:
            None: Asserts event values, fresh reads and no repeated rewrites.
        """
        for generation in (2020, 2024):
            with self.subTest(generation=generation):
                dll = FakeTimeDLL(generation)
                client, worker, _clock = self.connected(dll)
                worker.check(client)
                self.assertEqual(client.simulator_info.generation, generation)
                self.assertEqual([2026, 289, 20, 40], [v for _, v in dll.sent_values])
                self.assertEqual(2, dll.read_count)
                self.assertIn("correction verified", worker.status)
                worker.check(client)
                self.assertEqual(4, len(dll.sent_values))
                self.assertFalse(any(
                    name.startswith("camera") for name, _ in dll.calls
                ))

    def test_stop_returns_while_native_transmit_is_held(self) -> None:
        """Run the actual Tk toggle and a heartbeat with native transmit held.

        Returns:
            None: The Tcl event loop advances before release. The admitted
                setter drains and no subsequent setter enters.
        """
        dll = FakeTimeDLL()
        client, worker, _clock = self.connected(dll)
        sample = client.read()
        assert sample is not None
        entered, release = threading.Event(), threading.Event()
        expired = threading.Event()
        original = dll.SimConnect_TransmitClientEvent

        def held_transmit(*arguments: int | ctypes.c_void_p) -> int:
            """Hold the first actually admitted native setter until released.

            Args:
                arguments (int | ctypes.c_void_p): Native handle and SDK inputs.
            Returns:
                int: Fake DLL HRESULT after releasing the native call.
            """
            entered.set()
            if not release.wait(UTC_FIXTURE_BARRIER_SECONDS):
                expired.set()
            return original(*arguments)

        dll.SimConnect_TransmitClientEvent = NativeFunction(held_transmit)
        result: list[bool] = []
        operation = threading.Thread(
            target=lambda: result.append(client.correct(sample, dll.host)),
        )
        root = tk.Tcl()
        app = UtcLifecycleAppMock()
        app.exiting = False
        app.updates.blocked.return_value = False
        app.config = MAIN.WatcherConfig(sync_utc_time=True)
        app.utc_preference = create_utc_preference(self, True)
        app.sync_utc_time_var.get.return_value = False
        app.utc_sync = worker
        heartbeat: list[bool] = []
        operation.start()
        try:
            self.assertTrue(entered.wait(UTC_FIXTURE_BARRIER_SECONDS))
            root.after_idle(lambda: MAIN.WatcherApp.toggle_utc_sync(app))
            root.after_idle(lambda: heartbeat.append(worker.cancelled.is_set()))
            root.update()
            self.assertEqual([True], heartbeat)
            self.assertFalse(expired.is_set())
            self.assertTrue(operation.is_alive())
        finally:
            release.set()
            operation.join(UTC_FIXTURE_BARRIER_SECONDS)
        self.assertFalse(operation.is_alive())
        self.assertEqual([UTC.UTC_FIRST_SET_EVENT], [
            event_id for event_id, _value in dll.sent_values
        ])
        self.assertEqual([False], result)

    def test_watcher_stop_retains_held_manager_owner_without_blocking_tk(self) -> None:
        """Stop Watcher through Tk while its exact UTC native call is held.

        Returns:
            None: Stop revokes demand without joining the physical UTC owner;
                the Tk event queue advances and the retained thread exits only
                after the native call is released.
        """
        dll = FakeTimeDLL()
        entered, release = threading.Event(), threading.Event()
        expired = threading.Event()
        dispatches: list[bool] = []
        original_transmit = dll.SimConnect_TransmitClientEvent

        def held_transmit(*arguments: int | ctypes.c_void_p) -> int:
            """Hold an admitted native setter until Watcher Stop is observed.

            Args:
                arguments (int | ctypes.c_void_p): Native handle and SDK inputs.
            Returns:
                int: Fake DLL HRESULT after the native owner is released.
            """
            dispatches.append(True)
            entered.set()
            if not release.wait(UTC_FIXTURE_BARRIER_SECONDS):
                expired.set()
            return original_transmit(*arguments)

        dll.SimConnect_TransmitClientEvent = NativeFunction(held_transmit)
        manager = UTC.UtcSyncManager(lambda _level, _message: None)
        capture_owner = threading.Thread(name='held UTC capture owner')
        active = threading.Event()
        active.set()
        app = UtcLifecycleAppMock()
        app.exiting = False
        app._watch_start_pending = False
        app._watcher_reset_running = False
        app._watcher_profile_invalid = False
        app._watcher_profile = None
        app._ordinary_restart_closing = False
        app.utc_sync = manager
        app._cancel_ordinary_restart_for_action = mock.Mock()
        app._resume_retry_available = True
        app._set_watcher_recording = mock.Mock()
        app._contextual_watch_target = None
        app.flights.begin = mock.Mock()
        root = tk.Tcl()
        heartbeat: list[str] = []
        path = WINAPP_DIR / 'SimConnect.dll'

        with (
            mock.patch.object(UTC, 'UTC_SETTLE_SECONDS', 0.0),
            mock.patch.object(UTC, 'UTC_CHECK_INTERVAL_SECONDS', 0.01),
            mock.patch.object(UTC, 'msfs_running', return_value=True),
            mock.patch.object(UTC, 'os', SimpleNamespace(name='nt')),
            mock.patch.object(
                UTC.SimConnectTimeClient, 'resolve_dll_path',
                return_value=(path, []),
            ),
            mock.patch.object(ctypes, 'WinDLL', return_value=dll, create=True),
        ):
            try:
                manager.start('', active.is_set, owner=capture_owner)
                self.assertTrue(entered.wait(UTC_FIXTURE_BARRIER_SECONDS))
                exact_record = manager.owner_record
                self.assertIsNotNone(exact_record)
                self.assertIsNotNone(exact_record.worker)

                root.after_idle(lambda: MAIN.WatcherApp.stop(app))
                root.after_idle(lambda: heartbeat.append('event-loop-turn'))
                root.update()

                self.assertEqual(['event-loop-turn'], heartbeat)
                self.assertEqual('UTC sync draining', manager.status())
                self.assertIs(manager.owner_record, exact_record)
                self.assertTrue(manager.is_alive())
                self.assertTrue(exact_record.worker.is_alive())
                self.assertTrue(exact_record.worker.cancelled.is_set())
                self.assertEqual([True], dispatches)
                self.assertFalse(expired.is_set())
                app.flights.begin.assert_called_once_with(False)

                release.set()
                manager.join(UTC_FIXTURE_BARRIER_SECONDS)
                self.assertFalse(exact_record.worker.is_alive())
                self.assertFalse(manager.is_alive())
                self.assertEqual([UTC.UTC_FIRST_SET_EVENT], [
                    event_id for event_id, _value in dll.sent_values
                ])
            finally:
                release.set()
                manager.stop()
                manager.join(UTC_FIXTURE_BARRIER_SECONDS)
        self.assertFalse(expired.is_set())

    def test_manager_retains_owner_through_held_native_open_and_close(self) -> None:
        """Coalesce repeated requests while actual native open and close are held.

        Returns:
            None: One owner remains through 100 toggles across both barriers.
                Its latest replacement opens only after physical release.
        """
        dll = FakeTimeDLL()
        open_entered, release_open = threading.Event(), threading.Event()
        close_entered, release_close = threading.Event(), threading.Event()
        resumed_open = threading.Event()
        original_open, original_close = dll.open, dll.close

        def held_open(handle: ctypes.c_void_p, *arguments: int) -> int:
            """Hold the real fake-DLL open after its handle is established.

            Args:
                handle (ctypes.c_void_p): Native output handle pointer.
                arguments (int): Remaining SDK open arguments.

            Returns:
                int: The original fake-DLL HRESULT after release.
            """
            result = original_open(handle, *arguments)
            if open_entered.is_set():
                resumed_open.set()
                return result
            open_entered.set()
            release_open.wait(UTC_FIXTURE_BARRIER_SECONDS)
            return result

        def held_close(handle: ctypes.c_void_p) -> int:
            """Hold cleanup after the fake DLL records native close entry.

            Args:
                handle (ctypes.c_void_p): Owned native connection handle.

            Returns:
                int: The original fake-DLL close result after release.
            """
            result = original_close(handle)
            close_entered.set()
            release_close.wait(UTC_FIXTURE_BARRIER_SECONDS)
            return result

        dll.SimConnect_Open = NativeFunction(held_open)
        dll.SimConnect_Close = NativeFunction(held_close)
        manager = UTC.UtcSyncManager(lambda _level, _message: None)
        first_capture = threading.Thread()
        latest_capture = threading.Thread()
        allowed = threading.Event()
        allowed.set()
        path = WINAPP_DIR / "SimConnect.dll"
        with (
            mock.patch.object(UTC, "msfs_running", return_value=True),
            mock.patch.object(UTC, "os", SimpleNamespace(name="nt")),
            mock.patch.object(
                UTC.SimConnectTimeClient, "resolve_dll_path",
                return_value=(path, []),
            ),
            mock.patch.object(ctypes, "WinDLL", return_value=dll, create=True),
        ):
            try:
                manager.start("", allowed.is_set, owner=first_capture)
                self.assertTrue(open_entered.wait(UTC_FIXTURE_BARRIER_SECONDS))
                original_owner = manager.owner_record
                self.assertIsNotNone(original_owner)
                self.assertIsNotNone(original_owner.worker)
                for entered, release in (
                    (open_entered, release_open), (close_entered, release_close),
                ):
                    self.assertTrue(entered.wait(UTC_FIXTURE_BARRIER_SECONDS))
                    # Half of the requested toggles run behind each native call.
                    for _index in range(UTC_FIXTURE_TOGGLE_COUNT // 2):
                        manager.stop()
                        manager.start("", allowed.is_set, owner=latest_capture)
                        self.assertIs(original_owner, manager.owner_record)
                        self.assertTrue(original_owner.worker.is_alive())
                    self.assertEqual("UTC sync draining", manager.status())
                    self.assertFalse(resumed_open.is_set())
                    release.set()

                manager.join(UTC_FIXTURE_BARRIER_SECONDS)
                self.assertFalse(original_owner.worker.is_alive())
                manager.reconcile()
                self.assertTrue(resumed_open.wait(UTC_FIXTURE_BARRIER_SECONDS))
                self.assertIsNot(original_owner, manager.owner_record)
                self.assertIs(latest_capture, manager.demand.owner)
                self.assertEqual(2, sum(name == 'open' for name, _ in dll.calls))
            finally:
                release_open.set()
                release_close.set()
                manager.stop()
                manager.join(UTC_FIXTURE_BARRIER_SECONDS)
            self.assertFalse(manager.is_alive())
            self.assertEqual(2, dll.close_count)

    def test_threshold_boundaries_in_both_directions(self) -> None:
        """Allow exactly 60 seconds and correct 61 seconds in either direction.

        Returns:
            None: Asserts strict absolute-delta behavior, without local time.
        """
        for delta in (-61, -60, 0, 60, 61):
            with self.subTest(delta=delta):
                dll = FakeTimeDLL()
                dll.utc = dll.host + timedelta(seconds=delta)
                client, worker, _clock = self.connected(dll)
                worker.check(client)
                self.assertEqual(abs(delta) > 60, bool(dll.sent_values))

    def test_calendar_epoch_and_ordinal_setters(self) -> None:
        """Cover year/month rollover, leap day, ordinal 366 and timezone conversion.

        Returns:
            None: Asserts exact calendar values independently of fake setters.
        """
        vectors = (
            (datetime(2024, 2, 29, tzinfo=timezone.utc), 60),
            (datetime(2024, 12, 31, tzinfo=timezone.utc), 366),
            (datetime(2025, 1, 1, tzinfo=timezone.utc), 1),
            (datetime(2026, 3, 1, tzinfo=timezone.utc), 60),
        )
        for target, ordinal in vectors:
            with self.subTest(target=target):
                seconds = (target - UTC.UTC_EPOCH).total_seconds()
                self.assertEqual(target, UTC.absolute_time_utc(seconds))
                self.assertEqual(
                    (target.year, ordinal, 0, 0), UTC.utc_event_values(target)
                )
        offset = timezone(timedelta(hours=9))
        local = datetime(2025, 1, 1, 1, 0, tzinfo=offset)
        self.assertEqual((2024, 366, 16, 0), UTC.utc_event_values(local))
        for invalid in (float("nan"), float("inf"), -1.0, 1e30):
            with self.subTest(invalid=invalid), self.assertRaises(ValueError):
                UTC.absolute_time_utc(invalid)
        with self.assertRaises(ValueError):
            UTC.utc_event_values(datetime(2026, 1, 1))

    def test_loading_pause_menu_and_rate_never_write(self) -> None:
        """Suspend unsafe states, including active pause and non-1x rates.

        Returns:
            None: Asserts each unsafe condition leaves native setters unused.
        """
        for state in (
            "stopped", "unloaded", "pause", "active_pause",
            "menu", "settling", "rate",
        ):
            with self.subTest(state=state):
                dll = FakeTimeDLL()
                client, worker, clock = self.connected(dll)
                if state == "stopped":
                    dll.event(UTC.UTC_STOP_EVENT, 0)
                elif state == "unloaded":
                    client.flight_loaded = False
                elif state in ("pause", "active_pause"):
                    dll.event(UTC.UTC_PAUSE_EVENT, 4 if state == "active_pause" else 1)
                elif state == "menu":
                    dll.view = 15
                elif state == "settling":
                    client.changed_at = clock.now()
                else:
                    dll.rate = 4.0
                worker.check(client)
                self.assertEqual([], dll.sent_values)

    def test_repeat_flight_transitions_and_stale_samples(self) -> None:
        """Reject a previous flight's sample after queued stop/start transitions.

        Returns:
            None: Asserts settling is renewed before a second flight can write.
        """
        dll = FakeTimeDLL()
        client, worker, clock = self.connected(dll)
        sample = client.read()
        dll.event(UTC.UTC_STOP_EVENT, 0)
        dll.event(UTC.UTC_START_EVENT, 0)
        self.assertFalse(client.correct(sample, dll.host))
        self.assertEqual([], dll.sent_values)
        clock.value += UTC.UTC_SETTLE_SECONDS
        worker.check(client)
        self.assertIn("verified", worker.status)

    def test_ignored_events_have_bounded_backoff_for_both_generations(self) -> None:
        """Suspend an incompatible connection after three unverified attempts.

        Returns:
            None: Asserts no endless writes and readback remains mandatory.
        """
        for generation in (2020, 2024):
            with self.subTest(generation=generation):
                dll = FakeTimeDLL(generation, apply=False)
                client, worker, clock = self.connected(dll)
                worker.check(client)
                count = len(dll.sent_values)
                worker.check(client)
                self.assertEqual(count, len(dll.sent_values))
                for _attempt in range(UTC.UTC_MAX_ATTEMPTS - 1):
                    clock.value += UTC.UTC_RETRY_SECONDS
                    worker.check(client)
                self.assertTrue(worker.unsupported)
                count = len(dll.sent_values)
                clock.value += UTC.UTC_RETRY_SECONDS
                worker.check(client)
                self.assertEqual(count, len(dll.sent_values))
                self.assertIn("unsupported", worker.status)

    def test_asynchronous_setter_exception_is_correlated(self) -> None:
        """Reject accepted sends when the matching asynchronous exception arrives.

        Returns:
            None: Asserts failure/backoff instead of falsely verified success.
        """
        dll = FakeTimeDLL()
        dll.setter_exception = True
        client, worker, _clock = self.connected(dll)
        worker.check(client)
        self.assertEqual(1, worker.failures)
        self.assertIn("unverified", worker.status)
        self.assertIn("send=", worker.status)

    def test_invalid_missing_and_foreign_packets_do_not_write(self) -> None:
        """Treat nonfinite/truncated/mismatched data as non-writing failures.

        Returns:
            None: Asserts each invalid input leaves simulator events unused.
        """
        for mode in ("nan", "truncated", "foreign"):
            with self.subTest(mode=mode):
                dll = FakeTimeDLL()
                client, worker, _clock = self.connected(dll)
                dll.abs_override = float("nan") if mode == "nan" else None
                dll.truncated = mode == "truncated"
                dll.foreign_reply = mode == "foreign"
                if mode == "foreign":
                    worker.check(client)
                else:
                    with self.assertRaises(OSError):
                        worker.check(client)
                self.assertEqual([], dll.sent_values)

    def test_disconnect_and_cancellation_revoke_writes(self) -> None:
        """Do not send after checkbox stop, watcher stop or simulator QUIT.

        Returns:
            None: Asserts native correction cannot outlive admission.
        """
        for mode in ("cancel", "watcher", "quit"):
            with self.subTest(mode=mode):
                dll = FakeTimeDLL()
                client, worker, _clock = self.connected(dll)
                sample = client.read()
                if mode == "cancel":
                    worker.stop()
                elif mode == "watcher":
                    client.allowed = lambda: False
                else:
                    packet = packet_header(
                        SIM._SimConnectRecv(), SIM.SIMCONNECT_RECV_ID_QUIT
                    )
                    dll.packets.append((packet, ctypes.sizeof(packet)))
                if mode == "quit":
                    with self.assertRaises(OSError):
                        client.correct(sample, dll.host)
                else:
                    self.assertFalse(client.correct(sample, dll.host))
                self.assertEqual([], dll.sent_values)

    def test_reconnect_reprobes_after_unsupported_connection(self) -> None:
        """Reprobe a new simulator after bounded ignored setters and disconnection.

        Keep real host profile lookup and diagnostic redaction active through
        the disconnect path, including on Linux CI runners.

        Returns:
            None: Asserts a 2024 failure cannot disable a later 2020 session.
        """
        first = FakeTimeDLL(2024, apply=False)
        second = FakeTimeDLL(2020)
        clock = FakeClock()
        messages: list[str] = []

        def emit(_level: str, message: str) -> None:
            """Disconnect the rejected build, then stop after verified recovery.

            Args:
                _level (str): Unused ordinary activity severity.
                message (str): State-change diagnostic from the real policy
                    loop.

            Returns:
                None: Queues QUIT or revokes admission at the test boundary.
            """
            messages.append(message)
            if "unsupported for this connection" in message:
                packet = packet_header(
                    SIM._SimConnectRecv(), SIM.SIMCONNECT_RECV_ID_QUIT
                )
                first.packets.append((packet, ctypes.sizeof(packet)))
            elif "correction verified" in message:
                worker.stop()

        # 150 virtual seconds bound the scripted three-attempt/reconnect vector.
        worker = UTC.UtcSyncWorker(
            "", lambda: clock.now() < 150, emit,
            utc_now=lambda: second.host, monotonic=clock.now,
        )
        worker.cancelled.wait = clock.wait
        path = WINAPP_DIR / "SimConnect.dll"
        with (
            mock.patch.object(UTC, "msfs_running", return_value=True),
            mock.patch.object(UTC, "os", SimpleNamespace(name="nt")),
            mock.patch.object(
                UTC.SimConnectTimeClient, "resolve_dll_path",
                return_value=(path, []),
            ),
            mock.patch.object(
                ctypes, "WinDLL", side_effect=(first, second), create=True
            ),
        ):
            worker.run()
        self.assertTrue(any("unsupported" in message for message in messages))
        self.assertTrue(any(
            "awaiting simulator" in message and "closed by server" in message
            for message in messages
        ))
        self.assertTrue(any("correction verified" in message for message in messages))
        self.assertIn("2020", worker.simulator)
        self.assertFalse(worker.unsupported)
        self.assertEqual(1, first.close_count)
        self.assertEqual(1, second.close_count)

    def test_mapping_exception_is_a_connection_capability_failure(self) -> None:
        """A native event-mapping rejection is not successful UTC support.

        Returns:
            None: Asserts correlated setup errors prevent clock writes.
        """
        dll = FakeTimeDLL()
        client, _worker, _clock = self.connected(dll)
        client.send_ids[dll.last_send] = "MapClientEventToSimEvent"
        packet = dll.exception_packet(dll.last_send, exception=3)
        dll.packets.append((packet, ctypes.sizeof(packet)))
        with self.assertRaises(OSError):
            client.pump(0)
        self.assertTrue(client.capability_error)
        self.assertEqual([], dll.sent_values)


class UtcLifecycleTests(unittest.TestCase):
    """Preserve saved settings and exact watcher admission without a Tk display."""

    def test_saved_setting_defaults_off_and_roundtrips(self) -> None:
        """Old/malformed configs stay opt-out; true survives serialization.

        Returns:
            None: Asserts backward-compatible, explicit boolean opt-in.
        """
        self.assertFalse(MAIN.WatcherConfig.from_dict({}).sync_utc_time)
        malformed = MAIN.WatcherConfig.from_dict({"sync_utc_time": "false"})
        self.assertFalse(malformed.sync_utc_time)
        config = MAIN.WatcherConfig(sync_utc_time=True)
        self.assertTrue(MAIN.WatcherConfig.from_dict(config.to_dict()).sync_utc_time)

    def test_toggle_changes_only_runtime_preference_and_stops_immediately(self) -> None:
        """Do not persist unsaved credentials when changing the UTC checkbox.

        Returns:
            None: Asserts immediate cancellation and preservation of settings.
        """
        app = UtcLifecycleAppMock()
        app.exiting = False
        app.updates.blocked.return_value = False
        app.config = MAIN.WatcherConfig(api_key="saved", sync_utc_time=True)
        app.utc_preference = create_utc_preference(self, True)
        app.sync_utc_time_var.get.return_value = False
        app.current_config.side_effect = AssertionError("Must not read unsaved form")
        MAIN.WatcherApp.toggle_utc_sync(app)
        self.assertFalse(app.utc_preference.enabled)
        self.assertTrue(MAIN.WatcherApp._saved_watcher_config(app).sync_utc_time)
        self.assertEqual("saved", app.config.api_key)
        app.utc_sync.stop.assert_called_once()

    def test_rapid_toggle_keeps_latest_runtime_choice(self) -> None:
        """Reflect each UI toggle immediately while saves remain asynchronous.

        Returns:
            None: The cached choice ends at the newest ON request.
        """
        app = UtcLifecycleAppMock()
        app.exiting = False
        app.updates.blocked.return_value = False
        app.updates.gate.active = False
        app.config = MAIN.WatcherConfig(sync_utc_time=True)
        app.utc_preference = create_utc_preference(self, True)
        app.sync_utc_time_var.get.return_value = False
        MAIN.WatcherApp.toggle_utc_sync(app)
        self.assertFalse(app.utc_preference.enabled)
        app.sync_utc_time_var.get.return_value = True
        MAIN.WatcherApp.toggle_utc_sync(app)
        self.assertTrue(app.utc_preference.enabled)

    def test_watcher_admission_and_tray_share_start_stop(self) -> None:
        """Selected UTC work follows the exact watcher and its stop signal.

        Returns:
            None: Asserts off/stopped/draining states cannot start native work.
        """
        app = UtcLifecycleAppMock()
        app.exiting = False
        app.config = MAIN.WatcherConfig(sync_utc_time=True)
        app.utc_preference = create_utc_preference(self, True)
        app.updates.gate.active = False
        app.worker.is_alive.return_value = True
        app.worker.stop_event.is_set.return_value = False
        app.worker.drain_event.is_set.return_value = False
        app.worker._update_pause_requested.return_value = False
        MAIN.WatcherApp.refresh_utc_sync(app)
        allowed = app.utc_sync.start.call_args.args[1]
        self.assertIs(app.worker, app.utc_sync.start.call_args.kwargs['owner'])
        self.assertTrue(allowed())
        app.utc_preference.set_enabled(False)
        self.assertFalse(allowed())
        app.utc_preference.set_enabled(True)
        self.assertTrue(allowed())
        app.worker.drain_event.is_set.return_value = True
        self.assertFalse(allowed())
        app.worker.drain_event.is_set.return_value = False
        app.updates.gate.active = True
        self.assertFalse(allowed())
        app.updates.gate.active = False
        app.worker._update_pause_requested.return_value = True
        self.assertFalse(allowed())
        app.worker._update_pause_requested.return_value = False
        previous_worker = app.worker
        app.worker = mock.Mock()
        self.assertFalse(allowed())
        app.worker = previous_worker
        app.worker.stop_event.is_set.return_value = True
        self.assertFalse(allowed())
        MAIN.WatcherApp.refresh_utc_sync(app)
        app.utc_sync.stop.assert_called_once()
        MAIN.WatcherApp.tray_stop_watching(app)
        app.schedule_ui.assert_called_once_with(app.stop)

    def test_live_tk_utc_off_survives_write_failure_and_restart(self) -> None:
        """Drive the Tcl toggle while the current Watcher owns active work.

        Returns:
            None: A failed save keeps the worker fenced OFF across restart.
                The original capture and protected config are never replaced.
        """
        with tempfile.TemporaryDirectory() as temporary, mock.patch.dict(os.environ):
            root = Path(temporary)
            utc_preference._write_preference(root, True)
            app = UtcLifecycleAppMock()
            app.root = tk.Tcl()
            app.exiting = False
            app.updates.blocked.return_value = False
            app.updates.gate.active = False
            app.config = MAIN.WatcherConfig(sync_utc_time=True)
            app.sync_utc_time_var = tk.BooleanVar(master=app.root, value=True)
            app.utc_preference = UtcPreference(root, True, app.emit_utc_activity)
            active_worker = app.worker
            active_recording = app.flights
            active_worker.is_alive.return_value = True
            active_worker.stop_event.is_set.return_value = False
            active_worker.drain_event.is_set.return_value = False
            active_worker._update_pause_requested.return_value = False
            MAIN.WatcherApp.refresh_utc_sync(app)
            allowed = app.utc_sync.start.call_args.args[1]
            self.assertTrue(allowed())

            with mock.patch.object(
                utc_preference, 'atomic_write_json',
                side_effect=OSError('Synthetic UTC preference write failure.'),
            ) as save:
                app.sync_utc_time_var.set(False)
                MAIN.WatcherApp.toggle_utc_sync(app)
                self.assertFalse(app.sync_utc_time_var.get())
                self.assertFalse(allowed())
                app.utc_sync.stop.assert_called_once()
                app.utc_preference.poll()
                writer = app.utc_preference._writer
                self.assertIsNotNone(writer)
                writer.join(UTC_FIXTURE_BARRIER_SECONDS)
                self.assertFalse(writer.is_alive())
                save.assert_called_once()
                self.assertTrue(app.utc_preference.pending)
            self.assertIs(active_worker, app.worker)
            self.assertIs(active_recording, app.flights)
            active_worker.stop.assert_not_called()
            active_recording.stop.assert_not_called()
            app.mode_owner.save.assert_not_called()
            app.config_store.save.assert_not_called()
            app.emit_utc_activity.assert_called_once()
            self.assertIs(utc_preference._read_preference(root), True)
            restarted = UtcPreference(root, True, app.emit_utc_activity)
            self.assertFalse(restarted.enabled)
            restarted.poll()
            writer = restarted._writer
            self.assertIsNotNone(writer)
            writer.join(UTC_FIXTURE_BARRIER_SECONDS)
            self.assertFalse(writer.is_alive())
            self.assertFalse(restarted.pending)
            self.assertIs(utc_preference._read_preference(root), False)

    def test_manager_retains_cancelled_workers_for_update_drain(self) -> None:
        """Rapid toggles coalesce behind one physical native owner.

        Returns:
            None: Asserts one owner drains and the latest valid demand wins.
        """
        with mock.patch.object(UTC, "UtcSyncWorker") as factory:
            owner_a, owner_b = threading.Thread(), threading.Thread()
            old, new = mock.Mock(), mock.Mock()
            old.ident = None
            new.ident = None
            old_alive, new_alive = [True], [True]
            old.cancelled = threading.Event()
            new.cancelled = threading.Event()
            old.is_alive.side_effect = lambda: old_alive[0]
            new.is_alive.side_effect = lambda: new_alive[0]
            old.stop.side_effect = old.cancelled.set
            new.stop.side_effect = new.cancelled.set
            factory.side_effect = (old, new)
            manager = UTC.UtcSyncManager(lambda _level, _message: None)
            demand_a = lambda: True
            demand_b = lambda: True
            manager.start("first.dll", demand_a, owner=owner_a)
            manager.stop()
            for _index in range(UTC_FIXTURE_TOGGLE_COUNT):
                manager.start("second.dll", demand_b, owner=owner_b)
                manager.stop()
            manager.start("second.dll", demand_b, owner=owner_b)
            self.assertEqual(1, factory.call_count)
            self.assertTrue(manager.is_alive())
            self.assertEqual("UTC sync draining", manager.status())
            old_alive[0] = False
            manager.reconcile()
            self.assertEqual(2, factory.call_count)
            self.assertIs(manager.demand.owner, owner_b)
            self.assertTrue(manager.is_alive())
            manager.stop()
            manager.join()
            old.join.assert_not_called()
            new.join.assert_not_called()

    def test_manager_start_failure_fences_late_worker_entry(self) -> None:
        """A pre-entry Thread.start failure stays retryable and fenced.

        Returns:
            None: Asserts the late target cannot enter after its reservation.
        """
        worker = mock.Mock()
        worker.cancelled = threading.Event()
        worker.entry_started = False
        worker.ident = None
        worker.start.side_effect = RuntimeError("synthetic pre-entry failure")
        with mock.patch.object(UTC, "UtcSyncWorker", return_value=worker):
            manager = UTC.UtcSyncManager(lambda _level, _message: None)
            manager.start("fixture.dll", lambda: True, owner=threading.Thread())
            late_entry = UTC.UtcSyncWorker.call_args.kwargs["entry_admitted"]
            self.assertFalse(late_entry())
            self.assertFalse(manager.is_alive())
            self.assertEqual("UTC sync start retry pending", manager.status())
            manager.stop()
            self.assertEqual("UTC sync stopped", manager.status())

    def test_admitted_start_exception_retains_owner_until_physical_exit(self) -> None:
        """An admitted target remains the sole owner when start then raises.

        Returns:
            None: Asserts live ownership, then bounded retry after real exit.
        """
        worker = mock.Mock()
        worker.cancelled = threading.Event()
        worker.ident = None
        alive = [True]
        worker.is_alive.side_effect = lambda: alive[0]
        factory = mock.Mock(return_value=worker)
        manager = UTC.UtcSyncManager(lambda _level, _message: None)

        def admitted_then_raise() -> None:
            """Enter the captured target before simulating a late start error.

            Returns:
                None: Raises after the manager marks physical admission.
            """
            self.assertTrue(factory.call_args.kwargs["entry_admitted"]())
            raise RuntimeError("synthetic post-entry failure")

        worker.start.side_effect = admitted_then_raise
        with mock.patch.object(UTC, "UtcSyncWorker", factory):
            manager.start("fixture.dll", lambda: True, owner=threading.Thread())
            self.assertTrue(manager.is_alive())
            self.assertEqual("running", manager.owner_record.state)
            alive[0] = False
            manager.reconcile()
            self.assertFalse(manager.is_alive())
            self.assertEqual("UTC sync start retry pending", manager.status())


if __name__ == "__main__":
    unittest.main()
