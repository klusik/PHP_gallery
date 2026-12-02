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

import gc
import hashlib
import importlib.machinery
import importlib.util
import inspect
import json
import multiprocessing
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
from typing import Callable
from unittest import mock

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from uploader.watcher import state as watcher_state
from uploader import state_store
from uploader.flight_jobs import ImportBindings, connection_binding
from uploader.imports.manual_upload import ManualUploadThread
from uploader.models import ActivityEvent, ImportItem, ImportJob, JsonValue
from uploader import discovery as watch_discovery
from uploader.watcher.queue import (
    WATCH_QUEUE_STABILITY_MIN_SECONDS,
    WatchQueueStore,
    WatchSource,
    observe_watch_source,
)
from uploader.watcher.workers import watcher as watcher_worker
from uploader.watcher.ui.imports_activity import ImportActivityMixin
from uploader import http_transport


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
# Purpose: Make a resumed Finish wait on an exact synthetic server retry hint.
# Type: float. Units: seconds. Scope: one safe pre-dispatch retry before restart.
# Consumers: the restarted-Finish and held-Activity restart workload fixtures.
# Rationale: A distinct delay proves Retry-After survives queue persistence without
# sleeping in real time; the resumed fixture advances only its wall clock.
WORKLOAD_RESTART_RETRY_AFTER_SECONDS = 120.0
# Purpose: Keep real source metadata strictly before the synthetic Finish cutoff.
# Type: float. Units: seconds. Scope: one restarted-Finish workload's fake wall clock.
# Consumers: test_finished_capture_restarts_same_queue_without_replaying_ambiguous_upload.
# Rationale: Account for filesystem timestamp precision on Windows and POSIX.
WORKLOAD_SOURCE_CUTOFF_MARGIN_SECONDS = 1.0
# Purpose: Identify the optional Activity row held beside accepted Watcher work.
# Type: str. Units: event message. Scope: one isolated mixed restart fixture.
# Consumers: test_held_activity_finish_projection_and_restart_success.
# Rationale: A stable marker proves the real sidecar writer completed after release.
WORKLOAD_HELD_ACTIVITY_MESSAGE = "Held optional Activity fixture row"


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

    def test_finished_capture_restarts_same_queue_without_replaying_ambiguous_upload(
        self,
    ) -> None:
        """Resume one durable Finish after safe retry; retain an ambiguous result.

        Returns:
            None: One source remains byte exact, the same queue binding and
                Finish cutoff survive a real worker lease handoff, and an
                admitted unknown result is retained without another dispatch.
        """
        # Retire Tcl variables from preceding native UI cases on the test
        # thread before the first background Watcher starts allocating.
        gc.collect()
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
        state_patch = mock.patch.object(
            watcher_state, "STATE_PATH", profile / "upload_state.json",
        )
        profile_patch.start()
        state_patch.start()
        self.addCleanup(profile_patch.stop)
        self.addCleanup(state_patch.stop)

        source = folder / "finish-restart.jpg"
        original = b"single exact original through restart"
        source.write_bytes(original)
        real_clock = time
        source_stat = source.stat()
        fake_clock = FakeWallClock(
            max(
                real_clock.time(), source_stat.st_ctime, source_stat.st_mtime,
            ) + WORKLOAD_SOURCE_CUTOFF_MARGIN_SECONDS,
        )
        worker_time = SimpleNamespace(
            time=fake_clock.now,
            monotonic=real_clock.monotonic,
            sleep=real_clock.sleep,
        )
        time_patch = mock.patch.object(watcher_worker, "time", worker_time)
        time_patch.start()
        self.addCleanup(time_patch.stop)
        source_hash = hashlib.sha256(original).hexdigest()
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
        events: queue.Queue[object] = queue.Queue()
        upload_calls: list[tuple[str, bool]] = []
        finish_calls = 0
        original_finish_method: Callable[[float], None]
        worker_one: threading.Thread | None = None
        worker_two: threading.Thread | None = None
        failure_id = ""
        retained_retry_after: float | None = None
        original_cutoff = 0.0
        session_id = ""
        queue_binding = ""
        prompt_count_measured = False
        metrics: dict[str, int | bool | str | None] = {
            "lost_original_count": None,
            "safe_predispatch_retry_count": 0,
            "physical_request_start_count": 0,
            "duplicate_physical_request_count": 0,
            "explicit_finish_call_count": 0,
            "safe_retry_durably_persisted": False,
            "ambiguous_item_retained_for_review": False,
            "prompt_count_measured": prompt_count_measured,
            "profile_lease_reacquired_after_restart": False,
            "same_queue_session_after_restart": False,
            "source_byte_exact_after_restart": False,
        }

        def make_watcher(resume: bool) -> watcher_worker.WatcherThread:
            """Construct the real consumer against the same saved capture queue.

            Args:
                resume (bool): Restore the durable queue when true.

            Returns:
                WatcherThread: Configured production worker, not yet started.
            """
            with mock.patch.object(
                watcher_worker, "SimConnectCameraClient",
                return_value=mock.Mock(),
            ), mock.patch.object(
                watcher_worker, "WatchDirectorySignal",
                StaticDirectorySignal,
            ):
                watcher = self.main.WatcherThread(config, events)
            watcher.configure_drain(session, (), resume=resume)
            watcher._queue.clock = fake_clock.now
            watcher.remote_inventory = mock.Mock()
            watcher.remote_inventory.refresh.return_value = True
            watcher.remote_inventory.has_hash.return_value = False
            watcher.stability = mock.Mock()
            watcher.stability.stable.return_value = True
            watcher.sim_camera_metadata_fields = mock.Mock(return_value={})
            return watcher

        def finish_once(cutoff: float) -> None:
            """Count the one explicit Finish admission made by this fixture.

            Args:
                cutoff (float): User Finish cutoff admitted by the Watcher.

            Returns:
                None: Delegates the unmodified cutoff persistence to the queue.
            """
            nonlocal finish_calls
            finish_calls += 1
            original_finish_method(cutoff)

        try:
            worker_one = make_watcher(False)
            original_finish_method = worker_one._queue.finish
            worker_one._queue.finish = finish_once
            worker_one.request_drain()
            original_cutoff = float(worker_one._queue.data["cutoff"])
            session_id = str(worker_one._queue.data["session_id"])
            queue_binding = str(worker_one._queue.binding)
            first_journal = worker_one._queue.path
            if not max(source_stat.st_ctime, source_stat.st_mtime) < original_cutoff:
                failure_id = "source_metadata_not_pre_cutoff"
            if not worker_one._queue.data.get("frozen"):
                raise RuntimeError("Finish was not durably frozen before start.")

            def safe_before_dispatch(
                _url: str,
                _path: Path,
                _metadata: dict[str, str],
                _file_hash: str,
                _expected_size: int,
            ) -> dict[str, int]:
                """Inject one exact 429 before any request could start.

                Args:
                    _url (str): Synthetic upload endpoint.
                    _path (Path): Exact source at the queue head.
                    _metadata (dict[str, str]): Empty simulator metadata.
                    _file_hash (str): Verified source digest.
                    _expected_size (int): Verified source size.

                Returns:
                    dict[str, int]: Never returned; models a proven safe refusal.
                Raises:
                    LegacyUploadResponseError: Typed pre-dispatch 429 and delay.
                """
                upload_calls.append(("safe_retry", False))
                raise http_transport.LegacyUploadResponseError(
                    429, int(WORKLOAD_RESTART_RETRY_AFTER_SECONDS),
                    request_started=False,
                )

            worker_one.upload_watched_file = safe_before_dispatch
            worker_one.start()
            deadline = real_clock.monotonic() + WORKLOAD_EVENT_TIMEOUT_SECONDS
            while real_clock.monotonic() < deadline:
                head = worker_one._queue.head()
                if head is not None and head.state == "retry_wait":
                    retained_retry_after = head.next_retry_at - fake_clock.now()
                    if head.http_status != 429:
                        failure_id = "safe_retry_status_not_persisted"
                    break
                if not worker_one.is_alive():
                    failure_id = "first_owner_exited_before_safe_retry"
                    break
                real_clock.sleep(WORKLOAD_SAMPLE_INTERVAL_SECONDS)
            else:
                failure_id = "safe_retry_not_persisted"
            if retained_retry_after != WORKLOAD_RESTART_RETRY_AFTER_SECONDS:
                failure_id = failure_id or "retry_after_not_exactly_preserved"

            row_before_restart = watcher_worker.WatchQueueStore.read_journal(
                first_journal,
            )
            persisted_items = row_before_restart.get("items")
            persisted_retry = (
                persisted_items[0]
                if isinstance(persisted_items, list) and persisted_items
                and isinstance(persisted_items[0], dict) else None
            )
            metrics["safe_retry_durably_persisted"] = bool(
                persisted_retry is not None
                and persisted_retry.get("state") == "retry_wait"
                and persisted_retry.get("http_status") == 429
                and persisted_retry.get("next_retry_at")
                == fake_clock.now() + WORKLOAD_RESTART_RETRY_AFTER_SECONDS
            )
            if not metrics["safe_retry_durably_persisted"]:
                failure_id = failure_id or "safe_retry_not_durably_persisted"
            if (row_before_restart.get("cutoff") != original_cutoff
                    or row_before_restart.get("session_id") != session_id
                    or row_before_restart.get("binding") != queue_binding):
                failure_id = failure_id or "finish_identity_changed_before_restart"
            worker_one.stop()
            worker_one._producer_wake.set()
            worker_one._consumer_wake.set()
            worker_one.join(WORKLOAD_EVENT_TIMEOUT_SECONDS)
            if worker_one.is_alive():
                failure_id = failure_id or "first_owner_did_not_release_for_restart"
            profile_lease_probe = watcher_worker.UploadPipelineLease(profile)
            try:
                profile_lease_probe.acquire()
            except watcher_worker.LinkedTargetLeaseError:
                failure_id = failure_id or "first_profile_lease_not_released"
            else:
                profile_lease_probe.release()

            fake_clock.advance(
                max(
                    0.0,
                    float(row_before_restart["items"][0]["next_retry_at"])
                    - fake_clock.now(),
                ),
            )
            worker_two = make_watcher(True)
            if (worker_two._queue.path != first_journal
                    or worker_two._queue.data.get("session_id") != session_id
                    or worker_two._queue.binding != queue_binding
                    or worker_two._queue.data.get("cutoff") != original_cutoff):
                failure_id = failure_id or "restart_did_not_restore_same_finished_queue"

            def ambiguous_after_dispatch(
                _url: str,
                path: Path,
                _metadata: dict[str, str],
                _file_hash: str,
                _expected_size: int,
            ) -> dict[str, int]:
                """Admit one request and keep its unknown server result for review.

                Args:
                    _url (str): Synthetic upload endpoint.
                    path (Path): Exact source at the durable FIFO head.
                    _metadata (dict[str, str]): Empty simulator metadata.
                    _file_hash (str): Verified source digest.
                    _expected_size (int): Verified source size.

                Returns:
                    dict[str, int]: Never returned; the server outcome is unknown.

                Raises:
                    LegacyUploadResponseError: Ambiguous admitted HTTP failure.
                """
                upload_calls.append((path.name, True))
                worker_two._mark_watch_dispatch()
                try:
                    raise http_transport.LegacyUploadResponseError(
                        502, request_started=True,
                    )
                finally:
                    worker_two._transport_active.clear()

            worker_two.upload_watched_file = ambiguous_after_dispatch
            worker_two.start()
            deadline = real_clock.monotonic() + WORKLOAD_EVENT_TIMEOUT_SECONDS
            while real_clock.monotonic() < deadline:
                head = worker_two._queue.head()
                if head is not None and head.state == "uncertain":
                    break
                if not worker_two.is_alive():
                    failure_id = failure_id or "resumed_owner_exited_before_ambiguity"
                    break
                real_clock.sleep(WORKLOAD_SAMPLE_INTERVAL_SECONDS)
            else:
                failure_id = failure_id or "ambiguous_outcome_not_retained"
            persisted_after = watcher_worker.WatchQueueStore.read_journal(
                first_journal,
            )
            final_head = worker_two._queue.head()
            metrics.update({
                "lost_original_count": int(
                    not source.is_file()
                    or hashlib.sha256(source.read_bytes()).hexdigest() != source_hash
                ),
                "safe_predispatch_retry_count": sum(
                    not did_start for _name, did_start in upload_calls
                ),
                "physical_request_start_count": sum(
                    did_start for _name, did_start in upload_calls
                ),
                "duplicate_physical_request_count": max(
                    0, sum(did_start for _name, did_start in upload_calls) - 1,
                ),
                "explicit_finish_call_count": finish_calls,
                "ambiguous_item_retained_for_review": (
                    final_head is not None and final_head.state == "uncertain"
                    and persisted_after.get("cutoff") == original_cutoff
                    and persisted_after.get("frozen") is True
                    and persisted_after.get("completed") is not True
                ),
                "same_queue_session_after_restart": (
                    persisted_after.get("session_id") == session_id
                    and persisted_after.get("binding") == queue_binding
                    and persisted_after.get("cutoff") == original_cutoff
                ),
                "profile_lease_reacquired_after_restart": (
                    worker_two._pipeline_lease is not None
                    and worker_two._pipeline_lease._native is not None
                ),
                "source_byte_exact_after_restart": (
                    source.is_file()
                    and hashlib.sha256(source.read_bytes()).hexdigest() == source_hash
                ),
            })
            if not metrics["ambiguous_item_retained_for_review"]:
                failure_id = failure_id or "ambiguous_result_not_safely_retained"
            if not metrics["same_queue_session_after_restart"]:
                failure_id = failure_id or "same_finish_not_verified_after_restart"
            if metrics["lost_original_count"] != 0:
                failure_id = failure_id or "original_not_byte_exact_after_restart"
        except Exception as exc:  # noqa: BLE001
            failure_id = failure_id or f"restart_fixture_exception_{type(exc).__name__}"
        finally:
            for worker in (worker_one, worker_two):
                if worker is None:
                    continue
                worker.stop()
                worker._producer_wake.set()
                worker._consumer_wake.set()
                if worker.ident is not None:
                    worker.join(WORKLOAD_EVENT_TIMEOUT_SECONDS)

        self.assertEqual("", failure_id, f"Restart workload failed: {failure_id}")
        self.assertEqual(0, metrics["lost_original_count"])
        self.assertEqual(1, metrics["safe_predispatch_retry_count"])
        self.assertEqual(1, metrics["physical_request_start_count"])
        self.assertEqual(0, metrics["duplicate_physical_request_count"])
        self.assertEqual(1, metrics["explicit_finish_call_count"])
        self.assertIs(metrics["safe_retry_durably_persisted"], True)
        self.assertIs(metrics["ambiguous_item_retained_for_review"], True)
        self.assertIs(metrics["profile_lease_reacquired_after_restart"], True)
        self.assertIs(metrics["same_queue_session_after_restart"], True)
        self.assertIs(metrics["source_byte_exact_after_restart"], True)
        self.assertIs(metrics["prompt_count_measured"], False)

    def test_held_activity_finish_projection_and_restart_success(self) -> None:
        """Hold optional Activity while the same finished queue resumes.

        Returns:
            None: One real Watcher owner persists Retry-After, a second owner
                automatically confirms the same source, and read-only recovery
                plus accepted Import save finish during the Activity hold.
        """
        activity_writer_type = getattr(state_store, "ActivityWriter", None)
        if not callable(activity_writer_type):
            self.skipTest("Pinned runtime predates the optional Activity sidecar.")
        restore_parameters = inspect.signature(
            watcher_worker.WatchQueueStore.restore,
        ).parameters
        if "read_only" not in restore_parameters:
            self.skipTest("Pinned runtime predates validated read-only queue projection.")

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
        state_patch = mock.patch.object(
            watcher_state, "STATE_PATH", profile / "upload_state.json",
        )
        profile_patch.start()
        state_patch.start()
        self.addCleanup(profile_patch.stop)
        self.addCleanup(state_patch.stop)

        source = folder / "same-owner-restart.jpg"
        original = b"one exact source through Activity hold and restart"
        source.write_bytes(original)
        source_hash = hashlib.sha256(original).hexdigest()
        source_stat = source.stat()
        real_clock = time
        fake_clock = FakeWallClock(
            max(source_stat.st_ctime, source_stat.st_mtime, real_clock.time())
            + WORKLOAD_SOURCE_CUTOFF_MARGIN_SECONDS,
        )
        worker_time = SimpleNamespace(
            time=fake_clock.now,
            monotonic=real_clock.monotonic,
            sleep=real_clock.sleep,
        )
        time_patch = mock.patch.object(watcher_worker, "time", worker_time)
        time_patch.start()
        self.addCleanup(time_patch.stop)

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
        events: queue.Queue[object] = queue.Queue()
        state_path = profile / "upload_state.json"
        atomic_write = state_store.atomic_write_json
        atomic_write(state_path, state_store.default_upload_state())
        ledger_before = state_path.read_bytes()
        store = state_store.JobStateStore(state_path)
        activity_path_provider = getattr(store, "_activity_history_path", None)
        append_events = getattr(store, "append_events", None)
        if not callable(activity_path_provider) or not callable(append_events):
            self.skipTest("Pinned runtime has no independent Activity history owner.")
        activity_path = activity_path_provider()

        activity_started = threading.Event()
        release_activity = threading.Event()
        import_finished = threading.Event()
        projection_finished = threading.Event()
        import_errors: list[str] = []
        projection_errors: list[str] = []
        projection_facts: dict[str, object] = {}
        readback_failure_injected = False
        readback_patch_stop: Callable[[], None] | None = None
        ledger_after_import = b""
        activity_writer = activity_writer_type(store)
        import_thread: threading.Thread | None = None
        projection_thread: threading.Thread | None = None
        worker_one: watcher_worker.WatcherThread | None = None
        worker_two: watcher_worker.WatcherThread | None = None
        upload_attempts: list[tuple[str, bool]] = []
        safe_retry_deadline: float | None = None
        resumed_upload_owner_ident: int | None = None
        retry_item_id = ""
        retry_sequence = 0
        cutoff = 0.0
        queue_binding = ""
        session_id = ""
        finish_calls = 0
        explicit_finish_actions = 0
        post_restart_finish_actions = 0
        activity_writer_closed = False
        failure_id = ""
        report_path: Path | None = None
        metrics: dict[str, JsonValue] = {
            "schema_version": 1,
            "scenario": "held_activity_finished_queue_restart_success",
            "activity_write_held": False,
            "read_only_projection_completed_during_activity_hold": False,
            "read_only_projection_preserved_journal_bytes": False,
            "transient_readback_failure_recovered_exact_row": False,
            "import_save_completed_during_activity_hold": False,
            "accepted_ledger_bytes_unchanged_during_activity_hold": False,
            "accepted_import_job_preserved_after_restart": False,
            "activity_row_read_after_release": False,
            "safe_retry_after_seconds": None,
            "explicit_finish_action_count": 0,
            "finish_journal_publication_count": 0,
            "post_restart_finish_action_count": 0,
            "gui_modal_prompts_measured": False,
            "operator_action_measurement_scope": (
                "counts direct WatcherThread Finish calls; GUI prompts/review clicks unmeasured"
            ),
            "transport_evidence": "injected local positive response; no live Gallery request",
            "same_queue_session_after_restart": False,
            "same_binding_and_cutoff_after_restart": False,
            "same_retry_item_after_restart": False,
            "automatic_resume_owner_count": 0,
            "confirmed_receipt_count": 0,
            "upload_callback_invocation_count": 0,
            "synthetic_dispatch_start_count": 0,
            "duplicate_synthetic_dispatch_count": 0,
            "queue_completed_persisted": False,
            "source_byte_exact_after_restart": False,
            "lost_response_reconciliation": (
                "not exercised; separate ambiguous-restart fixture retains unknown result"
            ),
            "failure_id": "",
        }

        def make_watcher(resume: bool) -> watcher_worker.WatcherThread:
            """Construct the real capture owner for the exact saved session.

            Args:
                resume (bool): Restore the durable queue when true.
            Returns:
                WatcherThread: Configured production owner, not yet started.
            """
            with mock.patch.object(
                watcher_worker, "SimConnectCameraClient",
                return_value=mock.Mock(),
            ), mock.patch.object(
                watcher_worker, "WatchDirectorySignal", StaticDirectorySignal,
            ):
                watcher = self.main.WatcherThread(config, events)
            watcher.configure_drain(session, (), resume=resume)
            watcher._queue.clock = fake_clock.now
            watcher.remote_inventory = mock.Mock()
            watcher.remote_inventory.refresh.return_value = True
            watcher.remote_inventory.has_hash.return_value = False
            watcher.stability = mock.Mock()
            watcher.stability.stable.return_value = True
            watcher.sim_camera_metadata_fields = mock.Mock(return_value={})
            return watcher

        def fail_before_dispatch(
            _url: str,
            _path: Path,
            _metadata: dict[str, str],
            _file_hash: str,
            _expected_size: int,
        ) -> dict[str, int]:
            """Persist one explicit 429 that proves no physical request began.

            Args:
                _url (str): Synthetic upload endpoint.
                _path (Path): Exact source at the frozen FIFO head.
                _metadata (dict[str, str]): Empty simulator metadata.
                _file_hash (str): Verified original source digest.
                _expected_size (int): Verified source byte count.
            Returns:
                dict[str, int]: Never returned for a proven safe refusal.
            Raises:
                LegacyUploadResponseError: Typed pre-dispatch 429 and delay.
            """
            upload_attempts.append((source.name, False))
            raise http_transport.LegacyUploadResponseError(
                429, int(WORKLOAD_RESTART_RETRY_AFTER_SECONDS),
                request_started=False,
            )

        def confirm_after_restart(
            _url: str,
            path: Path,
            _metadata: dict[str, str],
            file_hash: str,
            _expected_size: int,
        ) -> dict[str, int]:
            """Return one synthetic positive confirmation from the new owner.

            Args:
                _url (str): Synthetic upload endpoint.
                path (Path): Exact source restored at the saved FIFO head.
                _metadata (dict[str, str]): Empty simulator metadata.
                file_hash (str): Verified source digest passed to transport.
                _expected_size (int): Verified source byte count.
            Returns:
                dict[str, int]: Production worker's positive upload response.
            """
            nonlocal resumed_upload_owner_ident
            resumed_upload_owner_ident = threading.get_ident()
            upload_attempts.append((path.name, True))
            if hashlib.sha256(path.read_bytes()).hexdigest() != file_hash:
                raise RuntimeError("Restarted source digest changed.")
            assert worker_two is not None
            worker_two._mark_watch_dispatch()
            return {"uploaded": 1, "scanned": 1}

        def hold_activity_write(
            destination: Path, payload: dict[str, JsonValue], *,
            require_sync: bool = False, max_bytes: int | None = None,
        ) -> None:
            """Hold only the optional sidecar before atomic publication.

            Args:
                destination (Path): Exact state document selected by its owner.
                payload (dict[str, JsonValue]): Complete bounded JSON payload.
                require_sync (bool): Whether the selected write requires fsync.
                max_bytes (int | None): Accepted snapshot byte cap, if supplied.
            Returns:
                None: Releases the selected sidecar write, then publishes normally.
            """
            if destination == activity_path:
                activity_started.set()
                if not release_activity.wait(WORKLOAD_EVENT_TIMEOUT_SECONDS):
                    raise TimeoutError("Held Activity write was not released.")
            # The pinned pre-fix replay has no accepted snapshot cap argument.
            size_limit = {'max_bytes': max_bytes} if max_bytes is not None else {}
            atomic_write(destination, payload, require_sync=require_sync, **size_limit)

        original_read_journal = watcher_worker.WatchQueueStore.read_journal

        def transient_retry_row_read(path: Path) -> dict[str, JsonValue]:
            """Inject one read error only after the exact retry row is published.

            Args:
                path (Path): Journal path requested by the existing queue owner.
            Returns:
                dict[str, JsonValue]: Strictly decoded durable journal document.
            Raises:
                OSError: One transient post-publication readback failure.
            """
            nonlocal readback_failure_injected
            row = original_read_journal(path)
            items = row.get("items")
            head = items[0] if isinstance(items, list) and items else None
            source_row = head.get("source") if isinstance(head, dict) else None
            if (path == journal_path and not readback_failure_injected
                    and row.get("session_id") == session_id
                    and row.get("binding") == queue_binding
                    and row.get("cutoff") == cutoff
                    and isinstance(head, dict)
                    and isinstance(source_row, dict)
                    and head.get("state") == "retry_wait"
                    and head.get("http_status") == 429
                    and source_row.get("path") == str(source)):
                readback_failure_injected = True
                raise OSError("fixture transient retry-row readback failure")
            return row

        def save_import_job() -> None:
            """Persist one accepted Import job while Activity fsync is held.

            Returns:
                None: Captures the real save result and exact ledger bytes.
            """
            nonlocal ledger_after_import
            try:
                store.save_job(import_job)
                ledger_after_import = state_path.read_bytes()
            except Exception as error:  # noqa: BLE001
                import_errors.append(type(error).__name__)
            finally:
                import_finished.set()

        def read_validated_projection() -> None:
            """Read the same journal through the production read-only restore.

            Returns:
                None: Captures identity, cutoff, order and retry-head facts.
            """
            try:
                read_only = watcher_worker.WatchQueueStore(
                    journal_path, queue_binding, folder, False,
                )
                read_only.restore(read_only=True)
                row = read_only.committed_snapshot()
                items = row.get("items")
                first = items[0] if isinstance(items, list) and items else None
                projection_facts.update({
                    "session_id": row.get("session_id"),
                    "binding": row.get("binding"),
                    "cutoff": row.get("cutoff"),
                    "order_verified": row.get("order_verified"),
                    "head_state": first.get("state") if isinstance(first, dict) else None,
                    "head_retry_at": first.get("next_retry_at") if isinstance(first, dict) else None,
                    "head_item_id": first.get("item_id") if isinstance(first, dict) else None,
                    "head_sequence": first.get("sequence") if isinstance(first, dict) else None,
                    "head_source_path": (
                        first.get("source", {}).get("path")
                        if isinstance(first, dict)
                        and isinstance(first.get("source"), dict) else None
                    ),
                    "head_sha256": first.get("sha256") if isinstance(first, dict) else None,
                })
            except Exception as error:  # noqa: BLE001
                projection_errors.append(type(error).__name__)
            finally:
                projection_finished.set()

        journal_path = session / "watch-drain.json"
        journal_bytes_before_projection = b""
        final_queue_row: dict[str, JsonValue] = {}
        receipt_count = 0
        writer_patch = mock.patch.object(
            state_store, "atomic_write_json", side_effect=hold_activity_write,
        )
        try:
            with writer_patch:
                self.assertTrue(activity_writer.submit(ActivityEvent(
                    level="info", message=WORKLOAD_HELD_ACTIVITY_MESSAGE,
                    operation="watcher", timestamp=fake_clock.now(),
                )))
                if not activity_started.wait(WORKLOAD_EVENT_TIMEOUT_SECONDS):
                    failure_id = "activity_write_not_held"
                    raise TimeoutError(failure_id)
                metrics["activity_write_held"] = True

                import_job = ImportJob.create(
                    "files", "held Activity preservation", "fixture gallery",
                )
                import_thread = threading.Thread(target=save_import_job, daemon=True)
                import_thread.start()
                if not import_finished.wait(WORKLOAD_EVENT_TIMEOUT_SECONDS):
                    failure_id = "import_save_blocked_by_activity"
                    raise TimeoutError(failure_id)
                metrics["import_save_completed_during_activity_hold"] = not import_errors
                metrics["accepted_ledger_bytes_unchanged_during_activity_hold"] = (
                    ledger_after_import != b""
                    and state_path.read_bytes() == ledger_after_import
                )
                if not metrics["accepted_ledger_bytes_unchanged_during_activity_hold"]:
                    failure_id = "held_activity_changed_accepted_ledger_bytes"
                    raise RuntimeError(failure_id)

                worker_one = make_watcher(False)
                original_finish = worker_one._queue.finish

                def count_finish(cutoff_value: float) -> None:
                    """Count the one real explicit Finish journal publication.

                    Args:
                        cutoff_value (float): Exact user Finish cutoff.
                    Returns:
                        None: Delegates the unmodified production transition.
                    """
                    nonlocal finish_calls
                    finish_calls += 1
                    original_finish(cutoff_value)

                worker_one._queue.finish = count_finish
                original_request_drain = worker_one.request_drain

                def explicit_finish_action() -> None:
                    """Invoke and count the fixture's single owner Finish action.

                    Returns:
                        None: Delegates the real Watcher request_drain path.
                    """
                    nonlocal explicit_finish_actions
                    explicit_finish_actions += 1
                    original_request_drain()

                worker_one.request_drain = explicit_finish_action
                worker_one.upload_watched_file = fail_before_dispatch
                explicit_finish_action()
                cutoff = float(worker_one._queue.data["cutoff"])
                queue_binding = str(worker_one._queue.binding)
                session_id = str(worker_one._queue.data["session_id"])
                readback_patcher = mock.patch.object(
                    watcher_worker.WatchQueueStore,
                    "read_journal",
                    side_effect=transient_retry_row_read,
                )
                readback_patcher.start()
                readback_patch_stop = readback_patcher.stop
                worker_one.start()

                deadline = real_clock.monotonic() + WORKLOAD_EVENT_TIMEOUT_SECONDS
                while real_clock.monotonic() < deadline:
                    head = worker_one._queue.head()
                    if head is not None and head.state == "retry_wait":
                        safe_retry_deadline = head.next_retry_at
                        retry_item_id = head.item_id
                        retry_sequence = head.sequence
                        break
                    if not worker_one.is_alive():
                        failure_id = "first_owner_exited_before_safe_retry"
                        break
                    real_clock.sleep(WORKLOAD_SAMPLE_INTERVAL_SECONDS)
                if safe_retry_deadline is None:
                    failure_id = failure_id or "safe_retry_not_persisted"
                    raise TimeoutError(failure_id)
                readback_patch_stop()
                readback_patch_stop = None
                metrics["transient_readback_failure_recovered_exact_row"] = (
                    readback_failure_injected
                    and worker_one._queue.head() is not None
                    and worker_one._queue.head().state == "retry_wait"
                    and worker_one._queue.head().item_id == retry_item_id
                )
                if not metrics["transient_readback_failure_recovered_exact_row"]:
                    failure_id = "transient_readback_recovery_not_proven"
                    raise RuntimeError(failure_id)
                retry_after = safe_retry_deadline - fake_clock.now()
                metrics["safe_retry_after_seconds"] = retry_after
                if retry_after != WORKLOAD_RESTART_RETRY_AFTER_SECONDS:
                    failure_id = "retry_after_not_exactly_persisted"
                    raise RuntimeError(failure_id)

                journal_bytes_before_projection = journal_path.read_bytes()
                projection_thread = threading.Thread(
                    target=read_validated_projection, daemon=True,
                )
                projection_thread.start()
                if not projection_finished.wait(WORKLOAD_EVENT_TIMEOUT_SECONDS):
                    failure_id = "read_only_projection_blocked_by_activity"
                    raise TimeoutError(failure_id)
                metrics["read_only_projection_completed_during_activity_hold"] = (
                    not projection_errors
                    and projection_facts.get("session_id") == session_id
                    and projection_facts.get("binding") == queue_binding
                    and projection_facts.get("cutoff") == cutoff
                    and projection_facts.get("order_verified") is True
                    and projection_facts.get("head_state") == "retry_wait"
                    and projection_facts.get("head_retry_at") == safe_retry_deadline
                    and projection_facts.get("head_item_id") == retry_item_id
                    and projection_facts.get("head_sequence") == retry_sequence
                    and projection_facts.get("head_source_path") == str(source)
                    and projection_facts.get("head_sha256") == source_hash
                )
                metrics["read_only_projection_preserved_journal_bytes"] = (
                    journal_path.read_bytes() == journal_bytes_before_projection
                )
                if not metrics["read_only_projection_completed_during_activity_hold"]:
                    failure_id = "recoverable_projection_missing_exact_retry_witness"
                    raise RuntimeError(failure_id)
                if not metrics["read_only_projection_preserved_journal_bytes"]:
                    failure_id = "read_only_projection_changed_journal_bytes"
                    raise RuntimeError(failure_id)

                worker_one.stop()
                worker_one._producer_wake.set()
                worker_one._consumer_wake.set()
                worker_one.join(WORKLOAD_EVENT_TIMEOUT_SECONDS)
                if worker_one.is_alive():
                    failure_id = "first_owner_did_not_release_for_restart"
                    raise TimeoutError(failure_id)
                profile_lease_probe = watcher_worker.UploadPipelineLease(profile)
                profile_lease_probe.acquire()
                profile_lease_probe.release()

                fake_clock.advance(max(0.0, safe_retry_deadline - fake_clock.now()))
                worker_two = make_watcher(True)
                if (worker_two._queue.path != journal_path
                        or worker_two._queue.data.get("session_id") != session_id
                        or worker_two._queue.binding != queue_binding
                        or worker_two._queue.data.get("cutoff") != cutoff):
                    failure_id = "restart_changed_finished_queue_identity"
                    raise RuntimeError(failure_id)
                original_resumed_request_drain = worker_two.request_drain

                def count_post_restart_finish_action() -> None:
                    """Count any explicit Finish action issued after restart.

                    Returns:
                        None: Delegates the original owner method if called.
                    """
                    nonlocal post_restart_finish_actions
                    post_restart_finish_actions += 1
                    original_resumed_request_drain()

                worker_two.request_drain = count_post_restart_finish_action
                worker_two.upload_watched_file = confirm_after_restart
                original_resumed_start = worker_two.start
                resumed_start_calls = 0

                def count_automatic_resume_start() -> None:
                    """Count the actual restored owner thread start call.

                    Returns:
                        None: Starts the production Watcher thread unchanged.
                    """
                    nonlocal resumed_start_calls
                    resumed_start_calls += 1
                    original_resumed_start()

                worker_two.start = count_automatic_resume_start
                worker_two.start()
                deadline = real_clock.monotonic() + WORKLOAD_EVENT_TIMEOUT_SECONDS
                while real_clock.monotonic() < deadline:
                    final_queue_row = worker_two._queue.data
                    if final_queue_row.get("completed") is True:
                        break
                    if not worker_two.is_alive():
                        failure_id = "resumed_owner_exited_before_terminal_confirmation"
                        break
                    real_clock.sleep(WORKLOAD_SAMPLE_INTERVAL_SECONDS)
                if final_queue_row.get("completed") is not True:
                    failure_id = failure_id or "automatic_resume_did_not_complete"
                    raise TimeoutError(failure_id)
                final_queue_row = watcher_worker.WatchQueueStore.read_journal(
                    journal_path,
                )
                metrics["automatic_resume_owner_count"] = int(
                    resumed_start_calls == 1
                    and resumed_upload_owner_ident is not None
                    and resumed_upload_owner_ident == worker_two.ident
                )
                persisted_items = final_queue_row.get("items")
                if not isinstance(persisted_items, list):
                    failure_id = "completed_queue_has_no_item_collection"
                    raise ValueError(failure_id)
                final_head = (
                    persisted_items[0]
                    if persisted_items and isinstance(persisted_items[0], dict)
                    else None
                )
                receipt_count = sum(
                    isinstance(item, dict)
                    and item.get("state") == "acknowledged"
                    and item.get("disposition") in ("uploaded", "confirmed_by_receipt")
                    for item in persisted_items
                )
                metrics.update({
                    "explicit_finish_action_count": explicit_finish_actions,
                    "finish_journal_publication_count": finish_calls,
                    "post_restart_finish_action_count": post_restart_finish_actions,
                    "same_queue_session_after_restart": (
                        final_queue_row.get("session_id") == session_id
                    ),
                    "same_binding_and_cutoff_after_restart": (
                        final_queue_row.get("binding") == queue_binding
                        and final_queue_row.get("cutoff") == cutoff
                    ),
                    "same_retry_item_after_restart": (
                        final_head is not None
                        and final_head.get("item_id") == retry_item_id
                        and final_head.get("sequence") == retry_sequence
                        and final_head.get("source", {}).get("path") == str(source)
                        and final_head.get("sha256") == source_hash
                    ),
                    "confirmed_receipt_count": receipt_count,
                    "upload_callback_invocation_count": len(upload_attempts),
                    "synthetic_dispatch_start_count": sum(
                        did_start for _name, did_start in upload_attempts
                    ),
                    "duplicate_synthetic_dispatch_count": max(
                        0, sum(did_start for _name, did_start in upload_attempts) - 1,
                    ),
                    "queue_completed_persisted": (
                        final_queue_row.get("completed") is True
                    ),
                    "source_byte_exact_after_restart": (
                        source.is_file()
                        and hashlib.sha256(source.read_bytes()).hexdigest() == source_hash
                    ),
                })
                if not metrics["same_queue_session_after_restart"]:
                    failure_id = "restart_session_identity_changed"
                elif metrics["automatic_resume_owner_count"] != 1:
                    failure_id = "resumed_owner_thread_not_measured"
                elif not metrics["same_binding_and_cutoff_after_restart"]:
                    failure_id = "restart_binding_or_cutoff_changed"
                elif not metrics["same_retry_item_after_restart"]:
                    failure_id = "restart_retry_item_identity_changed"
                elif receipt_count != 1:
                    failure_id = "automatic_resume_missing_terminal_receipt"
                elif len(upload_attempts) != 2 or sum(
                    did_start for _name, did_start in upload_attempts
                ) != 1:
                    failure_id = "retry_replayed_or_dispatch_count_changed"
                elif explicit_finish_actions != 1 or finish_calls != 1:
                    failure_id = "explicit_finish_action_count_changed"
                elif post_restart_finish_actions != 0:
                    failure_id = "restart_required_another_finish_action"
                elif not metrics["source_byte_exact_after_restart"]:
                    failure_id = "original_not_byte_exact_after_restart"

            release_activity.set()
            activity_writer_closed = activity_writer.close(
                WORKLOAD_EVENT_TIMEOUT_SECONDS,
            )
            if import_thread is not None:
                import_thread.join(WORKLOAD_EVENT_TIMEOUT_SECONDS)
            if projection_thread is not None:
                projection_thread.join(WORKLOAD_EVENT_TIMEOUT_SECONDS)
        except Exception as exc:  # noqa: BLE001
            failure_id = failure_id or f"activity_restart_exception_{type(exc).__name__}"
            metrics["failure_id"] = failure_id
        finally:
            release_activity.set()
            if readback_patch_stop is not None:
                readback_patch_stop()
            if activity_writer is not None and not activity_writer_closed:
                activity_writer_closed = activity_writer.close(
                    WORKLOAD_EVENT_TIMEOUT_SECONDS,
                )
            for worker in (worker_one, worker_two):
                if worker is None:
                    continue
                worker.stop()
                worker._producer_wake.set()
                worker._consumer_wake.set()
                if worker.ident is not None:
                    worker.join(WORKLOAD_EVENT_TIMEOUT_SECONDS)
            for thread in (import_thread, projection_thread):
                if thread is not None:
                    thread.join(WORKLOAD_EVENT_TIMEOUT_SECONDS)

        try:
            saved_job = store.get_job(import_job.id) if import_thread is not None else None
            metrics["accepted_import_job_preserved_after_restart"] = (
                saved_job is not None and saved_job.to_dict() == import_job.to_dict()
            )
            metrics["activity_row_read_after_release"] = any(
                event.message == WORKLOAD_HELD_ACTIVITY_MESSAGE
                for event in store.list_events()
            )
            if not activity_writer_closed:
                failure_id = failure_id or "activity_writer_did_not_flush_after_release"
            if import_errors or import_thread is None or import_thread.is_alive():
                failure_id = failure_id or "accepted_import_save_failed"
            if not metrics["accepted_ledger_bytes_unchanged_during_activity_hold"]:
                failure_id = failure_id or "held_activity_changed_accepted_ledger_bytes"
            if not metrics["accepted_import_job_preserved_after_restart"]:
                failure_id = failure_id or "activity_or_watcher_changed_import_job"
            if not metrics["activity_row_read_after_release"]:
                failure_id = failure_id or "activity_row_missing_after_release"
        except Exception as exc:  # noqa: BLE001
            failure_id = failure_id or f"post_release_evidence_{type(exc).__name__}"

        metrics["explicit_finish_action_count"] = explicit_finish_actions
        metrics["finish_journal_publication_count"] = finish_calls
        metrics["failure_id"] = failure_id
        artifact_directory_text = os.environ.get("PHP_GALLERY_WATCH_RECOVERY_QA_DIR")
        artifact_directory = (
            Path(artifact_directory_text) if artifact_directory_text else
            Path(tempfile.gettempdir()) / "php-gallery-watch-recovery-qa"
        )
        artifact_directory.mkdir(parents=True, exist_ok=True)
        report_path = artifact_directory / (
            f"watcher-activity-restart-{os.getpid()}-"
            f"{threading.get_ident()}.json"
        )
        report_path.write_text(
            json.dumps(metrics, indent=2, sort_keys=True), encoding="utf-8",
        )

        self.assertEqual(
            "", failure_id,
            f"Activity/restart workload failed ({failure_id}); redacted metrics: {report_path}",
        )
        self.assertTrue(metrics["activity_write_held"])
        self.assertTrue(metrics["read_only_projection_completed_during_activity_hold"])
        self.assertTrue(metrics["read_only_projection_preserved_journal_bytes"])
        self.assertTrue(metrics["transient_readback_failure_recovered_exact_row"])
        self.assertTrue(metrics["import_save_completed_during_activity_hold"])
        self.assertTrue(metrics["accepted_ledger_bytes_unchanged_during_activity_hold"])
        self.assertTrue(metrics["accepted_import_job_preserved_after_restart"])
        self.assertTrue(metrics["activity_row_read_after_release"])
        self.assertEqual(WORKLOAD_RESTART_RETRY_AFTER_SECONDS, metrics["safe_retry_after_seconds"])
        self.assertEqual(1, metrics["explicit_finish_action_count"])
        self.assertEqual(1, metrics["finish_journal_publication_count"])
        self.assertEqual(0, metrics["post_restart_finish_action_count"])
        self.assertIs(metrics["gui_modal_prompts_measured"], False)
        self.assertTrue(metrics["same_queue_session_after_restart"])
        self.assertTrue(metrics["same_binding_and_cutoff_after_restart"])
        self.assertTrue(metrics["same_retry_item_after_restart"])
        self.assertEqual(1, metrics["automatic_resume_owner_count"])
        self.assertEqual(1, metrics["confirmed_receipt_count"])
        self.assertEqual(2, metrics["upload_callback_invocation_count"])
        self.assertEqual(1, metrics["synthetic_dispatch_start_count"])
        self.assertEqual(0, metrics["duplicate_synthetic_dispatch_count"])
        self.assertTrue(metrics["queue_completed_persisted"])
        self.assertTrue(metrics["source_byte_exact_after_restart"])

    def _observe_baseline_import_pause(self, baseline: str) -> None:
        """Record the older Pause while the admitted upload can still settle.

        Args:
            baseline (str): Exact runtime SHA already sealed by the hosted replay.
        Returns:
            None: Observes that the original Tk action leaves a live owner
                and no durable Pause in an independently reloaded accepted row.
        """
        with tempfile.TemporaryDirectory(prefix='watcher-baseline-import-') as folder:
            profile = Path(folder)
            sources = [profile / '01-first.png', profile / '02-next.png']
            job = ImportJob.create('files', 'Replay inputs', 'Replay gallery')
            for path in sources:
                original = path.name.encode('utf-8')
                path.write_bytes(original)
                job.items.append(ImportItem(
                    path.stem, str(path), path.name, state='queued', size=len(original),
                    sha256=hashlib.sha256(original).hexdigest(),
                ))
            job.bytes_total = sum(item.size for item in job.items)
            store = state_store.JobStateStore(profile / 'upload_state.json')
            store.save_job(job)
            config = watcher_state.WatcherConfig(
                gallery_url='https://gallery.example.test', api_key='pinned-replay-key',
                watched_folder=str(profile), create_thumbnails=False,
                attach_sim_camera_metadata=False,
            )
            endpoint = http_transport.normalize_upload_url(config.gallery_url)
            binding = connection_binding(endpoint, config.api_key)
            ImportBindings(profile / 'flights').admit_job(store, job, binding)
            # One physical worker is sufficient to observe the two-source FIFO.
            worker = ManualUploadThread(
                config, sources, False, 1, 1, queue.Queue(), job=job,
                job_store=store,
            )
            entered = threading.Event()
            release = threading.Event()
            dispatches: list[str] = []

            def submit(
                _endpoint: str, _key: str, path: Path, _thumbnails: bool,
                *, before_dispatch: Callable[[], None], **_prepared: object,
            ) -> dict[str, bool | int]:
                """Hold the real write-ahead attempt at the synthetic wire.

                Args:
                    _endpoint (str): Authorized replay-only Gallery route.
                    _key (str): Replay-only saved key.
                    path (Path): Exact source selected by the accepted FIFO.
                    _thumbnails (bool): Captured server-thumbnail preference.
                    before_dispatch (Callable[[], None]): Real attempt checkpoint.
                    **_prepared (object{}): Multipart source checks and request metadata.
                Returns:
                    dict[str, bool | int]: Success with ok, uploaded and scanned fields.
                Raises:
                    TimeoutError: The fixture did not release its held response.
                """
                before_dispatch()
                dispatches.append(path.name)
                entered.set()
                if not release.wait(WORKLOAD_EVENT_TIMEOUT_SECONDS):
                    raise TimeoutError('The replay did not release its response.')
                return {'ok': True, 'uploaded': 1, 'scanned': 1}

            host = SimpleNamespace(
                manual_worker=worker, manual_status_var=mock.Mock(),
                import_activity_var=mock.Mock(), pause_import_button=mock.Mock(),
                resume_import_button=mock.Mock(),
            )
            with (
                mock.patch.object(watcher_state, 'CONFIG_DIR', profile),
                mock.patch.object(watcher_worker.watch_common.FileStabilityTracker, 'stable', return_value=True),
                mock.patch.object(watcher_worker.WatcherThread, 'sim_camera_metadata_fields', return_value={}),
                mock.patch.object(http_transport.RemoteInventorySession, 'refresh', return_value=True),
                mock.patch.object(http_transport.RemoteInventorySession, 'has_hash', return_value=False),
                mock.patch.object(http_transport, 'multipart_upload', side_effect=submit),
            ):
                worker.start()
                try:
                    self.assertTrue(entered.wait(WORKLOAD_EVENT_TIMEOUT_SECONDS))
                    ImportActivityMixin.pause_manual_upload(host)
                    release.set()
                    reader = state_store.JobStateStore(store.path)
                    deadline = time.monotonic() + WORKLOAD_EVENT_TIMEOUT_SECONDS
                    while time.monotonic() < deadline:
                        saved = reader.get_job(job.id)
                        if saved is not None and saved.items[0].state == 'confirmed':
                            break
                        time.sleep(WORKLOAD_SAMPLE_INTERVAL_SECONDS)
                    else:
                        self.fail('The pinned worker did not settle the admitted head.')
                    self.assertEqual([sources[0].name], dispatches)
                    self.assertIsNotNone(saved)
                    self.assertNotIn('paused', saved.to_dict())
                    self.assertTrue(worker.pause_event.is_set())
                    self.assertTrue(worker.is_alive())
                    artifacts = os.environ.get('PHP_GALLERY_WATCH_RECOVERY_QA_DIR')
                    if artifacts:
                        destination = Path(artifacts)
                        destination.mkdir(parents=True, exist_ok=True)
                        (destination / 'import-pause-pinned-baseline.json').write_text(
                            json.dumps({
                                'runtime_sha': baseline, 'continued_live_owner': True,
                                'durable_pause_present': False, 'explicit_pause_actions': 1,
                                'settled_dispatches': len(dispatches), 'queued_unattempted': 1,
                            }), encoding='utf-8',
                        )
                finally:
                    release.set()
                    worker.stop()
                    worker.join(WORKLOAD_EVENT_TIMEOUT_SECONDS)
                    self.assertFalse(worker.is_alive())

    def test_mixed_faults_preserve_useful_progress(self) -> None:
        """Drain accepted FIFO work across outage, transport hold and retry.

        Returns:
            None: Writes the redacted workload metrics, verifies its accepted
                work, and proves an otherwise intact FIFO can repair ordering.
        """
        baseline = os.environ.get('WATCHER_WORKLOAD_BASELINE')
        if baseline:
            self._observe_baseline_import_pause(baseline)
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
        source_published_at: dict[str, float] = {}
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
                source_published_at[path.name] = fake_clock.now()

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
        original_threads = set(threading.enumerate())
        original_children = set(multiprocessing.active_children())
        peak_threads = peak_children = peak_events = 0
        oldest_pending_seconds = progress_age_seconds = 0.0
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

        def observe_resources() -> None:
            """Record queue age and OS owners at an existing workload boundary.

            Returns:
                None: Updates high-water marks without an extra polling thread.
            """
            nonlocal peak_threads, peak_children, peak_events
            nonlocal oldest_pending_seconds, progress_age_seconds
            peak_threads = max(
                peak_threads, len(set(threading.enumerate()) - original_threads),
            )
            peak_children = max(
                peak_children,
                len(set(multiprocessing.active_children()) - original_children),
            )
            peak_events = max(peak_events, events.qsize())
            now = fake_clock.now()
            items = watcher._queue.items()
            waiting = (
                now - source_published_at[Path(item.source.path).name] for item in items
                if item.state not in ('acknowledged', 'skipped')
            )
            oldest_pending_seconds = max(
                oldest_pending_seconds, max(waiting, default=0.0),
            )
            last_progress = max(
                (item.disposition_at for item in items if item.disposition_at > 0),
                default=initial_virtual_wall,
            )
            progress_age_seconds = max(progress_age_seconds, now - last_progress)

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
                    observe_resources()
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
                    observe_resources()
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
                        observe_resources()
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
                    "peak_sampled_additional_threads": peak_threads,
                    "peak_sampled_additional_child_processes": peak_children,
                    "peak_sampled_unconsumed_worker_events": peak_events,
                    "oldest_sampled_pending_virtual_seconds": oldest_pending_seconds,
                    "max_sampled_progress_age_virtual_seconds": progress_age_seconds,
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

        # Reproduce the independently repairable same-membership projection
        # fault after the established workload has completed successfully.
        projection_root = root / "pending-projection-replay"
        projection_folder = projection_root / "watch"
        projection_session = projection_root / "session"
        projection_folder.mkdir(parents=True)
        projection_session.mkdir()
        projection_paths = (
            projection_folder / "first-original.jpg",
            projection_folder / "second-original.jpg",
        )
        projection_originals = (
            b"first exact projection original",
            b"second exact projection original",
        )
        for path, original in zip(
            projection_paths, projection_originals, strict=True,
        ):
            path.write_bytes(original)
        projection_clock = real_clock.time()
        projection_cutoff = (
            projection_clock + WORKLOAD_SOURCE_CUTOFF_MARGIN_SECONDS
        )
        projection_journal = projection_session / "watch-drain.json"
        projection_binding = "mixed-workload-projection-target"
        projection_queue = WatchQueueStore(
            projection_journal, projection_binding, projection_folder, False,
            clock=lambda: projection_clock,
        )
        projection_queue.initialize([])
        projection_queue.finish(projection_cutoff)
        projection_sources = [
            observe_watch_source(path, projection_clock)
            for path in projection_paths
        ]
        self.assertEqual(2, projection_queue.reconcile(projection_sources))
        original_fifo = projection_queue.items()
        original_fifo_paths = [item.source.path for item in original_fifo]
        original_session_row = projection_queue.committed_snapshot()
        self.assertEqual(
            [str(path) for path in projection_paths], original_fifo_paths,
        )
        self.assertEqual(projection_binding, original_session_row["binding"])
        self.assertEqual("session", original_session_row["session_id"])
        self.assertEqual(projection_cutoff, original_session_row["cutoff"])

        injected_row = WatchQueueStore.read_journal(projection_journal)
        self.assertEqual(original_fifo_paths, injected_row["pending"])
        injected_row["pending"] = list(reversed(injected_row["pending"]))
        state_store.atomic_write_json(
            projection_journal, injected_row, require_sync=True,
        )

        projection_restored = WatchQueueStore(
            projection_journal, projection_binding, projection_folder, False,
            clock=lambda: projection_clock,
        )
        projection_restored.restore()
        repaired_row = projection_restored.committed_snapshot()
        self.assertEqual(original_fifo_paths, repaired_row["pending"])
        self.assertEqual(
            [(item.item_id, item.sequence) for item in original_fifo],
            [(item.item_id, item.sequence) for item in projection_restored.items()],
        )
        self.assertEqual(projection_binding, repaired_row["binding"])
        self.assertEqual("session", repaired_row["session_id"])
        self.assertEqual(projection_cutoff, repaired_row["cutoff"])
        self.assertEqual(
            original_fifo_paths,
            WatchQueueStore.read_journal(projection_journal)["pending"],
        )
        self.assertEqual(
            list(projection_originals),
            [path.read_bytes() for path in projection_paths],
        )


if __name__ == "__main__":
    unittest.main()
