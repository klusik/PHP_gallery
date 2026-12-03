# Project: PHP Gallery
# Module Type: Regression Test
# Purpose: Verify automatic simulator location strategies and native packet handling.
# Responsibilities:
#   - Exercise SimConnect camera and aircraft paths without a simulator or native DLL.
# Repository: https://github.com/klusik/PHP_gallery
#
# File: winapp/tests/test_simconnect.py
#
# Author:
#   Rudolf Klusal
#
# License:
#   MIT License (see LICENSE file in repository)
"""Deterministic SimConnect transport and watched-upload regression contracts.

Native calls are replaced with Python doubles, but the transport consumes real
ctypes receive structures through its native callback wrapper. These tests cover
packet handling, strategy selection, DLL discovery and upload tolerance without
opening a simulator, loading a real DLL or contacting a gallery. They cannot
establish compatibility with a running MSFS installation; that requires a live
Windows smoke test with the distributed runtime.
"""

import ctypes
import hashlib
import importlib.machinery
import importlib.util
import queue
import struct
import sys
import tempfile
import threading
import types
import unittest
from watcher_test_support import initialize_watcher_fixture
from pathlib import Path
from unittest import mock
from typing import Callable, List, Optional, Tuple, TypeAlias

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from uploader import simconnect_location as SIM
from uploader import game_presence as PRESENCE
from uploader.diagnostics import redact_text
from uploader.watcher.workers import watcher as watcher_worker

# ``ctypes.byref`` returns a raw C argument wrapper rather than a POINTER.
NativeByRef: TypeAlias = type(ctypes.byref(ctypes.c_void_p()))
SimConnectDispatchCallback: TypeAlias = Callable[
    [ctypes.POINTER(SIM._SimConnectRecv), int, ctypes.c_void_p],
    None,
]
NativeArgument: TypeAlias = (
    NativeByRef
    | ctypes.c_void_p
    | SimConnectDispatchCallback
    | bytes
    | int
    | float
    | None
)


# Purpose: Keep synthetic dispatch expiry independent of host scheduling.
# Type: float. Units: seconds. Scope: one exact SimConnect transport fixture.
# Consumers: SimConnectTransportTests.acquire.
# Rationale: Keep the existing short 80 ms budget without imposing runner latency.
TEST_SIMCONNECT_TIMEOUT_SECONDS = 0.08
# Purpose: Keep distinct camera and aircraft turns in the shared-deadline case.
# Type: float. Units: seconds. Scope: synthetic no-packet deadline regression.
# Consumers: SimConnectTransportTests.test_camera_and_aircraft_timeouts_share_one_total_deadline.
# Rationale: 0.2 preserves the established combined timeout under test.
TEST_SIMCONNECT_SHARED_BUDGET_SECONDS = 0.2
# Purpose: Give simulated time a nonzero reference for deadline arithmetic.
# Type: float. Units: seconds. Scope: one fake monotonic clock.
# Consumers: DispatchClock. Rationale: 100 is a normal initialized clock value.
TEST_SIMCONNECT_CLOCK_START_SECONDS = 100.0
# Purpose: Measure the deterministic bound without floating-point rounding noise.
# Type: float. Units: seconds. Scope: no-packet dispatch deadline assertion.
# Consumers: DispatchClock and SimConnectTransportTests.
# Rationale: 1 microsecond guarantees polling advances on a rounding tie and
# 10 microseconds absorbs that rounding while staying within one polling step.
TEST_SIMCONNECT_MINIMUM_ADVANCE_SECONDS = 0.000001
# Purpose: Allow only floating-point comparison slack in the deadline assertion.
# Type: float. Units: seconds. Scope: deterministic no-packet timeout test.
# Consumers: SimConnectTransportTests.test_camera_and_aircraft_timeouts_share_one_total_deadline.
# Rationale: ten microseconds covers arithmetic rounding without masking a late dispatch.
TEST_SIMCONNECT_ROUNDING_SECONDS = 0.00001


class DispatchClock:
    """Advance the synthetic DLL's monotonic deadline only during explicit waits."""

    def __init__(self) -> None:
        """Start from a nonzero monotonic reference.

        Returns:
            None: Prepares a fresh clock for one synthetic simulator acquisition.
        """
        self.now = TEST_SIMCONNECT_CLOCK_START_SECONDS

    def monotonic(self) -> float:
        """Return the current synthetic dispatch time.

        Returns:
            float: Elapsed seconds from the fixture's monotonic reference.
        """
        return self.now

    def sleep(self, duration: float) -> None:
        """Advance the fixture without waiting on the hosted runner.

        Args:
            duration (float): Sleep requested by the real dispatch loop in seconds.
        Returns:
            None: Advances at least one representable deadline step.
        """
        self.now += max(duration, TEST_SIMCONNECT_MINIMUM_ADVANCE_SECONDS)


class NativeFunction:
    """Native callable double that accepts ctypes signature configuration."""

    def __init__(self, function: Callable[..., int]) -> None:
        """Wrap a native-call double with writable ctypes signature attributes.

        Args:
            function (Callable[..., int]): DLL export fake; exports have different
                SDK signatures but return an HRESULT integer.
        Returns:
            None: Stores the callable and initializes empty ctypes signature slots.
        """
        self.function = function
        self.argtypes = None
        self.restype = None

    def __call__(self, *args: NativeArgument) -> int:
        """Forward the configured native call and preserve its result or exception.

        Args:
            *args (NativeArgument): SDK arguments: raw ``ctypes.byref`` wrappers,
                connection handles, callback, byte strings, numeric values or None.
        Returns:
            int: The wrapped DLL export's HRESULT, unchanged.
        """
        return self.function(*args)


def packet_header(
    packet: ctypes.Structure,
    receive_id: int,
) -> ctypes.Structure:
    """Populate a receive structure's common wire header fields.

    Args:
        packet (ctypes.Structure): Concrete SimConnect receive structure to tag.
        receive_id (int): SDK receive identifier written to ``dwID``.
    Returns:
        ctypes.Structure: The same populated packet, ready for ctypes dispatch.
    """
    packet.dwSize = ctypes.sizeof(packet)
    packet.dwVersion = 0
    packet.dwID = receive_id
    return packet


class SimulatorPresenceTests(unittest.TestCase):
    """Keep label detection independent of telemetry and native side effects."""

    def setUp(self) -> None:
        """Model a running supported simulator for native transport vectors.

        Returns:
            None: Restores the process admission mock after each test.
        """
        patcher = mock.patch.object(PRESENCE, "msfs_running", return_value=True)
        patcher.start()
        self.addCleanup(patcher.stop)

    def test_absent_msfs_skips_dll_resolution(self) -> None:
        """Keep ordinary games from loading or probing SimConnect.

        Returns:
            None: No native runtime discovery occurs without MSFS 2020/2024.
        """
        observer = PRESENCE.GamePresence(lambda: "", WINAPP_DIR)
        with (
            mock.patch.object(PRESENCE, "msfs_running", return_value=False),
            mock.patch.object(PRESENCE.SimConnectLocationClient, "resolve_dll_path") as resolve,
        ):
            self.assertFalse(observer.probe())
            resolve.assert_not_called()

    def test_presence_reconnects_and_closes_without_requesting_data(self) -> None:
        """Observe start, exit and restart using only open/close operations.

        Returns:
            None: Every successful probe closes its handle, while a failed
                open clears availability without data or simulator writes.
        """
        observer = PRESENCE.GamePresence(lambda: "saved-runtime.dll", WINAPP_DIR)
        dll = FakeSimConnectDLL()
        with (
            mock.patch.object(PRESENCE, "os", types.SimpleNamespace(name="nt")),
            mock.patch.object(
                PRESENCE.SimConnectLocationClient, "resolve_dll_path",
                return_value=(Path("runtime.dll"), []),
            ),
            mock.patch.object(PRESENCE.ctypes, "WinDLL", return_value=dll, create=True),
        ):
            self.assertTrue(observer.probe())
            dll.open_result = -2147467259  # Native E_FAIL: simulator unavailable.
            self.assertFalse(observer.probe())
            dll.open_result = 0
            self.assertTrue(observer.probe())
        self.assertEqual(2, dll.close_count)
        self.assertEqual(
            ["open", "close", "open", "open", "close"],
            [name for name, _arguments in dll.calls],
        )

    def test_unavailable_runtime_and_empty_handle_use_general_wording(self) -> None:
        """Treat missing runtimes, load failures and empty handles as absent.

        Returns:
            None: Optional presence failures remain false and never close an
                invalid handle or require a simulator for ordinary games.
        """
        observer = PRESENCE.GamePresence(lambda: "", WINAPP_DIR)
        with (
            mock.patch.object(PRESENCE, "os", types.SimpleNamespace(name="nt")),
            mock.patch.object(
                PRESENCE.SimConnectLocationClient, "resolve_dll_path",
                return_value=(None, []),
            ) as resolve,
            mock.patch.object(PRESENCE.ctypes, "WinDLL", create=True) as load,
        ):
            self.assertFalse(observer.probe())
            load.assert_not_called()
            resolve.return_value = (Path("runtime.dll"), [])
            load.side_effect = OSError("runtime unavailable")
            self.assertFalse(observer.probe())
            load.side_effect = None
            # Successful HRESULT alone is insufficient without a native handle.
            load.return_value.SimConnect_Open.return_value = 0
            self.assertFalse(observer.probe())
            load.return_value.SimConnect_Close.assert_not_called()

    def test_observer_clears_cached_presence_when_stopped(self) -> None:
        """Retain changing probe results only until observer cancellation.

        Returns:
            None: Start/exit/restart observations reach the cache, bounded
                waits use the declared interval, and teardown clears it.
        """
        observer = PRESENCE.GamePresence(lambda: "", WINAPP_DIR)
        observed = []
        expected = [True, False, True]

        def retain_observation(_delay: float | None) -> None:
            """Record the completed poll and end the fixture at its final state.

            Args:
                _delay (float | None): Scheduled wake interval in seconds.
            Returns:
                None: The final fixture signals cancellation to the observer.
            """
            observed.append(observer.available)
            if len(observed) == len(expected):
                observer.cancelled.set()

        with (
            mock.patch.object(observer._wake, 'wait', side_effect=retain_observation) as wake,
            mock.patch.object(observer, "probe", side_effect=expected),
            mock.patch.object(PRESENCE, "current_user_game_processes", return_value=set()),
        ):
            observer.run()
        self.assertEqual(expected, observed)
        self.assertFalse(observer.available)
        self.assertEqual(
            wake.call_args_list,
            [mock.call(PRESENCE.PRESENCE_POLL_SECONDS)] * len(expected),
        )
        observer.cancelled.clear()
        observer._wake.clear()
        observer.stop()
        self.assertTrue(observer.cancelled.is_set())
        self.assertTrue(observer._wake.is_set())


class FakeSimConnectDLL:
    """Dispatch real ctypes packets through assignable native-function doubles.

    Each native send gets a send ID, which an exception uses to identify its
    originating call. Aircraft data instead uses a request ID and definition ID;
    these independent identifiers intentionally exercise different correlations.
    Coordinates use latitude/longitude degrees and altitude feet, matching the
    camera wire contract and the requested aircraft SimVar units.
    """

    def __init__(
        self,
        generation: int | None = 2024,
        camera: str = "success",
        aircraft: str = "success",
        camera_exports: bool = True,
        open_result: int = 0,
    ) -> None:
        """Choose OPEN identity, provider responses and the presence of camera exports.

        Response modes can queue success, malformed data or explicit exceptions,
        return a failed HRESULT, raise a native-call error, or leave dispatch
        empty to model a timeout. No real Windows DLL is instantiated.

        Args:
            generation (int | None): Simulator generation for the OPEN identity;
                ``None`` models an unknown product generation.
            camera (str): Camera response mode, including success, timeout and
                the named malformed or failure cases exercised by the tests.
            aircraft (str): Aircraft response mode, including success, timeout
                and malformed or failure cases.
            camera_exports (bool): Whether the four optional camera exports exist.
            open_result (int): HRESULT returned by OPEN; zero queues an OPEN reply.
        Returns:
            None: Initializes packet queues, captured calls and export doubles.
        """
        self.generation = generation
        self.camera = camera
        self.aircraft = aircraft
        self.open_result = open_result
        self.packets = []
        self.calls = []
        self.last_send = 0
        self.camera_send = 0
        self.unknown_camera_send = 0
        self.close_count = 0
        self.release_fails = False
        self.aircraft_coordinates = (48.25, 12.75, 2000.0)
        self.camera_coordinates = (49.125, 13.5, 2284.0)
        self.foreign_aircraft = False
        for name, function in {
            "SimConnect_Open": self.open,
            "SimConnect_Close": self.close,
            "SimConnect_CallDispatch": self.call_dispatch,
            "SimConnect_GetLastSentPacketID": self.last_sent_packet,
            "SimConnect_AddToDataDefinition": self.add_definition,
            "SimConnect_RequestDataOnSimObject": self.request_aircraft,
        }.items():
            setattr(self, name, NativeFunction(function))
        if camera_exports:
            for name, function in {
                "SimConnect_CameraAcquire": self.acquire,
                "SimConnect_CameraRelease": self.release,
                "SimConnect_CameraGetStatus": self.camera_status,
                "SimConnect_CameraGet": self.request_camera,
            }.items():
                setattr(self, name, NativeFunction(function))

    def send(self, name: str, arguments: tuple[NativeArgument, ...]) -> None:
        """Record one named export call and advance its send identifier.

        Args:
            name (str): Short export operation name retained in call order.
            arguments (tuple[NativeArgument, ...]): SDK arguments in their native order.
        Returns:
            None: Appends the call and increments the native send counter.
        """
        self.calls.append((name, arguments))
        self.last_send += 1

    def open(self, handle: NativeByRef, *args: NativeArgument) -> int:
        """Set the caller's handle and queue an OPEN reply unless configured to fail.

        Args:
            handle (NativeByRef): Raw ``ctypes.byref`` wrapper around the output handle.
            *args (NativeArgument): Application name, null window handle, flags,
                event handle and configuration index from the SDK OPEN call.
        Returns:
            int: Configured failing HRESULT or zero after queuing the OPEN packet.
        """
        self.send("open", args)
        if self.open_result:
            return self.open_result
        ctypes.cast(handle, ctypes.POINTER(ctypes.c_void_p))[0] = ctypes.c_void_p(123)
        packet = packet_header(SIM._SimConnectRecvOpen(), SIM.SIMCONNECT_RECV_ID_OPEN)
        # The OPEN handshake uses product code names rather than launcher labels.
        packet.szApplicationName = {2024: b"SunRise", 2020: b"KittyHawk", None: b"Unidentified simulator"}[self.generation]
        packet.dwApplicationVersionMajor = 12 if self.generation == 2024 else 11
        packet.dwApplicationVersionMinor = 0
        packet.dwApplicationBuildMajor = 282174
        packet.dwApplicationBuildMinor = 999
        packet.dwSimConnectVersionMajor = 11
        packet.dwSimConnectVersionMinor = 0
        packet.dwSimConnectBuildMajor = 62651
        packet.dwSimConnectBuildMinor = 3
        self.packets.append((packet, ctypes.sizeof(packet)))
        return 0

    def close(self, *args: NativeArgument) -> int:
        """Record transport cleanup separately from camera ownership release.

        Args:
            *args (NativeArgument): Connection handle passed to the SDK close export.
        Returns:
            int: Successful close HRESULT, zero.
        """
        self.send("close", args)
        self.close_count += 1
        return 0

    def acquire(self, *args: NativeArgument) -> int:
        """Model successful acquisition of camera ownership and its send ID.

        Args:
            *args (NativeArgument): Connection handle and camera client ID.
        Returns:
            int: Successful camera-acquire HRESULT, zero.
        """
        self.send("camera_acquire", args)
        return 0

    def release(self, *args: NativeArgument) -> int:
        """Release camera ownership or inject a cleanup error without closing the handle.

        Args:
            *args (NativeArgument): Connection handle and camera client ID.
        Returns:
            int: Successful camera-release HRESULT, zero.
        """
        self.send("camera_release", args)
        if self.release_fails:
            raise OSError("camera release failed")
        return 0

    def camera_status(self, *args: NativeArgument) -> int:
        """Accept the optional camera-status query without a status packet.

        Args:
            *args (NativeArgument): Connection handle supplied to the status query.
        Returns:
            int: Successful camera-status HRESULT, zero.
        """
        self.send("camera_status", args)
        return 0

    def exception_packet(
        self,
        send_id: int,
        exception: int = 1,
    ) -> SIM._SimConnectRecvException:
        """Build a receive exception correlated to a native send.

        Args:
            send_id (int): Native send identifier stored in ``dwSendID``.
            exception (int): SDK exception code stored in ``dwException``.
        Returns:
            SIM._SimConnectRecvException: Packed exception receive structure.
        """
        packet = packet_header(SIM._SimConnectRecvException(), SIM.SIMCONNECT_RECV_ID_EXCEPTION)
        packet.dwException = exception
        packet.dwSendID = send_id
        packet.dwIndex = 0
        return packet

    def request_camera(self, *args: NativeArgument) -> int:
        """Supply packed WORLD camera data or the configured camera failure mode.

        Args:
            *args (NativeArgument): Connection handle and WORLD referential identifier.
        Returns:
            int: Successful HRESULT, or the configured failure HRESULT.
        """
        self.send("camera_get", args)
        self.camera_send = self.last_send
        if self.camera == "raise":
            raise OSError("native camera call failed")
        if self.camera == "hresult":
            return -2147467259
        if self.camera == "exception":
            packet = self.exception_packet(self.camera_send)
            self.packets.append((packet, ctypes.sizeof(packet)))
        elif self.camera in {"success", "invalid", "truncated", "nonworld"}:
            packet = packet_header(SIM._SimConnectRecvCameraData(), SIM.SIMCONNECT_RECV_ID_CAMERA_DATA)
            packet.CameraData.Position.x, packet.CameraData.Position.y, packet.CameraData.Position.z = self.camera_coordinates
            packet.CameraData.PositionReferential = SIM.SIMCONNECT_POSITION_REFERENTIAL_WORLD
            if self.camera == "invalid":
                packet.CameraData.Position.x = float("nan")
            elif self.camera == "nonworld":
                packet.CameraData.PositionReferential = 0
            size = ctypes.sizeof(packet) - 1 if self.camera == "truncated" else ctypes.sizeof(packet)
            self.packets.append((packet, size))
        return 0

    def last_sent_packet(self, _handle: ctypes.c_void_p, send_id: NativeByRef) -> int:
        """Write the last native send ID through the caller's uint32 output pointer.

        Args:
            _handle (ctypes.c_void_p): Native connection handle, unused by this fake.
            send_id (NativeByRef): Raw by-reference uint32 output argument.
        Returns:
            int: Successful HRESULT, zero.
        """
        ctypes.cast(send_id, ctypes.POINTER(ctypes.c_uint32))[0] = self.last_send
        return 0

    def add_definition(self, *args: NativeArgument) -> int:
        """Record SimVars and units used to define aircraft coordinates.

        Args:
            *args (NativeArgument): Handle, definition ID, SimVar name, units,
                datatype, epsilon and datum identifier in SDK order.
        Returns:
            int: Successful data-definition HRESULT, zero.
        """
        self.send("add_definition", args)
        return 0

    def aircraft_packet(
        self,
        request: int,
        definition: int,
    ) -> SIM._SimConnectRecvSimobjectData:
        """Build a user-aircraft reply containing three FLOAT64 coordinates.

        Args:
            request (int): Request ID written to the receive packet.
            definition (int): Data-definition ID written to the receive packet.
        Returns:
            SIM._SimConnectRecvSimobjectData: Packet with the configured coordinates.
        """
        packet = packet_header(SIM._SimConnectRecvSimobjectData(), SIM.SIMCONNECT_RECV_ID_SIMOBJECT_DATA)
        packet.dwRequestID = request
        packet.dwObjectID = 0
        packet.dwDefineID = definition
        packet.dwDefineCount = 3
        packet.dwentrynumber = 1
        packet.dwoutof = 1
        packet.latitude, packet.longitude, packet.altitude = self.aircraft_coordinates
        return packet

    def request_aircraft(self, *args: NativeArgument) -> int:
        """Queue aircraft replies and optional foreign data or camera errors.

        Args:
            *args (NativeArgument): SDK request arguments: handle, request ID,
                definition ID, object ID, period, flags and three interval values.
        Returns:
            int: Successful request HRESULT, or the configured failure HRESULT.
        """
        self.send("aircraft_get", args)
        request, definition = int(args[1]), int(args[2])
        if self.camera == "late_exception":
            packet = self.exception_packet(self.camera_send)
            self.packets.append((packet, ctypes.sizeof(packet)))
        elif self.camera == "late_camera_api_unknown":
            packet = self.exception_packet(self.unknown_camera_send, exception=46)
            self.packets.append((packet, ctypes.sizeof(packet)))
        if self.aircraft == "hresult":
            return -2147467259
        if self.aircraft == "exception":
            packet = self.exception_packet(self.last_send)
            self.packets.append((packet, ctypes.sizeof(packet)))
        elif self.aircraft in {"success", "invalid", "truncated"}:
            if self.foreign_aircraft:
                for foreign_request, foreign_definition in ((request + 20, definition), (request, definition + 20)):
                    packet = self.aircraft_packet(foreign_request, foreign_definition)
                    packet.latitude = -80.0
                    self.packets.append((packet, ctypes.sizeof(packet)))
            packet = self.aircraft_packet(request, definition)
            if self.aircraft == "invalid":
                packet.longitude = float("inf")
            size = ctypes.sizeof(packet) - 1 if self.aircraft == "truncated" else ctypes.sizeof(packet)
            self.packets.append((packet, size))
        return 0

    def call_dispatch(
        self,
        _handle: ctypes.c_void_p,
        callback: Callable[
            [ctypes.POINTER(SIM._SimConnectRecv), int, ctypes.c_void_p],
            None,
        ],
        context: ctypes.c_void_p | None,
    ) -> int:
        """Deliver one queued packet through the native receive callback.

        Args:
            _handle (ctypes.c_void_p): Native connection handle, unused by this fake.
            callback (Callable[[ctypes.POINTER(SIM._SimConnectRecv), int, ctypes.c_void_p], None]):
                Callback receiving the base packet pointer, byte count and context.
            context (ctypes.c_void_p | None): Opaque context forwarded unchanged;
                the production client passes None.
        Returns:
            int: Successful dispatch HRESULT, zero.
        """
        if self.packets:
            packet, size = self.packets.pop(0)
            callback(ctypes.cast(ctypes.pointer(packet), ctypes.POINTER(SIM._SimConnectRecv)), size, context)
        return 0


class WireSimConnectDLL(FakeSimConnectDLL):
    """Supply independently encoded SDK packets instead of production ctypes layouts."""

    def __init__(
        self,
        generation: int = 2020,
        camera: str = "success",
        replies: Optional[List[Tuple[bytes, int]]] = None,
    ) -> None:
        """Choose provider behavior and optional exact wire aircraft replies.

        Args:
            generation (int): Simulator generation encoded into the OPEN reply.
            camera (str): Camera provider mode passed to the shared fake DLL.
            replies (Optional[List[Tuple[bytes, int]]]): Ordered pairs of raw SDK
                packet bytes and callback byte counts, or ``None`` to build a
                matching aircraft reply from the request IDs.
        Returns:
            None: Initializes the shared fake DLL and stores the wire replies.
        """
        super().__init__(generation=generation, camera=camera)
        self.replies = replies

    def open(self, handle: NativeByRef, *args: NativeArgument) -> int:
        """Encode OPEN receive ID 2 and SDK fixed-width identity fields.

        Args:
            handle (NativeByRef): Raw ``ctypes.byref`` wrapper around the output handle.
            *args (NativeArgument): Application name, null window handle, flags,
                event handle and configuration index from the SDK OPEN call.
        Returns:
            int: Successful OPEN HRESULT, zero, after queueing the wire packet.
        """
        self.send("open", args)
        ctypes.cast(handle, ctypes.POINTER(ctypes.c_void_p))[0] = ctypes.c_void_p(123)
        name = b"KittyHawk" if self.generation == 2020 else b"SunRise"
        wire = struct.pack("<3I256s10I", 308, 0, 2, name, 11 if self.generation == 2020 else 12, 0, 282174, 999, 11, 0, 62651, 3, 0, 0)
        self.packets.append((ctypes.create_string_buffer(wire, len(wire)), len(wire)))
        return 0

    @staticmethod
    def aircraft_wire(
        request: int = 1,
        definition: int = 1,
        object_id: int = 73,
        coordinates: Tuple[float, float, float] = (48.25, 12.75, 2000.0),
        declared_size: int = 64,
    ) -> bytes:
        """Encode an SDK SIMOBJECT_DATA reply with its fixed-width fields.

        Args:
            request (int): Request ID stored in the fourth DWORD.
            definition (int): Definition ID stored in the sixth DWORD.
            object_id (int): Simulator object ID stored in the fifth DWORD.
            coordinates (Tuple[float, float, float]): Latitude, longitude and
                altitude values encoded as three little-endian doubles.
            declared_size (int): Packet byte size written in the first DWORD.
        Returns:
            bytes: Packed SDK receive ID 8 header and coordinate payload.
        """
        return struct.pack("<10I3d", declared_size, 0, 8, request, object_id, definition, 0, 1, 1, 3, *coordinates)

    def request_aircraft(self, *args: NativeArgument) -> int:
        """Queue selected wire buffers with their original callback byte counts.

        Args:
            *args (NativeArgument): SDK request arguments; the request and
                definition IDs select the default correlated wire reply.
        Returns:
            int: Successful request HRESULT, zero.
        """
        self.send("aircraft_get", args)
        replies = self.replies if self.replies is not None else [(self.aircraft_wire(int(args[1]), int(args[2])), 64)]
        for wire, callback_size in replies:
            self.packets.append((ctypes.create_string_buffer(wire, len(wire)), callback_size))
        return 0


class SimConnectTransportTests(unittest.TestCase):
    """Protect both generations, fallbacks, bounded waits and packet correlation."""

    def acquire(
        self, dll: FakeSimConnectDLL, client: SIM.SimConnectLocationClient | None = None,
        clock: DispatchClock | None = None,
    ) -> tuple[SIM.SimCameraLocation | None, str, SIM.SimConnectLocationClient]:
        """Exercise the real ctypes dispatch and its deterministic total budget.

        Args:
            dll (FakeSimConnectDLL): In-memory camera/aircraft API and packet source.
            client (SIM.SimConnectLocationClient | None): Optional existing repeat-call owner.
            clock (DispatchClock | None): Optional clock to inspect after dispatch.
        Returns:
            tuple[SIM.SimCameraLocation | None, str, SIM.SimConnectLocationClient]:
                Provider result or unavailable, safe message, and original client.
        """
        if client is None:
            client = SIM.SimConnectLocationClient(timeout_seconds=TEST_SIMCONNECT_TIMEOUT_SECONDS)
        dll_path = WINAPP_DIR / "SimConnect.dll"
        with (
            mock.patch.object(SIM.os, "name", "nt"),
            mock.patch.object(SIM, "time", clock if clock is not None else DispatchClock()),
            mock.patch.object(client, "resolve_dll_path", return_value=(dll_path, [dll_path])),
            mock.patch.object(SIM.ctypes, "WinDLL", return_value=dll, create=True),
        ):
            location, message = client.current_location()
        return location, message, client

    def test_msfs_2024_uses_world_camera_without_aircraft_request(self) -> None:
        """Keep the existing 2024 WORLD camera path as the preferred source.

        Returns:
            None: Confirms the camera result is used without an aircraft request.
        """
        dll = FakeSimConnectDLL()
        location, message, client = self.acquire(dll)
        self.assertEqual("camera_world_position", location.source)
        self.assertEqual(dll.camera_coordinates, (location.latitude, location.longitude, location.altitude))
        self.assertFalse(any(name == "aircraft_get" for name, _ in dll.calls))
        self.assertEqual(2024, client.simulator_info.generation)
        self.assertEqual(1, dll.close_count)

    def test_independent_fs2020_wire_accepts_actual_user_aircraft_object_id(self) -> None:
        """Accept receive ID 8 with a simulator-assigned user object ID.

        Returns:
            None: Verifies packet identity, offsets, coordinates and dispatch history.
        """
        dll = WireSimConnectDLL()
        location, message, client = self.acquire(dll)
        self.assertIsNotNone(location, message)
        self.assertEqual("aircraft_position", location.source)
        self.assertEqual((48.25, 12.75, 2000.0), (location.latitude, location.longitude, location.altitude))
        report = client.diagnostics_snapshot()
        self.assertEqual([2, 8], report["dispatch_sequence"])
        self.assertEqual(73, report["aircraft_packets"][-1]["object_id"])
        self.assertEqual(40, report["aircraft_packets"][-1]["payload_offset"])
        packet = report["aircraft_packets"][-1]
        self.assertEqual(1, packet["expected_request_id"])
        self.assertEqual(1, packet["expected_definition_id"])
        self.assertEqual(packet["expected_request_id"], packet["request_id"])
        self.assertEqual(packet["expected_definition_id"], packet["definition_id"])
        self.assertEqual(64, packet["cb_data"])
        self.assertEqual(64, packet["dw_size"])
        self.assertEqual(40, packet["header_size"])
        self.assertEqual(24, packet["payload_available"])
        self.assertNotIn("timeout", message.lower())
        self.assertEqual(1, dll.close_count)

    def test_independent_wire_isolated_identifier_mismatches_are_observable(self) -> None:
        """Reject foreign requests or definitions with concrete reasons.

        Returns:
            None: Confirms each mismatch is recorded without becoming a timeout.
        """
        for field, request, definition in (("request", 99, 1), ("definition", 1, 99)):
            with self.subTest(field=field):
                wire = WireSimConnectDLL.aircraft_wire(request=request, definition=definition)
                location, message, client = self.acquire(WireSimConnectDLL(replies=[(wire, len(wire))]))
                self.assertIsNone(location)
                report = client.diagnostics_snapshot()
                self.assertIn(field, report["aircraft_reason"].lower())
                self.assertIn("99", report["aircraft_reason"])
                self.assertTrue(report["aircraft_packets"][-1]["rejection"])
                self.assertNotIn("timeout", message.lower())

    def test_independent_wire_foreign_packets_do_not_block_later_matching_reply(self) -> None:
        """Continue dispatch after mismatches and accept a matching reply.

        Returns:
            None: Verifies both foreign packets are rejected before the match.
        """
        replies = [(WireSimConnectDLL.aircraft_wire(request=99), 64), (WireSimConnectDLL.aircraft_wire(definition=99), 64), (WireSimConnectDLL.aircraft_wire(), 64)]
        location, message, client = self.acquire(WireSimConnectDLL(replies=replies))
        self.assertIsNotNone(location, message)
        self.assertEqual(48.25, location.latitude)
        packets = client.diagnostics_snapshot()["aircraft_packets"]
        self.assertEqual(3, len(packets))
        self.assertTrue(packets[0]["rejection"])
        self.assertTrue(packets[1]["rejection"])
        self.assertFalse(packets[2]["rejection"])

    def test_independent_wire_truncation_never_reads_beyond_native_bounds(self) -> None:
        """Reject short buffers and inconsistent packet lengths with useful reasons.

        Returns:
            None: Checks malformed header, payload and callback length variants.
        """
        wire = WireSimConnectDLL.aircraft_wire()
        cases = (("common header", wire[:8], 8), ("metadata", WireSimConnectDLL.aircraft_wire(declared_size=36)[:36], 36), ("payload", WireSimConnectDLL.aircraft_wire(declared_size=63)[:63], 63), ("callback length", wire, 63), ("declared short", WireSimConnectDLL.aircraft_wire(declared_size=40), 64), ("declared oversized", WireSimConnectDLL.aircraft_wire(declared_size=65), 64))
        for label, packet, callback_size in cases:
            with self.subTest(case=label):
                location, message, client = self.acquire(WireSimConnectDLL(replies=[(packet, callback_size)]))
                self.assertIsNone(location)
                reason = client.diagnostics_snapshot()["aircraft_reason"].lower()
                self.assertTrue(any(word in reason for word in ("small", "size", "short", "truncated", "payload", "header")), reason)
                self.assertNotIn("timeout", message.lower())

    def test_independent_wire_accepts_finite_zero_coordinates_and_altitude(self) -> None:
        """Keep numeric zero valid for each coordinate and at the origin.

        Returns:
            None: Verifies finite zero latitude, longitude and altitude are retained.
        """
        for coordinates in ((0.0, 12.75, 2000.0), (48.25, 0.0, 2000.0), (48.25, 12.75, 0.0), (0.0, 0.0, 0.0)):
            with self.subTest(coordinates=coordinates):
                wire = WireSimConnectDLL.aircraft_wire(coordinates=coordinates)
                location, message, _ = self.acquire(WireSimConnectDLL(replies=[(wire, 64)]))
                self.assertIsNotNone(location, message)
                self.assertEqual(coordinates, (location.latitude, location.longitude, location.altitude))

    def test_fs2024_camera_failure_decodes_independent_aircraft_wire(self) -> None:
        """Preserve camera-first strategy and decode wire-format aircraft fallback.

        Returns:
            None: Confirms camera failure proceeds to an independently encoded reply.
        """
        dll = WireSimConnectDLL(generation=2024, camera="exception")
        location, message, _ = self.acquire(dll)
        self.assertIsNotNone(location, message)
        self.assertEqual("aircraft_position_fallback", location.source)
        self.assertTrue(any(name == "camera_get" for name, _ in dll.calls))
        self.assertTrue(any(name == "aircraft_get" for name, _ in dll.calls))

    def test_wire_mismatch_reason_survives_windows_path_redaction(self) -> None:
        """Keep packet mismatch details visible when DLL paths are redacted.

        Returns:
            None: Confirms useful IDs remain while the user path is removed.
        """
        wire = WireSimConnectDLL.aircraft_wire(request=99)
        _, _, client = self.acquire(WireSimConnectDLL(replies=[(wire, 64)]))
        client.dll_message = "Using SimConnect.dll: C:\\Users\\pilot\\SimConnect.dll"
        redacted = redact_text(client.diagnostic_message(client.aircraft_error))
        self.assertIn("request ID mismatch", redacted)
        self.assertIn("received 99", redacted)
        self.assertIn("provider=aircraft_position", redacted)
        self.assertIn("last aircraft packet", redacted)
        self.assertIn("expected_request_id", redacted)
        self.assertNotIn("C:\\Users\\pilot", redacted)

    def test_wire_diagnostic_history_is_bounded_and_resets_between_acquisitions(self) -> None:
        """Bound foreign packet history and clear it before the next acquisition.

        Returns:
            None: Asserts exact packet counts and retained history with a
                deterministic dispatch clock instead of host scheduler timing.
        """
        replies = [(WireSimConnectDLL.aircraft_wire(request=99), 64) for _ in range(20)]
        replies.append((WireSimConnectDLL.aircraft_wire(), 64))
        client = SIM.SimConnectLocationClient(timeout_seconds=0.5)
        simulated_time = 0.0

        def advance(seconds: float) -> None:
            """Advance only this transport fixture's owned monotonic time.

            Args:
                seconds (float): Exact sleep interval requested by the transport.
            Returns:
                None: Preserves elapsed dispatch time without host sleep jitter.
            """
            nonlocal simulated_time
            simulated_time += seconds

        clock = types.SimpleNamespace(monotonic=lambda: simulated_time, sleep=advance)
        with mock.patch.object(SIM, "time", clock):
            location, message, _ = self.acquire(WireSimConnectDLL(replies=replies), client)
            self.assertIsNotNone(location, message)
            report = client.diagnostics_snapshot()
            self.assertEqual(21, report["aircraft_data_packets"])
            self.assertEqual(8, len(report["aircraft_packets"]))
            self.assertEqual(12, len(report["dispatch_sequence"]))
            location, message, _ = self.acquire(WireSimConnectDLL(), client)
        self.assertIsNotNone(location, message)
        report = client.diagnostics_snapshot()
        self.assertEqual(1, report["aircraft_data_packets"])
        self.assertEqual(1, len(report["aircraft_packets"]))
        self.assertEqual([2, 8], report["dispatch_sequence"])
        self.assertEqual("", report["aircraft_reason"])

    def test_msfs_2024_camera_failures_fall_back_to_aircraft(self) -> None:
        """Recover aircraft coordinates after each supported camera failure.

        Returns:
            None: Checks timeout, exception, HRESULT and malformed-camera fallback.
        """
        for failure in ("timeout", "exception", "hresult", "raise", "invalid", "truncated", "nonworld"):
            with self.subTest(failure=failure):
                dll = FakeSimConnectDLL(camera=failure)
                location, message, client = self.acquire(dll)
                self.assertIsNotNone(location, message)
                self.assertEqual("aircraft_position_fallback", location.source)
                self.assertEqual(dll.aircraft_coordinates, (location.latitude, location.longitude, location.altitude))
                self.assertEqual(1, dll.close_count)

    def test_msfs_2020_never_calls_camera(self) -> None:
        """Select classic aircraft SimVars and units for the 2020 handshake.

        Returns:
            None: Verifies the requested latitude, longitude and altitude units.
        """
        dll = FakeSimConnectDLL(generation=2020)
        location, message, client = self.acquire(dll)
        self.assertIsNotNone(location, message)
        self.assertEqual("aircraft_position", location.source)
        self.assertEqual(2020, client.simulator_info.generation)
        self.assertFalse(any(name.startswith("camera_") for name, _ in dll.calls))
        definitions = [arguments for name, arguments in dll.calls if name == "add_definition"]
        self.assertEqual([b"PLANE LATITUDE", b"PLANE LONGITUDE", b"PLANE ALTITUDE"], [arguments[2] for arguments in definitions])
        self.assertEqual([b"degrees", b"degrees", b"feet"], [arguments[3] for arguments in definitions])

    def test_unknown_generation_always_attempts_aircraft(self) -> None:
        """Ensure uncertain simulator metadata still permits aircraft acquisition.

        Returns:
            None: Confirms an unknown OPEN identity reaches the aircraft provider.
        """
        dll = FakeSimConnectDLL(generation=None, camera="timeout")
        location, message, client = self.acquire(dll)
        self.assertIsNotNone(location, message)
        self.assertIsNone(client.simulator_info.generation)
        self.assertTrue(any(name == "aircraft_get" for name, _ in dll.calls))

    def test_missing_camera_exports_still_uses_aircraft_transport(self) -> None:
        """Separate camera export availability from basic transport availability.

        Returns:
            None: Confirms aircraft data remains available without camera exports.
        """
        dll = FakeSimConnectDLL(camera_exports=False)
        location, message, client = self.acquire(dll)
        self.assertIsNotNone(location, message)
        self.assertTrue(location.source.startswith("aircraft_position"))

    def test_complete_failure_is_nonfatal_and_closes_connection(self) -> None:
        """Return no location when both providers fail and close the connection.

        Returns:
            None: Provider failure remains diagnostic and closes its transport.
        """
        dll = FakeSimConnectDLL(camera="exception", aircraft="exception")
        location, message, client = self.acquire(dll)
        self.assertIsNone(location)
        self.assertIn("exception", message.lower())
        self.assertNotIn("before the timeout", message.lower())
        self.assertEqual(1, dll.close_count)

    def test_no_running_simulator_returns_connection_failure(self) -> None:
        """Stop provider requests when the server connection cannot open.

        Returns:
            None: Confirms the failed OPEN prevents both provider requests.
        """
        dll = FakeSimConnectDLL(open_result=-2147467259)
        location, message, client = self.acquire(dll)
        self.assertIsNone(location)
        self.assertIn("connection", message.lower())
        self.assertFalse(any(name.startswith("camera_") or name == "aircraft_get" for name, _ in dll.calls))

    def test_late_camera_exception_cannot_cancel_aircraft_fallback(self) -> None:
        """Correlate delayed camera exceptions to their original send.

        Returns:
            None: Confirms a late camera exception leaves aircraft fallback usable.
        """
        dll = FakeSimConnectDLL(camera="late_exception")
        location, message, client = self.acquire(dll)
        self.assertIsNotNone(location, message)
        self.assertEqual("aircraft_position_fallback", location.source)

    def test_foreign_request_and_definition_cannot_supply_aircraft_location(self) -> None:
        """Ignore packets belonging to a different request or data definition.

        Returns:
            None: Confirms later matching aircraft coordinates are accepted.
        """
        dll = FakeSimConnectDLL(generation=2020)
        dll.foreign_aircraft = True
        location, message, client = self.acquire(dll)
        self.assertIsNotNone(location, message)
        self.assertEqual(dll.aircraft_coordinates[0], location.latitude)

    def test_unmapped_late_camera_api_exception_does_not_cancel_aircraft_fallback(self) -> None:
        """Recognize camera API exceptions without a mapped send identifier.

        Returns:
            None: Verifies the camera error is retained while aircraft succeeds.
        """
        for send_id in (0, 9999):
            with self.subTest(send_id=send_id):
                dll = FakeSimConnectDLL(camera="late_camera_api_unknown")
                dll.unknown_camera_send = send_id
                location, message, client = self.acquire(dll)
                self.assertIsNotNone(location, message)
                self.assertEqual("aircraft_position_fallback", location.source)
                report = client.diagnostics_snapshot()
                self.assertIn("46", report["camera_reason"])
                self.assertEqual("", report["aircraft_reason"])

    def test_rapid_successive_calls_reset_previous_location_and_failure(self) -> None:
        """Prevent prior coordinates or failures leaking into the next request.

        Returns:
            None: Confirms successive success, failure and success results are fresh.
        """
        client = SIM.SimConnectLocationClient(timeout_seconds=0.08)
        for latitude in (10.0, 20.0, 30.0):
            dll = FakeSimConnectDLL(generation=2020)
            dll.aircraft_coordinates = (latitude, 12.75, 2000.0)
            location, message, _ = self.acquire(dll, client)
            self.assertIsNotNone(location, message)
            self.assertEqual(latitude, location.latitude)
        dll = FakeSimConnectDLL(generation=2020, aircraft="exception")
        self.assertIsNone(self.acquire(dll, client)[0])
        dll = FakeSimConnectDLL()
        self.assertEqual("camera_world_position", self.acquire(dll, client)[0].source)

    def test_release_failure_still_closes_connection(self) -> None:
        """Close the transport even when camera cleanup raises an error.

        Returns:
            None: Release failure does not leave the transport open.
        """
        dll = FakeSimConnectDLL()
        dll.release_fails = True
        location, message, _ = self.acquire(dll)
        self.assertIsNotNone(location, message)
        self.assertEqual(1, dll.close_count)

    def test_invalid_and_truncated_aircraft_data_are_not_uploaded(self) -> None:
        """Reject nonfinite coordinates and incomplete aircraft packets.

        Returns:
            None: Confirms invalid or truncated data produces no location result.
        """
        for response in ("invalid", "truncated"):
            with self.subTest(response=response):
                location, message, _ = self.acquire(FakeSimConnectDLL(generation=2020, aircraft=response))
                self.assertIsNone(location)
                self.assertTrue("invalid" in message.lower() or "small" in message.lower() or "truncated" in message.lower(), message)

    def test_dll_not_found_returns_a_soft_failure_without_loading_native_code(self) -> None:
        """Keep missing runtime discovery nonfatal without calling the native loader.

        Returns:
            None: Checks the safe failure message and confirms no DLL load attempt.
        """
        client = SIM.SimConnectLocationClient()
        with mock.patch.object(SIM.os, "name", "nt"), mock.patch.object(client, "resolve_dll_path", return_value=(None, [])), mock.patch.object(SIM.ctypes, "WinDLL", create=True) as loader:
            location, message = client.current_location()
        self.assertIsNone(location)
        self.assertIn("SimConnect.dll is unavailable", message)
        loader.assert_not_called()
        self.assertEqual("not connected", client.diagnostics_snapshot()["connection"])

    def test_diagnostics_and_events_identify_provider_and_fallback_reason(self) -> None:
        """Expose generation, selected source and camera failure in diagnostics.

        Returns:
            None: Checks the snapshot fields and emitted fallback events.
        """
        events = []
        client = SIM.SimConnectLocationClient(timeout_seconds=0.08, event_sink=lambda level, message: events.append((level, message)))
        location, message, _ = self.acquire(FakeSimConnectDLL(camera="exception"), client)
        self.assertIsNotNone(location, message)
        report = client.diagnostics_snapshot()
        self.assertEqual(2024, report["generation"])
        self.assertEqual("success", report["last_result"])
        self.assertEqual("aircraft_position_fallback", report["source"])
        self.assertIn("exception", report["camera_reason"].lower())
        self.assertTrue(any(level == "warning" and "Falling back to aircraft" in text for level, text in events))
        self.assertTrue(any("source=aircraft_position_fallback" in text for _, text in events))

    def test_one_client_serializes_concurrent_native_connections(self) -> None:
        """Prevent concurrent callers sharing connection or dispatch state.

        Returns:
            None: Confirms both serialized callers finish with independent opens.
        """
        client = SIM.SimConnectLocationClient(timeout_seconds=0.2)
        dll = FakeSimConnectDLL(generation=2020)
        opened = threading.Event()
        release_open = threading.Event()
        second_started = threading.Event()
        original_open = dll.open

        def held_open(*args: NativeArgument) -> int:
            """Hold the first connection open while the second caller starts.

            Args:
                *args (NativeArgument): By-reference output handle followed by
                    the SDK OPEN name, window/event handles, flags and index.
            Returns:
                int: The original fake export's OPEN HRESULT after releasing the barrier.
            """
            result = original_open(*args)
            opened.set()
            release_open.wait(1.0)
            return result

        dll.SimConnect_Open = NativeFunction(held_open)
        results = []

        def query(second: bool = False) -> None:
            """Collect one location acquisition from a worker thread.

            Args:
                second (bool): Whether this is the second caller observed by the test.
            Returns:
                None: Appends the client's location result to the shared result list.
            """
            if second:
                second_started.set()
            results.append(client.current_location())

        dll_path = WINAPP_DIR / "SimConnect.dll"
        with mock.patch.object(SIM.os, "name", "nt"), mock.patch.object(client, "resolve_dll_path", return_value=(dll_path, [dll_path])), mock.patch.object(SIM.ctypes, "WinDLL", return_value=dll, create=True):
            first = threading.Thread(target=query)
            second = threading.Thread(target=query, args=(True,))
            try:
                first.start()
                self.assertTrue(opened.wait(1.0))
                second.start()
                self.assertTrue(second_started.wait(1.0))
            finally:
                release_open.set()
                first.join(2.0)
                if second.ident is not None:
                    second.join(2.0)
        self.assertFalse(first.is_alive())
        self.assertFalse(second.is_alive())
        self.assertEqual(2, len(results))
        self.assertTrue(all(location is not None for location, _ in results), results)
        self.assertEqual(["open", "close", "open", "close"], [name for name, _ in dll.calls if name in {"open", "close"}])

    def test_callback_exception_is_caught_and_aircraft_fallback_succeeds(self) -> None:
        """Convert a callback error into a camera failure and allow fallback.

        Returns:
            None: Confirms the exception is recorded and aircraft data is returned.
        """
        client = SIM.SimConnectLocationClient(timeout_seconds=0.2)
        dispatch = client.dispatch
        raised = []

        def fail_camera_once(
            data: ctypes.POINTER(SIM._SimConnectRecv),
            size: int,
            context: ctypes.c_void_p,
        ) -> None:
            """Inject one camera callback error and delegate remaining packets.

            Args:
                data (ctypes.POINTER(SIM._SimConnectRecv)): Native receive packet pointer.
                size (int): Receive packet byte count from the fake DLL.
                context (ctypes.c_void_p): Callback context forwarded to dispatch.
            Returns:
                None: Delegates ordinary packets and raises only for the first camera phase.
            """
            if client.phase == "camera" and not raised:
                raised.append(True)
                raise OSError("malformed native camera callback")
            dispatch(data, size, context)

        with mock.patch.object(client, "dispatch", side_effect=fail_camera_once):
            location, message, _ = self.acquire(FakeSimConnectDLL(), client)
        self.assertEqual([True], raised)
        self.assertIsNotNone(location, message)
        self.assertEqual("aircraft_position_fallback", location.source)
        self.assertIn("callback", client.diagnostics_snapshot()["camera_reason"].lower())

    def test_camera_and_aircraft_timeouts_share_one_total_deadline(self) -> None:
        """Bound both unavailable providers by one budget without wall-clock timing.

        Returns:
            None: Verifies both provider phases fit the same configured deadline.
        """
        clock = DispatchClock()
        started = clock.now
        # The combined budget intentionally leaves distinct camera and aircraft turns.
        client = SIM.SimConnectLocationClient(timeout_seconds=TEST_SIMCONNECT_SHARED_BUDGET_SECONDS)
        dll = FakeSimConnectDLL(camera="timeout", aircraft="timeout")
        location, message, _ = self.acquire(dll, client, clock)
        self.assertIsNone(location)
        self.assertTrue(any(name == "aircraft_get" for name, _ in dll.calls))
        self.assertLessEqual(clock.now - started, client.timeout_seconds + TEST_SIMCONNECT_ROUNDING_SECONDS)
        report = client.diagnostics_snapshot()
        self.assertIn("timeout", report["camera_reason"].lower())
        self.assertIn("timeout", report["aircraft_reason"].lower())


class SimulatorHandshakeTests(unittest.TestCase):
    """Match actual server identities and conservatively reject conflicting metadata."""

    def test_server_names_versions_and_conflicts(self) -> None:
        """Recognize known identities and avoid guesses for conflicting servers.

        Returns:
            None: Checks family, generation and version strings across handshake cases.
        """
        cases = (
            (b"KittyHawk", 11, "MSFS", 2020),
            (b"SunRise", 12, "MSFS", 2024),
            (b"kItTyHaWk", 11, "MSFS", 2020),
            (b"sUnRiSe", 12, "MSFS", 2024),
            (b"Microsoft Flight Simulator", 11, "MSFS", 2020),
            (b"Microsoft Flight Simulator", 12, "MSFS", 2024),
            (b"MSFS 2020", 11, "MSFS", 2020),
            (b"Microsoft Flight Simulator 2024", 12, "MSFS", 2024),
            (b"KittyHawk", 12, "MSFS", None),
            (b"SunRise", 11, "MSFS", None),
            (b"Microsoft Flight Simulator 2020", 12, "MSFS", None),
            (b"Microsoft Flight Simulator 2024", 11, "MSFS", None),
            (b"Unidentified simulator", 11, "unknown", None),
            (b"Future Simulator", 13, "unknown", None),
            (b"Microsoft Flight Simulator", 13, "MSFS", None),
            (b"Microsoft Flight Simulator 2028", 12, "MSFS", None),
        )
        for name, major, family, generation in cases:
            with self.subTest(name=name, major=major):
                packet = packet_header(SIM._SimConnectRecvOpen(), SIM.SIMCONNECT_RECV_ID_OPEN)
                packet.szApplicationName = name
                packet.dwApplicationVersionMajor = major
                packet.dwApplicationBuildMajor = 282174
                packet.dwApplicationBuildMinor = 999
                packet.dwSimConnectVersionMajor = 11
                packet.dwSimConnectBuildMajor = 62651
                packet.dwSimConnectBuildMinor = 3
                info = SIM.SimulatorInfo.from_open(packet)
                self.assertEqual(family, info.family)
                self.assertEqual(generation, info.generation)
                self.assertEqual(f"{major}.0.282174.999", info.app_version)
                self.assertEqual("11.0.62651.3", info.simconnect_version)


class SimConnectLoaderTests(unittest.TestCase):
    """Prefer the distributed runtime, while preserving explicit advanced overrides."""

    def test_frozen_embedded_runtime_precedes_legacy_adjacent_copy(self) -> None:
        """Prefer the extracted bundled DLL, with adjacent discovery as fallback.

        Returns:
            None: Verifies the embedded path first and the adjacent path after removal.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            executable = root / "installed" / "Uploader.exe"
            adjacent = executable.parent / "SimConnect.dll"
            embedded_root = root / "extracted"
            embedded = embedded_root / "runtime" / "simconnect" / "SimConnect.dll"
            for dll in (adjacent, embedded):
                dll.parent.mkdir(parents=True, exist_ok=True)
                dll.write_bytes(b"runtime fixture")
            client = SIM.SimConnectLocationClient(app_dir=embedded_root)
            with mock.patch.object(SIM.sys, "frozen", True, create=True), mock.patch.object(SIM.sys, "executable", str(executable)), mock.patch.object(SIM.sys, "_MEIPASS", str(embedded_root), create=True), mock.patch.dict(SIM.os.environ, {SIM.SIMCONNECT_DLL_ENV_VAR: ""}):
                selected, tried = client.resolve_dll_path()
            self.assertEqual(embedded.resolve(), selected)
            self.assertNotIn(adjacent.resolve(), tried)
            embedded.unlink()
            with mock.patch.object(SIM.sys, "frozen", True, create=True), mock.patch.object(SIM.sys, "executable", str(executable)), mock.patch.object(SIM.sys, "_MEIPASS", str(embedded_root), create=True), mock.patch.dict(SIM.os.environ, {SIM.SIMCONNECT_DLL_ENV_VAR: ""}):
                selected, tried = client.resolve_dll_path()
            self.assertEqual(adjacent.resolve(), selected)
            self.assertIn(embedded.resolve(), tried)

    def test_source_runtime_and_explicit_override_environment_precedence(self) -> None:
        """Respect valid overrides and recover bundled paths after invalid ones.

        Returns:
            None: Checks configured, environment and bundled DLL path precedence.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / "source"
            bundled = source / "SimConnect.dll"
            override = root / "override.dll"
            env_dll = root / "environment.dll"
            source.mkdir()
            for dll in (bundled, override, env_dll):
                dll.write_bytes(b"runtime fixture")
            cases = (
                ("", "", bundled),
                (str(override), str(env_dll), override),
                ("", str(env_dll), env_dll),
                (str(root / "missing-override.dll"), str(env_dll), env_dll),
                (str(root / "missing-override.dll"), str(root / "missing-env.dll"), bundled),
            )
            for configured, env_value, expected in cases:
                with self.subTest(configured=configured, env=env_value):
                    client = SIM.SimConnectLocationClient(configured, app_dir=source)
                    with mock.patch.object(SIM.sys, "frozen", False, create=True), mock.patch.object(SIM.sys, "_MEIPASS", None, create=True), mock.patch.dict(SIM.os.environ, {SIM.SIMCONNECT_DLL_ENV_VAR: env_value}):
                        selected, tried = client.resolve_dll_path()
                    self.assertEqual(expected.resolve(), selected)
                    self.assertEqual(len(set(tried)), len(tried))


def load_main_module() -> types.ModuleType:
    """Load the uploader entry point without opening its Tkinter application.

    Returns:
        types.ModuleType: Executed launcher module used by watched-upload fixtures.
    """
    loader = importlib.machinery.SourceFileLoader("gallery_simconnect_integration_test", str(WINAPP_DIR / "gallery_watch_upload.pyw"))
    spec = importlib.util.spec_from_loader(loader.name, loader)
    module = importlib.util.module_from_spec(spec)
    loader.exec_module(module)
    return module


class WatchedUploadLocationTests(unittest.TestCase):
    """An optional simulator location must never prevent a watched upload."""

    def setUp(self) -> None:
        """Admit the existing native-location vectors as running MSFS.

        Returns:
            None: Restores process detection after each watched-upload vector.
        """
        patcher = mock.patch.object(watcher_worker, "msfs_running", return_value=True)
        patcher.start()
        self.addCleanup(patcher.stop)

    def test_absent_msfs_uploads_without_location_or_warning(self) -> None:
        """Skip optional GPS silently when playing an ordinary game.

        Returns:
            None: No location request or warning is emitted without MSFS.
        """
        watcher = self.watcher()
        with mock.patch.object(watcher_worker, "msfs_running", return_value=False):
            self.assertEqual({}, watcher.sim_camera_metadata_fields(Path("game.png")))
        watcher.simconnect_client.current_location.assert_not_called()
        watcher.simconnect_client.diagnostics_snapshot.assert_not_called()
        self.assertTrue(watcher.events.empty())

    @classmethod
    def setUpClass(cls) -> None:
        """Load the entry point once without GUI or persistent workers.

        Returns:
            None: Stores the imported launcher module on the test class.
        """
        cls.main = load_main_module()

    def watcher(self) -> threading.Thread:
        """Create an isolated watcher without reading or writing persisted state.

        Returns:
            threading.Thread: An unstarted production WatcherThread with
                network and native work replaced by test doubles.
        """
        watcher = object.__new__(self.main.WatcherThread)
        initialize_watcher_fixture(watcher, self.main, self)
        watcher.linked_target = None
        watcher._linked_lease = None
        watcher.config = self.main.WatcherConfig(gallery_url="https://example.test", api_key="test-key", delete_uploaded_files=False)
        watcher.events = queue.Queue()
        watcher.stop_event = threading.Event()
        watcher.initial_paths = set()
        watcher.accepted_paths = set()
        watcher._admission_lock = threading.RLock()
        watcher.drain_event = threading.Event()
        watcher.drain_only = False
        watcher.drain_requested_at = 0.0
        watcher.drain_started_monotonic = 0.0
        watcher.drain_error = ""
        watcher.drain_manifest = None
        watcher.remote_skipped_paths = set()
        watcher.stability = mock.Mock()
        watcher.stability.stable.return_value = True
        watcher.state = mock.Mock()
        watcher.state.already_uploaded_path.return_value = False
        watcher.state.already_uploaded_hash.return_value = False
        watcher.state.can_attempt.return_value = True
        watcher.remote_inventory = mock.Mock()
        watcher.remote_inventory.refresh.return_value = True
        watcher.remote_inventory.last_error = None
        watcher.remote_inventory.has_hash.return_value = False
        watcher.simconnect_client = SIM.SimConnectLocationClient()
        watcher.simconnect_client.current_location = mock.Mock()
        watcher.simconnect_client.diagnostics_snapshot = mock.Mock(
            return_value={"result": "unavailable"},
        )
        watcher.simconnect_diagnostics = {}
        watcher.upload_watched_file = mock.Mock(return_value={"uploaded": 1, "scanned": 1})
        return watcher

    def test_location_failure_and_unexpected_exception_do_not_block_upload(self) -> None:
        """Keep the upload working when geolocation is unavailable or broken.

        Returns:
            None: Confirms upload and its per-worker duplicate tracking.
        """
        for result in ((None, "simulator is not running"), RuntimeError("native provider failed")):
            with self.subTest(result=str(result)), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                photo = root / "flight.png"
                photo.write_bytes(b"watched image")
                watcher = self.watcher()
                if isinstance(result, Exception):
                    watcher.simconnect_client.current_location.side_effect = result
                else:
                    watcher.simconnect_client.current_location.return_value = result
                watcher.scan_once(root, "https://example.test/?route=api/upload")
                watcher.upload_watched_file.assert_called_once()
                self.assertEqual({}, watcher.upload_watched_file.call_args.args[2])
                watcher.state.mark_uploaded.assert_not_called()
                self.assertIn((photo, hashlib.sha256(b"watched image").hexdigest()),
                              watcher.remote_skipped_paths)
                watcher.state.mark_failure.assert_not_called()

    def test_aircraft_source_is_internal_and_preserves_existing_form_contract(self) -> None:
        """Keep aircraft provenance internal and preserve multipart fields.

        Returns:
            None: Confirms the upload form contains the established GPS field values.
        """
        watcher = self.watcher()
        watcher.simconnect_client.current_location.return_value = (SIM.SimCameraLocation(49.123, 13.456, 2284.0, source="aircraft_position"), "aircraft position received")
        fields = watcher.sim_camera_metadata_fields(Path("flight.png"))
        self.assertEqual("simconnect_camera", fields["sim_location_source"])
        self.assertEqual("49.1230000", fields["sim_camera_latitude"])
        self.assertEqual("13.4560000", fields["sim_camera_longitude"])
        self.assertEqual("2284.00", fields["sim_camera_altitude"])

    def test_disabled_location_does_not_call_native_transport(self) -> None:
        """Honor the metadata preference without probing SimConnect.

        Returns:
            None: Confirms disabled location metadata yields no fields or native call.
        """
        watcher = self.watcher()
        watcher.config.attach_sim_camera_metadata = False
        self.assertEqual({}, watcher.sim_camera_metadata_fields(Path("flight.png")))
        watcher.simconnect_client.current_location.assert_not_called()


if __name__ == "__main__":
    unittest.main()
