# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/flight_recorder.py
# Module Type: Flight Recording Service
# Purpose: Record optional read-only simulator observations to durable sessions.
# Responsibilities:
#   - Own the recorder thread and append bounded JSONL checkpoints.
#   - Recover incomplete sessions through the shared analysis model.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Background frame-sampled flight recording with durable JSONL checkpoints."""
import json
import os
import stat
from collections import deque
import logging
import math
import threading
import time
import uuid
from datetime import datetime, timezone
from pathlib import Path
from typing import Callable

from uploader.flight_data import (
    AIRBORNE_AGL_MINIMUM_METRES,
    AIRBORNE_GROUND_SPEED_MINIMUM_MPS,
    PHASE_AIRBORNE_CONFIRM_SAMPLES,
    PHASE_APPROACH_AGL_METRES,
    PHASE_CLIMB_MINIMUM_MPS,
    PHASE_DESCENT_MAXIMUM_MPS,
    TELEPORT_DISTANCE_LIMIT_NM,
    FlightAnalysis,
    FlightSample,
    _sample,
    analyze_session,
)
from uploader.simconnect_flight import SimConnectFlightClient
from uploader.localization import gettext_noop
from uploader.windows_game_processes import msfs_running
from uploader.windows_file_identity import FILE_ATTRIBUTE_REPARSE_POINT

# Initial wait after a disconnected simulator or open failure.
# Type: float. Units: seconds. Scope: consecutive connection failures.
# Consumers: FlightRecorder.run. Rationale: avoid repeated native loader attempts.
FLIGHT_RECONNECT_INITIAL_SECONDS = 2.0
# Maximum wait between retries while the simulator remains unavailable.
# Type: float. Units: seconds. Scope: consecutive connection failures.
# Consumers: FlightRecorder.run. Rationale: bounded quiet recovery without busy spin.
FLIGHT_RECONNECT_MAX_SECONDS = 30.0
# Retry failed native close while retaining the recorder's real owner.
# Type: float. Units: seconds. Scope: one flight recorder closing one handle.
# Consumers: FlightRecorder.run. Rationale: retry transient close failures
# without releasing native ownership or spinning the recorder loop.
FLIGHT_NATIVE_CLOSE_RETRY_INITIAL_SECONDS = 1.0
# Bound the delay between retries of the same unconfirmed native close.
# Type: float. Units: seconds. Scope: one flight recorder closing one handle.
# Consumers: FlightRecorder.run. Rationale: preserve physical ownership while
# limiting wakeups if the simulator remains unavailable.
FLIGHT_NATIVE_CLOSE_RETRY_MAX_SECONDS = 30.0
# Limit accepted frame samples to twenty per second; SimConnect supplies the
# newest core packet from a bounded queue drain at this requested cadence.
# Type: float. Units: seconds. Scope: one recorder thread.
# Consumers: FlightRecorder.run. Rationale: preserve touchdown evidence while
# bounding file growth below the simulator's native visual-frame frequency.
FLIGHT_SAMPLE_INTERVAL_SECONDS = 0.05
# Require uninterrupted dense persisted rows before restoring rollout capture.
# Type: float. Units: seconds. Scope: one resumed flight session.
# Consumers: FlightRecorder.from_session.
# Rationale: three acquisition intervals tolerate scheduling jitter while
# excluding the ordinary one-second cruise samples.
FLIGHT_RESUME_DENSE_GAP_LIMIT_SECONDS = FLIGHT_SAMPLE_INTERVAL_SECONDS * 3.0
# Require several observations after a proven airborne-to-ground transition.
# Type: int. Units: samples. Scope: verified rollout capture on resume.
# Consumers: FlightRecorder.from_session.
# Rationale: three dense ground observations exclude an isolated ground row.
FLIGHT_RESUME_ROLLOUT_GROUND_SAMPLES = 3
# Expire compact live readings when acquisition stalls rather than show stale
# instrument values as current flight data.
# Type: float. Units: seconds. Scope: recorder telemetry display snapshot.
# Consumers: FlightRecorder.telemetry_snapshot and FlightUI.refresh_telemetry.
# Rationale: three seconds tolerates dispatch jitter and bounds stale display.
LIVE_TELEMETRY_MAX_AGE_SECONDS = 3.0
# Treat this host elapsed gap as a pause or lost cadence.
# Type: float. Units: seconds. Scope: consecutive samples.
# Consumers: FlightRecorder._discontinuity.
# Rationale: large gaps cannot prove continuous trajectory.
FLIGHT_GAP_LIMIT_SECONDS = 5.0
# Force session metadata checkpoint at this sample count.
# Type: int. Units: samples. Scope: one active session.
# Consumers: FlightRecorder._write_sample. Rationale: bound crash recovery loss.
CHECKPOINT_SAMPLE_INTERVAL = 100
# Keep five seconds of raw frames before approach trigger for touchdown evidence.
# Type: int. Units: samples. Scope: one recorder process.
# Consumers: FlightRecorder.run. Rationale: recover short pre-contact windows.
FLIGHT_RAW_RING_SAMPLES = 100
# Persist only each one-second cruise observation after acquisition at 20 Hz.
# Type: float. Units: seconds. Scope: stable high-altitude flight.
# Consumers: FlightRecorder.run. Rationale: keep multi-hour sessions bounded.
FLIGHT_CRUISE_PERSIST_INTERVAL_SECONDS = 1.0
# Enter high-resolution persistence near the surface.
# Type: float. Units: metres AGL. Scope: one flight session.
# Consumers: FlightRecorder.run. Rationale: preserve approach and touchdown evidence.
FLIGHT_APPROACH_CAPTURE_AGL_METRES = 300.0
# Return to sparse cruise persistence after a climb away from an approach.
# Type: float. Units: metres AGL. Scope: approach/go-around detection.
# Consumers: FlightRecorder.run. Rationale: keep go-around capture bounded.
FLIGHT_APPROACH_EXIT_AGL_METRES = 500.0
# Purpose: Explicitly arm the final-approach detail latch before touchdown.
# Type: float; Units: metres AGL; Scope: one approach.
# Consumers: _FlightPersistencePolicy. Rationale: 30.48 m is 100 ft; descent
# here retains every acquired frame through landing, including slow rollout.
FLIGHT_FINAL_APPROACH_AGL_METRES = 30.48
# Purpose: Recognize sustained taxi speed after a landing without runway data.
# Type: float; Units: metres/second; Scope: dense rollout retention.
# Consumers: _FlightPersistencePolicy. Rationale: 15 kt is a conservative proxy
# for leaving the landing roll, never a claimed runway-exit detection.
FLIGHT_ROLLOUT_TAXI_MPS = 15.0 / 1.9438444924406
# Purpose: Avoid ending dense retention on a brief slow or false ground frame.
# Type: float; Units: seconds; Scope: post-contact taxi state.
# Consumers: _FlightPersistencePolicy. Rationale: ten seconds of consecutive
# on-ground taxi-speed observations confirm the transition to normal retention.
FLIGHT_ROLLOUT_TAXI_CONFIRM_SECONDS = 10.0
# Global ceiling for raw flight samples; existing PDFs are excluded.
# Type: int. Units: bytes. Scope: one recorder storage root.
# Consumers: FlightRecorder._initialize_storage_budget and _write_sample.
# Rationale: retain every report while bounding aggregate raw-session storage.
MAX_GLOBAL_RAW_SESSION_BYTES = 2147483648
# Maximum raw bytes retained in one session.
# Type: int. Units: bytes. Scope: one session directory.
# Consumers: FlightRecorder._write_sample. Rationale: hard bound on disk usage.
MAX_SESSION_BYTES = 268435456
# Refuse oversized or unbounded resume metadata before decoding it.
# Type: int. Units: bytes. Scope: one resumed session.json document.
# Consumers: FlightRecorder.from_session. Rationale: metadata is tiny and the
# cap keeps local recovery independent of attacker-controlled file allocation.
FLIGHT_RESUME_METADATA_MAX_BYTES = 1024 * 1024
# Bound in-memory warning evidence.
# Type: int. Units: messages. Scope: one recording session.
# Consumers: FlightRecorder._checkpoint and run.
# Rationale: repeated errors cannot grow metadata indefinitely.
MAX_SESSION_WARNINGS = 100
# Bound finalization wait before refusing analysis of an active writer.
# Type: float. Units: seconds. Scope: explicit finalize call.
# Consumers: FlightRecorder.finalize.
# Rationale: never read a concurrently appended JSONL file.
FLIGHT_FINALIZE_WAIT_SECONDS = 15.0
EARTH_RADIUS_NM = 3440.065


def _canonical_session_id(value: str) -> bool:
    """Recognize the exact lower-case UUID hex identity used for sessions.

    Args:
        value (str): Persisted directory name or explicit resumed identity.

    Returns:
        bool: True only when the value is the canonical UUID `.hex` form.
    """
    try:
        return uuid.UUID(value).hex == value
    except ValueError:
        return False


class _FlightPersistencePolicy:
    """Bound raw frame retention while preserving approach and contact detail."""

    def __init__(self, *, rollout_elapsed: float | None = None) -> None:
        """Create the pre-event buffer and establish the initial cadence.

        Args:
            rollout_elapsed (float | None): Last elapsed seconds in verified
                dense rollout history, or None for a fresh sparse policy.

        Returns:
            None: The policy is ready for chronological raw frame input.
        """
        self.raw_ring: deque[FlightSample] = deque(
            maxlen=FLIGHT_RAW_RING_SAMPLES
        )
        resumed_rollout = rollout_elapsed is not None
        self.airborne_seen = resumed_rollout
        self.high_resolution = resumed_rollout
        self.last_cruise_persist = (
            -FLIGHT_CRUISE_PERSIST_INTERVAL_SECONDS
            if rollout_elapsed is None else rollout_elapsed
        )
        self.rollout_capture_active = resumed_rollout
        self.rollout_capture_done = resumed_rollout
        self.final_approach = False
        self.taxi_since: float | None = None
        self.last_persisted_elapsed = -1.0 if rollout_elapsed is None else rollout_elapsed

    def samples_to_persist(self, sample: FlightSample) -> list[FlightSample]:
        """Choose durable frames for one newly acquired simulator observation.

        Args:
            sample (FlightSample): New 20 Hz user-aircraft observation.

        Returns:
            list[FlightSample]: Zero or more frames to append in chronological
                order; every acquired approach/landing frame is retained until
                sustained taxi speed or a climb away. No 20 Hz frame is thinned.
        """
        self.raw_ring.append(sample)
        if (
            sample.on_ground is False
            or (
                sample.agl_m is not None
                and sample.agl_m > AIRBORNE_AGL_MINIMUM_METRES
            )
        ):
            self.airborne_seen = True
        near_surface = (
            sample.agl_m is not None
            and sample.agl_m <= FLIGHT_APPROACH_CAPTURE_AGL_METRES
            and self.airborne_seen
            and sample.on_ground is not True
        )
        touchdown = self.airborne_seen and sample.on_ground is True
        if sample.on_ground is False:
            self.rollout_capture_done = False
            self.taxi_since = None
        if (
            sample.on_ground is False and sample.agl_m is not None
            and sample.agl_m <= FLIGHT_FINAL_APPROACH_AGL_METRES
            and sample.vertical_speed_mps is not None
            and sample.vertical_speed_mps < 0.0
        ):
            self.final_approach = True
        if (
            touchdown and not self.rollout_capture_active
            and not self.rollout_capture_done
        ):
            self.rollout_capture_active = True
            self.rollout_capture_done = True
        if self.rollout_capture_active:
            if (
                sample.on_ground is True and sample.ground_speed_mps is not None
                and sample.ground_speed_mps <= FLIGHT_ROLLOUT_TAXI_MPS
                and not sample.discontinuity_before
            ):
                if self.taxi_since is None:
                    self.taxi_since = sample.session_elapsed_seconds
                if (
                    sample.session_elapsed_seconds - self.taxi_since
                    >= FLIGHT_ROLLOUT_TAXI_CONFIRM_SECONDS
                ):
                    self.high_resolution = False
                    self.rollout_capture_active = False
                    self.final_approach = False
            else:
                self.taxi_since = None
        if (
            self.high_resolution
            and sample.on_ground is False
            and sample.agl_m is not None
            and sample.agl_m > FLIGHT_APPROACH_EXIT_AGL_METRES
        ):
            self.high_resolution = False
            self.rollout_capture_active = False
            self.final_approach = False
            self.taxi_since = None
        preserve_rollout = self.rollout_capture_active
        persisted: list[FlightSample] = []
        if near_surface or preserve_rollout:
            if not self.high_resolution:
                persisted = [
                    buffered
                    for buffered in self.raw_ring
                    if buffered.session_elapsed_seconds
                    > self.last_persisted_elapsed
                ]
                self.high_resolution = True
            else:
                persisted = [sample]
        elif not self.high_resolution and (
            sample.session_elapsed_seconds - self.last_cruise_persist
            >= FLIGHT_CRUISE_PERSIST_INTERVAL_SECONDS
        ):
            persisted = [sample]
            self.last_cruise_persist = sample.session_elapsed_seconds
        elif self.high_resolution:
            persisted = [sample]
        if persisted:
            self.last_persisted_elapsed = persisted[-1].session_elapsed_seconds
        return persisted


class FlightRecorder(threading.Thread):
    """Record a session independently from screenshot and upload workers."""

    def __init__(
        self,
        directory: Path,
        gallery_identity: str,
        dll_path: str,
        emit: Callable[[str, str], None],
        *,
        _session_id: str | None = None,
    ) -> None:
        """Create an idle durable recorder for one gallery identity.

        Args:
            directory (Path): Parent where the session directory is created.
            gallery_identity (str): Non-secret stable gallery label.
            dll_path (str): Optional explicit SimConnect.dll path.
            emit (Callable[[str, str], None]): Thread-safe level/message sink.
            _session_id (str | None): Internal validated session ID for a
                resumed session; None creates a new session ID.

        Returns:
            None: Initializes but does not start the worker.
        """
        super().__init__(name="FlightRecorder", daemon=True)
        self.gallery_identity = gallery_identity
        self.dll_path = dll_path
        self.emit = emit
        if (_session_id is not None
                and not _canonical_session_id(_session_id)):
            raise ValueError("Flight session identity is invalid.")
        self.session_id = _session_id or uuid.uuid4().hex
        self.directory = Path(directory) / self.session_id
        self.stop_event = threading.Event()
        self.pause_event = threading.Event()
        self.started_monotonic: float | None = None
        self.started_utc = datetime.now(timezone.utc).isoformat()
        self.simulator = "unknown"
        self.simulator_build: str | None = None
        self.aircraft: str | None = None
        self.completed = False
        self._terminal_checkpoint_verified = False
        self._terminal_checkpoint_payload: dict[str, object] | None = None
        self.warnings: list[str] = []
        self._sample_count = 0
        self._capture_mode = "normal"
        self._detail_sample_count = 0
        self._detail_max_gap_seconds = 0.0
        self._global_remaining_bytes = MAX_GLOBAL_RAW_SESSION_BYTES
        self._last_sample: FlightSample | None = None
        self._latest_sample: FlightSample | None = None
        self._latest_sample_received: float | None = None
        self._last_simulator_elapsed: float | None = None
        self._last_utc: datetime | None = None
        self._elapsed_offset = 0.0
        self._checkpoint_lock = threading.Lock()
        self._sample_admission_lock = threading.Lock()
        self._admitted_sample_batches = 0
        self._stopped_with_admitted_samples = False
        self._pending_discontinuity: str | None = None
        self._activity_candidate: str | None = None
        self._activity_candidate_count = 0
        self._activity_phase: str | None = None
        self._verified_rollout_elapsed: float | None = None

    @classmethod
    def from_session(
        cls, session_directory: Path, gallery_identity: str, dll_path: str,
        emit: Callable[[str, str], None],
    ) -> "FlightRecorder":
        """Restore one incomplete recorder without creating a new identity.

        Args:
            session_directory (Path): Existing owned session folder containing
                session.json and optional samples.jsonl.
            gallery_identity (str): Exact non-secret label expected for the
                original gallery or upload endpoint.
            dll_path (str): Optional explicit SimConnect.dll path for resuming.
            emit (Callable[[str, str], None]): Thread-safe level/message sink.

        Returns:
            FlightRecorder: Idle recorder continuing the same UUID and sample
                sequence, ready for the caller to start after plan admission.

        Raises:
            ValueError: Metadata, identity, paths or sample history is unsafe.
            OSError: A required session file cannot be inspected safely.
        """
        directory = Path(session_directory)
        try:
            directory_info = directory.lstat()
            if (not stat.S_ISDIR(directory_info.st_mode)
                    or stat.S_ISLNK(directory_info.st_mode)
                    or (getattr(directory_info, "st_file_attributes", 0)
                        & FILE_ATTRIBUTE_REPARSE_POINT)):
                raise ValueError("Flight session path is redirected.")
            if not _canonical_session_id(directory.name):
                raise ValueError("Flight session identity is invalid.")
            metadata_path = directory / "session.json"
            metadata_info = metadata_path.lstat()
            if (not stat.S_ISREG(metadata_info.st_mode)
                    or stat.S_ISLNK(metadata_info.st_mode)
                    or (getattr(metadata_info, "st_file_attributes", 0)
                        & FILE_ATTRIBUTE_REPARSE_POINT)
                    or metadata_info.st_size > FLIGHT_RESUME_METADATA_MAX_BYTES):
                raise ValueError("Flight session metadata needs review.")
            with metadata_path.open("rb") as stream:
                opened_metadata_info = os.fstat(stream.fileno())
                if not os.path.samestat(metadata_info, opened_metadata_info):
                    raise ValueError("Flight session metadata changed during recovery.")
                metadata_bytes = stream.read(FLIGHT_RESUME_METADATA_MAX_BYTES + 1)
                final_metadata_info = os.fstat(stream.fileno())
            named_metadata_info = metadata_path.lstat()
            if (len(metadata_bytes) != metadata_info.st_size
                    or not os.path.samestat(opened_metadata_info, final_metadata_info)
                    or not os.path.samestat(final_metadata_info, named_metadata_info)
                    or metadata_info.st_mtime_ns != final_metadata_info.st_mtime_ns):
                raise ValueError("Flight session metadata changed during recovery.")
            metadata = json.loads(metadata_bytes.decode("utf-8"))
        except (OSError, UnicodeError, json.JSONDecodeError, RecursionError):
            raise ValueError("Flight session metadata needs review.") from None
        if not isinstance(metadata, dict):
            raise ValueError("Flight session metadata needs review.")
        started_utc = metadata.get("started_utc")
        try:
            started_time = datetime.fromisoformat(started_utc)
        except (TypeError, ValueError):
            raise ValueError("Flight session start time needs review.") from None
        if (type(metadata.get("schema_version")) is not int
                or metadata.get("schema_version") != 1
                or metadata.get("session_id") != directory.name
                or metadata.get("gallery_identity") != gallery_identity
                or type(metadata.get("sample_count")) is not int
                or metadata.get("sample_count") < 0
                or not isinstance(metadata.get("recording_ended"), bool)
                or started_time.utcoffset() is None):
            raise ValueError("Flight session identity needs review.")

        simulator = metadata.get("simulator")
        simulator_build = metadata.get("simulator_build")
        aircraft = metadata.get("aircraft")
        warnings = metadata.get("warnings")
        capture_mode = metadata.get("capture_mode", "normal")
        detail_samples = metadata.get("detail_samples", 0)
        detail_gap = metadata.get("detail_max_gap_seconds", 0.0)
        try:
            detail_gap_value = float(detail_gap)
        except (OverflowError, TypeError, ValueError):
            raise ValueError("Flight session details need review.") from None
        if (not isinstance(simulator, str)
                or simulator_build is not None
                and not isinstance(simulator_build, str)
                or aircraft is not None and not isinstance(aircraft, str)
                or not isinstance(warnings, list)
                or any(not isinstance(value, str) for value in warnings)
                or capture_mode not in (
                    "normal", "approach", "final approach", "rollout",
                )
                or type(detail_samples) is not int or detail_samples < 0
                or isinstance(detail_gap, bool)
                or not isinstance(detail_gap, (int, float))
                or not math.isfinite(detail_gap_value) or detail_gap_value < 0):
            raise ValueError("Flight session details need review.")

        sample_path = directory / "samples.jsonl"
        sample_count = 0
        checkpoint_sample_count = metadata["sample_count"]
        last_sample: FlightSample | None = None
        dense_ground_rows = 0
        if sample_path.exists() or sample_path.is_symlink():
            try:
                sample_info = sample_path.lstat()
                if (not stat.S_ISREG(sample_info.st_mode)
                        or stat.S_ISLNK(sample_info.st_mode)
                        or (getattr(sample_info, "st_file_attributes", 0)
                            & FILE_ATTRIBUTE_REPARSE_POINT)
                        or sample_info.st_size > MAX_SESSION_BYTES):
                    raise ValueError("Flight sample history needs review.")
                with sample_path.open("rb") as stream:
                    opened_info = os.fstat(stream.fileno())
                    if not os.path.samestat(sample_info, opened_info):
                        raise ValueError("Flight sample history changed during recovery.")
                    final_byte = b""
                    while True:
                        line = stream.readline()
                        if not line:
                            break
                        final_byte = line[-1:]
                        if final_byte != b"\n":
                            raise ValueError("Flight sample history is incomplete.")
                        try:
                            envelope = json.loads(line.decode("utf-8"))
                        except (UnicodeError, json.JSONDecodeError, RecursionError):
                            raise ValueError("Flight sample history needs review.") from None
                        row = envelope.get("sample") if isinstance(envelope, dict) else None
                        if (not isinstance(envelope, dict)
                                or envelope.get("type") != "sample"
                                or not isinstance(row, dict)):
                            raise ValueError("Flight sample history needs review.")
                        try:
                            sample = _sample(row)
                        except (OverflowError, TypeError, ValueError):
                            raise ValueError(
                                "Flight sample history needs review."
                            ) from None
                        if sample is None:
                            raise ValueError("Flight sample history needs review.")
                        try:
                            recorded = datetime.fromisoformat(sample.recorded_utc)
                        except ValueError:
                            raise ValueError("Flight sample time needs review.") from None
                        if recorded.utcoffset() is None:
                            raise ValueError("Flight sample time needs review.")
                        if (
                            last_sample is not None and sample.on_ground is True
                            and (dense_ground_rows or last_sample.on_ground is False)
                            and not (
                                last_sample.discontinuity_before or sample.discontinuity_before
                            )
                            and 0.0 < (sample.session_elapsed_seconds
                                       - last_sample.session_elapsed_seconds)
                            <= FLIGHT_RESUME_DENSE_GAP_LIMIT_SECONDS
                        ):
                            dense_ground_rows = min(
                                dense_ground_rows + 1, FLIGHT_RESUME_ROLLOUT_GROUND_SAMPLES,
                            )
                        else:
                            dense_ground_rows = 0
                        sample_count += 1
                        last_sample = sample
                    after_info = os.fstat(stream.fileno())
                    named_after = sample_path.lstat()
                    if (not os.path.samestat(sample_info, after_info)
                            or not os.path.samestat(after_info, named_after)
                            or sample_info.st_size != after_info.st_size
                            or sample_info.st_mtime_ns != after_info.st_mtime_ns):
                        raise ValueError("Flight sample history changed during recovery.")
            except OSError:
                raise ValueError("Flight sample history needs review.") from None
        try:
            final_directory_info = directory.lstat()
        except OSError:
            raise ValueError("Flight session path changed during recovery.") from None
        if (not os.path.samestat(directory_info, final_directory_info)
                or stat.S_ISLNK(final_directory_info.st_mode)
                or (getattr(final_directory_info, "st_file_attributes", 0)
                    & FILE_ATTRIBUTE_REPARSE_POINT)):
            raise ValueError("Flight session path changed during recovery.")
        if (sample_count < checkpoint_sample_count
                or detail_samples > sample_count):
            raise ValueError("Flight sample history conflicts with its checkpoint.")
        recorder = cls(
            directory.parent, gallery_identity, dll_path, emit,
            _session_id=directory.name,
        )
        recorder.simulator = simulator
        recorder.simulator_build = simulator_build
        recorder.aircraft = aircraft
        recorder.started_utc = started_utc
        recorder.warnings = warnings[-MAX_SESSION_WARNINGS:]
        recorder._sample_count = sample_count
        recorder._capture_mode = capture_mode
        recorder._detail_sample_count = detail_samples
        recorder._detail_max_gap_seconds = detail_gap_value
        recorder._last_sample = last_sample
        if last_sample is not None:
            if dense_ground_rows >= FLIGHT_RESUME_ROLLOUT_GROUND_SAMPLES:
                recorder._verified_rollout_elapsed = last_sample.session_elapsed_seconds
            recorder._last_simulator_elapsed = last_sample.simulator_elapsed_seconds
            recorder._last_utc = datetime.fromisoformat(last_sample.recorded_utc)
            utc_gap = max(
                0.0,
                (datetime.now(timezone.utc) - recorder._last_utc).total_seconds(),
            )
            recorder._elapsed_offset = last_sample.session_elapsed_seconds + utc_gap
            recorder._pending_discontinuity = "application resumed after restart"
        return recorder

    def _new_persistence_policy(self) -> _FlightPersistencePolicy:
        """Create the capture policy and restore only proven rollout state.

        Returns:
            _FlightPersistencePolicy: Fresh policy, or one conservatively
                resumed from the verified durable sample tail.
        """
        policy = _FlightPersistencePolicy(rollout_elapsed=self._verified_rollout_elapsed)
        self._verified_rollout_elapsed = None
        return policy

    def stop(self) -> None:
        """Request graceful stop and wake the cadence wait.

        Returns:
            None: Prevents later telemetry batches from being admitted, then
                wakes the worker to flush final metadata before exiting.
        """
        with self._sample_admission_lock:
            if self._admitted_sample_batches:
                self._stopped_with_admitted_samples = True
            self.stop_event.set()

    def has_report_samples(self) -> bool:
        """Report whether this session has or is admitting telemetry evidence.

        Returns:
            bool: True after a flushed sample, during an admitted telemetry
                batch, or when stop captured an admitted batch. The admission
                lock makes the result stable against new work after stop.
        """
        with self._sample_admission_lock:
            return (
                self._sample_count > 0
                or self._admitted_sample_batches > 0
                or self._stopped_with_admitted_samples
            )

    def pause(self) -> None:
        """Pause acquisition while preserving the current session.

        Returns:
            None: Resumption begins a discontinuous track segment.
        """
        self.pause_event.set()
        self._latest_sample = None

    def resume(self) -> None:
        """Resume acquisition and mark the next sample as discontinuous.

        Returns:
            None: Capture resumes on the next frame opportunity.
        """
        if self.pause_event.is_set():
            self.pause_event.clear()
            if self._pending_discontinuity is None:
                self._pending_discontinuity = "recorder resumed after pause"

    def diagnostics_snapshot(self) -> dict[str, str | int | float | bool | None]:
        """Read current recorder progress without querying the simulator.

        Returns:
            dict[str, str | int | float | bool | None]: Session ID, worker running and
                paused flags, saved sample_count, simulator/build/aircraft
                identity, capture_mode, retained detail_samples, largest
                detail_max_gap_seconds and last_warning or None. Values are a best-effort
                snapshot of the independent worker's current progress.
        """
        return {
            "session_id": self.session_id,
            "running": self.is_alive(),
            "paused": self.pause_event.is_set(),
            "sample_count": self._sample_count,
            "capture_mode": self._capture_mode,
            "detail_samples": self._detail_sample_count,
            "detail_max_gap_seconds": self._detail_max_gap_seconds,
            "simulator": self.simulator,
            "simulator_build": self.simulator_build,
            "aircraft": self.aircraft,
            "last_warning": self.warnings[-1] if self.warnings else None,
        }

    def telemetry_snapshot(self) -> dict[str, float | None] | None:
        """Copy fresh instrument values from the existing recorder connection.

        Returns:
            dict[str, float | None] | None: indicated_airspeed_mps, altitude_m
                and vertical_speed_mps from the latest valid acquisition;
                None while stopped, paused, disconnected or older than three
                seconds. No native request is made by the UI reader.
        """
        observation = self.latest_observation()
        if observation is None:
            return None
        sample, _received = observation
        return {
            "indicated_airspeed_mps": sample.indicated_airspeed_mps,
            "altitude_m": sample.altitude_m,
            "vertical_speed_mps": sample.vertical_speed_mps,
        }

    def latest_observation(self) -> tuple[FlightSample, float] | None:
        """Read the coherent sample and receipt time already cached by capture.

        Returns:
            tuple[FlightSample, float] | None: Read-only frame and host
                monotonic receipt time while fresh, or None during pauses,
                stopping, stale data and connection gaps.
        """
        sample = self._latest_sample
        received = self._latest_sample_received
        if (
            sample is None or received is None or not self.is_alive()
            or self.pause_event.is_set() or self.stop_event.is_set()
            or time.monotonic() - received > LIVE_TELEMETRY_MAX_AGE_SECONDS
            or sample is not self._latest_sample
        ):
            return None
        return sample, received

    def _checkpoint(self, ended: bool = False) -> None:
        """Atomically replace metadata after progress or termination.

        Args:
            ended (bool): Whether recording has ended.

        Returns:
            None: A same-directory temporary file is atomically renamed.
        Raises:
            OSError: A terminal checkpoint cannot be read back exactly.
        """
        elapsed = (
            self._elapsed_offset + time.monotonic() - self.started_monotonic
            if self.started_monotonic is not None else 0.0
        )
        payload = {
            "schema_version": 1,
            "session_id": self.session_id,
            "gallery_identity": self.gallery_identity,
            "simulator": self.simulator,
            "simulator_build": self.simulator_build,
            "aircraft": self.aircraft,
            "started_utc": self.started_utc,
            "started_monotonic": 0.0,
            "ended_monotonic": elapsed if ended else None,
            "recording_ended": ended,
            "warnings": self.warnings[-MAX_SESSION_WARNINGS:],
            "sample_count": self._sample_count,
            "capture_mode": self._capture_mode,
            "detail_samples": self._detail_sample_count,
            "detail_max_gap_seconds": self._detail_max_gap_seconds,
        }
        path = self.directory / "session.json"
        temp = path.with_suffix(".json.tmp")
        with self._checkpoint_lock:
            temp.write_text(json.dumps(payload, ensure_ascii=False), encoding="utf-8")
            temp.replace(path)
            if ended:
                readback = json.loads(path.read_text(encoding="utf-8"))
                if not isinstance(readback, dict) or readback != payload:
                    raise OSError("Flight recorder checkpoint did not read back.")
                self._terminal_checkpoint_verified = True
                self._terminal_checkpoint_payload = payload

    def verify_terminal_checkpoint(self) -> bool:
        """Recheck the exact terminal metadata before report analysis.

        Returns:
            bool: True only when the stopped recorder's current metadata still
                matches its read-back terminal checkpoint byte-for-value.
        """
        if (self.is_alive() or not self.completed
                or not self._terminal_checkpoint_verified
                or self._terminal_checkpoint_payload is None):
            return False
        try:
            with self._checkpoint_lock:
                metadata = json.loads(
                    (self.directory / "session.json").read_text(encoding="utf-8"),
                )
        except (OSError, UnicodeError, json.JSONDecodeError, RecursionError):
            return False
        return metadata == self._terminal_checkpoint_payload

    def _discontinuity(
        self,
        sample: FlightSample,
        previous: FlightSample | None,
    ) -> str | None:
        """Identify cadence, clock, position or transport breaks.

        Args:
            sample (FlightSample): Current normalized telemetry.
            previous (FlightSample | None): Previous accepted sample.

        Returns:
            str | None: Break reason or None when continuity is plausible.
        """
        if self._pending_discontinuity:
            reason = self._pending_discontinuity
            self._pending_discontinuity = None
            return reason
        if sample.discontinuity_before:
            return sample.discontinuity_before
        if previous is None:
            return None
        gap = sample.session_elapsed_seconds - previous.session_elapsed_seconds
        if gap < 0 or gap > FLIGHT_GAP_LIMIT_SECONDS:
            return "sample cadence gap"
        if (
            sample.simulator_elapsed_seconds is not None
            and self._last_simulator_elapsed is not None
        ):
            sim_gap = sample.simulator_elapsed_seconds - self._last_simulator_elapsed
            if sim_gap < -0.5 or abs(sim_gap - gap) > FLIGHT_GAP_LIMIT_SECONDS:
                return "simulator time discontinuity or pause"
        if self._last_utc is not None:
            utc_gap = (
                datetime.fromisoformat(sample.recorded_utc) - self._last_utc
            ).total_seconds()
            if abs(utc_gap - gap) > FLIGHT_GAP_LIMIT_SECONDS:
                return "host clock correction"
        distance = self._haversine_nm(previous, sample)
        if distance is not None and distance > TELEPORT_DISTANCE_LIMIT_NM:
            return "aircraft position discontinuity"
        return None

    @staticmethod
    def _haversine_nm(first: FlightSample, second: FlightSample) -> float | None:
        """Measure approximate great-circle distance between positions.

        Args:
            first (FlightSample): Earlier sample.
            second (FlightSample): Later sample.

        Returns:
            float | None: Nautical-mile distance or None when coordinates are unknown.
        """
        coords = (
            first.latitude_deg, first.longitude_deg,
            second.latitude_deg, second.longitude_deg,
        )
        if any(value is None for value in coords):
            return None
        lat1, lon1, lat2, lon2 = (
            math.radians(value) for value in coords if value is not None
        )
        value = (
            math.sin((lat2 - lat1) / 2) ** 2
            + math.cos(lat1) * math.cos(lat2)
            * math.sin((lon2 - lon1) / 2) ** 2
        )
        return 2 * EARTH_RADIUS_NM * math.asin(min(1.0, math.sqrt(value)))

    def _emit_phase_change(self, sample: FlightSample) -> None:
        """Emit a concise stable activity label without creating report events.

        Args:
            sample (FlightSample): Accepted simulator telemetry frame.

        Returns:
            None: A stable label is emitted only when it changes.
        """
        if sample.discontinuity_before:
            self._activity_candidate = None
            self._activity_candidate_count = 0
            return
        phase: str | None = None
        if sample.on_ground is True:
            phase = "ground"
        elif (
            sample.on_ground is False
            and sample.agl_m is not None
            and sample.agl_m > AIRBORNE_AGL_MINIMUM_METRES
            and sample.ground_speed_mps is not None
            and sample.ground_speed_mps > AIRBORNE_GROUND_SPEED_MINIMUM_MPS
        ):
            vertical = sample.vertical_speed_mps
            if vertical is not None and vertical > PHASE_CLIMB_MINIMUM_MPS:
                phase = "climb"
            elif vertical is not None and vertical < PHASE_DESCENT_MAXIMUM_MPS:
                phase = (
                    "approach"
                    if sample.agl_m <= PHASE_APPROACH_AGL_METRES
                    else "descent"
                )
            else:
                phase = "airborne"
        if phase is None:
            self._activity_candidate = None
            self._activity_candidate_count = 0
            return
        if phase == self._activity_candidate:
            self._activity_candidate_count += 1
        else:
            self._activity_candidate = phase
            self._activity_candidate_count = 1
        if (
            self._activity_candidate_count >= PHASE_AIRBORNE_CONFIRM_SAMPLES
            and phase != self._activity_phase
        ):
            self._activity_phase = phase
            self.emit("info", f"Flight activity: {phase}.")

    def _initialize_storage_budget(
        self,
        maximum_bytes: int = MAX_GLOBAL_RAW_SESSION_BYTES,
    ) -> None:
        """Measure stored raw sessions once and reserve remaining global capacity.

        Args:
            maximum_bytes (int): Global budget override, primarily for fixtures.

        Returns:
            None: Existing report files are never inspected or removed.
        """
        stored_bytes = 0
        root = self.directory.parent
        if root.exists():
            for sample_path in root.glob("*/samples.jsonl"):
                try:
                    stored_bytes += sample_path.stat().st_size
                except OSError:
                    continue
        self._global_remaining_bytes = max(
            0,
            maximum_bytes - stored_bytes,
        )

    def _write_sample(self, sample: FlightSample) -> bool:
        """Append a flushed JSONL record if the disk bound allows it.

        Args:
            sample (FlightSample): Current simulator frame.

        Returns:
            bool: True if written; False when the session byte cap is reached.
        """
        path = self.directory / "samples.jsonl"
        sample.discontinuity_before = self._discontinuity(
            sample, self._last_sample
        )
        record = json.dumps(
            {"type": "sample", "sample": sample.to_dict()},
            ensure_ascii=False,
            allow_nan=False,
        ) + "\n"
        current_size = path.stat().st_size if path.exists() else 0
        encoded_size = len(record.encode("utf-8"))
        if (
            current_size + encoded_size > MAX_SESSION_BYTES
            or encoded_size > self._global_remaining_bytes
        ):
            self.warnings.append(
                "Raw flight storage quota reached; recording stopped. "
                "Existing reports were retained."
            )
            self.warnings = self.warnings[-MAX_SESSION_WARNINGS:]
            return False
        with path.open("a", encoding="utf-8") as stream:
            stream.write(record)
            stream.flush()
        self._global_remaining_bytes -= encoded_size
        with self._sample_admission_lock:
            self._sample_count += 1
            sample_count = self._sample_count
            self._last_sample = sample
            self._last_simulator_elapsed = sample.simulator_elapsed_seconds
            self._last_utc = datetime.fromisoformat(sample.recorded_utc)
        if sample_count % CHECKPOINT_SAMPLE_INTERVAL == 0:
            self._checkpoint()
        if sample_count == 1:
            self.emit("info", "Flight recording: first telemetry sample saved.")
        return True

    def run(self) -> None:
        """Wait for MSFS 2020/2024, then acquire and checkpoint frame samples.

        Returns:
            None: Retains ownership through confirmed native close, then
                persists the read-back terminal session metadata.

        Raises:
            OSError: Initial storage or the final durable checkpoint fails.
        """
        self._initialize_storage_budget()
        self.directory.mkdir(parents=True, exist_ok=True)
        self.started_monotonic = time.monotonic()
        self._checkpoint()
        client = SimConnectFlightClient(self.dll_path, self.emit)
        persistence = self._new_persistence_policy()
        failure_count = 0
        retry_delay = FLIGHT_RECONNECT_INITIAL_SECONDS
        self.emit(
            "info", "Flight recorder armed; waiting for valid aircraft telemetry."
        )
        try:
            while not self.stop_event.is_set():
                if self.pause_event.is_set():
                    self.stop_event.wait(FLIGHT_SAMPLE_INTERVAL_SECONDS)
                    continue
                # Check only before opening; connected capture retains its
                # native cadence and detects simulator exit through SimConnect.
                if not client.handle.value and not msfs_running():
                    self._latest_sample = None
                    self.stop_event.wait(FLIGHT_RECONNECT_INITIAL_SECONDS)
                    continue
                tick = time.monotonic()
                try:
                    observation = client.sample()
                    if observation is None:
                        self._latest_sample = None
                        if client.last_error or not client.handle.value:
                            failure_count += 1
                            message = client.last_error or (
                                "Simulator unavailable; reconnecting with backoff."
                            )
                            if not self.warnings or self.warnings[-1] != message:
                                self.warnings.append(message)
                                self.warnings = self.warnings[-MAX_SESSION_WARNINGS:]
                                self._checkpoint()
                            if failure_count == 1:
                                self.emit(
                                    "warning",
                                    message,
                                )
                            self.stop_event.wait(retry_delay)
                            retry_delay = min(
                                FLIGHT_RECONNECT_MAX_SECONDS,
                                retry_delay * 2.0,
                            )
                    else:
                        with self._sample_admission_lock:
                            admitted = not self.stop_event.is_set()
                            if admitted:
                                self._admitted_sample_batches += 1
                        if not admitted:
                            break
                        try:
                            failure_count = 0
                            retry_delay = FLIGHT_RECONNECT_INITIAL_SECONDS
                            sample, identity = observation
                            received = time.monotonic()
                            sample.session_elapsed_seconds = max(
                                self._elapsed_offset
                                + time.monotonic() - self.started_monotonic,
                                self._elapsed_offset,
                            )
                            self.simulator = identity.get("simulator") or self.simulator
                            self.simulator_build = (
                                identity.get("simulator_build")
                                or self.simulator_build
                            )
                            self.aircraft = identity.get("aircraft") or self.aircraft
                            if identity.get("discontinuity"):
                                sample.discontinuity_before = identity["discontinuity"]
                            retained = persistence.samples_to_persist(sample)
                            mode = "rollout" if persistence.rollout_capture_active else (
                                "final approach" if persistence.final_approach else (
                                    "approach" if persistence.high_resolution else "normal"
                                )
                            )
                            if mode != self._capture_mode:
                                self.emit("info", f"Flight capture: {mode}; " + (
                                    "target=20 Hz; every acquired frame is retained."
                                    if mode != "normal" else
                                    "normal 1 Hz storage after sustained taxi or climb away."
                                ))
                                self._capture_mode = mode
                            for persisted_sample in retained:
                                previous = self._last_sample
                                if self._write_sample(persisted_sample):
                                    if persistence.high_resolution:
                                        self._detail_sample_count += 1
                                        if previous is not None:
                                            self._detail_max_gap_seconds = max(
                                                self._detail_max_gap_seconds,
                                                persisted_sample.session_elapsed_seconds
                                                - previous.session_elapsed_seconds,
                                            )
                                    self._emit_phase_change(persisted_sample)
                                else:
                                    self.stop()
                                    break
                            # Publish only once the frame's fields are settled.
                            # Clear the previous reference before changing its
                            # timestamp so readers can detect a torn observation.
                            self._latest_sample = None
                            self._latest_sample_received = received
                            if (
                                not self.pause_event.is_set()
                                and not self.stop_event.is_set()
                                and client.running is not False
                                and client.pause_flags in (None, 0)
                            ):
                                self._latest_sample = sample
                        finally:
                            with self._sample_admission_lock:
                                self._admitted_sample_batches -= 1
                except Exception as exc:
                    failure_count += 1
                    retry_delay = min(
                        FLIGHT_RECONNECT_MAX_SECONDS,
                        max(FLIGHT_RECONNECT_INITIAL_SECONDS, retry_delay * 2.0),
                    )
                    message = f"Flight sample unavailable: {type(exc).__name__}: {exc}"
                    if not self.warnings or self.warnings[-1] != message:
                        self.warnings.append(message[:500])
                        self.warnings = self.warnings[-MAX_SESSION_WARNINGS:]
                        logging.debug(message, exc_info=True)
                        self._checkpoint()
                    self.stop_event.wait(retry_delay)
                remaining = FLIGHT_SAMPLE_INTERVAL_SECONDS - (
                    time.monotonic() - tick
                )
                self.stop_event.wait(max(0.01, remaining))
        finally:
            close_delay = FLIGHT_NATIVE_CLOSE_RETRY_INITIAL_SECONDS
            previous_close_error = ""
            while True:
                try:
                    client.stop()
                    break
                except OSError:
                    close_error = gettext_noop(
                        "Waiting for SimConnect to release the flight recorder."
                    )
                    if close_error != previous_close_error:
                        self.warnings.append(close_error)
                        self.warnings = self.warnings[-MAX_SESSION_WARNINGS:]
                        previous_close_error = close_error
                        try:
                            self.emit("warning", close_error)
                        except Exception:
                            try:
                                logging.warning(
                                    "Flight recorder close warning callback failed.",
                                    exc_info=True,
                                )
                            except Exception:
                                pass
                    threading.Event().wait(close_delay)
                    close_delay = min(
                        FLIGHT_NATIVE_CLOSE_RETRY_MAX_SECONDS,
                        close_delay * 2.0,
                    )
            self._checkpoint(ended=True)
            self.completed = True
            self.emit(
                "info",
                f"Flight recording stopped; {self._sample_count} samples saved.",
            )

    def finalize(self) -> FlightAnalysis:
        """Stop, wait for the writer, then analyze a stable session.

        Returns:
            FlightAnalysis: Recovered summary and bounded plot observations.

        Raises:
            RuntimeError: Recorder was not started.
            TimeoutError: Native worker still writes after the bounded wait.
            OSError: The final recorder checkpoint is absent or unverified.
        """
        if self.ident is None:
            raise RuntimeError("Flight recorder must be started before finalize.")
        self.stop()
        self.join(timeout=FLIGHT_FINALIZE_WAIT_SECONDS)
        if self.is_alive():
            raise TimeoutError("Flight recorder has not finished writing.")
        if not self._terminal_checkpoint_verified or not self.completed:
            raise OSError("Flight recorder checkpoint is not terminal.")
        return analyze_session(self.directory)
