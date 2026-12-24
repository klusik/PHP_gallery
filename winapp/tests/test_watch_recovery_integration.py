# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_watch_recovery_integration.py
# Module Type: Integration Regression Test
# Purpose: Verify recovery decisions against real watcher and linked-state owners.
# Responsibilities:
#   - Exercise real leases, queue publications and linked uncertainty history.
#   - Keep transport synthetic while asserting FIFO dispatch and receipt fences.
#   - Verify approved retries retain history and normal duplicate policy.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise Watcher recovery with production queue, state and lease owners."""

from copy import deepcopy
import errno
import queue
import os
import sys
import tempfile
import threading
import time
import unittest
from pathlib import Path
from types import ModuleType, SimpleNamespace
from unittest import mock

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from watcher_test_support import PREPARATION_WAIT_SECONDS, load_main_module
import uploader.diagnostics as diagnostics
from uploader.linking import LinkingResponseError
from uploader.diagnostics import watch_incident_history
from uploader.linking.core import (
    UPLOAD_RETRY_AFTER_MAX_SECONDS, validated_retry_after,
)
from uploader.watcher.capture_session import CaptureReview, inspect_watch_folder
from uploader.models import JsonValue
from uploader.linked_upload import UploadPipelineLease
from uploader.watcher.queue import (
    WATCH_QUEUE_RETRY_SECONDS, WatchQueueItem, observe_watch_source,
)
from uploader.watcher import state as watcher_state
from uploader.watcher.workers import watcher as watcher_worker

# Purpose: Keep retry-after restart times independent of the host wall clock.
# Type: float. Units: Unix seconds. Scope: synthetic retry integration case.
# Consumers: WatchRecoveryIntegrationTests.test_retry_after_validation_survives_queue_restart.
# Rationale: A fixed epoch makes persisted absolute deadlines directly comparable.
RETRY_AFTER_RESTART_EPOCH = 2_000_000_000.0

# Purpose: Represent one valid server-provided retry delay in the restart fixture.
# Type: str. Units: Retry-After delta-seconds. Scope: synthetic HTTP evidence.
# Consumers: WatchRecoveryIntegrationTests.test_retry_after_validation_survives_queue_restart.
# Rationale: Verify a valid hint remains honored beside the absurd-hint fallback.
VALID_RETRY_AFTER_HEADER = '60'


class WatchRecoveryIntegrationTests(unittest.TestCase):
    """Verify recovery against linked state and the actual FIFO consumer."""

    @classmethod
    def setUpClass(cls) -> None:
        """Load the production desktop source without starting its GUI.

        Returns:
            None: Keeps the real WatcherThread and LinkedUploadState owners.
        """
        cls.main: ModuleType = load_main_module()

    def setUp(self) -> None:
        """Create isolated linked profile, source directory and real target state.

        Returns:
            None: Prepares a private profile and records original cleanup actions.
        """
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        self.folder = self.root / 'photos'
        self.folder.mkdir()
        self.profile = self.root / 'profile'
        self.profile.mkdir()
        config_patch = mock.patch.object(watcher_state, 'CONFIG_DIR', self.profile)
        config_patch.start()
        self.addCleanup(config_patch.stop)

        def target_binding() -> str:
            """Return this fixture's exact linked target fingerprint.

            Returns:
                str: Synthetic non-secret account/gallery binding.
            """
            return 'b' * 64

        def approved_scope() -> str:
            """Return the upload permission approved for this fixture target.

            Returns:
                str: Synthetic upload-only scope.
            """
            return 'upload'

        def can_upload() -> bool:
            """Report that the fixture target is authorized for upload.

            Returns:
                bool: True for this isolated synthetic gallery.
            """
            return True

        def matches_issuer(issuer: str) -> bool:
            """Match the one synthetic canonical installation origin.

            Args:
                issuer (str): Installation origin checked by linked admission.

            Returns:
                bool: True only for the fixture's fixed HTTPS origin.
            """
            return issuer == 'https://gallery.example.test'

        self.target = SimpleNamespace(
            binding=target_binding,
            issuer='https://gallery.example.test',
            user_id=7,
            gallery_id=11,
            title='Synthetic linked target',
            watch_key='fixture-watch-key',
            session=SimpleNamespace(
                approved_scope=approved_scope, can_upload=can_upload,
                matches_issuer=matches_issuer,
            ),
        )
        self.state = watcher_state.LinkedUploadState(self.target)
        self.state.save()

    def make_worker(self, session_name: str) -> threading.Thread:
        """Construct a real linked Watcher with a private durable drain journal.

        Args:
            session_name (str): Stable synthetic session directory name.

        Returns:
            WatcherThread: Real production worker, not started as a thread.
        """
        native = mock.patch.object(
            watcher_worker, 'SimConnectCameraClient', return_value=mock.Mock(),
        )
        native.start()
        self.addCleanup(native.stop)
        worker = self.main.WatcherThread(
            self.main.WatcherConfig(
                gallery_url='https://gallery.example.test', api_key='',
                watched_folder=str(self.folder), delete_uploaded_files=False,
                attach_sim_camera_metadata=False, stable_seconds=0.0,
            ), queue.Queue(), self.target,
        )
        self.addCleanup(worker._linked_lease.release)
        worker.configure_drain(self.root / session_name, [])
        worker._queue._retry_jitter_sample = lambda: 0.0
        worker.state = self.state
        worker.stability = mock.Mock()
        worker.stability.stable.return_value = True
        worker.remote_inventory = mock.Mock()
        worker.remote_inventory.refresh.return_value = True
        worker.remote_inventory.has_hash.return_value = False
        pipeline = UploadPipelineLease(self.profile)
        pipeline.acquire()
        self.addCleanup(pipeline.release)
        worker._pipeline_lease = pipeline
        worker._initialize_recovery_coordinator(pipeline)
        return worker

    def add_source(self, name: str, content: bytes) -> Path:
        """Create an ordinary synthetic original beneath the isolated folder.

        Args:
            name (str): Synthetic source basename.
            content (bytes): Fixture-only source content.

        Returns:
            Path: Created source path retained throughout the scenario.
        """
        path = self.folder / name
        path.write_bytes(content)
        return path

    def test_refresh_and_incident_capture_do_not_wait_for_held_journal(self) -> None:
        """Accept Refresh and cache incident history during a held journal.

        Returns:
            None: The recovery control path remains independent of journal I/O;
                Support reads the memory incident before optional disk writes.
        """
        worker = self.make_worker('refresh-held-journal')
        disk_command_patch = mock.patch.object(
            diagnostics, '_queue_watch_incident_command',
        )
        disk_command_patch.start()
        self.addCleanup(disk_command_patch.stop)
        journal = worker._queue
        journal.lock.acquire()
        refresh_ready = threading.Event()
        incident_ready = threading.Event()
        incidents: list[
            tuple[str, int, float | None] | None | BaseException
        ] = []

        def request_refresh() -> None:
            """Exercise the real nonblocking UI Refresh method.

            Returns:
                None: Signals whether Refresh returns while journal ownership is held.
            """
            worker.request_refresh()
            refresh_ready.set()

        def capture_incident() -> None:
            """Capture the real cached worker snapshot through diagnostics.

            Returns:
                None: Stores the incident ID or exception and always signals completion.
            """
            try:
                incidents.append(worker._capture_producer_incident(
                    'restart_producer', None,
                ))
            except BaseException as exc:
                incidents.append(exc)
            finally:
                incident_ready.set()

        refresh_thread = threading.Thread(target=request_refresh, daemon=True)
        capture_thread = threading.Thread(target=capture_incident, daemon=True)
        try:
            refresh_thread.start()
            capture_thread.start()
            self.assertTrue(
                refresh_ready.wait(PREPARATION_WAIT_SECONDS),
                'Refresh waited for the held journal.',
            )
            self.assertTrue(
                incident_ready.wait(PREPARATION_WAIT_SECONDS),
                'Incident capture waited for the held journal.',
            )
            captured = incidents[0]
            self.assertIsInstance(captured, tuple)
            assert isinstance(captured, tuple)
            incident_id = captured[0]
            self.assertIn(
                incident_id,
                watch_incident_history(self.profile, include_disk=False),
            )
        finally:
            journal.lock.release()
            refresh_thread.join(PREPARATION_WAIT_SECONDS)
            capture_thread.join(PREPARATION_WAIT_SECONDS)
            self.assertFalse(refresh_thread.is_alive())
            self.assertFalse(capture_thread.is_alive())

    def test_recovered_producer_episode_can_open_same_strategy_again(self) -> None:
        """Start a fresh incident after verified recovery closes the prior one.

        Returns:
            None: Same owner/generation/strategy episodes remain distinguishable.
        """
        worker = self.make_worker('repeated-producer-episode')
        disk_command_patch = mock.patch.object(
            diagnostics, '_queue_watch_incident_command',
        )
        disk_command_patch.start()
        self.addCleanup(disk_command_patch.stop)
        worker._producer_generation = 1
        first = worker._begin_producer_incident('restart_producer', None)
        self.assertIsNotNone(first)
        worker._last_verified_scan_monotonic = time.monotonic() + 1.0
        worker._mark_producer_recovery_verified(1)
        second = worker._begin_producer_incident('restart_producer', None)
        self.assertIsNotNone(second)
        self.assertNotEqual(first, second)

    def test_changed_physical_capture_root_cannot_admit_replacement_sources(self) -> None:
        """Retain work when the discovery root differs from its armed identity.

        Returns:
            None: A replacement directory cannot be mistaken for the original
                session even when it occupies the same configured path.
        """
        worker = self.make_worker('changed-root-identity')
        source = self.add_source('replacement-root.png', b'new physical root')
        original = worker._armed_root_identity
        assert original is not None
        worker._armed_root_identity = (original[0], original[1] + 1)
        before = worker._queue.path.read_bytes()
        with self.assertRaises(ValueError):
            worker._reconcile_watch_queue(self.folder)
        self.assertEqual(before, worker._queue.path.read_bytes())
        self.assertEqual([], worker._queue.items())
        self.assertTrue(source.exists())
        self.assertEqual('scan_incomplete', worker.health_snapshot().discovery_reason)
        self.assertEqual(
            'Reconnect the original watched folder. Pending uploads are kept.',
            worker._producer_error,
        )

    def test_source_generation_is_rechecked_before_ordinary_dispatch(self) -> None:
        """Fence ordinary HTTP dispatch when accepted bytes changed late.

        Returns:
            None: A changed source is durably blocked before dispatch and stays
                on disk for review.
        """
        source = self.add_source('late-change.png', b'accepted bytes')
        worker = self.make_worker('late-source-generation')
        worker._queue.reconcile([observe_watch_source(source, 1.0)])
        item = worker._queue.head()
        assert item is not None
        item = worker._queue.update(
            item, sha256=self.main.sha256_file(source), state='preparing',
        )
        worker._active_queue_item = item
        source.write_bytes(b'replaced bytes after preparation')
        with self.assertRaises(watcher_worker.UploadPreparationError):
            worker._mark_watch_dispatch()
        current = worker._queue.head()
        assert current is not None
        self.assertEqual('blocked', current.state)
        self.assertEqual('source', current.phase)
        self.assertFalse(worker._watch_dispatch_started)
        self.assertTrue(source.exists())

    def test_physical_capture_root_is_rechecked_before_dispatch(self) -> None:
        """Retain and retry the exact head after its original root returns.

        Returns:
            None: A root replacement defers dispatch, then the original source
                can proceed after its exact physical directory is restored.
        """
        source = self.add_source('root-swap.png', b'accepted bytes')
        worker = self.make_worker('root-swap-at-dispatch')
        worker._queue.reconcile([observe_watch_source(source, 1.0)])
        item = worker._queue.head()
        assert item is not None
        item = worker._queue.update(
            item, sha256=self.main.sha256_file(source), state='preparing',
        )
        worker._active_queue_item = item
        retired = self.root / 'retired-physical-root'
        self.folder.rename(retired)
        self.folder.mkdir()
        replacement = self.folder / source.name
        replacement.write_bytes(b'accepted bytes')
        with self.assertRaises(watcher_worker.UploadPreparationError):
            worker._mark_watch_dispatch()
        current = worker._queue.head()
        assert current is not None
        self.assertEqual(item.item_id, current.item_id)
        self.assertEqual(item.sequence, current.sequence)
        self.assertEqual(item.source.signature, current.source.signature)
        self.assertEqual('retry_wait', current.state)
        self.assertEqual('source', current.phase)
        self.assertFalse(worker._watch_dispatch_started)
        self.assertTrue(replacement.exists())
        self.assertEqual(b'accepted bytes', replacement.read_bytes())

        replacement_root = self.root / 'replacement-physical-root'
        self.folder.rename(replacement_root)
        retired.rename(self.folder)
        replacement_copy = replacement_root / source.name
        self.assertEqual(b'accepted bytes', source.read_bytes())
        current = worker._queue.head()
        assert current is not None
        retry_deadline = worker._retry_monotonic_deadlines[current.item_id]

        def accepted_transfer(
            url: str, path: Path, metadata: dict[str, str],
            file_hash: str, size: int,
        ) -> dict[str, JsonValue]:
            """Record the exact original path admitted after root recovery.

            Args:
                url (str): Synthetic linked gallery endpoint.
                path (Path): Prepared source path passed to the transport.
                metadata (dict[str, str]): Camera fields for the source.
                file_hash (str): Digest checked immediately before dispatch.
                size (int): Exact source length checked before dispatch.
            Returns:
                dict[str, JsonValue]: Positive synthetic upload acknowledgement.
            """
            worker._mark_watch_dispatch()
            self.assertEqual(source, path)
            self.assertEqual(self.main.sha256_file(source), file_hash)
            self.assertEqual(len(b'accepted bytes'), size)
            return {
                'ok': True, 'success': True, 'gallery_id': 11,
                'uploaded': 1, 'scanned': 1, 'image_ids': [32],
                'filenames': [path.name], 'upload_evidence': 'fresh_insert_v1',
            }

        worker.upload_watched_file = accepted_transfer
        with mock.patch.object(
            watcher_worker.time, 'monotonic', return_value=retry_deadline,
        ):
            worker._consume_head(self.folder, self.target.issuer)
        persisted_items = worker._queue.items()
        self.assertEqual(1, len(persisted_items))
        acknowledged = persisted_items[0]
        self.assertEqual(item.item_id, acknowledged.item_id)
        self.assertEqual(item.sequence, acknowledged.sequence)
        self.assertEqual(item.source.signature, acknowledged.source.signature)
        self.assertEqual('acknowledged', acknowledged.state)
        self.assertIsNone(worker._queue.head())
        self.assertTrue(source.exists())
        self.assertEqual(b'accepted bytes', source.read_bytes())
        self.assertTrue(replacement_copy.exists())
        self.assertEqual(b'accepted bytes', replacement_copy.read_bytes())

    def test_consumer_restore_verifies_fail_after_replace_producer_publication(
        self,
    ) -> None:
        """Restore one durable admission after producer readback failed.

        Returns:
            None: Consumer readback recovers the exact producer fault revision
                and retains the one same-session source without a new arrival.
        """
        source = self.add_source('publication-retry.png', b'pending original')
        worker = self.make_worker('publication-retry-session')
        journal = worker._queue
        original_read = journal.read_journal
        read_attempts = 0
        producer_fault = threading.Event()

        def fail_post_replace_readback(path: Path) -> dict[str, JsonValue]:
            """Lose readback and recovery reads after the atomic replacement.

            Args:
                path (Path): Exact durable queue path read by its owner.
            Returns:
                dict[str, JsonValue]: Exact durable queue document after failures.
            Raises:
                OSError: The publication read and its bounded recovery read fail.
            """
            nonlocal read_attempts
            read_attempts += 1
            if read_attempts in (2, 3):
                raise OSError('synthetic post-replace journal readback failure')
            return original_read(path)

        journal.read_journal = fail_post_replace_readback
        original_record_fault = worker._record_queue_persistence_fault

        def capture_producer_fault(
            message: str, *,
            owner: watcher_worker.WatchQueueFaultOwner = 'consumer',
        ) -> int:
            """Signal after the producer records its publication fault.

            Args:
                message (str): Fixed local persistence explanation.
                owner (WatchQueueFaultOwner): Queue owner recording the fault.
            Returns:
                int: Exact monotonically increasing fault revision.
            """
            revision = original_record_fault(message, owner=owner)
            if owner == 'producer':
                producer_fault.set()
            return revision

        worker._record_queue_persistence_fault = capture_producer_fault
        signal = SimpleNamespace(
            failed=False, failure_code=None,
            changed=lambda: False, close=lambda: None,
        )
        worker._producer_generation = 1
        worker._producer_stop.clear()
        original_session_id = journal.data['session_id']
        producer = threading.Thread(
            target=worker._produce_photographs,
            args=(self.folder, worker._producer_generation), daemon=True,
        )
        worker._producer_thread = producer
        with mock.patch.object(
                watcher_worker, 'WatchDirectorySignal', return_value=signal), \
                mock.patch.object(worker, '_producer_retry_delay', return_value=30.0):
            producer.start()
            try:
                self.assertTrue(
                    producer_fault.wait(PREPARATION_WAIT_SECONDS),
                    'Producer did not report the lost publication readback.',
                )
            finally:
                worker._producer_stop.set()
                worker._producer_wake.set()
                producer.join(PREPARATION_WAIT_SECONDS)
        self.assertFalse(producer.is_alive())
        self.assertEqual(3, read_attempts)
        self.assertEqual(original_session_id, journal.data['session_id'])
        self.assertEqual([], journal.items())
        self.assertTrue(journal.path.exists())
        self.assertEqual('producer', worker._queue_persistence_fault_owner)
        consumer_cleared_fault = threading.Event()
        original_clear_fault = worker._clear_queue_persistence_fault

        def stop_after_consumer_restore(
            revision: int, *,
            owner: watcher_worker.WatchQueueFaultOwner | None = None,
        ) -> bool:
            """Stop before queue work after the real consumer clears its fault.

            Args:
                revision (int): Exact fault revision captured before restore.
                owner (WatchQueueFaultOwner | None): Optional clear-owner fence.
            Returns:
                bool: Whether strict consumer recovery cleared this revision.
            """
            cleared = original_clear_fault(revision, owner=owner)
            if cleared:
                consumer_cleared_fault.set()
                worker.stop_event.set()
            return cleared

        worker._clear_queue_persistence_fault = stop_after_consumer_restore
        worker._ensure_capture_producer = lambda folder: False
        worker._start_producer_supervisor = lambda folder: None
        worker.upload_watched_file = mock.Mock(side_effect=AssertionError(
            'Consumer must stop after restoring the producer publication.'
        ))
        consumer = threading.Thread(target=worker._run_owned, daemon=True)
        consumer.start()
        try:
            self.assertTrue(
                consumer_cleared_fault.wait(PREPARATION_WAIT_SECONDS),
                'Exact consumer restore did not clear the producer fault revision.',
            )
        finally:
            worker.stop_event.set()
            worker._consumer_wake.set()
            consumer.join(PREPARATION_WAIT_SECONDS)
        self.assertFalse(consumer.is_alive())
        items = journal.items()
        self.assertEqual(1, len(items))
        self.assertEqual(str(source), items[0].source.path)
        self.assertEqual(original_session_id, journal.data['session_id'])
        worker.upload_watched_file.assert_not_called()
        self.assertEqual('', worker._queue_persistence_error)
        self.assertIsNone(worker._queue_persistence_fault_owner)
        self.assertEqual(1, worker._producer_generation)

    def test_consumer_fault_cannot_be_cleared_by_producer_or_replay_dispatching_head(
        self,
    ) -> None:
        """Keep a lost-reply head uncertain while producer admits its successor.

        Returns:
            None: Producer progress cannot clear a consumer-owned journal fault;
                exact consumer restore normalizes dispatching without replay.
        """
        first = self.add_source('lost-reply-a.png', b'first original')
        worker = self.make_worker('lost-reply-owner-session')
        journal = worker._queue
        journal.reconcile([observe_watch_source(first, 1.0)])
        dispatch_entered = threading.Event()
        release_dispatch = threading.Event()
        consumer_fault = threading.Event()
        restore_entered = threading.Event()
        release_restore = threading.Event()
        consumer_cleared_fault = threading.Event()
        revisited_uncertain = threading.Event()
        dispatches: list[str] = []
        original_publish = journal._publish
        uncertain_write_failed = False

        def fail_uncertain_publication(
            row: dict[str, JsonValue], *,
            expected_baseline: dict[str, JsonValue] | None = None,
            require_absent: bool = False,
        ) -> None:
            """Fail only the post-dispatch uncertain-state write once.

            Args:
                row (dict[str, JsonValue]): Candidate complete queue document.
                expected_baseline (dict[str, JsonValue] | None): Optional exact
                    literal baseline supplied by strict queue restore.
                require_absent (bool): Whether initialization requires no journal.
            Returns:
                None: All other queue state writes use the real publisher.
            Raises:
                OSError: The synthetic lost uncertainty-publication response.
            """
            nonlocal uncertain_write_failed
            items = row.get('items')
            if (not uncertain_write_failed and isinstance(items, list)
                    and items and isinstance(items[0], dict)
                    and items[0].get('state') == 'uncertain'):
                uncertain_write_failed = True
                raise OSError('synthetic uncertainty write failure')
            original_publish(
                row, expected_baseline=expected_baseline,
                require_absent=require_absent,
            )

        journal._publish = fail_uncertain_publication
        original_record_fault = worker._record_queue_persistence_fault

        def observe_consumer_fault(
            message: str, *,
            owner: watcher_worker.WatchQueueFaultOwner = 'consumer',
        ) -> int:
            """Expose the real consumer fault transition to the fixture thread.

            Args:
                message (str): Fixed local persistence explanation.
                owner (str): Fault owner recorded by production code.
            Returns:
                int: Exact monotonically increasing fault revision.
            """
            revision = original_record_fault(message, owner=owner)
            if owner == 'consumer':
                consumer_fault.set()
            return revision

        worker._record_queue_persistence_fault = observe_consumer_fault
        original_restore = journal.restore

        def pause_consumer_restore(
            *, for_close: bool = False, read_only: bool = False,
        ) -> None:
            """Pause only the consumer's first fault recovery before journal I/O.

            Args:
                for_close (bool): Preserve the queue's close-verification option.
                read_only (bool): Preserve the queue's inspection-only option.
            Returns:
                None: Lets producer publication race a still-owned consumer fault.
            """
            if worker._queue_persistence_error and not for_close and not read_only:
                restore_entered.set()
                if not release_restore.wait(PREPARATION_WAIT_SECONDS):
                    raise TimeoutError('Consumer restore fixture was not released.')
            original_restore(for_close=for_close, read_only=read_only)

        journal.restore = pause_consumer_restore
        original_clear_fault = worker._clear_queue_persistence_fault

        def observe_consumer_clear(
            revision: int, *,
            owner: watcher_worker.WatchQueueFaultOwner | None = None,
        ) -> bool:
            """Signal exact consumer-owned recovery after production readback.

            Args:
                revision (int): Fault generation captured before strict restore.
                owner (str | None): Optional exact owner constraint.
            Returns:
                bool: Whether production code cleared the exact current fault.
            """
            fault_owner = worker._queue_persistence_fault_owner
            cleared = original_clear_fault(revision, owner=owner)
            if cleared and fault_owner == 'consumer':
                consumer_cleared_fault.set()
            return cleared

        worker._clear_queue_persistence_fault = observe_consumer_clear
        original_consume = worker._consume_head

        def observe_uncertain_head(folder: Path, upload_url: str) -> None:
            """Observe the post-restore head pass without changing its behavior.

            Args:
                folder (Path): Original source folder passed to the consumer.
                upload_url (str): Captured linked gallery issuer.
            Returns:
                None: Signals after the exact uncertain head is safely retained.
            """
            original_consume(folder, upload_url)
            head = journal.head()
            if head is not None and head.item_id == first_item.item_id:
                if head.state == 'uncertain':
                    revisited_uncertain.set()

        first_item = journal.head()
        assert first_item is not None
        worker._consume_head = observe_uncertain_head

        def lose_upload_reply(
            url: str, path: Path, metadata: dict[str, str],
            file_hash: str, size: int,
        ) -> dict[str, JsonValue]:
            """Commit write-ahead and wait while the fixture controls reply loss.

            Args:
                url (str): Synthetic gallery installation endpoint.
                path (Path): Exact first FIFO source.
                metadata (dict[str, str]): Camera metadata provided for upload.
                file_hash (str): Digest pinned before dispatch.
                size (int): Exact accepted source byte length.
            Returns:
                dict[str, JsonValue]: Never returns; request outcome is unknown.
            Raises:
                RuntimeError: Synthetic lost reply after possible server commit.
            """
            worker._mark_watch_dispatch()
            dispatches.append(path.name)
            dispatch_entered.set()
            if not release_dispatch.wait(PREPARATION_WAIT_SECONDS):
                raise TimeoutError('Upload fixture was not released.')
            raise RuntimeError('synthetic lost reply after possible commit')

        worker.upload_watched_file = lose_upload_reply
        worker._ensure_capture_producer = lambda folder: False
        worker._start_producer_supervisor = lambda folder: None
        consumer = threading.Thread(target=worker._run_owned, daemon=True)
        consumer.start()
        try:
            self.assertTrue(
                dispatch_entered.wait(PREPARATION_WAIT_SECONDS),
                'Consumer did not reach the synthetic upload dispatch.',
            )
            release_dispatch.set()
            self.assertTrue(
                consumer_fault.wait(PREPARATION_WAIT_SECONDS),
                'Consumer did not retain the failed uncertainty publication.',
            )
            self.assertTrue(
                restore_entered.wait(PREPARATION_WAIT_SECONDS),
                'Consumer did not begin strict journal recovery.',
            )
            second = self.add_source('lost-reply-b.png', b'second original')
            # A fresh physical discovery and verified publication by the
            # producer still cannot clear the consumer's newer fault.
            worker._reconcile_watch_queue(self.folder)
            self.assertTrue(worker._queue_persistence_error)
            self.assertEqual('consumer', worker._queue_persistence_fault_owner)
            self.assertTrue(uncertain_write_failed)
            self.assertEqual(2, len(journal.items()))
            self.assertEqual(first_item.item_id, journal.items()[0].item_id)
            self.assertEqual(second.name, Path(journal.items()[1].source.path).name)
            release_restore.set()
            self.assertTrue(
                consumer_cleared_fault.wait(PREPARATION_WAIT_SECONDS),
                'Exact consumer restore did not clear its owned fault.',
            )
            self.assertTrue(
                revisited_uncertain.wait(PREPARATION_WAIT_SECONDS),
                'Restored uncertain head was not safely revisited.',
            )
            head = journal.head()
            assert head is not None
            self.assertEqual(first_item.item_id, head.item_id)
            self.assertEqual('uncertain', head.state)
            self.assertEqual(['lost-reply-a.png'], dispatches)
            self.assertEqual(
                ['lost-reply-a.png', 'lost-reply-b.png'],
                [Path(item.source.path).name for item in journal.items()],
            )
        finally:
            release_dispatch.set()
            release_restore.set()
            worker.stop_event.set()
            worker._consumer_wake.set()
            consumer.join(PREPARATION_WAIT_SECONDS)
        self.assertFalse(consumer.is_alive())

    def prepare_interrupted_approval(
        self, session_name: str,
    ) -> tuple[watcher_worker.WatcherThread, Path]:
        """Persist an approval intent and lose its queue disposition reply.

        Args:
            session_name (str): Isolated durable queue directory name.

        Returns:
            tuple[WatcherThread, Path]: Real worker and exact approved source
                with linked-history review already durably archived.
        """
        source = self.add_source(
            f'{session_name}.png', b'interrupted approval source bytes',
        )
        digest = self.main.sha256_file(source)
        self.state.mark_uncertain(source, digest)
        worker = self.make_worker(session_name)
        worker._queue.reconcile([observe_watch_source(source, 100.0)])
        head = worker._queue.head()
        assert head is not None
        worker._queue.update(
            head, state='uncertain', phase='upload', sha256=digest,
        )
        snapshot = worker.recovery_coordinator.snapshot()
        assert snapshot is not None
        with mock.patch.object(
            worker._queue, 'approve_photo_upload',
            side_effect=OSError('synthetic lost queue approval reply'),
        ):
            with self.assertRaises(OSError):
                worker.recovery_coordinator.approve_photo_upload(snapshot)
        self.assertIn('recovery_intent', worker._queue.data)
        self.assertEqual(1, len(self.state.data['reviewed_upload_attempts']))
        return worker, source

    def test_remote_observation_requires_current_capture_and_never_confirms_head(self) -> None:
        """Exercise preview reads through the real linked queue and capture port.

        Returns:
            None: Current media may be observed, while cancellation, target
                replacement and missing receipt leave the journal unchanged.
        """
        worker = self.make_worker('optional-preview')
        source = self.add_source('pending.png', b'disposable source')
        journal = worker._queue
        journal.reconcile([observe_watch_source(source, 1.0)])
        head = journal.head()
        assert head is not None
        journal.update(head, state='uncertain', phase='upload', http_status=503)
        coordinator = worker.recovery_coordinator
        snapshot = coordinator.snapshot()
        assert snapshot is not None
        review = CaptureReview(snapshot, False, False)
        port = SimpleNamespace(worker=worker)
        session = self.target.session
        session.media_page = mock.Mock(return_value=SimpleNamespace(
            photos=(SimpleNamespace(image_id=97),), next_after=None,
        ))
        session.media_photo = mock.Mock(return_value=(b'media', 'image/png'))
        cancelled = threading.Event()
        before = journal.path.read_bytes()
        read = self.main.DesktopCapture.review_remote
        self.assertEqual((b'media', 'observation'), read(port, review, cancelled))
        session.media_photo.assert_called_once_with(
            self.target.gallery_id, 97, True, cancelled=cancelled,
            cache_eligible=False, preload_eligible=False,
        )
        cancelled.set()
        self.assertIsNone(read(port, review, cancelled))
        session.media_page.assert_called_once()
        self.assertFalse(coordinator.can_confirm_receipt(snapshot))
        self.assertEqual(before, journal.path.read_bytes())

        def replace_target_during_read(
            gallery_id: int, image_id: int, thumbnail: bool, *,
            cancelled: threading.Event, cache_eligible: bool, preload_eligible: bool,
        ) -> tuple[bytes, str]:
            """Withdraw the target after guarded synthetic transport began.

            Args:
                gallery_id (int): Exact requested linked gallery.
                image_id (int): The last observed image in that gallery.
                thumbnail (bool): This route requests a bounded preview.
                cancelled (threading.Event): Review cancellation fence.
                cache_eligible (bool): Public cache admission from this read.
                preload_eligible (bool): Private preload admission from this read.

            Returns:
                tuple[bytes, str]: Media that is stale when returned to the worker.
            """
            worker.linked_target = None
            return b'late original preview', 'image/png'

        session.media_photo.side_effect = replace_target_during_read
        self.assertIsNone(read(port, review, threading.Event()))
        self.assertEqual(before, journal.path.read_bytes())
        self.assertTrue(source.exists())

    def test_passive_recovery_snapshot_does_not_wait_for_consumer_gate(self) -> None:
        """Read the durable head while a consumer owns its recovery gate.

        Returns:
            None: A passive snapshot completes without acquiring mutation
                authority or waiting for the synthetic consumer owner.
        """
        worker = self.make_worker('passive-snapshot-held-gate')
        source = self.add_source('held-gate.png', b'held consumer source')
        worker._queue.reconcile([observe_watch_source(source, 1.0)])
        before = worker._queue.path.read_bytes()
        gate = worker._recovery_gate
        gate.acquire()
        snapshot_ready = threading.Event()
        snapshot_result: list[object] = []

        def read_snapshot() -> None:
            """Capture the real coordinator's read-only head projection.

            Returns:
                None: Records either the snapshot or the exception for the
                    bounded owning-thread assertion.
            """
            try:
                snapshot_result.append(worker.recovery_coordinator.snapshot())
            except Exception as exc:
                snapshot_result.append(exc)
            finally:
                snapshot_ready.set()

        reader = threading.Thread(target=read_snapshot, daemon=True)
        try:
            reader.start()
            self.assertTrue(
                snapshot_ready.wait(PREPARATION_WAIT_SECONDS),
                'Passive recovery snapshot waited for the consumer gate.',
            )
            self.assertFalse(isinstance(snapshot_result[0], Exception))
            self.assertIsNotNone(snapshot_result[0])
            self.assertEqual(before, worker._queue.path.read_bytes())
        finally:
            gate.release()
            reader.join(1.0)
            self.assertFalse(reader.is_alive(), 'Snapshot fixture thread did not exit.')

    def test_lifecycle_wait_projection_does_not_take_journal_lock(self) -> None:
        """Publish live wait state while another owner holds the journal lock.

        Returns:
            None: Lock-free lifecycle facts and UI telemetry remain readable
                without entering durable queue persistence.
        """
        worker = self.make_worker('lifecycle-projection-held-journal')
        worker.emit_queue_snapshot()
        while not worker.events.empty():
            worker.events.get_nowait()
        journal = worker._queue
        journal.lock.acquire()
        projection_ready = threading.Event()
        projection_errors: list[BaseException] = []

        def publish_wait() -> None:
            """Update the real worker's supervised wait from another thread.

            Returns:
                None: Captures unexpected fixture failure and signals completion.
            """
            try:
                worker._set_lifecycle_wait('physical_transport_exit')
            except BaseException as exc:
                projection_errors.append(exc)
            finally:
                projection_ready.set()

        publisher = threading.Thread(target=publish_wait, daemon=True)
        try:
            publisher.start()
            self.assertTrue(
                projection_ready.wait(PREPARATION_WAIT_SECONDS),
                'Lifecycle telemetry waited for the durable journal lock.',
            )
            self.assertEqual([], projection_errors)
            facts = worker.lifecycle_snapshot()
            self.assertTrue(worker.health_snapshot().lifecycle_wait)
            self.assertFalse(facts.physical_transport_active)
            event = worker.events.get_nowait()
            self.assertEqual('watch_queue', event['kind'])
            self.assertEqual(
                'physical_transport_exit',
                event['payload']['lifecycle_wait'],
            )
        finally:
            journal.lock.release()
            publisher.join(PREPARATION_WAIT_SECONDS)
            self.assertFalse(publisher.is_alive(), 'Lifecycle publisher did not exit.')

    def test_recovery_snapshot_carries_exact_attempts_and_saved_retry_deadline(self) -> None:
        """Expose exact durable retry evidence and reject stale attempt counts.

        Returns:
            None: Passive recovery presents queue-owned attempts/deadline, while
                a later attempt change invalidates the displayed decision witness.
        """
        source = self.add_source('attempt-evidence.png', b'uncertain original')
        digest = self.main.sha256_file(source)
        self.state.mark_uncertain(source, digest)
        worker = self.make_worker('attempt-evidence-session')
        worker._queue.reconcile([observe_watch_source(source, 100.0)])
        head = worker._queue.head()
        assert head is not None
        retry_deadline = time.time() + 120.0
        head = worker._queue.update(
            head, state='uncertain', phase='upload', sha256=digest,
            attempts=2, next_retry_at=retry_deadline,
        )
        snapshot = worker.recovery_coordinator.snapshot()
        assert snapshot is not None
        self.assertEqual(head.attempts, snapshot.attempts)
        self.assertEqual(head.next_retry_at, snapshot.next_retry_at)
        self.assertTrue(worker.recovery_coordinator.can_approve_photo_upload(snapshot))
        worker._queue.update(head, attempts=3)
        self.assertFalse(worker.recovery_coordinator.can_approve_photo_upload(snapshot))

    def test_held_source_read_keeps_journal_available_and_rejects_stale_head(self) -> None:
        """Keep producer journal access during recovery's slow source check.

        Returns:
            None: A producer can durably append while local verification is
                held, and the old recovery view cannot authorize the changed head.
        """
        worker = self.make_worker('held-recovery-source-read')
        source = self.add_source('uncertain-held.png', b'uncertain original')
        journal = worker._queue
        journal.reconcile([observe_watch_source(source, 1.0)])
        head = journal.head()
        assert head is not None
        digest = self.main.sha256_file(source)
        head = journal.update(
            head, state='uncertain', phase='upload', sha256=digest,
            reason='Synthetic unknown upload outcome.',
        )
        coordinator = worker.recovery_coordinator
        snapshot = coordinator.snapshot()
        assert snapshot is not None
        read_entered = threading.Event()
        release_read = threading.Event()
        result: list[bool] = []

        def hold_source_verification(_head: WatchQueueItem) -> bool:
            """Hold only the slow local source predicate under test.

            Args:
                _head (WatchQueueItem): Exact uncertain FIFO head being reviewed.

            Returns:
                bool: True after the fixture releases the local read.

            Raises:
                TimeoutError: Fixture owner did not release the read in time.
            """
            read_entered.set()
            if not release_read.wait(PREPARATION_WAIT_SECONDS):
                raise TimeoutError('Held source verification was not released.')
            return True

        coordinator._source_matches = hold_source_verification

        def inspect_approval() -> None:
            """Record the recovery probe result after the held read resumes.

            Returns:
                None: Stores the exact boolean result for the test thread.
            """
            result.append(coordinator.can_approve_photo_upload(snapshot))

        reviewer = threading.Thread(target=inspect_approval, daemon=True)
        try:
            reviewer.start()
            self.assertTrue(
                read_entered.wait(PREPARATION_WAIT_SECONDS),
                'Recovery did not reach the held source verification.',
            )
            tail = self.add_source('producer-tail.png', b'producer tail')
            added = journal.reconcile([
                observe_watch_source(source, 1.0),
                observe_watch_source(tail, 2.0),
            ])
            self.assertEqual(1, added)
            self.assertEqual(2, journal.items()[-1].sequence)
            current = journal.head()
            assert current is not None
            journal.update(
                current, state='blocked', phase='source',
                reason='Synthetic source boundary changed during review.',
            )
        finally:
            release_read.set()
            reviewer.join(PREPARATION_WAIT_SECONDS)

        self.assertFalse(reviewer.is_alive(), 'Recovery probe did not finish.')
        self.assertEqual([False], result)
        self.assertEqual('blocked', journal.head().state)
        self.assertEqual(2, journal.items()[-1].sequence)

    def test_503_after_sequence_443_keeps_all_later_sources_in_original_order(self) -> None:
        """Replay 81 pending originals through the real linked Watcher consumer.

        Returns:
            None: A post-dispatch 503 cannot replay the head or admit its successor.
                Inspection preserves the journal, and explicit skip allows #445.
        """
        # Exact historical sequence and later FIFO count from the reported incident.
        last_acknowledged = 443
        later_pending = 80
        head_sequence = last_acknowledged + 1
        paths = [
            self.add_source(f'{sequence:03}.png', f'original {sequence}'.encode('ascii'))
            for sequence in range(1, head_sequence + later_pending + 1)
        ]
        worker = self.make_worker('original-503-incident')
        journal = worker._queue
        journal.reconcile([
            observe_watch_source(path, float(sequence))
            for sequence, path in enumerate(paths, start=1)
        ])
        persisted = deepcopy(journal.data)
        for acknowledged in persisted['items'][:last_acknowledged]:
            acknowledged['state'] = 'acknowledged'
            acknowledged['sha256'] = 'a' * 64
            acknowledged['disposition'] = 'uploaded'
        persisted['pending'] = [
            item['source']['path'] for item in persisted['items'][last_acknowledged:]
        ]
        journal._publish(persisted)
        dispatches: list[Path] = []
        returned = threading.Event()
        returned.set()

        def transfer(
            url: str, path: Path, metadata: dict[str, str], file_hash: str, size: int,
        ) -> dict[str, JsonValue]:
            """Dispatch one original and simulate a proxy losing only the first reply.

            Args:
                url (str): Synthetic gallery installation endpoint.
                path (Path): Exact source admitted by the real queue.
                metadata (dict[str, str]): Additional request metadata captured by the worker.
                file_hash (str): Verified upload bytes from preparation.
                size (int): Exact byte count captured during preparation.

            Returns:
                dict[str, JsonValue]: Fresh insert acknowledgement for the next original.

            Raises:
                LinkingResponseError: The first request completed with ambiguous 503.
            """
            worker._mark_watch_dispatch()
            dispatches.append(path)
            if path == paths[last_acknowledged]:
                raise LinkingResponseError(
                    'linking', 'app_linking_upload', 503, 'html', 'http_status',
                    operation_finished=returned,
                )
            return {
                'ok': True, 'success': True, 'gallery_id': self.target.gallery_id,
                'uploaded': 1, 'scanned': 1, 'image_ids': [head_sequence + 1],
                'filenames': [path.name], 'upload_evidence': 'fresh_insert_v1',
            }

        worker.upload_watched_file = transfer
        worker._consume_head(self.folder, self.target.issuer)
        coordinator = worker.recovery_coordinator
        snapshot = coordinator.snapshot()
        assert snapshot is not None
        self.assertEqual(
            (head_sequence, last_acknowledged, later_pending + 1, 'uncertain', 503),
            (snapshot.sequence, snapshot.last_confirmed_sequence, snapshot.pending_count,
             snapshot.state, snapshot.http_status),
        )
        before = journal.path.read_bytes()
        inspection = inspect_watch_folder(self.folder, {'.png'}, False, threading.Event())
        assert inspection is not None
        self.assertEqual(len(paths), inspection.supported)
        self.assertEqual(before, journal.path.read_bytes())
        worker._consume_head(self.folder, self.target.issuer)
        self.assertEqual([paths[last_acknowledged]], dispatches)
        self.assertFalse(coordinator.can_confirm_receipt(snapshot))

        coordinator.skip_head(snapshot)
        worker.apply_recovery_decision()
        worker._consume_head(self.folder, self.target.issuer)
        self.assertEqual(paths[last_acknowledged:last_acknowledged + 2], dispatches)
        items = journal.items()
        self.assertEqual('skipped_by_user', items[last_acknowledged].disposition)
        self.assertEqual('acknowledged', items[head_sequence].state)
        remaining = journal.head()
        assert remaining is not None
        self.assertEqual(head_sequence + 2, remaining.sequence)
        self.assertEqual(snapshot.session_id, journal.data['session_id'])
        self.assertTrue(all(path.is_file() for path in paths))

    def test_earlier_unknown_blocks_then_reviews_and_sends_same_head_once(self) -> None:
        """Review A without resolving it, then first-dispatch B in FIFO order.

        Returns:
            None: A remains retained and reviewed while B receives one success.
        """
        prior = self.add_source('prior-a.png', b'prior unknown original')
        prior_hash = self.main.sha256_file(prior)
        current = self.add_source('current-b.png', b'never dispatched original')
        later = self.add_source('later-c.png', b'next fifo original')
        worker = self.make_worker('same-session')
        worker._queue.reconcile([
            observe_watch_source(current, 100.0),
            observe_watch_source(later, 101.0),
        ])
        original_head = worker._queue.head()
        assert original_head is not None
        dispatches: list[str] = []
        dispatch_witnesses: list[tuple[str, int, str, str]] = []

        def transfer(
            url: str, path: Path, metadata: dict[str, str],
            file_hash: str, size: int,
        ) -> dict[str, JsonValue]:
            """Record B's synthetic network dispatch and return one success.

            Args:
                url (str): Synthetic upload endpoint.
                path (Path): Exact source admitted by the consumer.
                metadata (dict[str, str]): Optional simulator metadata fields.
                file_hash (str): SHA-256 supplied to the uploader.
                size (int): Expected original byte size.

            Returns:
                dict[str, JsonValue]: Positive upload acknowledgement envelope.
            """
            worker._mark_watch_dispatch()
            dispatches.append(path.name)
            current_head = worker._queue.head()
            assert current_head is not None
            dispatch_witnesses.append((
                current_head.item_id, current_head.sequence, str(path), file_hash,
            ))
            return {
                'ok': True, 'success': True, 'gallery_id': 11,
                'uploaded': 1, 'scanned': 1, 'image_ids': [32],
                'filenames': [path.name], 'upload_evidence': 'fresh_insert_v1',
            }

        worker.upload_watched_file = transfer
        worker.remote_inventory.refresh.side_effect = [False, True]
        worker.remote_inventory.last_error = None
        worker._consume_head(self.folder, 'https://gallery.example.test')
        retried = worker._queue.head()
        assert retried is not None
        self.assertEqual(original_head.item_id, retried.item_id)
        self.assertEqual(original_head.sequence, retried.sequence)
        self.assertEqual('retry_wait', retried.state)
        self.assertEqual('inventory', retried.phase)
        self.assertEqual(1, retried.attempts)
        self.assertEqual([], dispatches)

        # An older request becomes uncertain while B is safely waiting after
        # a pre-dispatch inventory failure. B has no durable dispatch witness.
        self.state.mark_uncertain(prior, prior_hash)
        worker._queue.update(retried, next_retry_at=0.0)
        retry_deadline = worker._retry_monotonic_deadlines[retried.item_id]
        with mock.patch.object(watcher_worker.time, 'monotonic', return_value=retry_deadline):
            worker._consume_head(self.folder, 'https://gallery.example.test')
        blocked = worker._queue.head()
        assert blocked is not None
        self.assertEqual(original_head.item_id, blocked.item_id)
        self.assertEqual(original_head.sequence, blocked.sequence)
        self.assertEqual('blocked', blocked.state)
        self.assertEqual('prior_upload_review', blocked.phase)
        self.assertEqual(1, blocked.attempts)
        self.assertEqual('same-session', worker._queue.data['session_id'])

        snapshot = worker.recovery_coordinator.snapshot()
        assert snapshot is not None
        self.assertTrue(snapshot.review_blocked_by_earlier_upload)
        self.assertEqual(str(prior), snapshot.prior_blocker_path)
        self.assertEqual(prior_hash, snapshot.prior_blocker_sha256)
        worker.recovery_coordinator.review_earlier_blocker(snapshot)
        self.assertTrue(self.state.data['failures'][str(prior)]['reviewed'])
        self.assertTrue(prior.exists())
        self.assertEqual(original_head.item_id, worker._queue.head().item_id)

        worker._consume_head(self.folder, 'https://gallery.example.test')
        self.assertEqual(['current-b.png'], dispatches)
        self.assertEqual([(original_head.item_id, original_head.sequence,
                           str(current), blocked.sha256)], dispatch_witnesses)
        self.assertEqual('acknowledged', worker._queue.items()[0].state)
        self.assertEqual('later-c.png', Path(worker._queue.head().source.path).name)
        self.assertTrue(current.exists())
        self.assertEqual('same-session', worker._queue.data['session_id'])

    def test_prior_unknown_marker_is_reviewed_by_fresh_owner_after_restart(self) -> None:
        """Inspect and review the exact prior-upload marker after owner restart.

        Returns:
            None: Restart remains read-only until one exact explicit review;
                the later source and earlier original remain untouched.
        """
        prior = self.add_source('restart-prior-a.png', b'prior uncertain original')
        prior_hash = self.main.sha256_file(prior)
        self.state.mark_uncertain(prior, prior_hash)
        current = self.add_source('restart-current-b.png', b'not yet dispatched')
        session_directory = self.root / 'restart-review-session'
        first = self.make_worker(session_directory.name)
        first._queue.reconcile([observe_watch_source(current, 200.0)])
        first.upload_watched_file = mock.Mock()
        first._consume_head(self.folder, 'https://gallery.example.test')
        before = first._queue.path.read_bytes()
        first_view = first.recovery_coordinator.snapshot()
        assert first_view is not None
        self.assertTrue(first_view.review_blocked_by_earlier_upload)
        self.assertEqual(str(prior), first_view.prior_blocker_path)
        self.assertEqual(prior_hash, first_view.prior_blocker_sha256)
        self.assertEqual(before, first._queue.path.read_bytes())
        first.upload_watched_file.assert_not_called()

        first._linked_lease.release()
        first._pipeline_lease.release()
        self.state = watcher_state.LinkedUploadState(self.target)
        restarted = self.main.WatcherThread(
            self.main.WatcherConfig(
                gallery_url='https://gallery.example.test', api_key='',
                watched_folder=str(self.folder), delete_uploaded_files=False,
                attach_sim_camera_metadata=False, stable_seconds=0.0,
            ), queue.Queue(), self.target,
        )
        self.addCleanup(restarted._linked_lease.release)
        restarted.configure_drain(session_directory, [], resume=True)
        restart_pipeline = UploadPipelineLease(self.profile)
        restart_pipeline.acquire()
        self.addCleanup(restart_pipeline.release)
        restarted._pipeline_lease = restart_pipeline
        restarted._initialize_recovery_coordinator(restart_pipeline)
        restarted.upload_watched_file = mock.Mock()

        restarted_view = restarted.recovery_coordinator.snapshot()
        assert restarted_view is not None
        self.assertEqual(first_view.session_id, restarted_view.session_id)
        self.assertTrue(restarted_view.review_blocked_by_earlier_upload)
        self.assertEqual(str(prior), restarted_view.prior_blocker_path)
        self.assertEqual(prior_hash, restarted_view.prior_blocker_sha256)
        self.assertEqual(before, restarted._queue.path.read_bytes())
        self.assertTrue(prior.exists())
        self.assertTrue(current.exists())
        restarted.upload_watched_file.assert_not_called()

        restarted.recovery_coordinator.review_earlier_blocker(restarted_view)
        saved = watcher_state.LinkedUploadState(self.target)
        self.assertTrue(saved.data['failures'][str(prior)]['reviewed'])
        self.assertTrue(prior.exists())
        self.assertTrue(current.exists())
        self.assertEqual('preparing', restarted._queue.head().state)
        restarted.upload_watched_file.assert_not_called()

    def test_repeated_retry_keeps_deadline_without_duplicate_activity(self) -> None:
        """Advance durable retries while reporting each changed fault once.

        Returns:
            None: The same exact head accumulates safe attempts and a later
                deadline, with a second warning only after the cause changes.
        """
        worker = self.make_worker('retry-activity')
        source = self.add_source('retry-activity.png', b'unchanged exact source')
        journal = worker._queue
        journal.clock = lambda: RETRY_AFTER_RESTART_EPOCH
        journal.reconcile([observe_watch_source(source, RETRY_AFTER_RESTART_EPOCH)])
        head = journal.head()
        assert head is not None
        offline = LinkingResponseError(
            'linking', 'app_linking_inventory', None, 'other', 'connect_failure',
            request_started=False,
        )
        refused = LinkingResponseError(
            'linking', 'app_linking_inventory', 503, 'json', 'http_status',
        )
        with mock.patch.object(worker, 'emit', wraps=worker.emit) as activity:
            worker._handle_watch_failure(head, offline, 'inventory')
            first = journal.head()
            assert first is not None
            worker._handle_watch_failure(head, offline, 'inventory')
            second = journal.head()
            assert second is not None
            self.assertGreater(second.next_retry_at, first.next_retry_at)
            activity.assert_called_once()
            worker._handle_watch_failure(head, refused, 'inventory')
            changed = journal.head()
            assert changed is not None
            self.assertEqual(2, activity.call_count)
        self.assertEqual(head.item_id, changed.item_id)
        self.assertEqual('retry_wait', changed.state)
        self.assertEqual(503, changed.http_status)
        self.assertGreater(changed.next_retry_at, second.next_retry_at)

    def test_retry_after_validation_survives_queue_restart(self) -> None:
        """Keep valid server delay and safely default an absurd hint across restart.

        Returns:
            None: The exact head and durable deadline survive an owner restart;
                malformed evidence cannot create an unbounded retry wait.
        """
        epoch = RETRY_AFTER_RESTART_EPOCH
        scenarios = (
            ('valid', VALID_RETRY_AFTER_HEADER, int(VALID_RETRY_AFTER_HEADER)),
            ('absurd', str(UPLOAD_RETRY_AFTER_MAX_SECONDS + 1), None),
        )
        for label, header, expected_delay in scenarios:
            with self.subTest(hint=label):
                self.folder = self.root / f'retry-{label}-photos'
                self.folder.mkdir()
                source = self.add_source(f'retry-{label}.png', b'retry fixture original')
                session_directory = self.root / f'retry-{label}-session'
                worker = self.make_worker(session_directory.name)
                worker._queue.clock = lambda: epoch
                worker._queue.reconcile([observe_watch_source(source, epoch)])
                original = worker._queue.head()
                assert original is not None
                accepted_delay = validated_retry_after([header], epoch)
                self.assertEqual(expected_delay, accepted_delay)
                failure = LinkingResponseError(
                    'linking', 'app_linking_upload', 429, 'json', 'http_status',
                    retry_after_seconds=accepted_delay, definitely_rejected=True,
                )
                worker._handle_watch_failure(original, failure, 'upload')
                waiting = worker._queue.head()
                assert waiting is not None
                delay = (expected_delay if expected_delay is not None
                         else WATCH_QUEUE_RETRY_SECONDS[0])
                self.assertEqual(epoch + delay, waiting.next_retry_at)
                self.assertEqual(original.item_id, waiting.item_id)
                self.assertEqual('retry_wait', waiting.state)

                worker._linked_lease.release()
                worker._pipeline_lease.release()
                restarted = self.main.WatcherThread(
                    self.main.WatcherConfig(
                        gallery_url='https://gallery.example.test', api_key='',
                        watched_folder=str(self.folder), delete_uploaded_files=False,
                        attach_sim_camera_metadata=False, stable_seconds=0.0,
                    ), queue.Queue(), self.target,
                )
                self.addCleanup(restarted._linked_lease.release)
                restarted.configure_drain(
                    session_directory, [], resume=True,
                )
                restart_pipeline = UploadPipelineLease(self.profile)
                restart_pipeline.acquire()
                self.addCleanup(restart_pipeline.release)
                restarted._pipeline_lease = restart_pipeline
                restarted._initialize_recovery_coordinator(restart_pipeline)
                restored = restarted._queue.head()
                assert restored is not None
                self.assertEqual(original.item_id, restored.item_id)
                self.assertEqual('retry_wait', restored.state)
                self.assertEqual(epoch + delay, restored.next_retry_at)
                self.assertTrue(source.exists())
                restarted._linked_lease.release()
                restart_pipeline.release()

    def test_multiple_unknown_markers_review_distinctly_and_keep_source_blocked(self) -> None:
        """Review each persisted unknown row without authorizing its bytes.

        Returns:
            None: Distinct stable witnesses are reviewed one at a time, while
                both unknown rows and their same-path source exclusion remain.
        """
        first_source = self.add_source('prior-a.png', b'unknown first original')
        second_source = self.add_source('prior-b.png', b'unknown second original')
        first_hash = self.main.sha256_file(first_source)
        second_hash = self.main.sha256_file(second_source)
        self.state.mark_uncertain(first_source, first_hash)
        # Seed a second schema-valid row as an interrupted historical journal
        # can contain several unknown writes even though new writes serialize.
        self.state.data['failures'][str(second_source)] = {
            'sha256': second_hash, 'uncertain': True,
            'last_error': 'Upload result unknown during prior session.',
            'last_failed_at': 101.0,
        }
        self.state.save()
        worker = self.make_worker('multiple-unknown-session')
        worker._queue.reconcile([observe_watch_source(first_source, 100.0)])
        worker.upload_watched_file = mock.Mock()

        worker._consume_head(self.folder, 'https://gallery.example.test')
        first_head = worker._queue.head()
        assert first_head is not None
        self.assertEqual('blocked', first_head.state)
        self.assertEqual('prior_upload_review', first_head.phase)
        first_view = worker.recovery_coordinator.snapshot()
        assert first_view is not None
        self.assertEqual(str(first_source), first_view.prior_blocker_path)
        self.assertEqual(first_hash, first_view.prior_blocker_sha256)
        first_marker = first_view.prior_blocker_marker

        worker.recovery_coordinator.review_earlier_blocker(first_view)
        self.assertTrue(self.state.data['failures'][str(first_source)]['reviewed'])
        self.assertTrue(self.state.data['failures'][str(second_source)]['uncertain'])
        self.assertTrue(first_source.exists())
        self.assertTrue(second_source.exists())

        worker._consume_head(self.folder, 'https://gallery.example.test')
        second_view = worker.recovery_coordinator.snapshot()
        assert second_view is not None
        self.assertEqual('blocked', second_view.state)
        self.assertTrue(second_view.review_blocked_by_earlier_upload)
        self.assertEqual(str(second_source), second_view.prior_blocker_path)
        self.assertEqual(second_hash, second_view.prior_blocker_sha256)
        self.assertNotEqual(first_marker, second_view.prior_blocker_marker)

        worker.recovery_coordinator.review_earlier_blocker(second_view)
        worker._consume_head(self.folder, 'https://gallery.example.test')
        current = worker._queue.head()
        assert current is not None
        self.assertEqual('uncertain', current.state)
        self.assertEqual('recovery', current.phase)
        self.assertTrue(self.state.has_uncertain_source(first_source, first_hash))
        self.assertTrue(self.state.data['failures'][str(first_source)]['uncertain'])
        self.assertTrue(self.state.data['failures'][str(second_source)]['uncertain'])
        worker.upload_watched_file.assert_not_called()
        self.assertTrue(first_source.exists())
        self.assertTrue(second_source.exists())

    def test_exact_receipt_mismatch_and_live_transport_refuse_confirmation(self) -> None:
        """Require matching queue ID/hash and idle owned transport for receipt ACK.

        Returns:
            None: Mismatched evidence and a live transport preserve the uncertain head.
        """
        source = self.add_source('uncertain.png', b'uncertain original')
        digest = self.main.sha256_file(source)
        self.state.mark_uncertain(source, digest)
        worker = self.make_worker('receipt-session')
        worker._queue.reconcile([observe_watch_source(source, 100.0)])
        head = worker._queue.head()
        assert head is not None
        head = worker._queue.update(
            head, state='uncertain', phase='upload', sha256=digest,
            reason='Upload response outcome unknown.',
        )
        worker.state.mark_uploaded(source, digest, source.stat().st_size, {
            'ok': True, 'success': True, 'gallery_id': 11,
            'uploaded': 1, 'scanned': 1, 'image_ids': [33],
            'filenames': [source.name], 'upload_evidence': 'fresh_insert_v1',
            'queue_item_id': head.item_id,
        })
        snapshot = worker.recovery_coordinator.snapshot()
        assert snapshot is not None
        path = worker.state.data['uploaded_paths'][str(source)]
        path['response']['queue_item_id'] = 'wrong-id'
        worker.state.save()
        self.assertFalse(worker.recovery_coordinator.can_confirm_receipt(snapshot))
        with self.assertRaises(ValueError):
            worker.recovery_coordinator.confirm_receipt(snapshot)

        path['response']['queue_item_id'] = head.item_id
        path['sha256'] = 'c' * 64
        worker.state.save()
        self.assertFalse(worker.recovery_coordinator.can_confirm_receipt(snapshot))

        path['sha256'] = digest
        worker.state.save()
        worker._pending_transport = threading.Event()
        self.assertFalse(worker._pending_transport.is_set())
        self.assertFalse(worker.recovery_coordinator.can_confirm_receipt(snapshot))
        with self.assertRaises(ValueError):
            worker.recovery_coordinator.confirm_receipt(snapshot)
        worker._pending_transport.set()
        self.assertTrue(worker.recovery_coordinator.can_confirm_receipt(snapshot))
        worker.recovery_coordinator.confirm_receipt(snapshot)
        self.assertEqual('acknowledged', worker._queue.items()[0].state)
        self.assertEqual('confirmed_by_receipt', worker._queue.items()[0].disposition)
        self.assertTrue(source.exists())
        worker._pipeline_lease._native.verify()
        worker._linked_lease._native.verify()

    def test_explicit_photo_approval_reuploads_once_and_keeps_unknown_history(self) -> None:
        """Retry the exact approved head through normal inventory and upload flow.

        Returns:
            None: The user approval is consumed once and old unknown evidence remains.
        """
        source = self.add_source('approved-uncertain.png', b'original uncertain bytes')
        digest = self.main.sha256_file(source)
        self.state.mark_uncertain(source, digest)
        original_failure = dict(self.state.data['failures'][str(source)])
        worker = self.make_worker('approved-session')
        worker._queue.reconcile([observe_watch_source(source, 100.0)])
        head = worker._queue.head()
        assert head is not None
        head = worker._queue.update(
            head, state='uncertain', phase='upload', sha256=digest,
            reason='Upload response outcome unknown.',
        )
        snapshot = worker.recovery_coordinator.snapshot()
        assert snapshot is not None
        self.assertTrue(worker.recovery_coordinator.can_approve_photo_upload(snapshot))
        worker.recovery_coordinator.approve_photo_upload(snapshot)
        archived = self.state.data['reviewed_upload_attempts']
        self.assertEqual(1, len(archived))
        self.assertEqual(original_failure, archived[0]['failure'])
        self.assertTrue(self.state.data['failures'][str(source)]['reviewed'])

        dispatches: list[str] = []

        def transfer(
            url: str, path: Path, metadata: dict[str, str],
            file_hash: str, size: int,
        ) -> dict[str, JsonValue]:
            """Record one normally checked retry and its fresh insert response.

            Args:
                url (str): Synthetic upload endpoint.
                path (Path): Exact source admitted by the queue.
                metadata (dict[str, str]): Optional camera metadata fields.
                file_hash (str): Hash checked by ordinary queue preparation.
                size (int): Source size checked by ordinary queue preparation.

            Returns:
                dict[str, JsonValue]: Synthetic successful insertion response.
            """
            worker._mark_watch_dispatch()
            dispatches.append(path.name)
            return {
                'ok': True, 'success': True, 'gallery_id': 11,
                'uploaded': 1, 'scanned': 1, 'image_ids': [34],
                'filenames': [path.name], 'upload_evidence': 'fresh_insert_v1',
            }

        worker.upload_watched_file = transfer
        worker._consume_head(self.folder, 'https://gallery.example.test')
        self.assertEqual(['approved-uncertain.png'], dispatches)
        self.assertIsNone(worker._queue.head())
        self.assertEqual('acknowledged', worker._queue.items()[0].state)
        self.assertIsNone(self.state.data['failures'].get(str(source)))
        self.assertEqual(original_failure, self.state.data['reviewed_upload_attempts'][0]['failure'])
        self.assertEqual('dispatched', worker._queue.data['approval_history'][0]['outcome'])
        self.assertTrue(source.exists())

    def test_explicit_approval_keeps_normal_remote_duplicate_skip(self) -> None:
        """Honor an ordinary remote duplicate found after explicit approval.

        Returns:
            None: No POST occurs and the matching queue item is normally acknowledged.
        """
        source = self.add_source('approved-duplicate.png', b'original duplicate bytes')
        digest = self.main.sha256_file(source)
        self.state.mark_uncertain(source, digest)
        worker = self.make_worker('approved-duplicate-session')
        worker._queue.reconcile([observe_watch_source(source, 100.0)])
        head = worker._queue.head()
        assert head is not None
        worker._queue.update(head, state='uncertain', phase='upload', sha256=digest)
        snapshot = worker.recovery_coordinator.snapshot()
        assert snapshot is not None
        worker.recovery_coordinator.approve_photo_upload(snapshot)
        worker.remote_inventory.has_hash.return_value = True
        dispatches: list[str] = []
        worker.upload_watched_file = mock.Mock(side_effect=AssertionError(
            'An ordinary remote duplicate must not be force-uploaded.',
        ))

        worker._consume_head(self.folder, 'https://gallery.example.test')

        self.assertEqual([], dispatches)
        self.assertIsNone(worker._queue.head())
        self.assertEqual('acknowledged', worker._queue.items()[0].state)
        self.assertEqual('duplicate', worker._queue.items()[0].disposition)
        self.assertIsNone(worker._queue.data['approved_upload'])
        self.assertEqual('resolved', worker._queue.data['approval_history'][0]['outcome'])
        self.assertTrue(source.exists())

    def test_approved_same_signature_replacement_keeps_original_hash_and_capability(self) -> None:
        """Reject changed bytes even when an in-place writer restores metadata.

        Returns:
            None: The queue retains the displayed SHA and refuses HTTP dispatch.
        """
        source = self.add_source('approved-same-signature.png', b'original bytes')
        digest = self.main.sha256_file(source)
        self.state.mark_uncertain(source, digest)
        worker = self.make_worker('approved-source-change-session')
        worker._queue.reconcile([observe_watch_source(source, 100.0)])
        head = worker._queue.head()
        assert head is not None
        worker._queue.update(head, state='uncertain', phase='upload', sha256=digest)
        snapshot = worker.recovery_coordinator.snapshot()
        assert snapshot is not None
        worker.recovery_coordinator.approve_photo_upload(snapshot)
        approved_source = worker._queue.head().source
        before = source.stat()
        source.write_bytes(b'replaced bytes')
        os.utime(source, ns=(before.st_atime_ns, before.st_mtime_ns))
        self.assertEqual(approved_source.signature,
                         observe_watch_source(source, 200.0).signature)
        worker.upload_watched_file = mock.Mock(side_effect=AssertionError(
            'Changed bytes must not be dispatched under the original approval.',
        ))

        worker._consume_head(self.folder, 'https://gallery.example.test')

        current = worker._queue.head()
        assert current is not None
        self.assertEqual('blocked', current.state)
        self.assertEqual(digest, current.sha256)
        self.assertIsNotNone(worker._queue.data['approved_upload'])

    def test_interrupted_photo_approval_repairs_linked_history_idempotently(self) -> None:
        """Repair a lost queue commit after the exact linked marker was archived.

        Returns:
            None: One approval is completed automatically with one archived
                failure, after physical ownership and a transient write refusal.
        """
        source = self.add_source('approved-repair.png', b'uncertain source bytes')
        digest = self.main.sha256_file(source)
        self.state.mark_uncertain(source, digest)
        worker = self.make_worker('approved-repair-session')
        worker._queue.reconcile([observe_watch_source(source, 100.0)])
        head = worker._queue.head()
        assert head is not None
        worker._queue.update(head, state='uncertain', phase='upload', sha256=digest)
        snapshot = worker.recovery_coordinator.snapshot()
        assert snapshot is not None

        with mock.patch.object(worker._queue, 'approve_photo_upload', side_effect=OSError(
                'simulated queue write failure after linked approval')):
            with self.assertRaises(OSError):
                worker.recovery_coordinator.approve_photo_upload(snapshot)
        self.assertIn('recovery_intent', worker._queue.data)
        self.assertEqual(1, len(self.state.data['reviewed_upload_attempts']))

        transport = threading.Event()
        worker._pending_transport = transport
        approved = worker._queue.approve_photo_upload
        with (
            mock.patch.object(watcher_worker.time, 'monotonic', return_value=0.0) as clock,
            mock.patch.object(
                worker._queue, 'approve_photo_upload',
                side_effect=PermissionError('Temporary queue replacement refusal'),
            ) as write,
        ):
            self.assertTrue(worker._retry_saved_recovery_decision())
            write.assert_not_called()
            transport.set()
            self.assertTrue(worker._retry_saved_recovery_decision())
            write.assert_called_once()
            with mock.patch.object(worker, 'is_alive', return_value=True):
                self.assertTrue(worker.saved_decision_retry_pending())
            self.assertTrue(worker._retry_saved_recovery_decision())
            write.assert_called_once()
            write.side_effect = OSError(errno.ENOSPC, 'The fixture storage is full.')
            clock.return_value = worker._saved_decision_retry_at
            self.assertTrue(worker._retry_saved_recovery_decision())
            self.assertEqual(2, write.call_count)
            self.assertTrue(worker._retry_saved_recovery_decision())
            self.assertEqual(2, write.call_count)
            write.side_effect = approved
            clock.return_value = worker._saved_decision_retry_at
            self.assertFalse(worker._retry_saved_recovery_decision())
            self.assertEqual(3, write.call_count)

        self.assertNotIn('recovery_intent', worker._queue.data)
        self.assertEqual(1, len(self.state.data['reviewed_upload_attempts']))
        self.assertEqual('preparing', worker._queue.head().state)
        self.assertTrue(worker._queue.approved_upload_matches(
            worker._queue.head(), 'linked',
        ))

    def test_interrupted_approval_retains_intent_when_source_changed(self) -> None:
        """Keep an unreconstructable approval after its source generation changes.

        Returns:
            None: Repair rejects changed bytes and retains the durable intent,
                source, and linked review history without authorizing upload.
        """
        worker, source = self.prepare_interrupted_approval(
            'stale-source-approval',
        )
        source.write_bytes(b'replaced after the lost queue reply')
        with self.assertRaisesRegex(ValueError, 'no longer matches its source'):
            worker.recovery_coordinator.repair_interrupted_decision()
        self.assertIn('recovery_intent', worker._queue.data)
        self.assertIsNone(worker._queue.data['approved_upload'])
        self.assertTrue(source.exists())
        self.assertEqual(1, len(self.state.data['reviewed_upload_attempts']))

    def test_interrupted_approval_retains_intent_when_target_changes(self) -> None:
        """Keep approval repair blocked after current target identity changes.

        Returns:
            None: Target mismatch leaves the recovery intent and original file
                intact and publishes no queue approval.
        """
        worker, source = self.prepare_interrupted_approval(
            'stale-target-approval',
        )
        worker.recovery_coordinator.target_binding = lambda: 'c' * 64
        with self.assertRaisesRegex(ValueError, 'context is not exclusively'):
            worker.recovery_coordinator.repair_interrupted_decision()
        self.assertIn('recovery_intent', worker._queue.data)
        self.assertIsNone(worker._queue.data['approved_upload'])
        self.assertTrue(source.exists())
        self.assertEqual(1, len(self.state.data['reviewed_upload_attempts']))


    def test_unwritten_linked_approval_repairs_only_after_fresh_state_load(self) -> None:
        """Do not publish queue approval from an unpersisted in-memory archive.

        Returns:
            None: Same-instance repair remains blocked; a fresh owner commits once.
        """
        source = self.add_source('approved-unwritten.png', b'uncertain source bytes')
        digest = self.main.sha256_file(source)
        self.state.mark_uncertain(source, digest)
        worker = self.make_worker('approved-unwritten-session')
        worker._queue.reconcile([observe_watch_source(source, 100.0)])
        head = worker._queue.head()
        assert head is not None
        worker._queue.update(head, state='uncertain', phase='upload', sha256=digest)
        snapshot = worker.recovery_coordinator.snapshot()
        assert snapshot is not None

        with mock.patch.object(self.state, 'save', side_effect=OSError(
                'simulated failure before linked history write')):
            with self.assertRaises(OSError):
                worker.recovery_coordinator.approve_photo_upload(snapshot)
        self.assertIn('recovery_intent', worker._queue.data)
        self.assertIsNone(worker._queue.data['approved_upload'])
        self.assertEqual(1, len(self.state.data['reviewed_upload_attempts']))

        with self.assertRaises(ValueError):
            worker.recovery_coordinator.repair_interrupted_decision()
        self.assertIn('recovery_intent', worker._queue.data)
        self.assertIsNone(worker._queue.data['approved_upload'])

        fresh_state = watcher_state.LinkedUploadState(self.target)
        worker.state = fresh_state
        worker.recovery_coordinator.repair_interrupted_decision()

        self.assertNotIn('recovery_intent', worker._queue.data)
        self.assertEqual(1, len(fresh_state.data['reviewed_upload_attempts']))
        self.assertEqual('preparing', worker._queue.head().state)
        confirmed_state = watcher_state.LinkedUploadState(self.target)
        self.assertEqual(1, len(confirmed_state.data['reviewed_upload_attempts']))

    def test_ambiguous_approved_retry_requires_a_new_human_decision(self) -> None:
        """Never auto-repeat a second ambiguous attempt after consuming approval.

        Returns:
            None: One explicit decision permits at most one possibly-sent request.
        """
        source = self.add_source('approved-ambiguous.png', b'ambiguous retry bytes')
        digest = self.main.sha256_file(source)
        self.state.mark_uncertain(source, digest)
        worker = self.make_worker('approved-ambiguous-session')
        worker._queue.reconcile([observe_watch_source(source, 100.0)])
        head = worker._queue.head()
        assert head is not None
        worker._queue.update(head, state='uncertain', phase='upload', sha256=digest)
        snapshot = worker.recovery_coordinator.snapshot()
        assert snapshot is not None
        worker.recovery_coordinator.approve_photo_upload(snapshot)
        dispatches: list[str] = []

        def ambiguous_transfer(
            url: str, path: Path, metadata: dict[str, str],
            file_hash: str, size: int,
        ) -> dict[str, JsonValue]:
            """Persist write-ahead then report a possibly-sent failure.

            Args:
                url (str): Synthetic upload endpoint.
                path (Path): Exact explicitly approved source.
                metadata (dict[str, str]): Optional camera metadata fields.
                file_hash (str): Current source SHA-256.
                size (int): Current source size.

            Returns:
                dict[str, JsonValue]: Never returns because this attempt is ambiguous.

            Raises:
                RuntimeError: Represents a response that cannot prove non-delivery.
            """
            worker._mark_watch_dispatch()
            dispatches.append(path.name)
            raise RuntimeError('synthetic unknown response after dispatch')

        worker.upload_watched_file = ambiguous_transfer
        worker._consume_head(self.folder, 'https://gallery.example.test')
        self.assertEqual(['approved-ambiguous.png'], dispatches)
        self.assertEqual('uncertain', worker._queue.head().state)
        self.assertFalse(worker._queue.approved_upload_matches(worker._queue.head()))

        worker._consume_head(self.folder, 'https://gallery.example.test')

        self.assertEqual(['approved-ambiguous.png'], dispatches)
        second_snapshot = worker.recovery_coordinator.snapshot()
        assert second_snapshot is not None
        self.assertTrue(worker.recovery_coordinator.can_approve_photo_upload(second_snapshot))
        worker.recovery_coordinator.approve_photo_upload(second_snapshot)
        self.assertEqual(2, len(self.state.data['reviewed_upload_attempts']))

    def test_prior_review_commit_then_lost_queue_reply_repairs_same_marker(self) -> None:
        """Repair A review after linked commit while B queue readback was lost.

        Returns:
            None: Restart repeats the exact A review and preserves unrelated history.
        """
        prior = self.add_source('prior-a.png', b'prior unknown original')
        prior_hash = self.main.sha256_file(prior)
        self.state.mark_uncertain(prior, prior_hash)
        unrelated_path = str(self.folder / 'unrelated-reviewed.png')
        unrelated_hash = 'd' * 64
        self.state.data['failures'][unrelated_path] = {
            'sha256': unrelated_hash, 'uncertain': True,
            'reviewed': True, 'last_error': 'Retained unrelated marker.',
        }
        self.state.save()
        current = self.add_source('current-b.png', b'never dispatched original')
        worker = self.make_worker('repair-session')
        worker._queue.reconcile([observe_watch_source(current, 100.0)])
        worker._consume_head(self.folder, 'https://gallery.example.test')
        snapshot = worker.recovery_coordinator.snapshot()
        assert snapshot is not None

        original_publish = worker._queue._publish

        def lose_blocked_head_publication(row: dict[str, JsonValue]) -> None:
            """Fail B's queue write after the linked A review has committed.

            Args:
                row (dict[str, JsonValue]): Candidate complete queue revision.

            Returns:
                None: Publishes unrelated revisions and raises for B preparation.

            Raises:
                OSError: Simulates a failed queue publication after linked commit.
            """
            records = row.get('items', [])
            head_record = records[0] if records else {}
            if (row.get('recovery_intent') is not None
                    and isinstance(head_record, dict)
                    and head_record.get('state') == 'preparing'):
                raise OSError('simulated queue write failure after linked commit')
            original_publish(row)

        with mock.patch.object(
                worker._queue, '_publish', side_effect=lose_blocked_head_publication):
            with self.assertRaises(OSError):
                worker.recovery_coordinator.review_earlier_blocker(snapshot)
        self.assertTrue(self.state.data['failures'][str(prior)]['reviewed'])
        self.assertEqual('blocked', worker._queue.head().state)
        self.assertIn('recovery_intent', worker._queue.data)

        worker._linked_lease.release()
        worker._pipeline_lease.release()
        restarted = self.main.WatcherThread(
            self.main.WatcherConfig(
                gallery_url='https://gallery.example.test', api_key='',
                watched_folder=str(self.folder), delete_uploaded_files=False,
                attach_sim_camera_metadata=False, stable_seconds=0.0,
            ), queue.Queue(), self.target,
        )
        self.addCleanup(restarted._linked_lease.release)
        restarted.configure_drain(
            self.root / 'repair-session', [], resume=True,
        )
        restart_pipeline = UploadPipelineLease(self.profile)
        restart_pipeline.acquire()
        self.addCleanup(restart_pipeline.release)
        restarted._pipeline_lease = restart_pipeline
        restarted._initialize_recovery_coordinator(restart_pipeline)
        restarted.recovery_coordinator.repair_interrupted_decision()
        self.assertNotIn('recovery_intent', restarted._queue.data)
        self.assertEqual('preparing', restarted._queue.head().state)
        self.assertTrue(restarted.state.data['failures'][str(prior)]['reviewed'])
        self.assertEqual(
            {'sha256': unrelated_hash, 'uncertain': True, 'reviewed': True,
             'last_error': 'Retained unrelated marker.'},
            restarted.state.data['failures'][unrelated_path],
        )
        self.assertTrue(prior.exists())
        self.assertTrue(current.exists())
