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
import queue
import tempfile
import threading
import time
import unittest
from dataclasses import replace
from pathlib import Path
from types import ModuleType, SimpleNamespace
from unittest import mock

from test_flight_watch_drain import load_main_module
from uploader.models import JsonValue
from uploader.linking import LinkingError, LinkingResponseError
from uploader.linked_upload import UploadPipelineLease
from uploader.watcher import state as watcher_state
from uploader import discovery as watch_discovery
from uploader.watcher.queue import (
    WATCH_QUEUE_STABILITY_MIN_SECONDS, WatchSource, observe_watch_source,
)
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

# Purpose: Let a fixture hash remain physically held beyond the dispatch assertion.
# Type: float. Units: seconds. Scope: one historical-read worker regression.
# Consumers: UploaderFifoTests.test_held_initial_fingerprint_does_not_block_new_head_dispatch.
# Rationale: Four ordinary fixture windows distinguish a live read from a caller wait.
FINGERPRINT_FIXTURE_HOLD_SECONDS = 4 * FIFO_FIXTURE_WAIT_SECONDS


class UploaderFifoTests(unittest.TestCase):
    """Require A to resolve durably before B can begin any network stage."""

    @classmethod
    def setUpClass(cls) -> None:
        """Load the production source without launching Tk or touching user state.

        Returns:
            None: Retains the source module for real Watcher construction.
        """
        # Other canonical cases own native Tk roots. Release any closed roots
        # on this runner thread before starting the producer/consumer threads.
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
        discovery = watcher_worker.discover_watch_sources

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
            sources = tuple(
                replace(item, born_at=self.births[Path(item.path).name],
                        captured_at=self.births[Path(item.path).name])
                for item in discovery(folder, suffixes, recursive)
            )
            return watch_discovery.WatchDiscoveryResult(
                sources=sources, complete=True, failure_counts={},
                failure_details=(),
            )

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

    def test_force_stop_holds_pipeline_until_cutoff_readback_and_request_end(self) -> None:
        """Keep both fences through Stop publication and the active late ACK.

        Returns:
            None: A failed save keeps the owner gated; success stops only after
                readback and releases the pipeline only after the HTTP owner exits.
        """
        source = self.create('owned-stop.png', b'owned-stop-source')
        entered, release_upload = threading.Event(), threading.Event()
        upload_result: dict[str, JsonValue] = {
            'ok': True, 'uploaded': 1, 'scanned': 1,
        }

        def upload(
            url: str, path: Path, metadata: dict[str, str], file_hash: str, size: int,
        ) -> dict[str, JsonValue]:
            """Hold the exact head after its durable write-ahead boundary.

            Args:
                url (str): Synthetic endpoint.
                path (Path): Active source owned by the queue head.
                metadata (dict[str, str]): Optional camera metadata.
                file_hash (str): Exact source digest.
                size (int): Original file size in bytes.

            Returns:
                dict[str, JsonValue]: Positive late acknowledgement after release.
            """
            self.worker._mark_watch_dispatch()
            entered.set()
            self.assertTrue(release_upload.wait(FIFO_FIXTURE_WAIT_SECONDS))
            return upload_result

        self.worker.upload_watched_file = upload
        self.worker.start()
        self.addCleanup(self.worker.join, FIFO_FIXTURE_WAIT_SECONDS)
        self.addCleanup(self.worker.stop)
        self.addCleanup(release_upload.set)
        app = object.__new__(self.main.WatcherApp)
        app.worker = self.worker
        app.utc_sync = mock.Mock()
        app.events = self.worker.events
        app.flights = SimpleNamespace(
            ui_language=SimpleNamespace(get=lambda: 'en'),
        )
        app.status_var = SimpleNamespace(set=lambda value: None)
        app._set_watcher_recording = lambda active: None
        self.assertTrue(entered.wait(FIFO_FIXTURE_WAIT_SECONDS))

        original_stop = self.worker._queue.stop_and_retain
        self.worker._queue.stop_and_retain = lambda cutoff: (_ for _ in ()).throw(
            OSError('fixture publication failure'),
        )
        failed_result: list[bool] = []
        self.assertTrue(self.main.WatcherApp.stop_and_keep_watch_pending(
            app, failed_result.append,
        ))
        deadline = time.monotonic() + FIFO_FIXTURE_WAIT_SECONDS
        failure_event = None
        while time.monotonic() < deadline and failure_event is None:
            try:
                event = self.worker.events.get(timeout=FIFO_EVENT_POLL_SECONDS)
            except queue.Empty:
                continue
            if isinstance(event, dict) and event.get('kind') == 'watch_stop_retained':
                failure_event = event
        self.assertIsNotNone(failure_event)
        failure_event['payload']['on_persisted'](False)
        self.assertEqual([False], failed_result)
        app._watch_retained_stop_pending.pop(id(self.worker), None)
        self.assertTrue(self.worker.is_alive())
        self.assertFalse(self.worker.stop_event.is_set())
        first_cutoff = self.worker._retained_stop_cutoff
        late_source = self.create('after-stop-click.png', b'after-click')
        self.assertEqual(0, self.worker._reconcile_watch_queue(self.folder))
        self.assertNotIn(
            str(late_source),
            [item.source.path for item in self.worker._queue.items()],
        )

        contender = UploadPipelineLease(self.root / 'profile')
        self.addCleanup(contender.release)
        with self.assertRaises(LinkingError):
            contender.acquire()

        persist_started, persist_release = threading.Event(), threading.Event()
        persisted_cutoffs: list[float] = []

        def delayed_stop(cutoff: float) -> None:
            """Hold Stop publication to expose ownership before readback.

            Args:
                cutoff (float): Stop time captured by the UI request.

            Returns:
                None: Publishes the original queue boundary after test release.
            """
            persist_started.set()
            self.assertTrue(persist_release.wait(FIFO_FIXTURE_WAIT_SECONDS))
            persisted_cutoffs.append(cutoff)
            original_stop(cutoff)

        self.worker._queue.stop_and_retain = delayed_stop
        saved_result: list[bool] = []
        self.assertTrue(self.main.WatcherApp.stop_and_keep_watch_pending(
            app, saved_result.append,
        ))
        self.assertTrue(persist_started.wait(FIFO_FIXTURE_WAIT_SECONDS))
        duplicate_result: list[bool] = []
        self.assertTrue(self.main.WatcherApp.stop_and_keep_watch_pending(
            app, duplicate_result.append,
        ))
        self.assertEqual(first_cutoff, self.worker._retained_stop_cutoff)
        self.assertFalse(self.worker.stop_event.is_set())
        with self.assertRaises(LinkingError):
            contender.acquire()
        persist_release.set()

        deadline = time.monotonic() + FIFO_FIXTURE_WAIT_SECONDS
        success_event = None
        while time.monotonic() < deadline and success_event is None:
            try:
                event = self.worker.events.get(timeout=FIFO_EVENT_POLL_SECONDS)
            except queue.Empty:
                continue
            if isinstance(event, dict) and event.get('kind') == 'watch_stop_retained':
                success_event = event
        self.assertIsNotNone(success_event)
        self.assertEqual([first_cutoff], persisted_cutoffs)
        success_event['payload']['on_persisted'](True)
        self.assertEqual([True], saved_result)
        self.assertEqual([True], duplicate_result)
        app._watch_retained_stop_pending.pop(id(self.worker), None)
        self.assertTrue(self.worker.stop_event.is_set())
        self.assertTrue(self.worker.is_alive())
        release_upload.set()
        self.worker.join(FIFO_FIXTURE_WAIT_SECONDS)
        self.assertFalse(self.worker.is_alive())
        self.assertTrue(source.exists())
        self.assertTrue(self.worker._queue.data['retained_stop'])
        self.assertEqual('acknowledged', self.worker._queue.items()[0].state)
        contender.acquire()
        contender.release()

    def test_explicit_resume_after_failed_force_stop_restores_capture_and_finish(self) -> None:
        """Resume the same Finish owner and producer only after explicit review.

        Returns:
            None: The pending source drains, a fresh scan completes Finish,
                and a post-cutoff source stays outside the original session.
        """
        source = self.create('resume-after-stop-failure.png', b'pending source')
        self.worker._queue.reconcile([
            observe_watch_source(source, self.now),
        ])
        original_cutoff = self.now
        self.worker._queue.finish(original_cutoff)
        attempts = 0
        uploaded: list[str] = []

        def fail_once_then_upload(
            url: str, path: Path, metadata: dict[str, str],
            file_hash: str, size: int,
        ) -> dict[str, JsonValue]:
            """Keep one safe retry pending, then acknowledge after explicit Resume.

            Args:
                url (str): Captured synthetic endpoint.
                path (Path): Exact pending original owned by this queue head.
                metadata (dict[str, str]): Optional camera metadata fields.
                file_hash (str): Exact source digest from the production worker.
                size (int): Original byte size from the source snapshot.

            Returns:
                dict[str, JsonValue]: Valid fixture acknowledgement after retry.

            Raises:
                UploadPreparationError: First attempt fails before dispatch.
            """
            nonlocal attempts
            attempts += 1
            if attempts == 1:
                raise self.main.UploadPreparationError('Synthetic local preparation failure.')
            self.worker._mark_watch_dispatch()
            uploaded.append(path.name)
            return {'ok': True, 'uploaded': 1, 'scanned': 1}

        self.worker.upload_watched_file = fail_once_then_upload
        self.worker.start()
        self.addCleanup(self.worker.join, FIFO_FIXTURE_WAIT_SECONDS)
        self.addCleanup(self.worker.stop)
        deadline = time.monotonic() + FIFO_FIXTURE_WAIT_SECONDS
        while time.monotonic() < deadline:
            head = self.worker._queue.head()
            if head is not None and head.state == 'retry_wait':
                break
            try:
                self.worker.events.get(timeout=FIFO_EVENT_POLL_SECONDS)
            except queue.Empty:
                pass
        head = self.worker._queue.head()
        self.assertIsNotNone(head)
        self.assertEqual('retry_wait', head.state)
        self.assertEqual(1, attempts)
        producer = self.worker._producer_thread
        self.assertIsNotNone(producer)

        app = object.__new__(self.main.WatcherApp)
        app.worker = self.worker
        app.utc_sync = mock.Mock()
        app.events = self.worker.events
        app.flights = SimpleNamespace(
            ui_language=SimpleNamespace(get=lambda: 'en'),
        )
        app.status_var = SimpleNamespace(set=lambda value: None)
        app._set_watcher_recording = lambda active: None

        def failed_publication(cutoff: float) -> None:
            """Fail retention publication while leaving the live owner fenced.

            Args:
                cutoff (float): Captured original Force Stop cutoff.

            Returns:
                None: Simulates a local persistence failure before readback.

            Raises:
                OSError: The fixture's deliberate publication failure.
            """
            raise OSError('Synthetic retained-stop publication failure.')

        self.worker._queue.stop_and_retain = failed_publication
        stop_result: list[bool] = []
        self.assertTrue(self.main.WatcherApp.stop_and_keep_watch_pending(
            app, stop_result.append,
        ))
        deadline = time.monotonic() + FIFO_FIXTURE_WAIT_SECONDS
        while time.monotonic() < deadline and not stop_result:
            try:
                event = self.worker.events.get(timeout=FIFO_EVENT_POLL_SECONDS)
            except queue.Empty:
                continue
            if isinstance(event, dict) and event.get('kind') == 'watch_stop_retained':
                event['payload']['on_persisted'](False)
        self.assertEqual([False], stop_result)
        self.assertFalse(self.worker.stop_event.is_set())
        self.assertTrue(self.worker._recovery_review_only)
        assert producer is not None
        producer.join(FIFO_FIXTURE_WAIT_SECONDS)
        self.assertFalse(producer.is_alive())

        late_source = self.create('arrived-after-finish-cutoff.png', b'late source')
        self.assertGreater(self.now, original_cutoff)
        snapshot = self.worker.recovery_coordinator.snapshot()
        self.assertIsNotNone(snapshot)
        self.assertFalse(snapshot.retained_stop)
        self.assertIsNotNone(self.worker.recovery_coordinator.resume_retained(snapshot))
        self.main.WatcherApp._watch_recovery_resolved(app, self.worker)
        self.assertFalse(self.worker._force_stop_requested.is_set())
        self.assertFalse(self.worker._producer_stop.is_set())
        self.now = max(self.now, head.next_retry_at)
        monotonic_deadline = self.worker._retry_monotonic_deadlines[head.item_id]
        real_monotonic = watcher_worker.time.monotonic
        elapsed = max(0.0, monotonic_deadline - real_monotonic())
        watcher_worker.time.monotonic = lambda: real_monotonic() + elapsed
        self.worker._consumer_wake.set()

        self.worker.join(FIFO_FIXTURE_WAIT_SECONDS)
        self.assertFalse(self.worker.is_alive())
        self.assertEqual(['resume-after-stop-failure.png'], uploaded)
        self.assertTrue(source.exists())
        self.assertNotIn(
            str(late_source),
            [item.source.path for item in self.worker._queue.items()],
        )
        self.assertEqual(original_cutoff, self.worker._queue.data['cutoff'])
        self.assertTrue(self.worker._queue.data['completed'])
        self.assertGreater(
            self.worker._queue.data['scan_generation'],
            self.worker._queue.data['last_change_scan_generation'],
        )
