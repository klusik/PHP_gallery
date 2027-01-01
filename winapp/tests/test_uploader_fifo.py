# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_uploader_fifo.py
# Module Type: Regression Test
# Purpose: Assert head-only request traces through real Watcher queue transitions.
# Responsibilities:
#   - Exercise retry, uncertainty, concurrent local admission and manual refresh.
#   - Reproduce outage arrivals without using any historical user screenshots.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Behavioral FIFO regressions with controlled time and simulated transport."""

import gc
import os
import queue
import tempfile
import threading
import time
import traceback
import unittest
from collections import deque
from dataclasses import replace
from pathlib import Path
from types import ModuleType, SimpleNamespace
from typing import Callable
from unittest import mock

from watcher_test_support import load_main_module
from uploader.models import JsonValue, PhotoUploadIdentity
from uploader import http_transport
from uploader.linking import LinkingError, LinkingResponseError
from uploader.linked_upload import UploadPipelineLease, _FileSegment
from uploader.watcher import state as watcher_state
from uploader import discovery as watch_discovery
from uploader.watcher.queue import (
    WATCH_QUEUE_RETRY_SECONDS, WATCH_QUEUE_STABILITY_MIN_SECONDS, WatchQueueItem,
    WatchSource, observe_watch_source,
)
from uploader.watcher.health import WatchHealthCondition
from uploader.watcher.workers import watcher as watcher_worker

# Purpose: Bound event-driven synthetic uploads without real network retries.
# Type: float. Units: seconds. Scope: controlled producer/consumer races.
# Consumers: threaded capture and force-refresh regression joins.
# Rationale: Three seconds exposes a deadlock without waiting for production backoff.
FIFO_FIXTURE_WAIT_SECONDS = 3.0

# Purpose: Keep synthetic source generations deterministically ordered.
# Type: float. Units: virtual capture seconds. Scope: one FIFO test fixture.
# Consumers: UploaderFifoTests.create and create_atomically.
# Rationale: A distinct timestamp per helper call is structural fixture data,
# not a retry or scheduling delay.
CAPTURE_FIXTURE_STEP_SECONDS = 0.1

# Purpose: Retain the first consumer step's last observations on assertion failure.
# Type: int. Units: event records. Scope: one synthetic two-source retry test.
# Consumers: test_temporarily_unavailable_original_waits_for_monotonic_retry.
# Rationale: Retain source checks, a verified read and the complete ordinary
# head transition through acknowledgement while bounding unexpected activity.
FIFO_RETRY_FAILURE_HISTORY_LIMIT = 12

# Purpose: Keep event polling responsive while bounded worker publication completes.
# Type: float. Units: seconds. Scope: Force Stop event-consumption regression only.
# Consumers: Two watcher stop-publication event queue reads.
# Rationale: Repeated short reads keep the same deadline checks responsive.
FIFO_EVENT_POLL_SECONDS = 0.05

# Purpose: Keep transient inventory Retry-After tests deterministic.
# Type: int. Units: seconds. Scope: one safe inventory retry regression.
# Consumers: UploaderFifoTests 503 live-deadline cases.
# Rationale: Five minutes matches the queue retry ceiling and exceeds both
# controlled wall-clock shifts without relying on real network time.
INVENTORY_RETRY_AFTER_FIXTURE_SECONDS = 300

# Purpose: Virtually sustain one outage well past maximum backoff.
# Type: int. Units: attempts. Scope: one isolated FIFO transport fixture.
# Consumers: test_long_outage_keeps_one_head_after_reaching_retry_cap.
# Rationale: Twelve attempts reach the cap and exercise multiple capped waits.
LONG_OUTAGE_FIXTURE_ATTEMPTS = 12

# Purpose: Let a fixture hash remain physically held beyond the dispatch assertion.
# Type: float. Units: seconds. Scope: one historical-read worker regression.
# Consumers: UploaderFifoTests.test_held_initial_fingerprint_does_not_block_new_head_dispatch.
# Rationale: Four ordinary fixture windows distinguish a live read from a caller wait.
FINGERPRINT_FIXTURE_HOLD_SECONDS = 4 * FIFO_FIXTURE_WAIT_SECONDS

# Purpose: Anchor all producer-supervisor fault timing to a virtual monotonic epoch.
# Type: float. Units: monotonic seconds. Scope: one supervisor ownership regression.
# Consumers: test_supervisor_retries_dead_starts_and_retains_live_stalled_owner.
# Rationale: A small synthetic epoch makes every retry boundary explicit without sleeping.
PRODUCER_SUPERVISION_FIXTURE_EPOCH = 10.0
# Purpose: Probe immediately before a controlled retry deadline.
# Type: float. Units: seconds. Scope: one producer retry boundary assertion.
# Consumers: test_supervisor_retries_dead_starts_and_retains_live_stalled_owner.
# Rationale: Ten milliseconds distinguishes not-yet-due from due without a real wait.
PRODUCER_SUPERVISION_DEADLINE_MARGIN_SECONDS = 0.01
# Purpose: Model two consecutive native thread start failures before recovery.
# Type: int. Units: start attempts. Scope: one producer supervisor fault sequence.
# Consumers: test_supervisor_retries_dead_starts_and_retains_live_stalled_owner.
# Rationale: Repeated dead starts prove exponential backoff advances across attempts.
PRODUCER_SUPERVISION_FAILED_STARTS = 2
# Purpose: Keep fake thread identities separate from normal small fixture counts.
# Type: int. Units: thread identifier. Scope: synthetic producer owners.
# Consumers: test_supervisor_retries_dead_starts_and_retains_live_stalled_owner.
# Rationale: Stable positive identities model physical starts without OS threads.
PRODUCER_SUPERVISION_SYNTHETIC_IDENT_BASE = 100


class UploaderFifoTests(unittest.TestCase):
    """Require A to resolve durably before B can begin any network stage."""

    def test_supervisor_retries_dead_starts_and_retains_live_stalled_owner(self) -> None:
        """Back off repeated dead starts and retain a live stalled producer.

        Returns:
            None: One exact live generation is woken once and never replaced
                until its physical exit permits a later retry.
        """
        clock = [PRODUCER_SUPERVISION_FIXTURE_EPOCH]

        class FakeThread:
            """Model physical producer starts and an explicitly controlled exit."""

            def __init__(
                self, target: Callable[..., None], args: tuple[Path, int],
                name: str, daemon: bool,
            ) -> None:
                """Capture the requested producer generation without starting it.

                Args:
                    target (Callable[..., None]): Production producer entrypoint.
                    args (tuple[Path, int]): Folder and producer generation.
                    name (str): Diagnostic thread name.
                    daemon (bool): Requested daemon ownership flag.

                Returns:
                    None: Appends this synthetic physical owner to the fixture ledger.
                """
                self.target = target
                self.args = args
                self.name = name
                self.daemon = daemon
                self.ident: int | None = None
                self.alive = False
                created_threads.append(self)

            def start(self) -> None:
                """Fail the first two starts and then retain one live owner.

                Returns:
                    None: Raises RuntimeError for configured dead starts.
                """
                if len(created_threads) <= PRODUCER_SUPERVISION_FAILED_STARTS:
                    raise RuntimeError('synthetic thread start failure')
                self.ident = (
                    PRODUCER_SUPERVISION_SYNTHETIC_IDENT_BASE
                    + len(created_threads)
                )
                self.alive = True

            def is_alive(self) -> bool:
                """Report this fixture owner's physical liveness state.

                Returns:
                    bool: Whether the synthetic producer has not exited.
                """
                return self.alive

        created_threads: list[FakeThread] = []

        condition = WatchHealthCondition(
            owner='producer', phase='scanning',
            reason_id='producer_no_progress', scope='queue',
            elapsed_seconds=watcher_worker.WATCH_HEALTH_NO_PROGRESS_SECONDS,
            deadline_wall=None,
            actions=('inspect_sources', 'retry_discovery', 'retain_queue'),
        )
        supervisor_observations: list[object] = []
        with (
            mock.patch.object(
                watcher_worker.time, 'monotonic',
                side_effect=lambda: clock[0],
            ),
            mock.patch.object(watcher_worker.threading, 'Thread', FakeThread),
            mock.patch.object(
                watcher_worker, 'project_watch_health',
                return_value=SimpleNamespace(active_conditions=(condition,)),
            ),
            mock.patch.object(
                self.worker, 'health_snapshot',
                return_value=watcher_worker.WatchHealthFacts(),
            ),
            mock.patch.object(
                self.worker, '_supervise_consumer_progress',
                side_effect=RuntimeError('synthetic private detail'),
            ),
            mock.patch.object(
                self.worker, '_publish_observation',
                side_effect=supervisor_observations.append,
            ),
            mock.patch.object(
                self.worker, '_begin_producer_incident',
                return_value='fixture-incident',
            ),
            mock.patch.object(self.worker, '_set_producer_incident_result'),
            mock.patch.object(
                self.worker, '_signal_producer_wake',
                wraps=self.worker._signal_producer_wake,
            ) as signal_wake,
        ):
            self.assertFalse(self.worker._ensure_capture_producer(self.folder))
            self.assertEqual(1, self.worker._producer_restart_attempts)
            first_deadline = (
                PRODUCER_SUPERVISION_FIXTURE_EPOCH
                + self.worker._producer_retry_delay(1)
            )
            self.assertEqual(first_deadline,
                             self.worker._producer_restart_not_before_monotonic)

            clock[0] = first_deadline - PRODUCER_SUPERVISION_DEADLINE_MARGIN_SECONDS
            self.worker._supervise_capture_producer_once(
                self.folder, now_monotonic=clock[0],
            )
            self.assertEqual(1, len(created_threads))

            clock[0] = first_deadline
            self.worker._supervise_capture_producer_once(
                self.folder, now_monotonic=clock[0],
            )
            self.assertEqual(2, len(created_threads))
            self.assertEqual(2, self.worker._producer_restart_attempts)
            second_deadline = (
                first_deadline + self.worker._producer_retry_delay(2)
            )
            self.assertEqual(second_deadline,
                             self.worker._producer_restart_not_before_monotonic)

            clock[0] = second_deadline - PRODUCER_SUPERVISION_DEADLINE_MARGIN_SECONDS
            self.worker._supervise_capture_producer_once(
                self.folder, now_monotonic=clock[0],
            )
            self.assertEqual(2, len(created_threads))

            clock[0] = second_deadline
            self.worker._supervise_capture_producer_once(
                self.folder, now_monotonic=clock[0],
            )
            producer = created_threads[-1]
            self.assertIs(self.worker._producer_thread, producer)
            self.assertEqual(3, self.worker._producer_generation)
            self.assertTrue(producer.is_alive())

            self.worker._producer_wake.clear()
            clock[0] += watcher_worker.WATCHER_PRODUCER_RETRY_BASE_SECONDS
            self.worker._supervise_capture_producer_once(
                self.folder, now_monotonic=clock[0],
            )
            self.assertTrue(self.worker._producer_wake.is_set())
            self.assertEqual(3, self.worker._producer_recovery_wake_generation)
            self.worker._producer_wake.clear()
            clock[0] += watcher_worker.WATCHER_PRODUCER_RETRY_BASE_SECONDS
            self.worker._supervise_capture_producer_once(
                self.folder, now_monotonic=clock[0],
            )
            self.assertEqual(1, signal_wake.call_count)
            self.assertEqual(3, len(created_threads))
            self.assertIs(self.worker._producer_thread, producer)

            producer.alive = False
            clock[0] += watcher_worker.WATCHER_PRODUCER_RETRY_BASE_SECONDS
            self.worker._supervise_capture_producer_once(
                self.folder, now_monotonic=clock[0],
            )
            third_deadline = (
                clock[0] + self.worker._producer_retry_delay(3)
            )
            self.assertEqual(third_deadline,
                             self.worker._producer_restart_not_before_monotonic)
            clock[0] = third_deadline - PRODUCER_SUPERVISION_DEADLINE_MARGIN_SECONDS
            self.worker._supervise_capture_producer_once(
                self.folder, now_monotonic=clock[0],
            )
            self.assertEqual(3, len(created_threads))

            clock[0] = third_deadline
            self.worker._supervise_capture_producer_once(
                self.folder, now_monotonic=clock[0],
            )
            self.assertEqual(4, len(created_threads))
            self.assertEqual(4, self.worker._producer_generation)
            self.assertIs(self.worker._producer_thread, created_threads[-1])
            self.assertTrue(self.worker._consumer_supervisor_error_reported)
            consumer_error_messages = [
                event[1] for event in supervisor_observations
                if (isinstance(event, tuple) and len(event) == 2
                    and event[0] == 'error'
                    and isinstance(event[1], str)
                    and event[1].startswith(
                        'Consumer recovery supervision failed unexpectedly',
                    ))
            ]
            self.assertEqual(1, len(consumer_error_messages))
            self.assertIn('(RuntimeError)', consumer_error_messages[0])
            self.assertNotIn(
                'synthetic private detail', consumer_error_messages[0],
            )

    def test_stability_timer_uses_monotonic_and_physical_file_identity(self) -> None:
        """Reset quiet time for a same-size, same-mtime replacement generation.

        Returns:
            None: Wall-clock metadata cannot age a live interval, and replaced
                file identity cannot inherit the prior generation's timer.
        """
        tracker = watcher_worker.watch_common.FileStabilityTracker(1.0)
        source = self.root / 'stability-identity.bin'
        replacement = self.root / 'stability-replacement.bin'
        source.write_bytes(b'old')
        replacement.write_bytes(b'new')
        timestamp_ns = 1_700_000_000_000_000_000
        os.utime(source, ns=(timestamp_ns, timestamp_ns))
        os.utime(replacement, ns=(timestamp_ns, timestamp_ns))
        with mock.patch.object(
                watcher_worker.watch_common.time, 'monotonic',
                side_effect=(10.0, 20.0, 20.0)):
            tracker.observe(source)
            self.assertTrue(tracker.stable(source))
            replacement.replace(source)
            self.assertFalse(tracker.stable(source))

    @classmethod
    def setUpClass(cls) -> None:
        """Load the production source without launching Tk or touching user state.

        Returns:
            None: Retains the source module for real Watcher construction.
        """
        # Release closed Qt roots before starting producer/consumer threads.
        gc.collect()
        cls.main: ModuleType = load_main_module()

    def setUp(self) -> None:
        """Prepare an isolated real Watcher with a controlled clock and fake server.

        Returns:
            None: Creates a durable private session and an observable request trace.
        """
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        self.folder = self.root / 'screenshots'
        self.folder.mkdir()
        self.now = time.time()
        self.births: dict[str, float] = {}
        self.trace: list[tuple[str, str]] = []
        profile = mock.patch.object(watcher_state, 'CONFIG_DIR', self.root / 'profile')
        profile.start()
        self.addCleanup(profile.stop)
        clock = mock.patch.object(watcher_worker, 'time', SimpleNamespace(
            time=lambda: self.now, monotonic=time.monotonic,
            strftime=time.strftime, localtime=time.localtime,
        ))
        clock.start()
        self.addCleanup(clock.stop)
        native = mock.patch.object(watcher_worker, 'SimConnectCameraClient', return_value=mock.Mock())
        native.start()
        self.addCleanup(native.stop)
        self.worker = self.main.WatcherThread(self.main.WatcherConfig(
            gallery_url='https://gallery.example.test', api_key='fixture-key',
            watched_folder=str(self.folder), delete_uploaded_files=False,
            attach_sim_camera_metadata=False, stable_seconds=0.0,
        ), queue.Queue())
        self.worker.configure_drain(self.root / 'session', [])
        self.worker._queue.clock = lambda: self.now
        self.worker.stability = mock.Mock()
        self.worker.stability.stable.return_value = True
        self.worker.remote_inventory = mock.Mock()
        self.worker.remote_inventory.refresh.side_effect = self.inventory
        self.worker.remote_inventory.has_hash.return_value = False
        self.worker.remote_inventory.last_error = None
        self.worker.upload_watched_file = mock.Mock(side_effect=self.transfer)
        discovery = watch_discovery.discover_watch_sources_partial

        def observe(
            folder: Path, suffixes: set[str], recursive: bool,
        ) -> watch_discovery.WatchDiscoveryResult:
            """Retain real discovery with deterministic admission timestamps.

            Args:
                folder (Path): Fixture-owned source directory.
                suffixes (set[str]): Production-supported image extensions.
                recursive (bool): Original capture recursion preference.

            Returns:
                WatchDiscoveryResult: Complete observations with controlled time evidence.
            """
            observed = discovery(folder, suffixes, recursive)
            sources = tuple(
                replace(item, born_at=self.births[Path(item.path).name],
                        captured_at=self.births[Path(item.path).name])
                for item in observed.sources
            )
            return replace(observed, sources=sources)

        observation = mock.patch.object(
            watcher_worker, 'discover_watch_sources_partial', side_effect=observe,
        )
        observation.start()
        self.addCleanup(observation.stop)

    def create(self, name: str, content: bytes | None = None) -> Path:
        """Create one synthetic screenshot at a deterministic capture time.

        Args:
            name (str): Synthetic basename beneath this fixture's source folder.
            content (bytes | None): Explicit bytes, or None for unique filename bytes.

        Returns:
            Path: New ordinary source file; no real screenshot is opened or uploaded.
        """
        self.now += CAPTURE_FIXTURE_STEP_SECONDS
        self.births[name] = self.now
        path = self.folder / name
        path.write_bytes(content if content is not None else name.encode('ascii'))
        return path

    def create_atomically(self, name: str, content: bytes) -> Path:
        """Publish a complete synthetic capture through an unsupported temp name.

        Args:
            name (str): Supported image basename beneath the capture folder.
            content (bytes): Complete synthetic image payload to publish.

        Returns:
            Path: The final supported image path after its atomic rename.
        """
        self.now += CAPTURE_FIXTURE_STEP_SECONDS
        self.births[name] = self.now
        path = self.folder / name
        temporary_path: Path | None = None
        try:
            with tempfile.NamedTemporaryFile(
                mode='wb', dir=self.folder, prefix='.capture-publish-',
                suffix='.tmp', delete=False,
            ) as staged:
                temporary_path = Path(staged.name)
                staged.write(content)
            temporary_path.replace(path)
        finally:
            if temporary_path is not None:
                temporary_path.unlink(missing_ok=True)
        return path

    def inventory(self, url: str, key: str, candidates: list[dict[str, JsonValue]], **options: bool) -> bool:
        """Record only the current head's simulated inventory request.

        Args:
            url (str): Synthetic captured endpoint.
            key (str): Fixture-only legacy credential, never sent anywhere.
            candidates (list[dict[str, JsonValue]]): Head descriptor with filename,
                client_id, size and SHA-256 fields.
            **options (bool): Production force/deep-check flags.

        Returns:
            bool: True for the configured successful inventory response.
        """
        self.assertEqual(1, len(candidates))
        self.trace.append(('inventory', candidates[0]['filename']))
        return True

    def transfer(
        self, url: str, path: Path, metadata: dict[str, str],
        file_hash: str, size: int,
    ) -> dict[str, JsonValue]:
        """Simulate one original's prepared HTTP dispatch and positive response.

        Args:
            url (str): Synthetic captured endpoint.
            path (Path): Current immutable head source.
            metadata (dict[str, str]): Optional camera metadata from the production owner.
            file_hash (str): Expected exact source SHA-256.
            size (int): Expected source byte length.

        Returns:
            dict[str, JsonValue]: Validated-success shaped ok/uploaded/scanned counts.
        """
        self.worker._mark_watch_dispatch()
        self.trace.append(('upload', path.name))
        return {'ok': True, 'uploaded': 1, 'scanned': 1}

    def scan(self) -> None:
        """Drive a real producer reconciliation and head-only processing cycle.

        Returns:
            None: Adds observable inventory/upload stages to this fixture's trace.
        """
        self.worker.scan_once(self.folder, 'https://gallery.example.test')

    def test_safe_retry_trace_is_a_a_b_c(self) -> None:
        """Never begin B after a safe temporary upload refusal of A.

        Returns:
            None: Request trace and persisted acknowledgements prove A,A,B,C order.
        """
        for name in ('a.png', 'b.png', 'c.png'):
            self.create(name)
        attempts = 0

        def upload(
            url: str, path: Path, metadata: dict[str, str], file_hash: str, size: int,
        ) -> dict[str, JsonValue]:
            """Refuse A once using attested pre-storage rate-limit metadata.

            Args:
                url (str): Synthetic captured endpoint.
                path (Path): Current queue head source.
                metadata (dict[str, str]): Synthetic camera metadata.
                file_hash (str): Expected source SHA-256.
                size (int): Expected original byte length.

            Returns:
                dict[str, JsonValue]: Positive ok/uploaded/scanned acknowledgement.

            Raises:
                LinkingResponseError: First A attempt receives a known safe refusal.
            """
            nonlocal attempts
            result = self.transfer(url, path, metadata, file_hash, size)
            attempts += 1
            if attempts == 1:
                raise LinkingResponseError(
                    'linking', 'app_linking_upload', 429, 'json', 'http_status',
                    definitely_rejected=True, retry_after_seconds=60,
                )
            return result

        self.worker.upload_watched_file.side_effect = upload
        monotonic_time = watcher_worker.time.monotonic
        monotonic_now = [monotonic_time()]
        watcher_worker.time.monotonic = lambda: monotonic_now[0]
        self.scan()
        self.assertEqual([('inventory', 'a.png'), ('upload', 'a.png')], self.trace)
        deadline = self.worker._queue.head().next_retry_at
        monotonic_deadline = self.worker._retry_monotonic_deadlines[
            self.worker._queue.head().item_id
        ]
        self.worker.request_refresh()
        self.scan()
        self.assertEqual(2, len(self.trace))
        self.now = deadline + 3600
        self.scan()
        self.assertEqual(2, len(self.trace))
        monotonic_now[0] = monotonic_deadline
        self.scan()
        self.assertEqual(['a.png', 'a.png', 'b.png', 'c.png'],
                         [name for stage, name in self.trace if stage == 'upload'])
        self.assertIsNone(self.worker._queue.head())

    def test_inventory_throttle_keeps_outage_arrivals_in_original_session(self) -> None:
        """Reproduce the missing 22 screenshots without a new initial snapshot.

        Returns:
            None: All outage arrivals are durable while A honors its wall and
                monotonic retry deadlines before the original FIFO resumes.
        """
        real_monotonic = watcher_worker.time.monotonic
        monotonic_now = [real_monotonic()]
        watcher_worker.time.monotonic = lambda: monotonic_now[0]
        self.create('a.png')
        failure = LinkingResponseError(
            'linking', 'app_linking_inventory', 429, 'json', 'http_status',
            retry_after_seconds=300,
        )
        self.worker.remote_inventory.last_error = failure
        self.worker.remote_inventory.refresh.return_value = False
        self.worker.remote_inventory.refresh.side_effect = None
        self.scan()
        for index in range(22):  # Structural historical outage vector, synthetic bytes only.
            self.create(f'outage-{index:02d}.png')
        self.worker.request_refresh()
        self.scan()
        self.assertEqual([], self.trace)
        self.assertEqual(23, len(self.worker._queue.items()))
        self.assertEqual([], self.worker._queue.data['initial'])
        self.assertFalse(self.worker.stop_event.is_set())
        self.assertEqual(0.0, self.worker._queue.data['cutoff'])
        self.worker.request_drain()
        head = self.worker._queue.head()
        assert head is not None
        wall_deadline = head.next_retry_at
        monotonic_deadline = self.worker._retry_monotonic_deadlines[head.item_id]
        self.now = wall_deadline
        self.worker.remote_inventory.refresh.side_effect = self.inventory
        self.worker.remote_inventory.last_error = None
        self.scan()
        self.assertEqual([], self.trace)
        monotonic_now[0] = monotonic_deadline
        self.scan()
        self.assertEqual(23, len([stage for stage, name in self.trace if stage == 'upload']))

    def test_inventory_503_retry_after_uses_live_deadline_after_forward_wall_jump(self) -> None:
        """Keep a safe 503 inventory retry behind its monotonic deadline.

        Returns:
            None: A forward wall jump cannot trigger an early inventory or upload.
        """
        real_monotonic = watcher_worker.time.monotonic
        monotonic_now = [real_monotonic()]
        watcher_worker.time.monotonic = lambda: monotonic_now[0]
        self.create('a.png')
        failure = LinkingResponseError(
            'linking', 'app_linking_inventory', 503, 'json', 'http_status',
            retry_after_seconds=INVENTORY_RETRY_AFTER_FIXTURE_SECONDS,
        )
        self.worker.remote_inventory.last_error = failure
        self.worker.remote_inventory.refresh.return_value = False
        self.worker.remote_inventory.refresh.side_effect = None
        self.scan()
        head = self.worker._queue.head()
        assert head is not None
        monotonic_deadline = self.worker._retry_monotonic_deadlines[head.item_id]

        self.now = head.next_retry_at + INVENTORY_RETRY_AFTER_FIXTURE_SECONDS
        self.worker.remote_inventory.refresh.side_effect = self.inventory
        self.worker.remote_inventory.last_error = None
        self.scan()
        self.assertEqual([], self.trace)

        monotonic_now[0] = monotonic_deadline
        self.scan()
        self.assertEqual(['inventory', 'upload'], [stage for stage, _ in self.trace])

    def test_inventory_503_retry_after_uses_live_deadline_after_backward_wall_jump(self) -> None:
        """Let safe inventory retry proceed when monotonic delay expires.

        Returns:
            None: A backward wall jump cannot extend a live retry past its floor.
        """
        real_monotonic = watcher_worker.time.monotonic
        monotonic_now = [real_monotonic()]
        watcher_worker.time.monotonic = lambda: monotonic_now[0]
        self.create('a.png')
        failure = LinkingResponseError(
            'linking', 'app_linking_inventory', 503, 'json', 'http_status',
            retry_after_seconds=INVENTORY_RETRY_AFTER_FIXTURE_SECONDS,
        )
        self.worker.remote_inventory.last_error = failure
        self.worker.remote_inventory.refresh.return_value = False
        self.worker.remote_inventory.refresh.side_effect = None
        self.scan()
        head = self.worker._queue.head()
        assert head is not None
        monotonic_deadline = self.worker._retry_monotonic_deadlines[head.item_id]

        self.now = head.next_retry_at - INVENTORY_RETRY_AFTER_FIXTURE_SECONDS
        self.worker.remote_inventory.refresh.side_effect = self.inventory
        self.worker.remote_inventory.last_error = None
        monotonic_now[0] = monotonic_deadline - 1
        self.scan()
        self.assertEqual([], self.trace)

        monotonic_now[0] = monotonic_deadline
        self.scan()
        self.assertEqual(['inventory', 'upload'], [stage for stage, _ in self.trace])

    def test_long_outage_keeps_one_head_after_reaching_retry_cap(self) -> None:
        """Keep exact FIFO intent through repeated capped server retries.

        Returns:
            None: The recovery sends both items once in order and consumes
                only one inventory request per elapsed failed attempt.
        """
        source = self.create('outage-first.png')
        later = self.create('outage-second.png')
        self.worker._queue.reconcile([
            observe_watch_source(source, self.births[source.name]),
            observe_watch_source(later, self.births[later.name]),
        ])
        self.worker._queue._retry_jitter_sample = lambda: 0.0
        ticks = [watcher_worker.time.monotonic()]
        watcher_worker.time.monotonic = lambda: ticks[0]
        endpoint = self.worker.config.gallery_url
        head_id = self.worker._queue.head().item_id
        refresh = self.worker.remote_inventory.refresh
        refresh.side_effect = None
        refresh.return_value = False
        for attempt in range(LONG_OUTAGE_FIXTURE_ATTEMPTS):
            self.worker.remote_inventory.last_error = LinkingResponseError(
                'linking', 'app_linking_inventory', 504, 'json', 'http_status',
            )
            self.worker._consume_head(self.folder, endpoint)
            head = self.worker._queue.head()
            assert head is not None
            self.assertEqual((head_id, 'retry_wait', attempt + 1), (head.item_id, head.state, head.attempts))
            self.worker._consume_head(self.folder, endpoint)
            self.assertEqual(attempt + 1, refresh.call_count)
            delay = head.next_retry_at - self.now
            self.assertLessEqual(delay, WATCH_QUEUE_RETRY_SECONDS[1])
            self.now = head.next_retry_at
            ticks[0] = self.worker._retry_monotonic_deadlines[head_id]
        self.assertEqual(WATCH_QUEUE_RETRY_SECONDS[1], delay)
        self.assertEqual([], self.trace)
        refresh.side_effect = self.inventory
        self.worker.remote_inventory.last_error = None
        self.worker._consume_head(self.folder, endpoint)
        self.worker._consume_head(self.folder, endpoint)
        self.assertEqual(
            [('inventory', source.name), ('upload', source.name),
             ('inventory', later.name), ('upload', later.name)],
            self.trace,
        )
        self.assertIsNone(self.worker._queue.head())

    def test_temporarily_unavailable_original_waits_for_monotonic_retry(self) -> None:
        """Resume the same original after source access returns and time jumps.

        Returns:
            None: No later request starts while the original is unavailable
                or its exact monotonic deadline remains pending.
        """
        self._assert_temporarily_unavailable_source_retries(observe_watch_source)

    def test_temporarily_unavailable_original_diagnostic_identifies_capture_time_tie(self) -> None:
        """Check the emitted assertion when the native capture clocks tie.

        Returns:
            None: The failure still identifies the original assertion and now
                explains selection of the later role without private fixture data.
        """
        capture_time = self.now

        def observe_equal_birth(path: Path, first_seen: float) -> WatchSource:
            """Model equal Windows birth times while keeping actual file identity.

            Args:
                path (Path): Fixture-owned real file admitted by the queue.
                first_seen (float): Original distinct fixture observation time.
            Returns:
                WatchSource: Real source observation with a tied native-order clock.
            """
            return replace(observe_watch_source(path, first_seen), born_at=capture_time,
                           captured_at=capture_time, clock='birth')

        with self.assertRaises(AssertionError) as failure:
            self._assert_temporarily_unavailable_source_retries(observe_equal_birth)
        output = ''.join(traceback.format_exception_only(failure.exception))
        primary, marker, explanation = output.partition(
            'first _consume_head expected original retry_wait/source',
        )
        self.assertIn(
            "AssertionError: Tuples differ: ('retry_wait', 'source') != ('observed', 'discovery')",
            primary,
        )
        self.assertTrue(marker)
        self.assertRegex(explanation, r"\('later', 'birth', [^,]+, 0\.0, 0\.0\)")
        self.assertIn("('later', 1, 'acknowledged', 'upload', 0)", explanation)
        self.assertIn("('source_read', 'later', 'completed')", explanation)
        self.assertNotIn(str(self.root), output)
        self.assertNotIn(repr(str(self.root))[1:-1], output)
        self.assertNotIn(self.worker.config.api_key, output)

    def _assert_temporarily_unavailable_source_retries(
        self, observe: Callable[[Path, float], WatchSource],
    ) -> None:
        """Exercise source unavailability with the selected acquisition clock.

        Args:
            observe (Callable[[Path, float], WatchSource]): Obtain the original
                and later queue observations in that order.
        Returns:
            None: The consumer retains the original until its exact retry time.
        Raises:
            AssertionError: A source, queue or retry invariant fails.
        """
        source = self.create('unavailable.png')
        later = self.create('later.png')
        roles = {source: 'original', later: 'later'}
        journal = self.worker._queue
        observations = [
            observe(source, self.births[source.name]),
            observe(later, self.births[later.name]),
        ]
        admitted = journal.reconcile(observations)
        before = journal.items()
        ticks = [watcher_worker.time.monotonic()]
        watcher_worker.time.monotonic = lambda: ticks[0]
        endpoint = self.worker.config.gallery_url
        is_file = Path.is_file
        read_source = watcher_worker.read_verified_linked_source
        update = journal.update
        classify = self.worker._handle_watch_failure
        history: deque[tuple[JsonValue, ...]] = deque(maxlen=FIFO_RETRY_FAILURE_HISTORY_LIMIT)

        def check(path: Path) -> bool:
            """Apply the existing unavailable-source simulation and record the result.

            Args:
                path (Path): Exact source checked by the production consumer.
            Returns:
                bool: False for the fixture's original, otherwise the real file check.
            Raises:
                OSError: The real file check raised before classifying a source.
            """
            source_role = roles.get(path, 'other')
            try:
                available = path != source and is_file(path)
            except OSError as failure:
                history.append(('is_file_error', source_role, type(failure).__name__))
                raise
            history.append(('is_file', source_role, available, self.worker._recovery_gate.locked()))
            return available

        def verify(snapshot: _FileSegment) -> str:
            """Observe whether the production verified source read completes.

            Args:
                snapshot (_FileSegment): Already admitted production file segment.
            Returns:
                str: Original SHA-256 from the production reader, omitted from diagnostics.
            Raises:
                OSError: The original source could not be read.
            """
            source_role = roles.get(snapshot.path, 'other')
            history.append(('source_read', source_role, 'started'))
            digest = read_source(snapshot)
            history.append(('source_read', source_role, 'completed'))
            return digest

        def advance(item: WatchQueueItem, **changes: JsonValue) -> WatchQueueItem:
            """Record a successfully persisted consumer decision.

            Args:
                item (WatchQueueItem): Durable head supplied by the production consumer.
                **changes (JsonValue): Requested queue transition delegated verbatim.
            Returns:
                WatchQueueItem: Published head record from the real journal.
            """
            updated = update(item, **changes)
            history.append(('transition', roles.get(Path(item.source.path), 'other'), item.sequence,
                            item.state, item.phase, updated.state, updated.phase, updated.attempts))
            return updated

        def classify_failure(item: WatchQueueItem, failure: Exception | None, phase: str) -> None:
            """Record the safe error category passed to the actual failure classifier.

            Args:
                item (WatchQueueItem): Exact head owning the failure.
                failure (Exception | None): Failure whose message and payload are omitted.
                phase (str): Production processing phase sent for classification.
            Returns:
                None: Delegates the original error and phase to the real consumer.
            """
            history.append(('classify_failure', roles.get(Path(item.source.path), 'other'), phase,
                            type(failure).__name__,
                            failure.errno if isinstance(failure, OSError) else None,
                            getattr(failure, 'winerror', None) if isinstance(failure, OSError) else None))
            classify(item, failure, phase)

        with (
            mock.patch.object(Path, 'is_file', new=check),
            mock.patch.object(watcher_worker, 'read_verified_linked_source', new=verify),
            mock.patch.object(journal, 'update', new=advance),
            mock.patch.object(self.worker, '_handle_watch_failure', new=classify_failure),
        ):
            step_started = time.perf_counter()
            self.worker._consume_head(self.folder, endpoint)
            step_elapsed = time.perf_counter() - step_started
        head = journal.head()

        def diagnostic() -> str:
            """Explain only the expected original's first retry-boundary assertion.

            Returns:
                str: Bounded fixture roles, relative clocks, queue and synchronization evidence.
            """
            origin = observations[0]
            discovery = [
                (roles.get(Path(item.path), 'other'), item.clock, item.first_seen - origin.first_seen,
                 item.born_at - origin.born_at, item.captured_at - origin.captured_at)
                for item in observations
            ]
            after = journal.items()[:FIFO_RETRY_FAILURE_HISTORY_LIMIT]
            queues = [
                [(roles.get(Path(item.source.path), 'other'), item.sequence, item.state, item.phase, item.attempts)
                 for item in rows]
                for rows in (before[:FIFO_RETRY_FAILURE_HISTORY_LIMIT], after)
            ]
            deadlines = self.worker._retry_monotonic_deadlines
            retry_wait = [(item.sequence, deadlines[item.item_id] - ticks[0])
                          for item in after if item.item_id in deadlines]
            pending = self.worker._pending_transport
            return (
                'first _consume_head expected original retry_wait/source\n'
                f'reconcile admitted={admitted} scan_generation={journal.scan_generation} '
                f'reconciliation_deferred={journal.reconciliation_deferred} '
                f'discovery(role,clock,seen_delta,birth_delta,capture_delta)={discovery}\n'
                f'queue before/after(role,sequence,state,phase,attempts)={queues}\n'
                f'execution history(is_file includes recovery gate held)={list(history)} '
                f'fixture requests={[stage for stage, _ in self.trace[:FIFO_RETRY_FAILURE_HISTORY_LIMIT]]}\n'
                f'worker_alive={self.worker.is_alive()} '
                f'recovery_gate_locked={self.worker._recovery_gate.locked()} '
                f'stop_requested={self.worker.stop_event.is_set()} '
                f'pause_requested={self.worker._update_pause_requested()} '
                f'force_finish_requested={self.worker._force_finish_requested.is_set()} '
                f'transport_pending={pending is not None and not pending.is_set()} '
                f'consumer_progress={self.worker._consumer_progress_phase} '
                f'real_step_elapsed_seconds={step_elapsed:.6f} '
                f'live_retry_remaining_seconds(sequence,delay)={retry_wait}'
            )

        try:
            assert head is not None
            self.assertEqual(('retry_wait', 'source'), (head.state, head.phase))
        except AssertionError as failure:
            try:
                failure.add_note(diagnostic())
            except Exception as diagnostic_error:  # noqa: BLE001
                failure.add_note(
                    'First consumer step diagnostic unavailable: ' + type(diagnostic_error).__name__,
                )
            raise
        self.now = head.next_retry_at + INVENTORY_RETRY_AFTER_FIXTURE_SECONDS
        self.worker._consume_head(self.folder, endpoint)
        self.assertEqual([], self.trace)
        ticks[0] = self.worker._retry_monotonic_deadlines[head.item_id]
        self.worker._consume_head(self.folder, endpoint)
        self.worker._consume_head(self.folder, endpoint)
        self.assertEqual(
            [('inventory', source.name), ('upload', source.name),
             ('inventory', later.name), ('upload', later.name)],
            self.trace,
        )
        self.assertEqual(b'unavailable.png', source.read_bytes())

    def test_unstable_head_prevents_every_later_request(self) -> None:
        """Retain a partial older file even when the newer file is stable.

        Returns:
            None: No inventory, preflight or upload occurs until the head stabilizes.
        """
        self.create('a.png', b'partial')
        self.create('b.png')
        self.worker.stability.stable.side_effect = lambda path: path.name != 'a.png'
        self.scan()
        self.assertEqual([], self.trace)
        self.assertEqual('stabilizing', self.worker._queue.head().state)

    def test_lost_upload_reply_blocks_resend_and_b_even_after_force(self) -> None:
        """Treat an upload timeout as unknown rather than permission to resend.

        Returns:
            None: A remains uncertain and repeated scans/refreshes create no request.
        """
        self.create('a.png')
        self.create('b.png')

        def lose_reply(
            url: str, path: Path, metadata: dict[str, str], file_hash: str, size: int,
        ) -> dict[str, JsonValue]:
            """Simulate storage followed by a missing HTTP acknowledgement.

            Args:
                url (str): Synthetic captured endpoint.
                path (Path): Current queue head source.
                metadata (dict[str, str]): Synthetic camera metadata.
                file_hash (str): Expected source SHA-256.
                size (int): Expected original byte length.

            Returns:
                dict[str, JsonValue]: Never returns a successful acknowledgement.

            Raises:
                LegacyUploadResponseError: Connection failed after dispatch.
            """
            self.transfer(url, path, metadata, file_hash, size)
            raise self.main.LegacyUploadResponseError(None)

        self.worker.upload_watched_file.side_effect = lose_reply
        self.scan()
        before = list(self.trace)
        self.worker.request_refresh()
        self.now += 3600  # Structural expired-wait vector, never an actual sleep.
        self.scan()
        self.assertEqual(before, self.trace)
        self.assertEqual('uncertain', self.worker._queue.head().state)
        self.assertTrue((self.folder / 'a.png').exists())

    def test_reserved_photo_recovers_its_exact_receipt_without_resending(self) -> None:
        """Recover a lost response using the durable capable head after reload.

        Returns:
            None: One POST and the exact status receipt acknowledge the head,
                without a legacy replay or a user recovery action.
        """
        source = self.create('a.png')
        self.worker._client_thumbnail_preference = False
        self.worker.remote_inventory.photo_operation_gallery_id = 7
        endpoint = 'https://gallery.example.test/index.php?page=upload_automation_upload'
        submitted: list[PhotoUploadIdentity] = []
        receipt_visible = False

        def metadata_request(
            _url: str, _key: str, request: dict[str, JsonValue], *,
            before_request: Callable[[], None] | None,
        ) -> tuple[dict[str, JsonValue], str]:
            """Observe reservation or return a previously committed receipt.

            Args:
                _url (str): Captured endpoint for this synthetic connection.
                _key (str): Captured fixture-only API key.
                request (dict[str, JsonValue]): Request with action, operation_id,
                    gallery_id and, on reservation, sha256, size and options.
                before_request (Callable[[], None] | None): Optional active owner checkpoint.
            Returns:
                tuple[dict[str, JsonValue], str]: Scoped response with ok, state,
                    operation_id, gallery_id and optional receipt, then endpoint.
            """
            self.trace.append((str(request['action']), str(request['operation_id'])))
            payload: dict[str, JsonValue] = {
                'ok': True, 'operation_id': request['operation_id'], 'gallery_id': request['gallery_id'],
                'state': 'confirmed' if receipt_visible else ('unknown' if submitted else 'pending'),
            }
            if receipt_visible:
                identity = submitted[0]
                payload['receipt'] = {'image_id': 91, 'sha256': identity.sha256, 'size': identity.size}
            return payload, endpoint

        def commit_and_lose_reply(
            _url: str, _key: str, _path: Path, _create_thumbnails: bool, *,
            before_request: Callable[[], None] | None, expected_sha256: str, expected_size: int,
            selected_endpoint: str, single_dispatch: bool, before_dispatch: Callable[[], None],
            photo_operation: PhotoUploadIdentity,
        ) -> dict[str, JsonValue]:
            """Store the only mutation before losing the response.

            Args:
                _url (str): Authorized endpoint chosen by reservation.
                _key (str): Fixture-only API key.
                _path (Path): Exact original owned by the active queue.
                _create_thumbnails (bool): Persisted derivative preference.
                before_request (Callable[[], None] | None): Optional active owner checkpoint.
                expected_sha256 (str): Verified original digest.
                expected_size (int): Verified original size in bytes.
                selected_endpoint (str): Exact endpoint confirmed by reservation.
                single_dispatch (bool): Use only the selected endpoint.
                before_dispatch (Callable[[], None]): Durable dispatch checkpoint.
                photo_operation (PhotoUploadIdentity): Bound operation for reconciliation.
            Returns:
                dict[str, JsonValue]: Upload response with state and receipt.
                    This fixture always raises before returning the response.
            Raises:
                LegacyUploadResponseError: Synthetic failure after server commitment.
            """
            identity = photo_operation
            self.assertEqual((identity.sha256, identity.size), (expected_sha256, expected_size))
            self.assertEqual(endpoint, selected_endpoint)
            self.assertTrue(single_dispatch)
            before_dispatch()
            self.assertTrue(self.worker._queue.head().photo_operation_reserved)
            submitted.append(identity)
            raise http_transport.LegacyUploadResponseError(None)

        with (
            mock.patch.object(http_transport, 'post_json_resolved', side_effect=metadata_request),
            mock.patch.object(http_transport, 'multipart_upload', side_effect=commit_and_lose_reply) as transport,
        ):
            self.scan()
            head = self.worker._queue.head()
            self.assertIsNotNone(head)
            self.assertEqual('retry_wait', head.state)
            self.assertTrue(head.photo_operation_reserved)
            self.assertEqual(head.item_id, submitted[0].operation_id)
            self.worker._queue.restore()
            self.worker._retry_monotonic_deadlines.clear()
            self.worker.remote_inventory.photo_operation_gallery_id = None
            self.now = head.next_retry_at
            self.scan()
            head = self.worker._queue.head()
            self.assertEqual('retry_wait', head.state)
            self.assertEqual('photo_receipt', head.phase)
            self.assertTrue(head.photo_operation_reserved)
            receipt_visible = True
            self.worker._retry_monotonic_deadlines.clear()
            self.now = head.next_retry_at
            self.scan()
        transport.assert_called_once()
        self.worker.upload_watched_file.assert_not_called()
        self.assertEqual([
            'inventory', 'photo_operation_reserve', 'photo_operation_status', 'photo_operation_status',
        ], [
            kind for kind, _value in self.trace
        ])
        self.assertEqual('acknowledged', self.worker._queue.items()[0].state)
        self.assertEqual(b'a.png', source.read_bytes())

    def test_thumbnail_failure_is_retryable_without_any_upload(self) -> None:
        """Classify local preparation errors before the write-ahead dispatch marker.

        Returns:
            None: Head waits automatically and B starts no pipeline stage.
        """
        self.create('a.png')
        self.create('b.png')
        self.worker.upload_watched_file.side_effect = OSError('thumbnail disk full')
        self.scan()
        self.assertEqual([('inventory', 'a.png')], self.trace)
        self.assertEqual('retry_wait', self.worker._queue.head().state)

    def test_invalid_acknowledgement_never_attests_unsent_upload(self) -> None:
        """Keep a rejected success envelope unknown after actual HTTP dispatch.

        Returns:
            None: A generic linking validation error cannot authorize resending A.
        """
        self.create('a.png')
        self.create('b.png')

        def invalid_reply(
            url: str, path: Path, metadata: dict[str, str], file_hash: str, size: int,
        ) -> dict[str, JsonValue]:
            """Model a successful store followed by invalid acknowledgement fields.

            Args:
                url (str): Synthetic captured endpoint.
                path (Path): Current FIFO head source.
                metadata (dict[str, str]): Synthetic camera metadata.
                file_hash (str): Expected source SHA-256.
                size (int): Expected original byte length.

            Returns:
                dict[str, JsonValue]: Never returns a validated acknowledgement.

            Raises:
                LinkingError: The stored upload's response cannot be confirmed.
            """
            self.transfer(url, path, metadata, file_hash, size)
            raise LinkingError('Gallery upload was not confirmed.')

        self.worker.upload_watched_file.side_effect = invalid_reply
        self.scan()
        self.worker.request_refresh()
        self.scan()
        self.assertEqual('uncertain', self.worker._queue.head().state)
        self.assertEqual([('inventory', 'a.png'), ('upload', 'a.png')], self.trace)

    def test_reappearing_confirmed_bytes_are_not_uploaded_twice(self) -> None:
        """Deduplicate restored OneDrive bytes while accepting changed same-path content.

        Returns:
            None: Restored identical bytes skip; a later new content generation uploads.
        """
        path = self.create('a.png', b'original')
        self.scan()
        original = self.worker._queue.items()[0]
        path.unlink()
        self.create('a.png', b'original')
        self.scan()
        self.assertEqual(1, len([entry for entry in self.trace if entry[0] == 'upload']))
        self.create('a.png', b'new contents')
        self.scan()
        self.assertEqual(2, len([entry for entry in self.trace if entry[0] == 'upload']))
        self.assertEqual(original.item_id, self.worker._queue.items()[0].item_id)

    def test_capture_persists_b_and_c_while_a_upload_is_blocked(self) -> None:
        """Run the actual independent producer during a blocked synchronous upload.

        Returns:
            None: B/C are durable before A finishes and have zero network requests.
        """
        self.create('a.png')
        entered, release, accepted = threading.Event(), threading.Event(), threading.Event()
        snapshot = self.worker.emit_queue_snapshot

        def publish() -> None:
            """Signal only after B/C have reached the real durable journal.

            Returns:
                None: Preserves production snapshots and releases the fixture observer.
            """
            snapshot()
            if len(self.worker._queue.items()) >= 3:
                accepted.set()

        def blocked(
            url: str, path: Path, metadata: dict[str, str], file_hash: str, size: int,
        ) -> dict[str, JsonValue]:
            """Hold A's dispatch while the independent producer observes new files.

            Args:
                url (str): Synthetic captured endpoint.
                path (Path): Current queue head source.
                metadata (dict[str, str]): Synthetic camera metadata.
                file_hash (str): Expected source SHA-256.
                size (int): Expected original byte length.

            Returns:
                dict[str, JsonValue]: Positive acknowledgement after release.
            """
            result = self.transfer(url, path, metadata, file_hash, size)
            if path.name == 'a.png':
                entered.set()
                self.assertTrue(release.wait(FIFO_FIXTURE_WAIT_SECONDS))
            return result

        self.worker.emit_queue_snapshot = publish
        self.worker.upload_watched_file.side_effect = blocked
        self.worker.start()
        try:
            self.assertTrue(entered.wait(FIFO_FIXTURE_WAIT_SECONDS))
            self.create('b.png')
            self.create('c.png')
            self.worker.request_refresh()
            self.assertTrue(accepted.wait(FIFO_FIXTURE_WAIT_SECONDS))
            self.assertEqual([('inventory', 'a.png'), ('upload', 'a.png')], self.trace)
            self.worker.request_drain()
            self.now += WATCH_QUEUE_STABILITY_MIN_SECONDS
            release.set()
            self.worker.join(FIFO_FIXTURE_WAIT_SECONDS)
            self.assertFalse(self.worker.is_alive())
            self.assertEqual(['a.png', 'b.png', 'c.png'],
                             [name for stage, name in self.trace if stage == 'upload'])
            self.assertTrue(self.worker._queue.data['completed'])
        finally:
            release.set()
            self.worker.stop()
            self.worker._producer_wake.set()
            self.worker.join(FIFO_FIXTURE_WAIT_SECONDS)

    def test_prior_linked_uncertainty_review_resumes_same_never_sent_head(self) -> None:
        """Review older A and dispatch B once without a new capture session.

        Returns:
            None: A remains retained/reviewed while the original B sequence is sent.
        """
        prior = self.folder / 'prior-a.png'
        prior.write_bytes(b'prior-uncertain-a')
        target = SimpleNamespace(
            binding=lambda: 'b' * 64,
            issuer='https://gallery.example.test',
            gallery_id=7,
            session=SimpleNamespace(
                approved_scope=lambda: 'upload', can_upload=lambda: True,
            ),
        )
        state = self.main.LinkedUploadState(target)
        state.save()
        state.mark_uncertain(prior, self.main.sha256_file(prior))
        worker = self.main.WatcherThread(
            self.main.WatcherConfig(
                gallery_url='https://gallery.example.test', api_key='',
                watched_folder=str(self.folder), delete_uploaded_files=False,
                attach_sim_camera_metadata=False, stable_seconds=0.0,
            ), queue.Queue(), target,
        )
        self.addCleanup(worker._linked_lease.release)
        session_dir = self.root / 'linked-session'
        worker.configure_drain(session_dir, [])
        current = self.create('current-b.png', b'never-sent-b')
        worker._queue.reconcile([
            observe_watch_source(current, self.now),
        ])
        worker.stability = mock.Mock()
        worker.stability.stable.return_value = True
        worker.remote_inventory = mock.Mock()
        worker.remote_inventory.refresh.return_value = True
        worker.remote_inventory.has_hash.return_value = False
        uploads: list[str] = []

        def upload(
            url: str, path: Path, metadata: dict[str, str], file_hash: str, size: int,
        ) -> dict[str, JsonValue]:
            """Record B's one simulated successful dispatch.

            Args:
                url (str): Synthetic gallery endpoint.
                path (Path): Current immutable queue head.
                metadata (dict[str, str]): Optional simulator metadata.
                file_hash (str): Hash of the exact dispatched source.
                size (int): Source size in bytes.

            Returns:
                dict[str, JsonValue]: Success acknowledgement accepted by the owner.
            """
            worker._mark_watch_dispatch()
            uploads.append(path.name)
            return {
                'ok': True, 'upload_evidence': 'fresh_insert_v1',
                'gallery_id': 7, 'uploaded': 1, 'scanned': 1,
                'image_ids': [901], 'filenames': ['gallery_901.png'],
            }

        worker.upload_watched_file = upload
        pipeline = UploadPipelineLease(self.root / 'profile')
        pipeline.acquire()
        self.addCleanup(pipeline.release)
        worker._pipeline_lease = pipeline
        worker.stability = mock.Mock()
        worker.stability.stable.return_value = True
        worker._consume_head(self.folder, 'https://gallery.example.test')
        self.assertEqual('blocked', worker._queue.head().state)
        self.assertEqual('prior_upload_review', worker._queue.head().phase)
        worker._initialize_recovery_coordinator(pipeline)
        worker.recovery_coordinator.repair_interrupted_decision()
        snapshot = worker.recovery_coordinator.snapshot()
        self.assertIsNotNone(snapshot)
        self.assertTrue(snapshot.review_blocked_by_earlier_upload)
        reviewed = worker.recovery_coordinator.review_earlier_blocker(snapshot)
        self.assertIsNotNone(reviewed)
        self.assertEqual('preparing', worker._queue.head().state)
        self.assertTrue(worker.state.data['failures'][str(prior)]['reviewed'])
        self.assertEqual('current-b.png', Path(worker._queue.head().source.path).name)
        worker._consume_head(self.folder, 'https://gallery.example.test')
        self.assertEqual(['current-b.png'], uploads)
        self.assertEqual('acknowledged', worker._queue.items()[0].state)
        self.assertTrue(prior.exists())
        self.assertTrue(current.exists())
        self.assertEqual('linked-session', worker._queue.data['session_id'])

    def test_force_stop_during_upload_retains_late_acknowledged_source(self) -> None:
        """Keep source bytes when Stop arrives before a valid late ACK.

        Returns:
            None: The exact head is acknowledged, retained and never deleted.
        """
        source = self.create('late-ack.png', b'late-ack-source')
        self.worker.config = replace(self.worker.config, delete_uploaded_files=True)
        self.worker.stability = mock.Mock()
        self.worker.stability.stable.return_value = True
        self.worker.remote_inventory.refresh.return_value = True
        self.worker.remote_inventory.has_hash.return_value = False
        item = self.worker._queue.reconcile([
            observe_watch_source(source, self.now),
        ])
        self.assertEqual(1, item)

        def upload(
            url: str, path: Path, metadata: dict[str, str], file_hash: str, size: int,
        ) -> dict[str, JsonValue]:
            """Persist Stop while the current synthetic request is returning.

            Args:
                url (str): Synthetic endpoint.
                path (Path): Current queue head source.
                metadata (dict[str, str]): Optional camera metadata.
                file_hash (str): Exact source digest.
                size (int): Original file size in bytes.

            Returns:
                dict[str, JsonValue]: Valid late success for the exact request.
            """
            self.worker._keep_sources_after_stop = True
            self.worker._queue.stop_and_retain(self.now)
            self.worker.stop()
            self.worker._mark_watch_dispatch()
            return {'ok': True, 'uploaded': 1, 'scanned': 1}

        self.worker.upload_watched_file = upload
        self.worker._consume_head(self.folder, 'https://gallery.example.test')
        self.assertTrue(self.worker._queue.data['retained_stop'])
        self.assertEqual('acknowledged', self.worker._queue.items()[0].state)
        self.assertTrue(source.exists())

    def test_live_transport_event_keeps_review_passive_and_pipeline_fenced(self) -> None:
        """Keep committed review available while a physical owner remains live.

        Returns:
            None: Review cannot mutate or release the pipeline until the exact
                transport event finishes, and the source remains retained.
        """
        source = self.create('transport-still-live.png', b'held-transport')
        self.worker._queue.reconcile([
            observe_watch_source(source, self.now),
        ])
        head = self.worker._queue.head()
        assert head is not None
        self.worker._queue.update(
            head, state='stabilizing', phase='stability',
        )
        pipeline = UploadPipelineLease(self.root / 'profile')
        pipeline.acquire()
        self.addCleanup(pipeline.release)
        self.worker._pipeline_lease = pipeline
        finished = threading.Event()
        self.worker._pending_transport = finished
        self.worker._transport_active.set()
        self.worker._initialize_recovery_coordinator(pipeline)
        self.addCleanup(finished.set)

        snapshot = self.worker.recovery_coordinator.snapshot()
        self.assertIsNotNone(snapshot)
        self.assertTrue(snapshot.transport_active)
        before = self.worker._queue.path.read_bytes()
        with self.assertRaisesRegex(ValueError, 'exclusively'):
            self.worker.recovery_coordinator.skip_head(snapshot)
        self.assertEqual(before, self.worker._queue.path.read_bytes())
        self.assertTrue(source.exists())
        self.assertEqual([], self.trace)
        contender = UploadPipelineLease(self.root / 'profile')
        self.addCleanup(contender.release)
        with self.assertRaises(LinkingError):
            contender.acquire()
        finished.set()
        self.worker._transport_active.clear()
        self.assertFalse(self.worker._physical_transport_state())
        self.assertTrue(source.exists())
        self.assertEqual([], self.trace)

    def test_held_initial_fingerprint_does_not_block_new_head_dispatch(self) -> None:
        """Keep an optional old-file hash outside the FIFO consumer wait path.

        Returns:
            None: A new accepted source dispatches while the single historical
                fingerprint helper remains blocked, with both sources retained.
        """
        historical = self.create('initial-baseline.png', b'old-baseline')
        worker = self.main.WatcherThread(
            self.main.WatcherConfig(
                gallery_url='https://gallery.example.test', api_key='fixture-key',
                watched_folder=str(self.folder), delete_uploaded_files=False,
                attach_sim_camera_metadata=False, stable_seconds=0.0,
            ), queue.Queue(),
        )
        worker.configure_drain(self.root / 'fingerprint-session', [historical])
        worker._queue.clock = lambda: self.now
        worker.stability = mock.Mock()
        worker.stability.stable.return_value = True
        worker.remote_inventory = mock.Mock(return_value=True)
        worker.remote_inventory.refresh.return_value = True
        worker.remote_inventory.has_hash.return_value = False
        worker.remote_inventory.last_error = None
        entered_hash = threading.Event()
        release_hash = threading.Event()
        dispatched = threading.Event()
        uploaded_paths: list[str] = []
        original_hash = watcher_worker.http_transport.sha256_file

        def held_hash(path: Path) -> str:
            """Hold only the startup exclusion's optional fingerprint read.

            Args:
                path (Path): Source path selected by the read-only helper.

            Returns:
                str: Exact SHA-256 digest after fixture release.
            """
            if path == historical:
                entered_hash.set()
                release_hash.wait(FINGERPRINT_FIXTURE_HOLD_SECONDS)
            return original_hash(path)

        def upload(
            url: str, path: Path, metadata: dict[str, str], file_hash: str, size: int,
        ) -> dict[str, JsonValue]:
            """Record one later FIFO upload while the old hash is held.

            Args:
                url (str): Synthetic endpoint.
                path (Path): Current accepted queue head.
                metadata (dict[str, str]): Optional camera fields.
                file_hash (str): Exact source digest.
                size (int): Original source byte count.

            Returns:
                dict[str, JsonValue]: Valid synthetic upload receipt.
            """
            worker._mark_watch_dispatch()
            uploaded_paths.append(path.name)
            dispatched.set()
            return {'ok': True, 'uploaded': 1, 'scanned': 1}

        worker.upload_watched_file = upload
        hash_patch = mock.patch.object(
            watcher_worker.http_transport, 'sha256_file', side_effect=held_hash,
        )
        hash_patch.start()
        self.addCleanup(hash_patch.stop)
        self.addCleanup(worker.join, FIFO_FIXTURE_WAIT_SECONDS)
        self.addCleanup(worker.stop)
        self.addCleanup(release_hash.set)
        worker.start()
        self.assertTrue(entered_hash.wait(FIFO_FIXTURE_WAIT_SECONDS))

        current = self.create_atomically(
            'new-accepted.png', b'accepted-while-hash-held',
        )
        self.assertEqual(b'accepted-while-hash-held', current.read_bytes())
        worker._reconcile_watch_queue(self.folder)
        self.assertIn(
            str(current), [item.source.path for item in worker._queue.items()],
        )
        worker._consumer_wake.set()
        self.assertTrue(dispatched.wait(FIFO_FIXTURE_WAIT_SECONDS))
        self.assertEqual(['new-accepted.png'], uploaded_paths)
        self.assertFalse(release_hash.is_set())
        self.assertTrue(historical.exists())
        self.assertTrue(current.exists())

        release_hash.set()
        fingerprint_thread = worker._initial_fingerprint_thread
        if fingerprint_thread is not None:
            fingerprint_thread.join(FIFO_FIXTURE_WAIT_SECONDS)
            self.assertFalse(fingerprint_thread.is_alive())
