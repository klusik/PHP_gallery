# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_flight_recorder.py
# Module Type: Flight Analysis Tests
# Purpose: Verify contact analysis, sim-time regression and bounded plot output.
# Responsibilities:
#   - Reject taxi and one-frame ground-flag chatter as landings.
#   - Recognize plausible rebounds without counting every ground frame.
#   - Preserve touchdown events when long-flight chart samples are reduced.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Deterministic replay coverage for flight session analysis."""
import ctypes
import json
import threading
import tempfile
import unittest
from datetime import datetime, timezone
from pathlib import Path
from unittest.mock import patch

from uploader.flight_data import (
    ANALYSIS_SAMPLE_WINDOW,
    ANALYSIS_VERSION,
    PHASE_AIRBORNE_CONFIRM_SAMPLES,
    PHASE_GOAROUND_SUSTAIN_SECONDS,
    PHASE_VERTICAL_CONFIRM_SECONDS,
    ROLLOUT_TAXI_CONFIRM_SECONDS,
    FlightSample,
    _sample,
    analyze_session,
)
from uploader import flight_recorder as recorder_module
from uploader.flight_recorder import (
    FlightRecorder,
    LIVE_TELEMETRY_MAX_AGE_SECONDS,
    _FlightPersistencePolicy,
)
import test_simconnect_flight as simconnect_fixture

# Purpose: Keep test sample timestamps aligned to transparent transition vectors.
# Type: float. Units: simulated seconds per sample. Scope: synthetic recorder tests.
# Consumers: make_sample and phase-boundary test fixtures.
# Rationale: one-second samples make expected transition times explicit without changing runtime defaults.
TEST_SAMPLE_INTERVAL_SECONDS = 1.0
TAXI_SAMPLE_COUNT = 4
LANDING_APPROACH_SAMPLE_COUNT = 16
LONG_HAUL_SAMPLE_COUNT = 9000
# Purpose: Exercise sparse cruise writes in the long-haul recorder replay.
# Type: int. Units: simulated seconds. Scope: recorder replay fixture.
# Consumers: test_recorder_longhaul_storage_is_sparse_and_keeps_dense_landing. Rationale: exercise sparse cruise writes.
RECORDER_LONG_HAUL_SECONDS = 3600
# Purpose: Model the raw frame cadence used by long-haul replay samples.
# Type: float. Units: seconds per raw frame. Scope: recorder replay fixture.
# Consumers: test_recorder_longhaul_storage_is_sparse_and_keeps_dense_landing. Rationale: model 20 Hz acquisition.
RECORDER_FRAME_INTERVAL_SECONDS = 0.05
# Type: int. Units: frames. Scope: approach and contact fixture.
# Consumers: test_recorder_longhaul_storage_is_sparse_and_keeps_dense_landing. Rationale: retain four seconds of evidence.
RECORDER_APPROACH_FRAME_COUNT = 80
# Model a restart well after touchdown, outside a short recent-sample tail.
# Type: int. Units: frames. Scope: one persisted rollout restart fixture.
# Consumers: test_resume_restores_only_verified_dense_rollout_capture.
# Rationale: Eighty 20 Hz ground frames span four seconds after contact.
RECORDER_RESTART_ROLLOUT_FRAME_COUNT = 80
# Purpose: Bound close-retry synchronization waits in the recorder regression.
# Type: float. Units: seconds. Scope: one synthetic close retry case.
# Consumers: test_native_close_failure_retains_recorder_until_release_is_confirmed.
# Rationale: deterministic barriers should fail promptly rather than hang CI.
FLIGHT_CLOSE_RETRY_FIXTURE_WAIT_SECONDS = 2.0
# Purpose: Let the genuine reconnect path retry promptly under fixture barriers.
# Type: float. Units: seconds. Scope: one recorder reconnect fixture.
# Consumers: test_quit_close_hold_reopens_inside_one_recorder.
# Rationale: preserve the existing short retry cadence during the held close.
FLIGHT_RECONNECT_FIXTURE_RETRY_SECONDS = 0.01
# Purpose: Persist a reopened provider observation immediately in the reconnect fixture.
# Type: float. Units: seconds. Scope: one recorder reconnect fixture.
# Consumers: test_quit_close_hold_reopens_inside_one_recorder.
# Rationale: make the post-reopen sample independent of retry timing.
FLIGHT_RECONNECT_FIXTURE_CRUISE_INTERVAL_SECONDS = 0.0
# Type: int. Units: frames. Scope: touchdown-analysis fixture.
# Consumers: test_taxi_is_ignored_and_descent_uses_simulator_clock.
# Rationale: require sustained airborne evidence before the flare samples.
APPROACH_AIRBORNE_PREROLL_COUNT = 4
# Type: float. Units: metres AGL. Scope: touchdown-analysis fixture.
# Consumers: test_taxi_is_ignored_and_descent_uses_simulator_clock.
# Rationale: exceed the production airborne threshold for each preroll frame.
APPROACH_AIRBORNE_PREROLL_AGL_METRES = 4.0
# Type: float. Units: metres per second. Scope: touchdown-analysis fixture.
# Consumers: test_taxi_is_ignored_and_descent_uses_simulator_clock.
# Rationale: keep synthetic altitude and simulator-clock slopes consistent.
APPROACH_FIXTURE_VERTICAL_SPEED_MPS = -4.0


def make_sample(
    elapsed: float,
    *,
    on_ground: bool | None,
    agl_m: float | None,
    vertical_speed_mps: float | None,
    altitude_m: float,
    latitude_deg: float = 49.0,
    longitude_deg: float = 14.0,
    simulator_elapsed: float | None = None,
    discontinuity: str | None = None,
    ground_speed_mps: float = 60.0,
) -> dict[str, object]:
    """Build one JSON-compatible synthetic recorder row.

    Args:
        elapsed (float): Host-monotonic session time in seconds.
        on_ground (bool | None): SDK ground state or unknown.
        agl_m (float | None): Height above ground in metres or unknown.
        vertical_speed_mps (float | None): Vertical speed in SI units.
        altitude_m (float): Aircraft altitude in metres.
        latitude_deg (float): Synthetic route latitude.
        longitude_deg (float): Synthetic route longitude.
        simulator_elapsed (float | None): Simulator elapsed clock.
        discontinuity (str | None): Optional track-split reason.
        ground_speed_mps (float): Synthetic groundspeed in metres per second.

    Returns:
        dict[str, object]: One persisted JSONL sample envelope.
    """
    return {
        "type": "sample",
        "sample": {
            "session_elapsed_seconds": elapsed,
            "recorded_utc": f"2026-01-01T00:00:{int(elapsed) % 60:02d}+00:00",
            "simulator_elapsed_seconds": simulator_elapsed,
            "latitude_deg": latitude_deg,
            "longitude_deg": longitude_deg,
            "altitude_m": altitude_m,
            "agl_m": agl_m,
            "vertical_speed_mps": vertical_speed_mps,
            "ground_speed_mps": ground_speed_mps,
            "on_ground": on_ground,
            "discontinuity_before": discontinuity,
        },
    }


def write_session(
    directory: Path,
    rows: list[dict[str, object]],
    *,
    recording_ended: bool = False,
    simulator_build: str | None = None,
) -> None:
    """Persist synthetic JSONL samples and a partial-session checkpoint.

    Args:
        directory (Path): Temporary folder used as the session directory.
        rows (list[dict[str, object]]): Ordered sample envelopes.
        recording_ended (bool): Whether the recorder stopped cleanly.
        simulator_build (str | None): OPEN server/API version provenance.


    Returns:
        None: Writes the files consumed by offline recovery.
    """
    (directory / "session.json").write_text(
        json.dumps({
            "session_id": "replay",
            "recording_ended": recording_ended,
            "simulator": "Microsoft Flight Simulator 2024",
            "simulator_build": simulator_build,
            "completed": False,
            "ended_monotonic": None,
        }),
        encoding="utf-8",
    )
    (directory / "samples.jsonl").write_text(
        "".join(json.dumps(row) + "\n" for row in rows),
        encoding="utf-8",
    )


class FlightAnalysisReplayTests(unittest.TestCase):
    """Verify full-resolution event extraction independently from chart sampling."""

    def test_stop_serializes_first_telemetry_admission(self) -> None:
        """Reject late telemetry and retain an admitted first sample on stop.

        Returns:
            None: A sample returned after Stop stays absent, while a sample
                already admitted during a held disk write remains report
                evidence and appears in the verified terminal checkpoint.
        """
        sample = FlightSample(
            session_elapsed_seconds=0.0,
            recorded_utc="2026-10-18T10:00:00+00:00",
            simulator_elapsed_seconds=0.0,
            altitude_m=100.0,
            agl_m=50.0,
            vertical_speed_mps=-1.0,
            on_ground=False,
        )

        for hold_sample in (True, False):
            with self.subTest(hold_sample=hold_sample):
                held = threading.Event()
                release = threading.Event()

                class OneObservationClient:
                    """Return one controlled valid telemetry observation."""

                    def __init__(self) -> None:
                        """Prepare the connected fake client state.

                        Returns:
                            None: Exposes the fields read by FlightRecorder.
                        """
                        self.handle = ctypes.c_void_p(1)
                        self.running: bool | None = None
                        self.pause_flags: int | None = None
                        self.last_error = ""

                    def sample(self) -> tuple[
                        FlightSample, dict[str, str | None],
                    ]:
                        """Return one frame, optionally after Stop is requested.

                        Returns:
                            tuple[FlightSample, dict[str, str | None]]: One
                                telemetry frame and its simulator identity.
                        Raises:
                            TimeoutError: The test did not release its barrier.
                        """
                        if hold_sample:
                            held.set()
                            if not release.wait(FLIGHT_CLOSE_RETRY_FIXTURE_WAIT_SECONDS):
                                raise TimeoutError("Observation was not released.")
                        return sample, {
                            "simulator": "Microsoft Flight Simulator 2024",
                            "simulator_build": None,
                            "aircraft": None,
                            "discontinuity": None,
                        }

                    def stop(self) -> None:
                        """Close the fake native client without side effects.

                        Returns:
                            None: The worker may publish its final checkpoint.
                        """

                with tempfile.TemporaryDirectory() as temporary:
                    recorder = FlightRecorder(
                        Path(temporary), "gallery #12", "",
                        lambda _level, _message: None,
                    )
                    original_write_sample = recorder._write_sample

                    def hold_sample_write(current: FlightSample) -> bool:
                        """Hold an admitted append until Stop observes it.

                        Args:
                            current (FlightSample): Admitted sample to persist.
                        Returns:
                            bool: The real recorder append result after release.
                        Raises:
                            TimeoutError: The test did not release the write.
                        """
                        if not hold_sample:
                            held.set()
                            if not release.wait(FLIGHT_CLOSE_RETRY_FIXTURE_WAIT_SECONDS):
                                raise TimeoutError("Sample write was not released.")
                        return original_write_sample(current)

                    with (
                        patch.object(
                            recorder_module, "SimConnectFlightClient",
                            return_value=OneObservationClient(),
                        ),
                        patch.object(
                            recorder_module, "msfs_running", return_value=True,
                        ),
                        patch.object(
                            recorder, "_write_sample", side_effect=hold_sample_write,
                        ),
                    ):
                        recorder.start()
                        try:
                            self.assertTrue(held.wait(
                                FLIGHT_CLOSE_RETRY_FIXTURE_WAIT_SECONDS,
                            ))
                            recorder.stop()
                            self.assertEqual(not hold_sample, recorder.has_report_samples())
                        finally:
                            recorder.stop()
                            release.set()
                            recorder.join(FLIGHT_CLOSE_RETRY_FIXTURE_WAIT_SECONDS)

                    self.assertFalse(recorder.is_alive())
                    self.assertTrue(recorder.verify_terminal_checkpoint())
                    metadata = json.loads(
                        (recorder.directory / "session.json")
                        .read_text(encoding="utf-8"),
                    )
                    if hold_sample:
                        self.assertFalse(recorder.has_report_samples())
                        self.assertEqual(0, metadata["sample_count"])
                        sample_path = recorder.directory / "samples.jsonl"
                        self.assertFalse(sample_path.exists())
                    else:
                        self.assertTrue(recorder.has_report_samples())
                        self.assertEqual(1, metadata["sample_count"])
                        self.assertEqual(
                            1,
                            len((recorder.directory / "samples.jsonl")
                                .read_text(encoding="utf-8").splitlines()),
                        )

    def test_quit_close_hold_reopens_inside_one_recorder(self) -> None:
        """Hold a QUIT close and reopen through the same recorder owner.

        Returns:
            None: The old native handle remains physically owned while held;
                only after confirmed close does this recorder open a fresh
                generation and persist its discontinuity in the same session.
        """
        close_entered = threading.Event()
        release_close = threading.Event()
        close_confirmed = threading.Event()
        first_sample_saved = threading.Event()
        reconnect_sample_saved = threading.Event()

        class HeldQuitCloseDLL(simconnect_fixture.FakeFlightDLL):
            """Pause the first generation's actual native close boundary."""

            def close(self, handle: ctypes.c_void_p) -> int:
                """Hold release until the test permits this native close.

                Args:
                    handle (ctypes.c_void_p): Native handle passed to the
                        provider's DLL close export.

                Returns:
                    int: The inherited fake SDK close result after release.

                Raises:
                    OSError: The fixture did not release its held close.
                """
                close_entered.set()
                if not release_close.wait(
                    FLIGHT_CLOSE_RETRY_FIXTURE_WAIT_SECONDS,
                ):
                    raise OSError("Held QUIT close was not released.")
                result = super().close(handle)
                close_confirmed.set()
                return result

        def emit(_level: str, message: str) -> None:
            """Signal that the recorder has written its first sample.

            Args:
                _level (str): Activity severity emitted by the recorder/provider.
                message (str): Non-secret diagnostic message from that owner.

            Returns:
                None: The persisted first sample wakes the assertion thread.
            """
            if message == "Flight recording: first telemetry sample saved.":
                first_sample_saved.set()

        first_dll = HeldQuitCloseDLL(2024)
        second_dll = simconnect_fixture.FakeFlightDLL(2020)
        quit_packet = simconnect_fixture.flight._SimConnectRecv()
        quit_packet.dwSize = simconnect_fixture.ctypes.sizeof(quit_packet)
        quit_packet.dwID = simconnect_fixture.flight.SIMCONNECT_RECV_ID_QUIT

        with tempfile.TemporaryDirectory() as temporary:
            recorder = FlightRecorder(
                Path(temporary), "gallery #12", "", emit,
            )
            write_sample = recorder._write_sample

            def observe_sample(sample: FlightSample) -> bool:
                """Signal reconnection after the recorder persists its sample.

                Args:
                    sample (FlightSample): Observation passed to the writer.

                Returns:
                    bool: The real writer's storage outcome.
                """
                saved = write_sample(sample)
                if saved and sample.discontinuity_before == "SimConnect reconnect":
                    reconnect_sample_saved.set()
                return saved

            session_directory = recorder.directory
            with (
                patch.object(
                    simconnect_fixture.flight,
                    "WINDOWS_NATIVE_TRANSPORT", True,
                ),
                patch.object(
                    simconnect_fixture.flight.ctypes,
                    "WinDLL",
                    side_effect=[first_dll, second_dll],
                    create=True,
                ),
                patch.object(recorder_module, "msfs_running", return_value=True),
                patch.object(recorder, "_write_sample", side_effect=observe_sample),
                patch.object(
                    recorder_module,
                    "FLIGHT_RECONNECT_INITIAL_SECONDS",
                    FLIGHT_RECONNECT_FIXTURE_RETRY_SECONDS,
                ),
                patch.object(
                    recorder_module,
                    "FLIGHT_CRUISE_PERSIST_INTERVAL_SECONDS",
                    FLIGHT_RECONNECT_FIXTURE_CRUISE_INTERVAL_SECONDS,
                ),
            ):
                recorder.start()
                try:
                    self.assertTrue(
                        first_sample_saved.wait(
                            FLIGHT_CLOSE_RETRY_FIXTURE_WAIT_SECONDS,
                        ),
                    )
                    first_dll.queue.append((
                        quit_packet,
                        simconnect_fixture.ctypes.sizeof(quit_packet),
                    ))
                    self.assertTrue(
                        close_entered.wait(
                            FLIGHT_CLOSE_RETRY_FIXTURE_WAIT_SECONDS,
                        ),
                    )
                    self.assertTrue(recorder.is_alive())
                    self.assertFalse(recorder.completed)
                    self.assertFalse(recorder._terminal_checkpoint_verified)
                    self.assertEqual(0, first_dll.closed)
                    self.assertFalse(any(
                        name == "open" for name, _arguments in second_dll.calls
                    ))
                    self.assertEqual(session_directory, recorder.directory)

                    release_close.set()
                    self.assertTrue(
                        close_confirmed.wait(
                            FLIGHT_CLOSE_RETRY_FIXTURE_WAIT_SECONDS,
                        ),
                    )
                    self.assertTrue(
                        reconnect_sample_saved.wait(
                            FLIGHT_CLOSE_RETRY_FIXTURE_WAIT_SECONDS,
                        ),
                    )
                    recorder.stop()
                    recorder.join(FLIGHT_CLOSE_RETRY_FIXTURE_WAIT_SECONDS)
                finally:
                    release_close.set()
                    recorder.stop()
                    recorder.join(FLIGHT_CLOSE_RETRY_FIXTURE_WAIT_SECONDS)

            self.assertFalse(recorder.is_alive())
            self.assertTrue(recorder.completed)
            self.assertTrue(recorder.verify_terminal_checkpoint())
            self.assertTrue(close_confirmed.is_set())
            self.assertEqual(1, first_dll.closed)
            self.assertEqual(
                1,
                sum(name == "open" for name, _arguments in second_dll.calls),
            )
            self.assertEqual(
                "Microsoft Flight Simulator 2020", recorder.simulator,
            )
            samples = [
                json.loads(line)
                for line in (session_directory / "samples.jsonl")
                .read_text(encoding="utf-8")
                .splitlines()
            ]
            self.assertGreaterEqual(len(samples), 2)
            self.assertEqual(
                "SimConnect reconnect",
                samples[-1]["sample"]["discontinuity_before"],
            )

    def test_native_close_failure_retains_recorder_until_release_is_confirmed(self) -> None:
        """Keep terminal checkpoint nonterminal until native close succeeds.

        Returns:
            None: One failed close remains physically owned and retries with
                backoff before the verified final checkpoint is published.
        """
        entered = threading.Event()
        sampling = threading.Event()
        retry_entered = threading.Event()
        release_retry = threading.Event()
        released = threading.Event()
        emitted: list[tuple[str, str]] = []

        def emit(level: str, message: str) -> None:
            """Record an event and fail the warning callback once called.

            Args:
                level (str): Activity severity.
                message (str): Stable activity source message.

            Returns:
                None: Retains the message and injects a warning-sink failure.

            Raises:
                RuntimeError: The warning sink is deliberately unavailable.
            """
            emitted.append((level, message))
            if level == "warning":
                raise RuntimeError("Injected warning callback failure.")

        class CloseRetryClient:
            """Fail one close attempt, then confirm the same owner released."""

            def __init__(self) -> None:
                """Initialize attempt count and completion signals.

                Returns:
                    None: Prepares deterministic native-close behavior.
                """
                self.attempts = 0
                self.handle = ctypes.c_void_p(1)
                self.running = True
                self.pause_flags = None
                self.last_error = ""

            def sample(self) -> None:
                """Show that the worker owns a native handle before Stop.

                Returns:
                    None: No flight observation is required to exercise release.
                """
                sampling.set()

            def stop(self) -> None:
                """Keep the first close unconfirmed and accept the retry.

                Returns:
                    None: Signals physical release after the second attempt.

                Raises:
                    OSError: The injected first native close failure.
                    TimeoutError: The test failed to release the retry barrier.
                """
                self.attempts += 1
                if self.attempts == 1:
                    entered.set()
                    raise OSError("close HRESULT failed")
                retry_entered.set()
                if not release_retry.wait(FLIGHT_CLOSE_RETRY_FIXTURE_WAIT_SECONDS):
                    raise TimeoutError("Test did not release the close retry.")
                released.set()

        with tempfile.TemporaryDirectory() as temporary:
            recorder = FlightRecorder(
                Path(temporary), "gallery #12", "",
                emit,
            )
            client = CloseRetryClient()
            with (
                patch.object(
                    recorder_module, "SimConnectFlightClient",
                    return_value=client,
                ),
                patch.object(
                    recorder_module,
                    "FLIGHT_NATIVE_CLOSE_RETRY_INITIAL_SECONDS", 0.01,
                ),
                patch.object(
                    recorder_module,
                    "FLIGHT_NATIVE_CLOSE_RETRY_MAX_SECONDS", 0.01,
                ),
            ):
                recorder.start()
                try:
                    self.assertTrue(sampling.wait(FLIGHT_CLOSE_RETRY_FIXTURE_WAIT_SECONDS))
                    recorder.stop()
                    self.assertTrue(
                        entered.wait(FLIGHT_CLOSE_RETRY_FIXTURE_WAIT_SECONDS),
                    )
                    self.assertTrue(
                        retry_entered.wait(FLIGHT_CLOSE_RETRY_FIXTURE_WAIT_SECONDS),
                    )
                    self.assertTrue(recorder.is_alive())
                    self.assertFalse(recorder.completed)
                    self.assertFalse(recorder._terminal_checkpoint_verified)
                finally:
                    recorder.stop()
                    release_retry.set()
                    recorder.join(FLIGHT_CLOSE_RETRY_FIXTURE_WAIT_SECONDS)
                self.assertTrue(released.is_set())

            self.assertFalse(recorder.is_alive())
            self.assertEqual(2, client.attempts)
            self.assertTrue(recorder.completed)
            self.assertTrue(recorder.verify_terminal_checkpoint())
            self.assertEqual(
                ["Waiting for SimConnect to release the flight recorder."],
                [message for level, message in emitted if level == "warning"],
            )

    def test_terminal_checkpoint_reverification_detects_metadata_change(self) -> None:
        """Refuse analysis if the exact terminal metadata later changes.

        Returns:
            None: Reverification accepts its own checkpoint and rejects mutation.
        """
        with tempfile.TemporaryDirectory() as temporary:
            recorder = FlightRecorder(
                Path(temporary), 'gallery #12', '',
                lambda _level, _message: None,
            )
            recorder.directory.mkdir(parents=True)
            recorder._checkpoint(ended=True)
            recorder.completed = True
            self.assertTrue(recorder.verify_terminal_checkpoint())
            (recorder.directory / 'session.json').write_text(
                json.dumps({'recording_ended': True, 'sample_count': 9}),
                encoding='utf-8',
            )
            self.assertFalse(recorder.verify_terminal_checkpoint())

    def test_terminal_checkpoint_readback_gates_analysis(self) -> None:
        """Refuse recorder analysis when terminal metadata is unverified.

        Returns:
            None: A failed checkpoint readback remains nonterminal even after
                the native worker has stopped.
        """
        with tempfile.TemporaryDirectory() as temporary:
            recorder = FlightRecorder(
                Path(temporary), 'gallery #12', '',
                lambda _level, _message: None,
            )
            recorder.directory.mkdir(parents=True)
            with patch.object(
                Path, 'read_text', side_effect=OSError('fixture readback failure'),
            ):
                with self.assertRaises(OSError):
                    recorder._checkpoint(ended=True)
            self.assertFalse(recorder._terminal_checkpoint_verified)
            self.assertFalse(recorder.completed)

            recorder.run = lambda: None
            recorder.start()
            with self.assertRaises(OSError):
                recorder.finalize()

    def test_resume_restores_same_session_and_appends_after_elapsed_gap(self) -> None:
        """Continue the existing durable recorder identity and sample stream.

        Returns:
            None: Old bytes and metadata remain unchanged; the resumed sample
                uses the same UUID, advances elapsed time and marks a split.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            original = FlightRecorder(
                root, "gallery #12", "", lambda _level, _message: None,
            )
            original.directory.mkdir(parents=True)
            original.started_utc = "2026-10-18T09:00:00+00:00"
            original.simulator = "Microsoft Flight Simulator 2024"
            original.simulator_build = "fixture-build"
            original.aircraft = "fixture-aircraft"
            original.warnings = ["fixture warning"]
            original._capture_mode = "approach"
            original._detail_sample_count = 1
            original._detail_max_gap_seconds = 0.75
            sample = FlightSample(
                session_elapsed_seconds=12.0,
                recorded_utc="2026-10-18T09:00:12+00:00",
                simulator_elapsed_seconds=11.5,
            )
            self.assertTrue(original._write_sample(sample))
            original._checkpoint()
            prior_bytes = (original.directory / "samples.jsonl").read_bytes()
            session_id = original.session_id

            resumed = FlightRecorder.from_session(
                original.directory, "gallery #12", "",
                lambda _level, _message: None,
            )

            self.assertEqual(session_id, resumed.session_id)
            self.assertEqual(original.directory, resumed.directory)
            self.assertEqual(original.started_utc, resumed.started_utc)
            self.assertEqual(original.simulator, resumed.simulator)
            self.assertEqual(original.simulator_build, resumed.simulator_build)
            self.assertEqual(original.aircraft, resumed.aircraft)
            self.assertEqual(original.warnings, resumed.warnings)
            self.assertEqual(1, resumed.diagnostics_snapshot()["sample_count"])
            self.assertEqual("approach", resumed.diagnostics_snapshot()["capture_mode"])
            self.assertEqual(1, resumed.diagnostics_snapshot()["detail_samples"])
            self.assertGreater(resumed._elapsed_offset, 12.0)
            self.assertEqual(prior_bytes, (original.directory / "samples.jsonl").read_bytes())

            next_sample = FlightSample(
                session_elapsed_seconds=resumed._elapsed_offset + 1.0,
                recorded_utc="2026-10-18T09:00:13+00:00",
                simulator_elapsed_seconds=12.5,
            )
            self.assertTrue(resumed._write_sample(next_sample))
            rows = (original.directory / "samples.jsonl").read_text(
                encoding="utf-8",
            ).splitlines()
            self.assertEqual(2, len(rows))
            self.assertEqual(prior_bytes.decode("utf-8").strip(), rows[0])
            appended = json.loads(rows[1])["sample"]
            self.assertEqual(
                "application resumed after restart",
                appended["discontinuity_before"],
            )
            self.assertGreater(appended["session_elapsed_seconds"], 12.0)
            # One extra byte is a boundary probe proving both records still
            # consume the unchanged global raw-session storage budget.
            resumed._initialize_storage_budget(
                (original.directory / "samples.jsonl").stat().st_size + 1,
            )
            self.assertEqual(1, resumed._global_remaining_bytes)

    def test_resume_uses_sample_log_after_checkpoint_publication_interruption(
        self,
    ) -> None:
        """Recover a flushed sample without trusting interrupted metadata.

        Returns:
            None: Restart keeps the original session and canonical checkpoint,
                ignores newer staging metadata, and marks the next sample gap.
        """
        with tempfile.TemporaryDirectory() as temporary:
            original = FlightRecorder(
                Path(temporary), "gallery #12", "",
                lambda _level, _message: None,
            )
            original.directory.mkdir(parents=True)
            original._checkpoint()
            metadata_path = original.directory / "session.json"
            staged_path = metadata_path.with_suffix(".json.tmp")
            prior_metadata = metadata_path.read_bytes()
            session_id = original.session_id
            recorded_utc = datetime.now(timezone.utc).isoformat()
            first_sample = FlightSample(
                session_elapsed_seconds=12.0,
                recorded_utc=recorded_utc,
                simulator_elapsed_seconds=11.5,
            )
            self.assertTrue(original._write_sample(first_sample))

            with patch.object(
                Path, "replace",
                side_effect=OSError(
                    "synthetic checkpoint publication interruption",
                ),
            ), self.assertRaisesRegex(OSError, "publication interruption"):
                original._checkpoint(ended=True)

            history_path = original.directory / "samples.jsonl"
            prior_history = history_path.read_bytes()
            staged_metadata = staged_path.read_bytes()
            staged_row = json.loads(staged_metadata.decode("utf-8"))
            self.assertEqual(0, json.loads(prior_metadata)["sample_count"])
            self.assertEqual(1, staged_row["sample_count"])
            self.assertTrue(staged_row["recording_ended"])
            self.assertNotEqual(prior_metadata, staged_metadata)
            self.assertFalse(original._terminal_checkpoint_verified)

            resumed = FlightRecorder.from_session(
                original.directory, "gallery #12", "",
                lambda _level, _message: None,
            )

            self.assertEqual(session_id, resumed.session_id)
            self.assertEqual(1, resumed.diagnostics_snapshot()["sample_count"])
            self.assertEqual(prior_metadata, metadata_path.read_bytes())
            self.assertEqual(staged_metadata, staged_path.read_bytes())
            self.assertEqual(prior_history, history_path.read_bytes())
            recovered_row = json.loads(prior_history.decode("utf-8"))
            self.assertEqual("sample", recovered_row["type"])
            self.assertEqual(
                first_sample.to_dict(), recovered_row["sample"],
            )
            self.assertFalse(resumed._terminal_checkpoint_verified)
            self.assertFalse(resumed.verify_terminal_checkpoint())

            next_sample = FlightSample(
                session_elapsed_seconds=resumed._elapsed_offset + 1.0,
                recorded_utc=datetime.now(timezone.utc).isoformat(),
                simulator_elapsed_seconds=12.5,
            )
            self.assertTrue(resumed._write_sample(next_sample))
            rows = history_path.read_text(encoding="utf-8").splitlines()
            self.assertEqual(2, len(rows))
            self.assertEqual(prior_history.decode("utf-8").strip(), rows[0])
            appended = json.loads(rows[1])["sample"]
            self.assertEqual(
                "application resumed after restart",
                appended["discontinuity_before"],
            )
            self.assertEqual(prior_metadata, metadata_path.read_bytes())
            self.assertEqual(staged_metadata, staged_path.read_bytes())

    def test_resume_restores_only_verified_dense_rollout_capture(self) -> None:
        """Keep dense rollout rows after restart, then return to sparse cruise.

        Returns:
            None: Restores dense capture several seconds into an uninterrupted
                rollout, rejects continuity after a persisted gap, and keeps
                the previous sample bytes exact in both cases.
        """
        with tempfile.TemporaryDirectory() as temporary:
            original = FlightRecorder(
                Path(temporary), "gallery #12", "",
                lambda _level, _message: None,
            )
            original.directory.mkdir(parents=True)
            recorded_utc = datetime.now(timezone.utc).isoformat()
            final_approach = FlightSample(
                session_elapsed_seconds=12.0,
                recorded_utc=recorded_utc,
                agl_m=20.0,
                vertical_speed_mps=-4.0,
                on_ground=False,
            )
            interval = recorder_module.FLIGHT_SAMPLE_INTERVAL_SECONDS
            rollout = [
                FlightSample(
                    session_elapsed_seconds=final_approach.session_elapsed_seconds
                    + index * interval,
                    recorded_utc=recorded_utc,
                    ground_speed_mps=30.0,
                    on_ground=True,
                )
                for index in range(1, RECORDER_RESTART_ROLLOUT_FRAME_COUNT + 1)
            ]
            for sample in (final_approach, *rollout):
                self.assertTrue(original._write_sample(sample))
            original._checkpoint()
            history = original.directory / "samples.jsonl"
            prior_bytes = history.read_bytes()

            resumed = FlightRecorder.from_session(
                original.directory, "gallery #12", "",
                lambda _level, _message: None,
            )
            self.assertEqual(prior_bytes, history.read_bytes())
            persistence = resumed._new_persistence_policy()
            self.assertTrue(persistence.airborne_seen)
            self.assertTrue(persistence.high_resolution)
            self.assertTrue(persistence.rollout_capture_active)

            start = resumed._elapsed_offset + interval
            taxi_intervals = round(
                recorder_module.FLIGHT_ROLLOUT_TAXI_CONFIRM_SECONDS / interval,
            )
            taxi_samples = [
                FlightSample(
                    session_elapsed_seconds=start + index * interval,
                    recorded_utc=recorded_utc,
                    ground_speed_mps=5.0,
                    on_ground=True,
                )
                for index in range(taxi_intervals + 1)
            ]
            persisted = [
                persistence.samples_to_persist(sample)
                for sample in taxi_samples
            ]
            self.assertTrue(all(rows == [sample] for rows, sample in zip(
                persisted[:-1], taxi_samples[:-1],
            )))
            self.assertEqual([taxi_samples[-1]], persisted[-1])
            self.assertFalse(persistence.high_resolution)
            self.assertFalse(persistence.rollout_capture_active)

            after_taxi = FlightSample(
                session_elapsed_seconds=(
                    taxi_samples[-1].session_elapsed_seconds + interval
                ),
                recorded_utc=recorded_utc,
                ground_speed_mps=5.0,
                on_ground=True,
            )
            self.assertEqual([], persistence.samples_to_persist(after_taxi))
            cruise_interval = FlightSample(
                session_elapsed_seconds=(
                    taxi_samples[-1].session_elapsed_seconds
                    + recorder_module.FLIGHT_CRUISE_PERSIST_INTERVAL_SECONDS
                ),
                recorded_utc=recorded_utc,
                ground_speed_mps=5.0,
                on_ground=True,
            )
            self.assertEqual(
                [cruise_interval],
                persistence.samples_to_persist(cruise_interval),
            )
            self.assertEqual(prior_bytes, history.read_bytes())

            late_ground = FlightSample(
                session_elapsed_seconds=rollout[-1].session_elapsed_seconds
                + recorder_module.FLIGHT_CRUISE_PERSIST_INTERVAL_SECONDS,
                recorded_utc=recorded_utc,
                ground_speed_mps=5.0,
                on_ground=True,
            )
            self.assertTrue(original._write_sample(late_ground))
            original._checkpoint()
            sparse_bytes = history.read_bytes()
            ambiguous = FlightRecorder.from_session(
                original.directory, "gallery #12", "",
                lambda _level, _message: None,
            )
            self.assertFalse(ambiguous._new_persistence_policy().high_resolution)
            self.assertEqual(sparse_bytes, history.read_bytes())

    def test_resume_refuses_corrupt_jsonl_without_rewriting_it(self) -> None:
        """Keep incomplete sample history intact for explicit recovery review.

        Returns:
            None: A partial JSONL tail raises a safe error and remains bytewise
                unchanged for later diagnosis.
        """
        with tempfile.TemporaryDirectory() as temporary:
            original = FlightRecorder(
                Path(temporary), "gallery", "", lambda _level, _message: None,
            )
            original.directory.mkdir(parents=True)
            original._checkpoint()
            history = original.directory / "samples.jsonl"
            history.write_bytes(b'{"type":"sample","sample":')
            before = history.read_bytes()

            with self.assertRaisesRegex(ValueError, "sample history"):
                FlightRecorder.from_session(
                    original.directory, "gallery", "",
                    lambda _level, _message: None,
                )

            self.assertEqual(before, history.read_bytes())

    def test_resume_refuses_symlinked_sample_history(self) -> None:
        """Do not follow a redirected JSONL path during session recovery.

        Returns:
            None: The link is refused before reading or rewriting its target.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            original = FlightRecorder(
                root / "sessions", "gallery", "",
                lambda _level, _message: None,
            )
            original.directory.mkdir(parents=True)
            original._write_sample(FlightSample(
                session_elapsed_seconds=1.0,
                recorded_utc="2026-10-18T09:00:01+00:00",
            ))
            original._checkpoint()
            history = original.directory / "samples.jsonl"
            target = root / "external-samples.jsonl"
            target.write_bytes(history.read_bytes())
            history.unlink()
            try:
                history.symlink_to(target)
            except OSError:
                self.skipTest("Symlink creation is unavailable on this runner.")
            target_bytes = target.read_bytes()

            with self.assertRaisesRegex(ValueError, "sample history"):
                FlightRecorder.from_session(
                    original.directory, "gallery", "",
                    lambda _level, _message: None,
                )

            self.assertEqual(target_bytes, target.read_bytes())

    def test_live_display_expires_and_pause_never_exposes_old_values(self) -> None:
        """Keep compact instrument snapshots passive and bounded in freshness.

        Returns:
            None: Fresh acquired values appear without disk persistence; stale,
                paused and stopped recorder states expose no live readings.
        """
        with tempfile.TemporaryDirectory() as temporary:
            recorder = FlightRecorder(Path(temporary), "gallery", "", lambda *_args: None)
            sample = FlightSample(
                session_elapsed_seconds=0.0, recorded_utc="2026-10-18T10:00:00+00:00",
                indicated_airspeed_mps=100.0, altitude_m=3000.0,
                vertical_speed_mps=5.0,
            )
            recorder._latest_sample = sample
            recorder._latest_sample_received = 0.0
            with (
                patch.object(recorder, "is_alive", return_value=True),
                patch("uploader.flight_recorder.time.monotonic", return_value=0.0),
            ):
                self.assertEqual(3000.0, recorder.telemetry_snapshot()["altitude_m"])
                recorder.pause()
                self.assertIsNone(recorder.telemetry_snapshot())
                recorder.resume()
                self.assertIsNone(recorder.telemetry_snapshot())
                recorder._latest_sample = sample
                with patch("uploader.flight_recorder.time.monotonic", return_value=LIVE_TELEMETRY_MAX_AGE_SECONDS + 0.1):
                    self.assertIsNone(recorder.telemetry_snapshot())
                recorder.stop()
                self.assertIsNone(recorder.telemetry_snapshot())

    def test_diagnostics_distinguish_saved_frames_from_paused_recorder(self) -> None:
        """Expose actual durable progress without opening a native connection.

        Returns:
            None: Diagnostics count flushed samples, preserve a failure reason,
                and distinguish paused state from an active worker.
        """
        with tempfile.TemporaryDirectory() as temporary:
            recorder = FlightRecorder(
                Path(temporary), "gallery", "", lambda _level, _message: None
            )
            recorder.directory.mkdir(parents=True)
            recorder.simulator = "Microsoft Flight Simulator 2024"
            sample = FlightSample(
                session_elapsed_seconds=0.0,
                recorded_utc="2026-10-18T09:00:00+00:00",
            )
            self.assertTrue(recorder._write_sample(sample))
            recorder.warnings.append("Core telemetry rejected (7).")
            recorder.pause()
            snapshot = recorder.diagnostics_snapshot()
            self.assertEqual(1, snapshot["sample_count"])
            self.assertTrue(snapshot["paused"])
            self.assertFalse(snapshot["running"])
            self.assertEqual(recorder.simulator, snapshot["simulator"])
            self.assertEqual(recorder.session_id, snapshot["session_id"])
            self.assertEqual(recorder.warnings[-1], snapshot["last_warning"])
            recorder.resume()
            self.assertFalse(recorder.diagnostics_snapshot()["paused"])

    def test_recorder_longhaul_storage_is_sparse_and_keeps_dense_landing(self) -> None:
        """Replay 20 Hz capture through cruise and preserve landing frame detail.

        Returns:
            None: Cruise storage stays bounded and the final landing remains dense.
        """
        policy = _FlightPersistencePolicy()
        persisted: list[FlightSample] = []
        frame_count = int(
            RECORDER_LONG_HAUL_SECONDS / RECORDER_FRAME_INTERVAL_SECONDS
        )
        recorded_utc = "2025-01-01T00:00:00+00:00"
        for index in range(frame_count):
            elapsed = index * RECORDER_FRAME_INTERVAL_SECONDS
            sample = FlightSample(
                session_elapsed_seconds=elapsed,
                recorded_utc=recorded_utc,
                simulator_elapsed_seconds=elapsed,
                agl_m=5000.0,
                on_ground=False,
            )
            persisted.extend(policy.samples_to_persist(sample))
        approach_start = frame_count
        for index in range(RECORDER_APPROACH_FRAME_COUNT):
            elapsed = (
                approach_start + index
            ) * RECORDER_FRAME_INTERVAL_SECONDS
            agl = max(0.0, 300.0 - index * 4.0)
            on_ground = agl == 0.0
            sample = FlightSample(
                session_elapsed_seconds=elapsed,
                recorded_utc=recorded_utc,
                simulator_elapsed_seconds=elapsed,
                agl_m=agl,
                on_ground=on_ground,
            )
            persisted.extend(policy.samples_to_persist(sample))
        persisted_times = [
            sample.session_elapsed_seconds for sample in persisted
        ]
        self.assertLess(len(persisted), 4000)
        self.assertEqual(
            RECORDER_APPROACH_FRAME_COUNT - 1,
            sum(
                left < right and abs(right - left - RECORDER_FRAME_INTERVAL_SECONDS) < 0.0001
                for left, right in zip(
                    persisted_times[-RECORDER_APPROACH_FRAME_COUNT:],
                    persisted_times[-RECORDER_APPROACH_FRAME_COUNT + 1:],
                )
            ),
        )
        self.assertEqual(
            frame_count + RECORDER_APPROACH_FRAME_COUNT - 1,
            int(persisted_times[-1] / RECORDER_FRAME_INTERVAL_SECONDS),
        )

    def test_global_raw_quota_keeps_prior_reports_and_reserves_only_remainder(self) -> None:
        """Measure quota once with a virtual budget instead of large fixture files.

        Returns:
            None: Existing raw sessions consume capacity without being deleted.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary) / "sessions"
            prior = root / "prior"
            prior.mkdir(parents=True)
            (prior / "samples.jsonl").write_text("1234567", encoding="utf-8")
            recorder = FlightRecorder(
                root,
                "gallery",
                "",
                lambda _level, _message: None,
            )
            recorder._initialize_storage_budget(maximum_bytes=10)
            self.assertEqual(3, recorder._global_remaining_bytes)
            self.assertEqual(
                "1234567",
                (prior / "samples.jsonl").read_text(encoding="utf-8"),
            )

    def test_recovery_preserves_optional_frame_fields(self) -> None:
        """Keep optional native telemetry available after offline recovery.

        Returns:
            None: All supported nullable values survive JSONL decoding.
        """
        row: dict[str, object] = {
            "session_elapsed_seconds": 1.0,
            "recorded_utc": "2025-01-01T00:00:00+00:00",
            "wind_velocity_mps": 5.5,
            "wind_direction_deg": 270.0,
            "total_weight_kg": 6200.0,
            "left_brake_position": 0.4,
            "right_brake_position": 0.5,
            "autopilot_master": True,
        }
        recovered = _sample(row)
        self.assertIsNotNone(recovered)
        self.assertEqual(5.5, recovered.wind_velocity_mps)
        self.assertEqual(270.0, recovered.wind_direction_deg)
        self.assertEqual(6200.0, recovered.total_weight_kg)
        self.assertEqual(0.4, recovered.left_brake_position)
        self.assertEqual(0.5, recovered.right_brake_position)
        self.assertTrue(recovered.autopilot_master)

    def test_taxi_is_ignored_and_descent_uses_simulator_clock(self) -> None:
        """Detect one touchdown after takeoff and fit the pre-contact sim-time slope.

        Returns:
            None: Asserts conservative event and bounded-chart output.
        """
        rows = [
            make_sample(
                float(index * TEST_SAMPLE_INTERVAL_SECONDS),
                on_ground=True,
                agl_m=0.0,
                vertical_speed_mps=0.0,
                altitude_m=100.0,
                simulator_elapsed=float(index),
            )
            for index in range(TAXI_SAMPLE_COUNT)
        ]
        approach_start = TAXI_SAMPLE_COUNT
        for offset in range(APPROACH_AIRBORNE_PREROLL_COUNT):
            rows.append(make_sample(
                float(approach_start + offset),
                on_ground=False,
                agl_m=(
                    APPROACH_AIRBORNE_PREROLL_AGL_METRES
                    + APPROACH_FIXTURE_VERTICAL_SPEED_MPS
                    * offset * RECORDER_FRAME_INTERVAL_SECONDS
                ),
                vertical_speed_mps=APPROACH_FIXTURE_VERTICAL_SPEED_MPS,
                altitude_m=(
                    100.0
                    + APPROACH_AIRBORNE_PREROLL_AGL_METRES
                    + APPROACH_FIXTURE_VERTICAL_SPEED_MPS
                    * offset * RECORDER_FRAME_INTERVAL_SECONDS
                ),
                simulator_elapsed=(
                    TAXI_SAMPLE_COUNT
                    + offset * RECORDER_FRAME_INTERVAL_SECONDS
                ),
            ))
        approach_start += APPROACH_AIRBORNE_PREROLL_COUNT
        for index in range(
            approach_start,
            approach_start + LANDING_APPROACH_SAMPLE_COUNT,
        ):
            seconds_before_touch = approach_start + LANDING_APPROACH_SAMPLE_COUNT - index
            agl = float(seconds_before_touch * 0.05 * 4)
            rows.append(make_sample(
                float(index),
                on_ground=False,
                agl_m=agl,
                vertical_speed_mps=APPROACH_FIXTURE_VERTICAL_SPEED_MPS,
                altitude_m=100.0 + agl,
                simulator_elapsed=(
                    TAXI_SAMPLE_COUNT
                    + APPROACH_AIRBORNE_PREROLL_COUNT
                    * RECORDER_FRAME_INTERVAL_SECONDS
                    + (index - approach_start)
                    * RECORDER_FRAME_INTERVAL_SECONDS
                ),
            ))
        touchdown = float(approach_start + LANDING_APPROACH_SAMPLE_COUNT)
        touchdown_simulator_elapsed = (
            APPROACH_AIRBORNE_PREROLL_COUNT + LANDING_APPROACH_SAMPLE_COUNT
        ) * RECORDER_FRAME_INTERVAL_SECONDS + TAXI_SAMPLE_COUNT
        for offset in range(2):
            rows.append(make_sample(
                touchdown + offset,
                on_ground=True,
                agl_m=0.0,
                vertical_speed_mps=-1.0 if offset == 0 else 0.0,
                altitude_m=100.0,
                simulator_elapsed=(
                    touchdown_simulator_elapsed
                    + offset * RECORDER_FRAME_INTERVAL_SECONDS
                ),
            ))
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rows)
            result = analyze_session(directory)
        self.assertEqual(1, len(result.landings))
        self.assertEqual(1, result.landings[0].contact_count)
        self.assertGreater(result.landings[0].descent_rate_fpm or 0.0, 700.0)
        self.assertLess(result.landings[0].descent_rate_fpm or 0.0, 900.0)

    def test_one_ground_flag_frame_is_not_confirmed_touchdown(self) -> None:
        """Reject a single ground flag that is followed by airborne samples.

        Returns:
            None: One low-AGL flag cannot create a landing without confirmation.
        """
        rows = [
            make_sample(
                float(index),
                on_ground=False,
                agl_m=40.0,
                vertical_speed_mps=-1.0,
                altitude_m=500.0,
                simulator_elapsed=float(index),
            )
            for index in range(6)
        ]
        rows.append(make_sample(
            6.0, on_ground=True, agl_m=0.0,
            vertical_speed_mps=-1.0, altitude_m=450.0,
            simulator_elapsed=6.0,
        ))
        rows.extend([
            make_sample(
                float(index),
                on_ground=False,
                agl_m=0.5,
                vertical_speed_mps=-1.0,
                altitude_m=450.0,
                simulator_elapsed=float(index),
            )
            for index in (7, 8, 9)
        ])
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rows)
            result = analyze_session(directory)
        self.assertEqual([], result.landings)

    def test_low_altitude_airborne_flyby_is_not_a_landing(self) -> None:
        """Do not convert low descending AGL into a false touchdown.

        Returns:
            None: Airborne ground-state=false rows produce no contact event.
        """
        rows = [
            make_sample(
                float(index),
                on_ground=False,
                agl_m=max(0.0, 50.0 - index * 5.0),
                vertical_speed_mps=-1.5,
                altitude_m=500.0 - index * 5.0,
                simulator_elapsed=float(index),
            )
            for index in range(11)
        ]
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rows)
            result = analyze_session(directory)
        self.assertEqual([], result.landings)

    def test_rollout_does_not_extend_last_confirmed_contact(self) -> None:
        """Keep landing contact time anchored to touchdown, not taxi parking.

        Returns:
            None: Sustained on-ground frames do not rewrite landing contact time.
        """
        rows = [
            make_sample(
                float(index),
                on_ground=False,
                agl_m=50.0,
                vertical_speed_mps=-1.0,
                altitude_m=500.0,
                simulator_elapsed=float(index),
            )
            for index in range(6)
        ]
        for index in range(6, 20):
            rows.append(make_sample(
                float(index),
                on_ground=True,
                agl_m=0.0,
                vertical_speed_mps=0.0,
                altitude_m=450.0,
                simulator_elapsed=float(index),
            ))
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rows)
            result = analyze_session(directory)
        self.assertEqual(1, len(result.landings))
        self.assertEqual(6.0, result.landings[0].first_contact_elapsed_seconds)
        self.assertEqual(6.0, result.landings[0].last_contact_elapsed_seconds)
        self.assertEqual(1, result.landings[0].contact_count)

    def test_goaround_uses_accumulated_twenty_hz_climb_gain(self) -> None:
        """Detect a sustained climb from its accumulated gain, not per-frame delta.

        Returns:
            None: Replayed approach frames emit one delayed go-around marker.
        """
        rows: list[dict[str, object]] = []
        frame_interval = 0.05
        frame_index = 0

        def add(
            on_ground: bool,
            agl_m: float,
            vertical_speed_mps: float,
            ground_speed_mps: float,
        ) -> None:
            """Append one physically coherent simulator frame.

            Args:
                on_ground (bool): SimConnect ground-state value.
                agl_m (float): Height above ground in metres.
                vertical_speed_mps (float): Vertical speed in metres per second.
                ground_speed_mps (float): Ground speed in metres per second.

            Returns:
                None: Adds one normalized replay row.
            """
            nonlocal frame_index
            elapsed = frame_index * frame_interval
            rows.append(make_sample(
                elapsed,
                on_ground=on_ground,
                agl_m=agl_m,
                vertical_speed_mps=vertical_speed_mps,
                altitude_m=100.0 + agl_m,
                simulator_elapsed=elapsed,
                ground_speed_mps=ground_speed_mps,
            ))
            frame_index += 1

        for _index in range(5):
            add(True, 0.0, 0.0, 0.0)
        for index in range(5):
            add(False, 5.0 + index, 2.0, 60.0)
        for index in range(40):
            add(False, 800.0 - index * 10.0, -2.0, 60.0)
        climb_start_index = frame_index
        for index in range(120):
            add(False, 410.0 + index * 0.1, 2.0, 60.0)
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rows)
            result = analyze_session(directory)
        goarounds = [event for event in result.events if event.phase == "goaround"]
        self.assertEqual(1, len(goarounds))
        self.assertGreaterEqual(
            goarounds[0].elapsed_seconds,
            climb_start_index * frame_interval
            + PHASE_GOAROUND_SUSTAIN_SECONDS,
        )

    def test_airborne_frame_resets_separated_ground_candidates(self) -> None:
        """Require consecutive contact evidence across intermittent airborne frames.

        Returns:
            None: One grounded frame on either side of a strong-air sample is
                insufficient to establish a touchdown.
        """
        rows = [
            make_sample(
                float(index),
                on_ground=False,
                agl_m=50.0,
                vertical_speed_mps=-1.0,
                altitude_m=500.0,
                simulator_elapsed=float(index),
            )
            for index in range(6)
        ]
        rows.append(make_sample(
            6.0, on_ground=True, agl_m=0.0,
            vertical_speed_mps=-1.0, altitude_m=450.0,
            simulator_elapsed=6.0,
        ))
        rows.append(make_sample(
            7.0, on_ground=False, agl_m=4.0,
            vertical_speed_mps=1.0, altitude_m=454.0,
            simulator_elapsed=7.0,
        ))
        rows.append(make_sample(
            8.0, on_ground=True, agl_m=0.0,
            vertical_speed_mps=0.0, altitude_m=450.0,
            simulator_elapsed=8.0,
        ))
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rows)
            result = analyze_session(directory)
        self.assertEqual([], result.landings)

    def test_ground_flag_chatter_does_not_create_bounce(self) -> None:
        """Reject a high-AGL one-frame ground flag as a second touch.

        Returns:
            None: Asserts conservative event and bounded-chart output.
        """
        rows = []
        for index in range(6):
            rows.append(make_sample(
                float(index),
                on_ground=False,
                agl_m=50.0,
                vertical_speed_mps=-1.0,
                altitude_m=500.0,
                simulator_elapsed=float(index),
            ))
        for index in (6, 7):
            rows.append(make_sample(
                float(index),
                on_ground=True,
                agl_m=0.0,
                vertical_speed_mps=0.0,
                altitude_m=450.0,
                simulator_elapsed=float(index),
            ))
        rows.append(make_sample(
            8.0, on_ground=False, agl_m=50.0,
            vertical_speed_mps=0.0, altitude_m=500.0,
            simulator_elapsed=8.0,
        ))
        for index in (9, 10):
            rows.append(make_sample(
                float(index), on_ground=True, agl_m=50.0,
                vertical_speed_mps=0.0, altitude_m=500.0,
                simulator_elapsed=float(index),
            ))
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rows)
            result = analyze_session(directory)
        self.assertEqual(1, len(result.landings))
        self.assertFalse(result.landings[0].bounce_possible)
        self.assertEqual(1, result.landings[0].contact_count)

    def test_contacts_retain_snapshots_rates_and_ground_rollout(self) -> None:
        """Retain each contact frame and only continuous ground-run metrics.

        Returns:
            None: Contact snapshots, derived rates and rollout remain aligned.
        """
        rows: list[dict[str, object]] = []

        def add(
            elapsed: float,
            on_ground: bool,
            agl_m: float,
            vertical_speed_mps: float,
            *,
            latitude_deg: float | None = None,
            contact_metadata: bool = False,
        ) -> None:
            """Append a frame with deterministic clocks and optional contact data.

            Args:
                elapsed (float): Host and simulator elapsed seconds.
                on_ground (bool): SimConnect ground-state signal.
                agl_m (float): Aircraft height above ground in metres.
                vertical_speed_mps (float): Vertical speed in metres per second.
                latitude_deg (float | None): Optional synthetic latitude.
                contact_metadata (bool): Add optional touchdown telemetry.

            Returns:
                None: Adds one replay sample.
            """
            row = make_sample(
                elapsed,
                on_ground=on_ground,
                agl_m=agl_m,
                vertical_speed_mps=vertical_speed_mps,
                altitude_m=100.0 + agl_m,
                latitude_deg=(
                    latitude_deg if latitude_deg is not None else 49.0
                ),
                simulator_elapsed=elapsed,
                ground_speed_mps=60.0 if not on_ground else 8.0,
            )
            values = row["sample"]
            if not isinstance(values, dict):
                return
            if contact_metadata:
                values.update({
                    "indicated_airspeed_mps": 72.0,
                    "pitch_deg": -1.25,
                    "wind_velocity_mps": 6.5,
                    "wind_direction_deg": 245.0,
                })
            rows.append(row)

        frame_interval = 0.05
        for index in range(20):
            elapsed = index * frame_interval
            add(
                elapsed,
                False,
                10.0 - index * 0.35,
                -7.0,
                latitude_deg=49.0 + index * 0.000001,
            )
        add(
            1.0, True, 0.0, -1.0,
            latitude_deg=49.000020,
            contact_metadata=True,
        )
        add(
            1.05, True, 0.0, 0.0,
            latitude_deg=49.000021,
        )
        for index in range(4):
            elapsed = 1.10 + index * frame_interval
            add(
                elapsed, True, 0.0, 0.0,
                latitude_deg=49.000022 + index * 0.00001,
            )
        for index in range(7):
            elapsed = 1.30 + index * frame_interval
            add(
                elapsed,
                False,
                4.0 + index * 1.0,
                2.0,
                latitude_deg=49.000070 + index * 0.000001,
            )
        descent_start = 1.65
        while descent_start <= 3.95:
            agl = 11.0 - (descent_start - 1.65) * 4.0
            add(
                descent_start,
                False,
                agl,
                -4.0,
                latitude_deg=49.000100 + (descent_start - 1.65) * 0.0001,
            )
            descent_start = round(descent_start + frame_interval, 8)
        add(4.0, True, 0.0, -1.0, latitude_deg=49.000340)
        add(4.05, True, 0.0, 0.0, latitude_deg=49.000341)

        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rows)
            result = analyze_session(directory)
        self.assertEqual(1, len(result.landings))
        landing = result.landings[0]
        self.assertEqual(2, landing.contact_count)
        self.assertEqual(2, len(landing.contact_samples))
        self.assertEqual(2, len(landing.contact_descent_rates_fpm))
        first_contact = landing.contact_samples[0]
        self.assertEqual(1.0, first_contact.session_elapsed_seconds)
        self.assertEqual(72.0, first_contact.indicated_airspeed_mps)
        self.assertEqual(-1.25, first_contact.pitch_deg)
        self.assertEqual(6.5, first_contact.wind_velocity_mps)
        second_contact = landing.contact_samples[1]
        self.assertIsNotNone(first_contact.latitude_deg)
        self.assertIsNotNone(second_contact.latitude_deg)
        self.assertGreater(
            second_contact.latitude_deg or 0.0,
            first_contact.latitude_deg or 0.0,
        )
        self.assertIsNotNone(landing.contact_descent_rates_fpm[0])
        self.assertIsNotNone(landing.contact_descent_rates_fpm[1])
        self.assertGreater(landing.rollout_seconds or 0.0, 0.0)
        self.assertLessEqual(landing.rollout_seconds or 0.0, 0.1)
        self.assertGreater(landing.rollout_distance_nm or 0.0, 0.0)
        self.assertLess(landing.rollout_distance_nm or 0.0, 0.001)
        payload = result.to_payload()
        self.assertEqual(2, len(payload["landings"][0]["contact_samples"]))
        json.dumps(payload)

    def test_short_low_rebound_is_possible_bounce_not_an_extra_landing(self) -> None:
        """Join one evidenced brief rebound to the original contact event.

        Returns:
            None: Asserts conservative event and bounded-chart output.
        """
        rows = []
        for index in range(6):
            rows.append(make_sample(
                float(index), on_ground=False, agl_m=10.0,
                vertical_speed_mps=-1.0, altitude_m=110.0,
                simulator_elapsed=float(index),
            ))
        for index in (6, 7):
            rows.append(make_sample(
                float(index), on_ground=True, agl_m=0.0,
                vertical_speed_mps=-1.0, altitude_m=100.0,
                simulator_elapsed=float(index),
            ))
        for index, height in ((8, 5.0), (9, 9.0)):
            rows.append(make_sample(
                float(index), on_ground=False, agl_m=height,
                vertical_speed_mps=2.0, altitude_m=100.0 + height,
                simulator_elapsed=float(index),
            ))
        for index in (10, 11):
            rows.append(make_sample(
                float(index), on_ground=True, agl_m=0.0,
                vertical_speed_mps=0.0, altitude_m=100.0,
                simulator_elapsed=float(index),
            ))
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rows)
            result = analyze_session(directory)
        self.assertEqual(1, len(result.landings))
        self.assertTrue(result.landings[0].bounce_possible)
        self.assertEqual(2, result.landings[0].contact_count)

    def test_goaround_and_discontinuity_do_not_invent_touchdown(self) -> None:
        """Keep high-altitude go-around frames from satisfying ground evidence.

        Returns:
            None: Asserts conservative event and bounded-chart output.
        """
        rows = [
            make_sample(
                float(index), on_ground=False, agl_m=100.0 + index * 20,
                vertical_speed_mps=8.0, altitude_m=500.0 + index * 20,
                simulator_elapsed=float(index),
                discontinuity="simulator resumed" if index == 3 else None,
            )
            for index in range(20)
        ]
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rows)
            result = analyze_session(directory)
        self.assertEqual([], result.landings)

    def test_phase_timeline_and_completion_require_final_landing(self) -> None:
        """Infer phases and call the flight complete only after final ground hold.

        Returns:
            None: Confirms event order, evidence shape and the completion gate.
        """
        rows: list[dict[str, object]] = []

        def add(
            on_ground: bool,
            agl_m: float,
            vertical_speed_mps: float,
            altitude_m: float,
            ground_speed_mps: float,
        ) -> None:
            """Append one synthetic phase sample.

            Args:
                on_ground (bool): SimConnect ground-state value.
                agl_m (float): Height above ground in metres.
                vertical_speed_mps (float): Vertical speed in SI units.
                altitude_m (float): Altitude in metres.
                ground_speed_mps (float): Ground speed in metres per second.

            Returns:
                None: Adds one chronological telemetry row.
            """
            elapsed = float(len(rows))
            rows.append(make_sample(
                elapsed,
                on_ground=on_ground,
                agl_m=agl_m,
                vertical_speed_mps=vertical_speed_mps,
                altitude_m=altitude_m,
                simulator_elapsed=elapsed,
                ground_speed_mps=ground_speed_mps,
            ))

        for _index in range(5):
            add(True, 0.0, 0.0, 100.0, 0.0)
        for _index in range(5):
            add(True, 0.0, 0.0, 100.0, 8.0)
        # Establish airborne evidence, then hold climb through confirmation.
        confirm_ticks = int(PHASE_VERTICAL_CONFIRM_SECONDS / TEST_SAMPLE_INTERVAL_SECONDS)
        for index in range(PHASE_AIRBORNE_CONFIRM_SAMPLES + confirm_ticks):
            add(False, 10.0 + index, 3.0, 110.0 + index, 60.0)
        for _index in range(12):
            add(False, 2000.0, 0.0, 2100.0, 60.0)
        # Include both ends of the confirmation interval before entering approach.
        for index in range(confirm_ticks + 1):
            add(False, 1600.0 - index * 100.0, -3.0, 1700.0 - index * 100.0, 60.0)
        for index in range(3):
            add(False, 500.0 - index * 100.0, -3.0, 600.0 - index * 100.0, 60.0)
        for index in range(3):
            add(False, 15.0 - index * 3.0, -2.0, 115.0 - index * 3.0, 60.0)
        for _index in range(6):
            add(True, 0.0, 0.0, 100.0, 0.0)

        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rows, recording_ended=True)
            result = analyze_session(directory)
        phases = [event.phase for event in result.events]
        self.assertNotIn("preflight", phases)
        for phase in (
            "taxiout", "takeoff", "climb", "cruise",
            "descent", "approach", "flare", "touchdown", "rollout",
            "taxiin", "ended",
        ):
            self.assertIn(phase, phases)
        self.assertTrue(result.completed)
        self.assertEqual(1, len(result.landings))
        self.assertTrue(all(event.evidence for event in result.events))
        self.assertEqual(
            phases,
            [event["phase"] for event in result.to_payload()["events"]],
        )

    def test_report_trims_parked_prefix_before_first_confirmed_pushback(self) -> None:
        """Keep parked samples on disk while dating the report at motion onset.

        Returns:
            None: A spurious groundspeed frame is ignored and the chart,
                duration and distance exclude the half-hour stationary prefix.
        """
        # Half an hour before pushback and six seconds of sustained ground motion.
        parked_seconds, moving_seconds = 30 * 60, 6
        rows = [
            make_sample(
                float(index), on_ground=True, agl_m=0.0,
                vertical_speed_mps=0.0, altitude_m=500.0,
                latitude_deg=49.0 + (index % 2) * 0.000001,
                ground_speed_mps=8.0 if index == 12 else 0.0,
            )
            for index in range(parked_seconds)
        ]
        rows.extend(
            make_sample(
                float(parked_seconds + index), on_ground=True, agl_m=0.0,
                vertical_speed_mps=0.0, altitude_m=500.0,
                latitude_deg=49.0 + index * 0.000018,
                ground_speed_mps=2.0,
            )
            for index in range(moving_seconds + 1)
        )
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rows, recording_ended=True)
            raw_path = directory / "samples.jsonl"
            raw = raw_path.read_bytes()
            result = analyze_session(directory)
            self.assertEqual(raw, raw_path.read_bytes())
        self.assertEqual(float(moving_seconds), result.duration_seconds)
        self.assertEqual(0.0, result.samples[0].session_elapsed_seconds)
        self.assertEqual(moving_seconds + 1, len(result.samples))
        self.assertNotIn("preflight", [event.phase for event in result.events])
        # Six two-metre observations account for about 0.0065 NM.
        self.assertAlmostEqual(0.0065, result.distance_nm, places=4)

    def test_zero_origin_outage_is_missing_but_continuous_crossing_is_valid(self) -> None:
        """Treat a distant zero pair as unavailable and preserve real zeroes.

        Returns:
            None: The resumed trace is split, other signals remain, and a
                plausible crossing of the equator and prime meridian survives.
        """
        for positions, outage in (
            ([(49.0, 14.0), (0.0, 0.0), (0.0, 0.0), (49.0001, 14.0)], True),
            ([(-0.0001, 0.0), (0.0, 0.0), (0.0001, 0.0), (0.0002, 0.0)], False),
        ):
            with self.subTest(outage=outage):
                rows = [
                    make_sample(
                        float(index), on_ground=False, agl_m=500.0,
                        vertical_speed_mps=0.0, altitude_m=1500.0,
                        latitude_deg=lat, longitude_deg=lon,
                    )
                    for index, (lat, lon) in enumerate(positions)
                ]
                with tempfile.TemporaryDirectory() as temporary:
                    directory = Path(temporary)
                    write_session(directory, rows)
                    result = analyze_session(directory)
                if outage:
                    self.assertIsNone(result.samples[1].latitude_deg)
                    self.assertIsNone(result.samples[2].longitude_deg)
                    self.assertEqual(1500.0, result.samples[1].altitude_m)
                    self.assertEqual("simulator position resumed", result.samples[3].discontinuity_before)
                    self.assertIsNone(result.distance_nm)
                    self.assertTrue(any("unavailable simulator position" in warning
                                        for warning in result.warnings))
                else:
                    self.assertEqual((0.0, 0.0), (
                        result.samples[1].latitude_deg, result.samples[1].longitude_deg,
                    ))
                    self.assertIsNotNone(result.distance_nm)

    def test_short_vertical_excursions_do_not_split_cruise(self) -> None:
        """Replay the same level-flight disturbances at both recorder cadences.

        Returns:
            None: Verifies contiguous evidence and the onset of sustained phases.
        """
        # Type: tuple[tuple[float, float | None], ...]; Units: seconds and m/s.
        # Scope: this replay. Consumers: the synthetic saved-session builder.
        # Rationale: 12 seconds settles cruise, a three-second dip or gap
        # interrupts evidence, and eight seconds confirms vertical motion.
        segments = (
            (12.0, 0.0), (3.0, 2.0), (3.0, None), (3.0, 2.0), (3.0, -3.0),
            (12.0, 0.0), (8.0, 3.0), (12.0, 0.0), (8.0, -3.0),
        )
        for cadence in (TEST_SAMPLE_INTERVAL_SECONDS, RECORDER_FRAME_INTERVAL_SECONDS):
            with self.subTest(cadence=cadence):
                rows: list[dict[str, object]] = []
                frame = 0
                agl = 2000.0  # Stay above the approach boundary in this replay.
                for duration, vertical in segments:
                    frames = round(duration / cadence)
                    if vertical is None:
                        frame += frames
                        continue
                    for _index in range(frames):
                        elapsed = frame * cadence
                        rows.append(make_sample(
                            elapsed, on_ground=False, agl_m=agl,
                            vertical_speed_mps=vertical, altitude_m=agl,
                            simulator_elapsed=elapsed,
                        ))
                        frame += 1
                        agl += vertical * cadence
                with tempfile.TemporaryDirectory() as temporary:
                    directory = Path(temporary)
                    write_session(directory, rows, recording_ended=True)
                    result = analyze_session(directory)
                events = [event for event in result.events
                          if event.phase in {"cruise", "climb", "descent"}]
                self.assertEqual(["cruise", "climb", "cruise", "descent"],
                                 [event.phase for event in events])
                # Seconds 36 and 56 are the starts of the two eight-second legs.
                self.assertEqual((36.0, 56.0),
                                 (events[1].elapsed_seconds, events[3].elapsed_seconds))

    def test_midflight_stop_is_partial_and_touch_and_go_is_explicit(self) -> None:
        """Keep a stopped airborne session partial and label a later liftoff.

        Returns:
            None: Checks completion and touch-and-go event evidence.
        """
        rows: list[dict[str, object]] = []
        for index in range(5):
            rows.append(make_sample(
                float(index), on_ground=False, agl_m=10.0 + index,
                vertical_speed_mps=3.0, altitude_m=110.0 + index,
                simulator_elapsed=float(index),
            ))
        for index in (5, 6, 7):
            rows.append(make_sample(
                float(index), on_ground=True, agl_m=0.0,
                vertical_speed_mps=0.0, altitude_m=100.0,
                simulator_elapsed=float(index),
            ))
        for index in range(8, 15):
            height = float(index - 7)
            rows.append(make_sample(
                float(index), on_ground=False, agl_m=height,
                vertical_speed_mps=2.0, altitude_m=100.0 + height,
                simulator_elapsed=float(index),
            ))
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rows, recording_ended=True)
            result = analyze_session(directory)
        self.assertFalse(result.completed)
        self.assertIn("touchandgo", [event.phase for event in result.events])
        self.assertEqual("ended", result.events[-1].phase)

    def test_landing_rollout_does_not_generate_a_rejected_takeoff(self) -> None:
        """Keep observed post-contact deceleration in the landing lifecycle.

        Returns:
            None: A confirmed landing followed by high-speed rollout and taxi
                produces touchdown/rollout without a false rejected-takeoff event.
        """
        # Fixed-altitude airborne and ground rows explicitly use zero V/S;
        # this vector isolates lifecycle classification from descent-rate fitting.
        rows = [make_sample(
            float(index), on_ground=False, agl_m=50.0, altitude_m=150.0,
            vertical_speed_mps=0.0,
            ground_speed_mps=60.0, simulator_elapsed=float(index),
        ) for index in range(4)]
        rows.extend(make_sample(
            float(index), on_ground=True, agl_m=0.0, altitude_m=100.0,
            vertical_speed_mps=0.0,
            ground_speed_mps=60.0 if index < 9 else 5.0,
            simulator_elapsed=float(index),
        ) for index in range(4, 18))
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rows, recording_ended=True)
            result = analyze_session(directory)
        self.assertEqual(1, len(result.landings))
        self.assertNotIn("rejectedtakeoff", [event.phase for event in result.events])

    def test_rejected_takeoff_and_goaround_are_evidence_gated(self) -> None:
        """Label high-speed aborted ground roll and corroborated go-around.

        Returns:
            None: Confirms distinct exceptional phase markers.
        """
        rejected_rows = [
            make_sample(
                float(index), on_ground=True, agl_m=0.0,
                vertical_speed_mps=0.0, altitude_m=100.0,
                simulator_elapsed=float(index), ground_speed_mps=40.0,
            )
            for index in range(5)
        ]
        rejected_rows.extend(
            make_sample(
                float(index), on_ground=True, agl_m=0.0,
                vertical_speed_mps=0.0, altitude_m=100.0,
                simulator_elapsed=float(index), ground_speed_mps=0.0,
            )
            for index in range(5, 11)
        )
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rejected_rows, recording_ended=True)
            rejected = analyze_session(directory)
        self.assertFalse(rejected.completed)
        self.assertIn("rejectedtakeoff", [event.phase for event in rejected.events])

        goaround_rows = [
            make_sample(
                float(index), on_ground=False, agl_m=500.0 - index,
                vertical_speed_mps=-3.0, altitude_m=600.0 - index,
                simulator_elapsed=float(index),
            )
            for index in range(5)
        ]
        goaround_rows.extend(
            make_sample(
                float(index), on_ground=False,
                agl_m=500.0 + (index - 5) * 10.0,
                vertical_speed_mps=3.0, altitude_m=600.0 + (index - 5) * 10.0,
                simulator_elapsed=float(index),
            )
            for index in range(5, 12)
        )
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, goaround_rows, recording_ended=True)
            goaround = analyze_session(directory)
        self.assertFalse(goaround.completed)
        self.assertIn("goaround", [event.phase for event in goaround.events])

    def test_live_activity_emits_only_stable_changes(self) -> None:
        """Emit concise activity updates after stable recorded telemetry.

        Returns:
            None: Confirms repeated samples produce one phase-change notice.
        """
        emitted: list[tuple[str, str]] = []
        with tempfile.TemporaryDirectory() as temporary:
            recorder = FlightRecorder(
                Path(temporary),
                "test-gallery",
                "",
                lambda level, message: emitted.append((level, message)),
            )
            for index in range(5):
                recorder._emit_phase_change(FlightSample(
                    session_elapsed_seconds=float(index),
                    recorded_utc="2026-01-01T00:00:00+00:00",
                    ground_speed_mps=0.0,
                    on_ground=True,
                ))
        self.assertEqual(1, len(emitted))
        self.assertIn("Flight activity: ground.", emitted[0][1])

    def test_plot_reduction_carries_omitted_discontinuities_forward(self) -> None:
        """Keep a break visible when both bounded reducers omit its source row.

        Returns:
            None: A chart consumer can still separate discontinuous segments.
        """
        rows = [
            make_sample(
                float(index),
                on_ground=False,
                agl_m=100.0,
                vertical_speed_mps=0.0,
                altitude_m=1000.0,
                simulator_elapsed=float(index),
                discontinuity=(
                    "simulator resumed" if index == 3 else None
                ),
            )
            for index in range(ANALYSIS_SAMPLE_WINDOW + 2)
        ]
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rows)
            result = analyze_session(directory)
        markers = [
            sample.discontinuity_before for sample in result.samples
            if sample.discontinuity_before
        ]
        self.assertIn("simulator resumed", markers)
        self.assertLessEqual(len(result.samples), 2000)

    def test_new_landing_resets_prior_taxi_rollout_confirmation(self) -> None:
        """Start a fresh rollout after taxi and a separately confirmed flight.

        Returns:
            None: Prior taxi confirmation does not suppress the second rollout.
        """
        rows: list[dict[str, object]] = []
        frame_interval = 0.05
        frame_index = 0

        def add(
            on_ground: bool,
            agl_m: float,
            vertical_speed_mps: float,
            ground_speed_mps: float,
        ) -> None:
            """Append one consistent synthetic recorder frame.

            Args:
                on_ground (bool): SimConnect ground-state value.
                agl_m (float): Height above ground in metres.
                vertical_speed_mps (float): Vertical speed in metres per second.
                ground_speed_mps (float): Groundspeed in metres per second.

            Returns:
                None: Adds the current frame to the replay.
            """
            nonlocal frame_index
            elapsed = frame_index * frame_interval
            rows.append(make_sample(
                elapsed,
                on_ground=on_ground,
                agl_m=agl_m,
                vertical_speed_mps=vertical_speed_mps,
                altitude_m=100.0 + agl_m,
                latitude_deg=49.0 + frame_index * 0.000001,
                simulator_elapsed=elapsed,
                ground_speed_mps=ground_speed_mps,
            ))
            frame_index += 1

        for index in range(20):
            add(False, 10.0 - index * 0.35, -7.0, 60.0)
        add(True, 0.0, -1.0, 5.0)
        add(True, 0.0, 0.0, 5.0)
        for _index in range(70):
            add(True, 0.0, 0.0, 5.0)
        for index in range(8):
            add(False, 4.0 + index * 4.0, 2.0, 60.0)
        for index in range(78):
            add(False, 32.0 - index * 0.4, -8.0, 60.0)
        add(True, 0.0, -1.0, 5.0)
        add(True, 0.0, 0.0, 5.0)
        for _index in range(10):
            add(True, 0.0, 0.0, 5.0)

        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rows)
            result = analyze_session(directory)
        self.assertEqual(2, len(result.landings))
        self.assertGreater(result.landings[0].rollout_seconds or 0.0, 2.5)
        self.assertGreater(result.landings[1].rollout_seconds or 0.0, 0.3)

    def test_rollout_stops_after_sustained_taxi_and_uses_simulator_time(self) -> None:
        """Measure only continuous ground run before a taxi/parking segment.

        Returns:
            None: Parking duration and distance do not extend rollout metrics.
        """
        rows: list[dict[str, object]] = []
        frame_interval = 0.05
        frame_index = 0

        def add(on_ground: bool, ground_speed: float) -> None:
            """Append a frame with shared host and simulator clocks.

            Args:
                on_ground (bool): SimConnect ground-state signal.
                ground_speed (float): Aircraft groundspeed in metres per second.

            Returns:
                None: Adds one replay sample.
            """
            nonlocal frame_index
            elapsed = frame_index * frame_interval
            rows.append(make_sample(
                elapsed,
                on_ground=on_ground,
                agl_m=0.0 if on_ground else 20.0,
                vertical_speed_mps=0.0,
                altitude_m=100.0 if on_ground else 120.0,
                latitude_deg=49.0 + frame_index * 0.000001,
                simulator_elapsed=elapsed,
                ground_speed_mps=ground_speed,
            ))
            frame_index += 1

        for _index in range(6):
            add(False, 60.0)
        for _index in range(2):
            add(True, 5.0)
        for _index in range(140):
            add(True, 5.0)
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rows)
            result = analyze_session(directory)
        self.assertEqual(1, len(result.landings))
        landing = result.landings[0]
        self.assertGreater(landing.rollout_seconds or 0.0, 2.5)
        self.assertLessEqual(
            landing.rollout_seconds or 0.0,
            ROLLOUT_TAXI_CONFIRM_SECONDS + 0.2,
        )
        self.assertLess(landing.rollout_distance_nm or 0.0, 0.005)

    def test_analysis_payload_retains_server_version_provenance(self) -> None:
        """Expose recorded OPEN build identity separately from simulator label.

        Returns:
            None: Payload carries its schema and API/server version fields.
        """
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(
                directory,
                [],
                simulator_build="11.0.282174.999 / SimConnect 11.0.62651.3",
            )
            result = analyze_session(directory)
        payload = result.to_payload()
        self.assertEqual(ANALYSIS_VERSION, payload["analysis_version"])
        self.assertEqual(
            "11.0.282174.999 / SimConnect 11.0.62651.3",
            payload["simulator_build"],
        )

    def test_long_haul_retains_final_touchdown_after_plot_reduction(self) -> None:
        """Analyze all landing events before reducing a long plot to its point cap.

        Returns:
            None: Asserts conservative event and bounded-chart output.
        """
        rows = [
            make_sample(
                float(index * TEST_SAMPLE_INTERVAL_SECONDS),
                on_ground=False,
                agl_m=100.0,
                vertical_speed_mps=0.0,
                altitude_m=1000.0,
                latitude_deg=49.0 + index * 0.000001,
                simulator_elapsed=float(index),
            )
            for index in range(LONG_HAUL_SAMPLE_COUNT)
        ]
        touch_time = float(LONG_HAUL_SAMPLE_COUNT)
        for index in (LONG_HAUL_SAMPLE_COUNT, LONG_HAUL_SAMPLE_COUNT + 1):
            rows.append(make_sample(
                float(index), on_ground=True, agl_m=0.0,
                vertical_speed_mps=-1.0, altitude_m=1000.0,
                latitude_deg=49.1, simulator_elapsed=float(index),
            ))
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            write_session(directory, rows)
            result = analyze_session(directory)
        self.assertEqual(1, len(result.landings))
        self.assertEqual(touch_time, result.landings[0].first_contact_elapsed_seconds)
        self.assertLessEqual(len(result.samples), 2000)
        self.assertEqual(float(LONG_HAUL_SAMPLE_COUNT + 1), result.samples[-1].session_elapsed_seconds)


if __name__ == "__main__":
    unittest.main()
