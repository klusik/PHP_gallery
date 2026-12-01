# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_watcher_liveness_workload.py
# Module Type: Watcher Liveness Workload Fixture
# Purpose: Measure accepted FIFO progress through deterministic synthetic faults.
# Responsibilities:
#   - Exercise the production Watcher, queue, pipeline lease and passive health projection.
#   - Persist redacted workload evidence even when a liveness assertion fails.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Run one bounded mixed-fault Watcher workload and retain numeric evidence."""

import importlib.machinery
import importlib.util
import hashlib
import json
import os
import queue
import sys
import tempfile
import threading
import time
import tracemalloc
import unittest
from pathlib import Path
from types import ModuleType, SimpleNamespace
from unittest import mock

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from uploader.watcher import state as watcher_state
from uploader.models import JsonValue
from uploader import discovery as watch_discovery
from uploader.watcher.queue import (
    WATCH_QUEUE_STABILITY_MIN_SECONDS,
    WatchSource,
)
from uploader.watcher.workers import watcher as watcher_worker


# Purpose: Bound every synthetic lifecycle wait and make a stuck owner visible.
# Type: float. Units: seconds. Scope: one workload event or worker join.
# Consumers: WatcherLivenessWorkloadTests. Rationale: A ten-second fixture
# budget covers thread scheduling and one durable retry while preventing suite hangs.
WORKLOAD_EVENT_TIMEOUT_SECONDS = 10.0
# Purpose: Observe passive state while leaving margin before synthetic transport release.
# Type: float. Units: seconds. Scope: one held-transport snapshot sample.
# Consumers: WatcherLivenessWorkloadTests.test_mixed_faults_preserve_useful_progress.
# Rationale: The shorter observation records a blocked callback without racing
# the fifteen-second synthetic transport safety release.
WORKLOAD_PASSIVE_PROBE_TIMEOUT_SECONDS = 3.0
# Purpose: Keep first synthetic request alive through passive and first-wave probes.
# Type: float. Units: seconds. Scope: first synthetic HTTP dispatch only.
# Consumers: the workload upload callback.
# Rationale: Exceeds the bounded first-wave admission wait; successful fixtures
# release it earlier after proving live producer progress.
WORKLOAD_TRANSPORT_HOLD_SECONDS = 15.0
# Purpose: Bound later live producer waves as one sequence.
# Type: float. Units: seconds. Scope: eleven waves after first transport release.
# Consumers: WatcherLivenessWorkloadTests.test_mixed_faults_preserve_useful_progress.
# Rationale: A shared deadline prevents per-wave timeouts multiplying suite time.
WORKLOAD_WAVE_ADMISSION_BUDGET_SECONDS = 30.0
# Purpose: Bound the serial final drain of the accepted synthetic cohort.
# Type: float. Units: seconds. Scope: up to 52 accepted source generations.
# Consumers: final acknowledgement wait and Watcher worker join.
# Rationale: Allows hosted Windows disk/hash/fsync variance while keeping one
# shared cutoff for the complete FIFO drain.
WORKLOAD_DRAIN_BUDGET_SECONDS = 60.0
# Purpose: Sample fixture-owned memory and journal growth during the workload.
# Type: float. Units: seconds. Scope: one workload observation interval.
# Consumers: WatcherLivenessWorkloadTests._sample_workload.
# Rationale: 20 ms captures lifecycle peaks without high-frequency polling.
WORKLOAD_SAMPLE_INTERVAL_SECONDS = 0.02
# Purpose: Exercise FIFO, retry and repeated-byte handling across rolling waves.
# Type: int. Units: accepted source generations. Scope: one synthetic capture.
# Consumers: WatcherLivenessWorkloadTests.test_mixed_faults_preserve_useful_progress.
# Rationale: Thirteen four-file waves bound fixture work while retaining a
# meaningful queue beyond the first outage and held request.
WORKLOAD_SOURCE_COUNT = 52
# Purpose: Keep each synthetic producer admission wave a small fixed batch.
# Type: int. Units: source generations. Scope: one workload capture wave.
# Consumers: source construction and rolling admission assertions.
# Rationale: Three unique byte payloads plus one duplicate exercise deduplication.
WORKLOAD_BATCH_SOURCE_COUNT = 4
# Purpose: Model a multi-hour rolling capture with producer-owned discoveries.
# Type: int. Units: source batches. Scope: one synthetic accepted capture.
# Consumers: WatcherLivenessWorkloadTests.test_mixed_faults_preserve_useful_progress.
# Rationale: Thirteen waves expose ongoing admission across virtual flight time.
WORKLOAD_BATCH_COUNT = 13
# Purpose: Separate virtual source waves without waiting in real time.
# Type: float. Units: virtual seconds. Scope: synthetic capture clock only.
# Consumers: test_mixed_faults_preserve_useful_progress.
# Rationale: Fifteen-minute spacing spans three virtual hours in bounded runtime.
WORKLOAD_BATCH_SPACING_SECONDS = 900.0
# Purpose: Count unique byte generations represented by the repeated-byte waves.
# Type: int. Units: unique originals. Scope: one synthetic accepted capture.
# Consumers: workload upload and receipt assertions.
# Rationale: Each wave contains three unique payloads and one duplicate.
WORKLOAD_UNIQUE_SOURCE_COUNT = 39


class FakeWallClock:
    """Advance retry wall time deterministically while monotonic time stays real."""

    def __init__(self, initial_wall: float) -> None:
        """Create a thread-safe synthetic Unix clock.

        Args:
            initial_wall (float): Initial wall time shared with real observations.

        Returns:
            None: The clock is ready for producer and consumer reads.
        """
        self._wall = initial_wall
        self._lock = threading.Lock()

    def now(self) -> float:
        """Return the current synthetic Unix timestamp.

        Returns:
            float: Current test-controlled wall time in seconds.
        """
        with self._lock:
            return self._wall

    def advance(self, seconds: float) -> None:
        """Advance only wall time, retaining real thread scheduling.

        Args:
            seconds (float): Positive fixture-controlled elapsed wall duration.

        Returns:
            None: The next queue retry observes the advanced wall timestamp.
        """
        with self._lock:
            self._wall += seconds


class StaticDirectorySignal:
    """Provide a portable no-event directory signal for polling reconciliation."""

    def __init__(self, folder: Path, recursive: bool) -> None:
        """Retain the production signal constructor's accepted shape.

        Args:
            folder (Path): Watched source folder.
            recursive (bool): Whether nested directories are in scope.

        Returns:
            None: This fixture relies on explicit producer wake events.
        """
        self.folder = folder
        self.recursive = recursive

    def changed(self) -> bool:
        """Report no autonomous directory notification.

        Returns:
            bool: False; tests explicitly wake the production producer.
        """
        return False

    def close(self) -> None:
        """Close the synthetic signal without touching the filesystem.

        Returns:
            None: No native notification handle was created.
        """
        return None


class SyntheticInventory:
    """Return one safe transient inventory failure for the second FIFO item."""

    def __init__(self, retry_published: threading.Event) -> None:
        """Prepare one deterministic pre-dispatch retry.

        Args:
            retry_published (threading.Event): Set by the Watcher warning callback.

        Returns:
            None: Inventory call state starts empty.
        """
        self.retry_published = retry_published
        self.refresh_count = 0
        self.last_error: Exception | None = None
        self.existing_hashes: set[str] = set()

    def refresh(
        self,
        upload_url: str,
        api_key: str,
        candidates: list[dict[str, str | int]],
        force: bool = False,
        deep_check: bool = False,
    ) -> bool:
        """Fail the second item's first inventory read, then return success.

        Args:
            upload_url (str): Synthetic Gallery upload endpoint.
            api_key (str): Fixture-only upload key.
            candidates (list[dict[str, str | int]]): Current head descriptor.
            force (bool): Whether the consumer requests a fresh lookup.
            deep_check (bool): Whether a bounded fallback is requested.

        Returns:
            bool: True after one deterministic transient pre-dispatch failure.
        """
        self.refresh_count += 1
        if self.refresh_count == 2:
            self.last_error = RuntimeError("synthetic inventory outage")
            return False
        self.last_error = None
        return True

    def has_hash(self, file_hash: str) -> bool:
        """Report no remote duplicate for distinct fixture source bytes.

        Args:
            file_hash (str): Captured SHA-256 digest for the FIFO head.

        Returns:
            bool: False; the production local queue covers the duplicate fixture.
        """
        return file_hash in self.existing_hashes


def load_watcher_module() -> ModuleType:
    """Load the real `.pyw` owner without creating a desktop application.

    Returns:
        ModuleType: Production module containing WatcherThread and WatcherConfig.
    """
    winapp_dir = Path(__file__).resolve().parents[1]
    loader = importlib.machinery.SourceFileLoader(
        "gallery_watcher_liveness_workload_test",
        str(winapp_dir / "gallery_watch_upload.pyw"),
    )
    spec = importlib.util.spec_from_loader(loader.name, loader)
    if spec is None:
        raise RuntimeError("Could not create the Watcher source import spec.")
    module = importlib.util.module_from_spec(spec)
    loader.exec_module(module)
    return module


class WatcherLivenessWorkloadTests(unittest.TestCase):
    """Measure production owner progress with synthetic local faults only."""

    @classmethod
    def setUpClass(cls) -> None:
        """Load production worker source once without opening Tk.

        Returns:
            None: The class retains the actual WatcherThread implementation.
        """
        cls.main = load_watcher_module()

    def _sample_workload(
        self,
        stop: threading.Event,
        watcher: threading.Thread,
        peak: dict[str, int],
        originals: list[Path],
    ) -> None:
        """Sample only the test-owned journal size and Python allocation peak.

        Args:
            stop (threading.Event): Event stopping this fixture monitor.
            watcher (threading.Thread): Production worker with a durable queue.
            peak (dict[str, int]): Mutable sampled journal and traced-byte maxima.
            originals (list[Path]): Synthetic source files whose retained bytes
                must remain measurable through the workload.

        Returns:
            None: Updates maxima until explicit fixture cleanup.
        """
        while not stop.wait(WORKLOAD_SAMPLE_INTERVAL_SECONDS):
            journal = getattr(watcher, "_queue", None)
            if journal is not None:
                try:
                    peak["journal_bytes"] = max(
                        peak["journal_bytes"], journal.path.stat().st_size,
                    )
                    items = journal.items()
                    peak["pending_count"] = max(
                        peak["pending_count"],
                        sum(item.state not in ("acknowledged", "skipped") for item in items),
                    )
                except OSError:
                    pass
            try:
                original_bytes = sum(
                    path.stat().st_size for path in originals if path.is_file()
                )
                peak["original_bytes"] = max(
                    peak["original_bytes"], original_bytes,
                )
            except OSError:
                pass
            _current, traced_peak = tracemalloc.get_traced_memory()
            peak["traced_memory_bytes"] = max(
                peak["traced_memory_bytes"], traced_peak,
            )

    def _wait_for_admitted_sources(
        self, watcher: threading.Thread, expected_count: int, deadline: float,
    ) -> None:
        """Wait for the live producer to durably admit one source wave.

        Args:
            watcher (threading.Thread): Production Watcher owner under test.
            expected_count (int): Minimum number of accepted queue generations.
            deadline (float): Shared monotonic cutoff for the entire wave sequence.
        Returns:
            None: The journal contains at least the requested source count.
        Raises:
            TimeoutError: The producer did not publish the requested wave.
            RuntimeError: The Watcher exited before accepting the wave.
        """
        while time.monotonic() < deadline:
            journal = getattr(watcher, "_queue", None)
            if journal is not None and len(journal.items()) >= expected_count:
                return
            if not watcher.is_alive():
                raise RuntimeError("Watcher exited before admitting a source wave.")
            time.sleep(WORKLOAD_SAMPLE_INTERVAL_SECONDS)
        raise TimeoutError("Live Watcher producer did not admit the source wave.")

    def test_mixed_faults_preserve_useful_progress(self) -> None:
        """Drain accepted FIFO work across outage, transport hold and retry.

        Returns:
            None: Redacted metrics are written before liveness assertions surface.
        """
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        root = Path(temporary.name)
        folder = root / "watch"
        session = root / "session"
        profile = root / "profile"
        folder.mkdir()
        session.mkdir()
        profile.mkdir()
        profile_patch = mock.patch.object(watcher_state, "CONFIG_DIR", profile)
        state_patch = mock.patch.object(watcher_state, "STATE_PATH", profile / "upload_state.json")
        profile_patch.start()
        state_patch.start()
        self.addCleanup(profile_patch.stop)
        self.addCleanup(state_patch.stop)

        real_clock = time
        fake_clock = FakeWallClock(real_clock.time())
        initial_virtual_wall = fake_clock.now()
        worker_time = SimpleNamespace(
            time=fake_clock.now,
            monotonic=real_clock.monotonic,
            sleep=real_clock.sleep,
        )
        time_patch = mock.patch.object(watcher_worker, "time", worker_time)
        time_patch.start()
        self.addCleanup(time_patch.stop)

        events: queue.Queue[object] = queue.Queue()
        config = self.main.WatcherConfig(
            gallery_url="https://gallery.example.test",
            api_key="fixture-only-key",
            watched_folder=str(folder),
            watch_recursive=False,
            delete_uploaded_files=False,
            attach_sim_camera_metadata=False,
            scan_interval_seconds=0.0,
            stable_seconds=0.0,
        )
        with mock.patch.object(
            watcher_worker, "SimConnectCameraClient", return_value=mock.Mock(),
        ), mock.patch.object(
            watcher_worker, "WatchDirectorySignal", StaticDirectorySignal,
        ):
            watcher = self.main.WatcherThread(config, events)

        paths: list[Path] = []
        contents: list[bytes] = []
        batch_index_by_name: dict[str, int] = {}
        for batch_index in range(WORKLOAD_BATCH_COUNT):
            if batch_index == 0:
                names = (
                    "01-first.jpg", "02-retry.jpg",
                    "03-same-bytes.jpg", "04-last.jpg",
                )
                payloads = (
                    b"first original", b"retry original",
                    b"first original", b"last original",
                )
            else:
                sequence = batch_index * WORKLOAD_BATCH_SOURCE_COUNT + 1
                names = (
                    f"{sequence:02d}-wave-{batch_index:02d}-first.jpg",
                    f"{sequence + 1:02d}-wave-{batch_index:02d}-second.jpg",
                    f"{sequence + 2:02d}-wave-{batch_index:02d}-same.jpg",
                    f"{sequence + 3:02d}-wave-{batch_index:02d}-last.jpg",
                )
                first_payload = f"wave-{batch_index:02d}-first".encode("ascii")
                payloads = (
                    first_payload,
                    f"wave-{batch_index:02d}-second".encode("ascii"),
                    first_payload,
                    f"wave-{batch_index:02d}-last".encode("ascii"),
                )
            paths.extend(folder / name for name in names)
            contents.extend(payloads)
            batch_index_by_name.update((name, batch_index) for name in names)
        source_digest_by_name: dict[str, str] = {}
        confirmed_hashes_by_wave: dict[int, set[str]] = {}

        def publish_wave(batch_index: int) -> None:
            """Create one bounded wave and retain exact original digests.

            Args:
                batch_index (int): Zero-based synthetic capture wave.
            Returns:
                None: The local source files are ready for real producer scan.
            Raises:
                OSError: A synthetic source file cannot be created.
            """
            first = batch_index * WORKLOAD_BATCH_SOURCE_COUNT
            for path, body in zip(
                paths[first:first + WORKLOAD_BATCH_SOURCE_COUNT],
                contents[first:first + WORKLOAD_BATCH_SOURCE_COUNT], strict=True,
            ):
                path.write_bytes(body)
                source_digest_by_name[path.name] = hashlib.sha256(body).hexdigest()

        watcher.configure_drain(session, set())
        watcher._queue.clock = fake_clock.now
        self.assertEqual([], watcher._queue.data["initial"])
        publish_wave(0)

        discovery_entered = threading.Event()
        producer_first_discovery_complete = threading.Event()
        discovery_release = threading.Event()
        discovery_failed = threading.Event()
        recovery_release = threading.Event()
        recovery_entered = threading.Event()
        discovery_recovered = threading.Event()
        transport_entered = threading.Event()
        transport_release = threading.Event()
        retry_published = threading.Event()
        retry_upload_finished = threading.Event()
        last_ack_finished = threading.Event()
        sampler_stop = threading.Event()
        uploads: list[str] = []
        inventory = SyntheticInventory(retry_published)
        watcher.remote_inventory = inventory
        watcher.stability = mock.Mock()
        watcher.stability.stable.return_value = True
        watcher.sim_camera_metadata_fields = mock.Mock(return_value={})
        peak = {
            "journal_bytes": 0,
            "pending_count": 0,
            "original_bytes": 0,
            "traced_memory_bytes": 0,
        }
        start_monotonic = real_clock.monotonic()
        capture_wave_accepted_counts: list[int] = []
        metrics: dict[str, JsonValue] = {
            "schema_version": 1,
            "scenario": "mixed_discovery_transport_retry_duplicate",
            "source_count": 0,
            "accepted_count": 0,
            "planned_source_count": WORKLOAD_SOURCE_COUNT,
            "planned_batch_count": WORKLOAD_BATCH_COUNT,
            "virtual_capture_elapsed_seconds": 0.0,
            "capture_batch_count": 0,
            "incremental_capture_wave_count": 0,
            "planned_unique_source_count": WORKLOAD_UNIQUE_SOURCE_COUNT,
            "unique_source_count": 0,
            "capture_wave_accepted_counts": capture_wave_accepted_counts,
            "first_wave_accepted_before_discovery_fault": False,
            "transport_entered_before_discovery_recovery": False,
            "upload_order": uploads,
            "detected_discovery_outage_seconds": None,
            "recovered_discovery_outage_seconds": None,
            "passive_recovery_snapshot_callback_latency_seconds": None,
            "passive_snapshot_completed_during_transport": False,
            "passive_snapshot_kind": "recovery_coordinator_snapshot_callback",
            "transport_release_to_last_ack_seconds": None,
            "peak_journal_bytes": 0,
            "peak_pending_count": 0,
            "peak_original_bytes": 0,
            "peak_traced_memory_bytes": 0,
            "acknowledged_count": 0,
            "skipped_count": 0,
            "accepted_journal_count": 0,
            "terminal_disposition_count": 0,
            "confirmed_upload_receipt_count": 0,
            "synthetic_confirmed_hash_count": 0,
            "synthetic_confirmed_hashes_per_wave": [],
            "dispatch_count": 0,
            "duplicate_dispatch_count": 0,
            "originals_preserved_count": 0,
            "elapsed_seconds": None,
            "failure_id": "",
        }
        monitor = threading.Thread(
            target=self._sample_workload,
            args=(sampler_stop, watcher, peak, paths),
            name="watcher-liveness-workload-sampler",
            daemon=True,
        )
        worker: threading.Thread = watcher
        main_emit = watcher.emit
        final_wave_last_name = paths[-1].name
        real_discovery = watcher_worker.discover_watch_sources
        discovery_call_count = 0
        discovery_failure_at: float | None = None
        discovery_detected_at: float | None = None
        discovery_recovery_at: float | None = None
        transport_released_at: float | None = None
        upload_done_at: float | None = None

        def record_emit(level: str, message: str) -> None:
            """Forward production events and capture only fixture phase markers.

            Args:
                level (str): Production event severity.
                message (str): Production event text from the synthetic owner.

            Returns:
                None: The real event path remains active and bounded markers fire.
            """
            nonlocal discovery_detected_at, upload_done_at
            main_emit(level, message)
            producer_error = str(getattr(watcher, "_producer_error", ""))
            if level == "error" and "discover" in producer_error.casefold():
                discovery_detected_at = real_clock.monotonic()
                discovery_failed.set()
            if message.startswith("Upload queue:") and "state=retry_wait" in message:
                retry_published.set()
            if message.startswith("Uploaded 02-retry.jpg:"):
                retry_upload_finished.set()
            if message.startswith(f"Uploaded {final_wave_last_name}:"):
                upload_done_at = real_clock.monotonic()
                last_ack_finished.set()

        def controlled_discovery(
            watched_folder: Path, suffixes: set[str], recursive: bool,
        ) -> list[WatchSource]:
            """Hold and inject one discovery outage, then use the real scanner.

            Args:
                watched_folder (Path): Original folder passed by the producer.
                suffixes (set[str]): Production-supported source extensions.
                recursive (bool): Captured recursion choice.

            Returns:
                list[WatchSource]: Real discovered source observations after recovery.

            Raises:
                OSError: One synthetic transient discovery failure is injected.
            """
            nonlocal discovery_call_count, discovery_failure_at, discovery_recovery_at
            discovery_call_count += 1
            if discovery_call_count == 2:
                discovery_failure_at = real_clock.monotonic()
                discovery_entered.set()
                if not discovery_release.wait(WORKLOAD_EVENT_TIMEOUT_SECONDS):
                    raise TimeoutError("Synthetic discovery release timed out.")
                raise OSError("synthetic transient discovery failure")
            if discovery_call_count >= 3:
                recovery_entered.set()
                if (not recovery_release.is_set()
                        and not recovery_release.wait(WORKLOAD_EVENT_TIMEOUT_SECONDS)):
                    raise TimeoutError("Synthetic recovery release timed out.")
            result = real_discovery(watched_folder, suffixes, recursive)
            if discovery_call_count >= 3 and discovery_recovery_at is None:
                discovery_recovery_at = real_clock.monotonic()
                discovery_recovered.set()
            if discovery_call_count == 1:
                producer_first_discovery_complete.set()
            return result

        def ensure_producer_before_consumer(watched_folder: Path) -> None:
            """Wait until the real producer has published the injected fault.

            Args:
                watched_folder (Path): Captured folder supplied by the worker.

            Returns:
                None: Consumer entry starts only after the failure is observable.

            Raises:
                TimeoutError: The producer did not publish the injected fault.
            """
            ensure = ensure_producer
            ensure(watched_folder)
            if not producer_first_discovery_complete.wait(
                WORKLOAD_EVENT_TIMEOUT_SECONDS,
            ):
                raise TimeoutError("Initial producer discovery did not complete.")
            watcher._producer_wake.set()
            if not discovery_entered.wait(WORKLOAD_EVENT_TIMEOUT_SECONDS):
                raise TimeoutError("Synthetic discovery did not start.")
            discovery_release.set()
            if not discovery_failed.wait(WORKLOAD_EVENT_TIMEOUT_SECONDS):
                raise TimeoutError("Synthetic discovery failure was not published.")
            first_wave_admitted = (
                len(watcher._queue.items()) >= WORKLOAD_BATCH_SOURCE_COUNT
            )
            metrics["first_wave_accepted_before_discovery_fault"] = (
                first_wave_admitted
            )
            if not first_wave_admitted:
                raise RuntimeError(
                    "First capture wave was not admitted before the discovery fault."
                )

        ensure_producer = watcher._ensure_capture_producer

        def upload(
            _upload_url: str,
            path: Path,
            _metadata: dict[str, str],
            file_hash: str,
            _expected_size: int,
        ) -> dict[str, int]:
            """Hold the first physical upload, then acknowledge each unique source.

            Args:
                _upload_url (str): Synthetic upload endpoint.
                path (Path): Exact FIFO head passed to the production consumer.
                _metadata (dict[str, str]): Empty optional simulator metadata.
                file_hash (str): Captured SHA-256 source digest.
                _expected_size (int): Captured byte length.

            Returns:
                dict[str, int]: Confirmed synthetic Gallery insertion response.

            Raises:
                TimeoutError: The test did not release the held synthetic request.
            """
            name = path.name
            uploads.append(name)
            if name == paths[0].name:
                watcher._mark_watch_dispatch()
                head = watcher._queue.head()
                if (head is None or Path(head.source.path) != path
                        or head.state != "dispatching"):
                    raise RuntimeError(
                        "Synthetic transport started without durable head evidence."
                    )
                watcher._transport_active.set()
                watcher.emit_queue_snapshot()
                transport_entered.set()
                try:
                    if not transport_release.wait(WORKLOAD_TRANSPORT_HOLD_SECONDS):
                        raise TimeoutError("Synthetic transport release timed out.")
                finally:
                    watcher._transport_active.clear()
                    watcher.emit_queue_snapshot()
            inventory.existing_hashes.add(file_hash)
            confirmed_hashes_by_wave.setdefault(
                batch_index_by_name[name], set(),
            ).add(file_hash)
            return {"uploaded": 1, "scanned": 1}

        passive_snapshot_done = threading.Event()
        passive_snapshot_latency: list[float] = []
        passive_snapshot_errors: list[str] = []

        def read_passive_snapshot() -> None:
            """Measure the real coordinator callback while transport is held.

            Returns:
                None: Stores latency or a redacted exception type for reporting.
            """
            started_at = real_clock.monotonic()
            try:
                coordinator = watcher.recovery_coordinator
                if coordinator is None:
                    raise RuntimeError("recovery coordinator unavailable")
                coordinator.snapshot()
                passive_snapshot_latency.append(
                    real_clock.monotonic() - started_at,
                )
            except Exception as exc:  # noqa: BLE001
                passive_snapshot_errors.append(type(exc).__name__)
            finally:
                passive_snapshot_done.set()

        passive_reader = threading.Thread(
            target=read_passive_snapshot,
            name="watcher-liveness-passive-snapshot",
            daemon=True,
        )
        passive_reader_started = False

        watcher.emit = record_emit
        watcher.upload_watched_file = upload
        failure_id = ""
        report_path: Path | None = None
        drain_deadline: float | None = None
        tracemalloc_was_tracing = tracemalloc.is_tracing()
        try:
            if hasattr(watcher_worker, "discover_watch_sources_partial"):
                def controlled_partial_discovery(
                    watched_folder: Path, suffixes: set[str], recursive: bool,
                ) -> watch_discovery.WatchDiscoveryResult:
                    """Preserve the workload fault seam for periodic discovery.

                    Args:
                        watched_folder (Path): Original producer source root.
                        suffixes (set[str]): Supported photo extensions.
                        recursive (bool): Captured recursion policy.

                    Returns:
                        WatchDiscoveryResult: Complete legacy fixture result,
                            or raises the same injected outage as strict replay.
                    """
                    sources = controlled_discovery(
                        watched_folder, suffixes, recursive,
                    )
                    return watch_discovery.WatchDiscoveryResult(
                        sources=tuple(sources), complete=True, failure_counts={},
                        failure_details=(),
                    )

                producer_discovery_name = "discover_watch_sources_partial"
                producer_discovery = controlled_partial_discovery
            else:
                # Historical replay runtimes have only the all-or-error API.
                producer_discovery_name = "discover_watch_sources"
                producer_discovery = controlled_discovery
            with mock.patch.object(
                watcher_worker, producer_discovery_name,
                side_effect=producer_discovery,
            ), mock.patch.object(
                watcher, "_ensure_capture_producer",
                side_effect=ensure_producer_before_consumer,
            ):
                tracemalloc.start()
                monitor.start()
                worker.start()
                transport_before_recovery = transport_entered.wait(
                    WORKLOAD_EVENT_TIMEOUT_SECONDS,
                )
                metrics["transport_entered_before_discovery_recovery"] = (
                    transport_before_recovery
                )
                if not discovery_failed.is_set():
                    failure_id = "discovery_fault_not_published_before_consumer"
                if not transport_before_recovery:
                    failure_id = failure_id or (
                        "accepted_head_blocked_until_discovery_recovery"
                    )
                    recovery_release.set()
                    watcher._producer_wake.set()
                    if not transport_entered.wait(WORKLOAD_EVENT_TIMEOUT_SECONDS):
                        failure_id = failure_id or "accepted_head_did_not_reach_transport"

                if transport_entered.is_set():
                    first_wave_count = WORKLOAD_BATCH_SOURCE_COUNT
                    self._wait_for_admitted_sources(worker, first_wave_count, (
                        real_clock.monotonic() + WORKLOAD_EVENT_TIMEOUT_SECONDS
                    ))
                    capture_wave_accepted_counts.append(first_wave_count)
                    passive_reader.start()
                    passive_reader_started = True
                    completed_during_transport = passive_snapshot_done.wait(
                        WORKLOAD_PASSIVE_PROBE_TIMEOUT_SECONDS,
                    )
                    metrics["passive_snapshot_completed_during_transport"] = (
                        completed_during_transport
                    )
                    if not completed_during_transport:
                        failure_id = failure_id or (
                            "passive_snapshot_blocked_by_held_transport"
                        )
                    if not recovery_entered.wait(
                        WORKLOAD_PASSIVE_PROBE_TIMEOUT_SECONDS,
                    ):
                        failure_id = failure_id or "post_fault_discovery_not_held"

                    recovery_release.set()
                    watcher._producer_wake.set()
                    if not discovery_recovered.wait(WORKLOAD_EVENT_TIMEOUT_SECONDS):
                        failure_id = failure_id or "discovery_did_not_recover"
                    else:
                        metrics["recovered_discovery_outage_seconds"] = (
                            (discovery_recovery_at or real_clock.monotonic())
                            - (discovery_detected_at or real_clock.monotonic())
                        )
                    fake_clock.advance(WORKLOAD_BATCH_SPACING_SECONDS)
                    publish_wave(1)
                    watcher._producer_wake.set()
                    first_extra_wave_count = 2 * WORKLOAD_BATCH_SOURCE_COUNT
                    self._wait_for_admitted_sources(
                        worker,
                        first_extra_wave_count,
                        real_clock.monotonic() + WORKLOAD_EVENT_TIMEOUT_SECONDS,
                    )
                    capture_wave_accepted_counts.append(first_extra_wave_count)
                    transport_release.set()
                    transport_released_at = real_clock.monotonic()
                    if discovery_failure_at is not None and discovery_detected_at is not None:
                        metrics["detected_discovery_outage_seconds"] = max(
                            0.0, discovery_detected_at - discovery_failure_at,
                        )

                    if not retry_published.wait(WORKLOAD_EVENT_TIMEOUT_SECONDS):
                        failure_id = failure_id or "fifo_retry_not_published"
                    else:
                        retry_head = watcher._queue.head()
                        if retry_head is None or retry_head.next_retry_at <= fake_clock.now():
                            failure_id = failure_id or "retry_deadline_not_preserved"
                        else:
                            fake_clock.advance(retry_head.next_retry_at - fake_clock.now())
                            watcher._consumer_wake.set()
                    if not retry_upload_finished.wait(WORKLOAD_EVENT_TIMEOUT_SECONDS):
                        failure_id = failure_id or "fifo_retry_did_not_complete"

                    wave_deadline = (
                        real_clock.monotonic()
                        + WORKLOAD_WAVE_ADMISSION_BUDGET_SECONDS
                    )
                    for batch_index in range(2, WORKLOAD_BATCH_COUNT):
                        fake_clock.advance(WORKLOAD_BATCH_SPACING_SECONDS)
                        publish_wave(batch_index)
                        watcher._producer_wake.set()
                        expected_count = (
                            (batch_index + 1) * WORKLOAD_BATCH_SOURCE_COUNT
                        )
                        self._wait_for_admitted_sources(
                            worker, expected_count, wave_deadline,
                        )
                        capture_wave_accepted_counts.append(expected_count)
                    drain_deadline = (
                        real_clock.monotonic() + WORKLOAD_DRAIN_BUDGET_SECONDS
                    )
                    if not last_ack_finished.wait(max(
                        0.0, drain_deadline - real_clock.monotonic(),
                    )):
                        failure_id = failure_id or "last_fifo_upload_did_not_finish"
                    if upload_done_at is not None and transport_released_at is not None:
                        metrics["transport_release_to_last_ack_seconds"] = (
                            upload_done_at - transport_released_at
                        )
                    watcher.request_drain()
                    cutoff = float(watcher._queue.data["cutoff"])
                    fake_clock.advance(WATCH_QUEUE_STABILITY_MIN_SECONDS)
                    watcher._producer_wake.set()
                    watcher._consumer_wake.set()
                    final_scan_deadline = (
                        min(
                            drain_deadline,
                            real_clock.monotonic()
                            + WORKLOAD_EVENT_TIMEOUT_SECONDS,
                        )
                    )
                    while real_clock.monotonic() < final_scan_deadline:
                        if (
                            watcher._queue.last_scan_at
                            >= cutoff + WATCH_QUEUE_STABILITY_MIN_SECONDS
                            and watcher._queue.scan_generation
                            > watcher._queue.data["last_change_scan_generation"]
                        ):
                            break
                        watcher._producer_wake.set()
                        watcher._consumer_wake.set()
                        real_clock.sleep(WORKLOAD_SAMPLE_INTERVAL_SECONDS)
                    else:
                        failure_id = failure_id or "post_cutoff_fresh_scan_not_observed"
            join_budget = (
                max(0.0, drain_deadline - real_clock.monotonic())
                if drain_deadline is not None else WORKLOAD_EVENT_TIMEOUT_SECONDS
            )
            worker.join(join_budget)
            if worker.is_alive():
                failure_id = failure_id or "watcher_worker_did_not_complete"
        except Exception as exc:
            failure_id = failure_id or f"fixture_exception_{type(exc).__name__}"
        finally:
            discovery_release.set()
            recovery_release.set()
            transport_release.set()
            watcher._transport_active.clear()
            watcher.stop_event.set()
            watcher._producer_stop.set()
            watcher._producer_wake.set()
            watcher._consumer_wake.set()
            if worker.ident is not None:
                worker.join(WORKLOAD_EVENT_TIMEOUT_SECONDS)
            sampler_stop.set()
            if monitor.ident is not None:
                monitor.join(WORKLOAD_EVENT_TIMEOUT_SECONDS)
            if passive_reader_started:
                passive_reader.join(WORKLOAD_EVENT_TIMEOUT_SECONDS)
            try:
                if passive_snapshot_latency:
                    metrics["passive_recovery_snapshot_callback_latency_seconds"] = (
                        passive_snapshot_latency[0]
                    )
                metrics["passive_snapshot_error_types"] = list(
                    passive_snapshot_errors,
                )
                if passive_snapshot_errors:
                    failure_id = failure_id or "passive_snapshot_callback_failed"
                if discovery_failure_at is not None and discovery_detected_at is not None:
                    metrics["detected_discovery_outage_seconds"] = max(
                        0.0, discovery_detected_at - discovery_failure_at,
                    )
                if discovery_recovery_at is not None and discovery_detected_at is not None:
                    metrics["recovered_discovery_outage_seconds"] = max(
                        0.0, discovery_recovery_at - discovery_detected_at,
                    )
                items = watcher._queue.items()
                final_queue_row = watcher._queue.data
                final_scan_observed = (
                    watcher._queue.last_scan_at
                    >= float(final_queue_row["cutoff"])
                    + WATCH_QUEUE_STABILITY_MIN_SECONDS
                    and watcher._queue.scan_generation
                    > final_queue_row["last_change_scan_generation"]
                )
                if final_queue_row.get("completed") is not True:
                    failure_id = failure_id or "durable_queue_completion_not_published"
                if not final_scan_observed:
                    failure_id = failure_id or "post_cutoff_fresh_scan_not_observed"
                terminal = [
                    item for item in items
                    if item.state in ("acknowledged", "skipped")
                ]
                receipts = [
                    item for item in items
                    if item.state == "acknowledged"
                    and item.disposition in ("uploaded", "confirmed_by_receipt")
                ]
                counts: dict[str, int] = {}
                for name in uploads:
                    digest = source_digest_by_name[name]
                    counts[digest] = counts.get(digest, 0) + 1
                metrics.update({
                    "source_count": sum(path.is_file() for path in paths),
                    "accepted_count": len(items),
                    "virtual_capture_elapsed_seconds": max(
                        0.0, fake_clock.now() - initial_virtual_wall,
                    ),
                    "capture_batch_count": len(capture_wave_accepted_counts),
                    "incremental_capture_wave_count": max(
                        0, len(capture_wave_accepted_counts) - 1,
                    ),
                    "unique_source_count": len(set(source_digest_by_name.values())),
                    "accepted_journal_count": len(items),
                    "acknowledged_count": sum(
                        item.state == "acknowledged" for item in items
                    ),
                    "skipped_count": sum(
                        item.state == "skipped" for item in items
                    ),
                    "terminal_disposition_count": len(terminal),
                    "queue_completed_persisted": (
                        final_queue_row.get("completed") is True
                    ),
                    "post_cutoff_fresh_scan_observed": final_scan_observed,
                    "confirmed_upload_receipt_count": len(receipts),
                    "synthetic_confirmed_hash_count": len(inventory.existing_hashes),
                    "synthetic_confirmed_hashes_per_wave": [
                        len(confirmed_hashes_by_wave.get(batch_index, set()))
                        for batch_index in range(WORKLOAD_BATCH_COUNT)
                    ],
                    "dispatch_count": len(uploads),
                    "duplicate_dispatch_count": sum(
                        count - 1 for count in counts.values() if count > 1
                    ),
                    "duplicate_disposition_count": sum(
                        item.state == "acknowledged"
                        and item.disposition == "duplicate"
                        for item in items
                    ),
                    "producer_discovery_call_count": discovery_call_count,
                    "originals_created_count": len(source_digest_by_name),
                    "originals_preserved_count": sum(
                        path.is_file()
                        and hashlib.sha256(path.read_bytes()).hexdigest()
                        == source_digest_by_name.get(path.name)
                        for path in paths
                        if path.name in source_digest_by_name
                    ),
                    "originals_byte_exact": all(
                        path.is_file()
                        and hashlib.sha256(path.read_bytes()).hexdigest()
                        == source_digest_by_name.get(path.name, "")
                        for path in paths
                    ) and len(source_digest_by_name) == WORKLOAD_SOURCE_COUNT,
                    "upload_order": list(uploads),
                    "peak_journal_bytes": peak["journal_bytes"],
                    "peak_pending_count": peak["pending_count"],
                    "peak_original_bytes": peak["original_bytes"],
                    "peak_traced_memory_bytes": peak["traced_memory_bytes"],
                    "elapsed_seconds": real_clock.monotonic() - start_monotonic,
                    "failure_id": failure_id,
                })
                qa_directory = os.environ.get("PHP_GALLERY_WATCH_RECOVERY_QA_DIR")
                artifact_directory = (
                    Path(qa_directory) if qa_directory else
                    Path(tempfile.gettempdir()) / "php-gallery-watch-recovery-qa"
                )
                artifact_directory.mkdir(parents=True, exist_ok=True)
                report_path = artifact_directory / (
                    f"watcher-liveness-workload-{os.getpid()}-"
                    f"{threading.get_ident()}.json"
                )
                report_path.write_text(
                    json.dumps(metrics, indent=2, sort_keys=True),
                    encoding="utf-8",
                )
            except Exception:
                failure_id = failure_id or "workload_metrics_write_failed"
            if not tracemalloc_was_tracing and tracemalloc.is_tracing():
                tracemalloc.stop()

        self.assertEqual(
            "", failure_id,
            f"Workload liveness assertion failed ({failure_id}); "
            f"redacted metrics: {report_path}",
        )
        self.assertEqual(WORKLOAD_SOURCE_COUNT, metrics["accepted_journal_count"])
        self.assertEqual(WORKLOAD_SOURCE_COUNT, metrics["source_count"])
        self.assertEqual(WORKLOAD_SOURCE_COUNT, metrics["accepted_count"])
        self.assertIs(metrics["queue_completed_persisted"], True)
        self.assertIs(metrics["post_cutoff_fresh_scan_observed"], True)
        self.assertEqual(WORKLOAD_BATCH_COUNT, metrics["capture_batch_count"])
        self.assertEqual(
            [
                (batch_index + 1) * WORKLOAD_BATCH_SOURCE_COUNT
                for batch_index in range(WORKLOAD_BATCH_COUNT)
            ],
            metrics["capture_wave_accepted_counts"],
        )
        self.assertEqual(
            metrics["accepted_journal_count"],
            metrics["terminal_disposition_count"],
        )
        self.assertEqual(WORKLOAD_UNIQUE_SOURCE_COUNT, metrics["confirmed_upload_receipt_count"])
        self.assertEqual(WORKLOAD_UNIQUE_SOURCE_COUNT, metrics["dispatch_count"])
        self.assertEqual(WORKLOAD_UNIQUE_SOURCE_COUNT, metrics["unique_source_count"])
        self.assertEqual(
            WORKLOAD_UNIQUE_SOURCE_COUNT,
            metrics["synthetic_confirmed_hash_count"],
        )
        self.assertEqual(
            [WORKLOAD_BATCH_SOURCE_COUNT - 1] * WORKLOAD_BATCH_COUNT,
            metrics["synthetic_confirmed_hashes_per_wave"],
        )
        self.assertEqual(WORKLOAD_BATCH_COUNT, metrics["duplicate_disposition_count"])
        self.assertEqual(0, metrics["duplicate_dispatch_count"])
        self.assertEqual(WORKLOAD_SOURCE_COUNT, metrics["originals_preserved_count"])
        self.assertIs(metrics["originals_byte_exact"], True)
        expected_upload_order = [
            path.name
            for batch_index in range(WORKLOAD_BATCH_COUNT)
            for item_index, path in enumerate(paths[
                batch_index * WORKLOAD_BATCH_SOURCE_COUNT:
                (batch_index + 1) * WORKLOAD_BATCH_SOURCE_COUNT
            ])
            if item_index != 2
        ]
        self.assertEqual(expected_upload_order, metrics["upload_order"])


if __name__ == "__main__":
    unittest.main()
