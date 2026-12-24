# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_watcher_continuation.py
# Module Type: Framework-neutral Watcher lifecycle regressions
# Purpose: Verify shared capture cleanup, force-finish and UTC ownership policy.
# Responsibilities: Exercise durable Watcher state and contextual Start guards.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise shared Watcher lifecycle policy without a GUI runtime."""

from dataclasses import replace
from itertools import chain, repeat
import json
import queue
from pathlib import Path
import tempfile
import threading
import time
import unittest
from threading import Event, Lock, RLock, Thread
from typing import Any, Callable
from types import SimpleNamespace
from unittest import mock

from uploader import http_transport, linked_upload
from uploader.flight_data import FlightAnalysis
from uploader.flight_jobs import (
    SessionPlan, WatcherContinuation, WorkspaceLease, connection_binding,
    read_document,
)
from uploader.flight_recorder import FlightRecorder
import uploader.flight_workflow as flight_workflow_module
from uploader.flight_workflow import FinalizationWorker
from uploader.linked_upload import LinkedUploadTarget, linked_target_binding
from uploader.mode_coordinator import GuiModeOwner, ModeView
from uploader.linking import UPLOAD_SCOPE
from uploader.models import JsonValue
from uploader.watcher import configuration as watcher_configuration
from uploader.watcher import desktop as watcher_desktop
from uploader.watcher import queue as watch_queue
from uploader.watcher import runtime as watcher_runtime
from uploader.watcher import state as watcher_state
from uploader.watcher.workers import common as watch_common
from uploader.watcher.capture_session import (
    CaptureStatus,
    ContextualWatcherTarget,
)
from uploader.watcher.profile import WatcherProfile, arm_active_capture_scope
from uploader.watcher.workers import watcher as watcher_workers
from uploader import state_store
from uploader.simconnect_time import UtcSyncManager

# Purpose: Bound local synchronization barriers in capture lifecycle tests.
# Type: float. Units: seconds. Scope: one synthetic lifecycle operation.
# Consumers: DesktopCaptureRevocationTests. Rationale: Five seconds exposes a
# stuck local worker without waiting on production network or simulator calls.
TEST_EVENT_WAIT_SECONDS = 5.0
# Purpose: Bound joins for one synthetic capture operation.
# Type: float. Units: seconds. Scope: one isolated lifecycle regression.
# Consumers: DesktopCaptureRevocationTests. Rationale: Five seconds is ample
# for local fixture work and makes a leaked worker fail promptly.
TEST_WORKER_JOIN_SECONDS = 5.0


def wait_for_event_kind(events: queue.Queue[Any], kind: str) -> dict[str, Any]:
    """Return one exact worker event before the local fixture deadline.

    Args:
        events (queue.Queue[Any]): Thread-safe event queue owned by the fixture.
        kind (str): Requested event kind.
    Returns:
        dict[str, Any]: Matching event with a `kind` field.
    Raises:
        AssertionError: No matching event arrived within the bounded wait.
    """
    deadline = time.monotonic() + TEST_EVENT_WAIT_SECONDS
    while time.monotonic() < deadline:
        try:
            event = events.get(timeout=max(0.01, deadline - time.monotonic()))
        except queue.Empty:
            break
        if isinstance(event, dict) and event.get('kind') == kind:
            return event
    raise AssertionError(f'Worker did not emit {kind!r} within the fixture bound.')

class WatcherContinuationTests(unittest.TestCase):
    """Verify the shared Watcher one-use admission gate and retained queue."""

    def setUp(self) -> None:
        """Create one private lease, original boundary and accepted photo.

        Returns:
            None: Every file path and worker belongs to this isolated fixture.
        """
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        root = Path(temporary.name)
        (root / 'config').mkdir()
        config_patch = mock.patch.object(watcher_state, 'CONFIG_DIR', root / 'config')
        config_patch.start()
        self.addCleanup(config_patch.stop)
        self.flight_root = root / 'flights'
        self.flight_root.mkdir()
        self.session_id = 'c' * 32
        self.session_directory = self.flight_root / self.session_id
        self.session_directory.mkdir()
        self.lease = WorkspaceLease(self.flight_root)
        self.addCleanup(self.lease.release)
        self.watch_folder = root / 'screenshots'
        self.watch_folder.mkdir()
        self.historical_photo = self.watch_folder / 'existing.png'
        self.pending_photo = self.watch_folder / 'accepted.png'
        self.historical_photo.write_bytes(b'pre-update historical screenshot')
        self.pending_photo.write_bytes(b'accepted before the update')
        self.binding = 'a' * 64
        SessionPlan(self.session_directory, self.binding, (), False).save()
        state_store.atomic_write_json(self.session_directory / 'watch-drain.json', {
            'schema_version': 1,
            'folder': str(self.watch_folder),
            'recursive': False,
            'initial': [str(self.historical_photo)],
            'pending': [str(self.pending_photo)],
            'initial_captured': True,
            'frozen': False,
            'cutoff': 0,
            'checkpoint': time.time(),
            'error': '',
        })
        self.record = WatcherContinuation(
            self.session_id, self.binding,
            WatcherContinuation.profile_digest(self.flight_root),
            '1.0.0', watcher_runtime.APP_VERSION, 'd' * 32,
            'legacy', False, time.time(), 'claimed',
        )
        self.record.save(self.lease)

    def make_watcher(
        self,
    ) -> tuple[watcher_workers.WatcherThread, queue.Queue[Any], list[Path]]:
        """Create a real continuation worker with only transport seams mocked.

        Returns:
            tuple[WatcherThread, queue.Queue[Any], list[Path]]: Unstarted worker,
                its structured event queue and paths successfully dispatched.
        """
        config = watcher_state.WatcherConfig(
            gallery_url='https://gallery.example.test',
            api_key='fixture-api-key',
            watched_folder=str(self.watch_folder),
            watch_recursive=False,
            delete_uploaded_files=False,
            scan_interval_seconds=0.0,
            stable_seconds=0.0,
        )
        events: queue.Queue[Any] = queue.Queue()
        with (
            mock.patch.object(watch_common, 'FileStabilityTracker') as stability_factory,
            mock.patch.object(http_transport, 'RemoteInventorySession') as inventory_factory,
            mock.patch.object(watcher_workers, 'SimConnectCameraClient') as simconnect_factory,
        ):
            simconnect_factory.return_value.diagnostics_snapshot.return_value = {}
            worker = watcher_workers.WatcherThread(config, events)
        worker.stability = stability_factory.return_value
        worker.stability.stable.return_value = True
        worker.remote_inventory = inventory_factory.return_value
        worker.remote_inventory.refresh.return_value = True
        worker.remote_inventory.has_hash.return_value = False
        worker.sim_camera_metadata_fields = mock.Mock(return_value={})
        dispatched: list[Path] = []

        def upload(
            _upload_url: str, path: Path, _metadata_fields: dict[str, str],
            _file_hash: str, _expected_size: int,
        ) -> dict[str, int]:
            """Record one accepted fixture upload and stop at its exact bound.

            Args:
                _upload_url (str): Test Gallery endpoint.
                path (Path): Immutable screenshot selected for dispatch.
                _metadata_fields (dict[str, str]): Captured image metadata.
                _file_hash (str): Source digest captured before request admission.
                _expected_size (int): Source byte count captured before admission.
            Returns:
                dict[str, int]: Minimal acknowledged upload response.
            """
            dispatched.append(path)
            if len(dispatched) == 2:
                worker.stop_event.set()
            return {'uploaded': 1, 'scanned': 1}

        worker.upload_watched_file = mock.Mock(side_effect=upload)
        worker.configure_drain(
            self.session_directory, (), resume=True, continuation=True,
        )
        return worker, events, dispatched

    def test_contextual_start_keeps_same_target_owner_and_inflight_intent(self) -> None:
        """Refuse same-gallery Starts before stopping or superseding an owner.

        Returns:
            None: Physical worker and concurrent same-target intent remain intact.
        """
        issuer = 'https://linked-fixture.example.test/Galerie'
        account_id = 29
        gallery_id = 83
        target_session = mock.Mock()
        target = LinkedUploadTarget(
            target_session, issuer, account_id, gallery_id,
            'Fixture linked gallery',
        )
        selected_target = (issuer, account_id, gallery_id)
        store = watcher_state.ConfigStore(self.flight_root / 'config.json')
        capture = watcher_desktop.DesktopCapture(
            store, store.load, mock.MagicMock(spec=GuiModeOwner), lambda: target,
        )
        worker = SimpleNamespace(
            linked_target=target, is_alive=mock.Mock(return_value=True),
        )
        capture.worker = worker
        prepare_target = mock.Mock()
        with mock.patch.object(capture, '_stop_previous_capture_for_start') as stop:
            with self.assertRaises(RuntimeError):
                capture.start_contextual(
                    prepare_target,
                    threading.Event(),
                    ContextualWatcherTarget(selected_target, selected_target),
                )
            stop.assert_not_called()
        prepare_target.assert_not_called()
        self.assertIs(worker, capture.worker)
        self.assertIsNone(capture.contextual_target)

        new_target = (
            'https://other-linked-fixture.example.test/Galerie', 31, 97,
        )
        with mock.patch.object(capture, '_stop_previous_capture_for_start') as stop:
            with self.assertRaises(RuntimeError):
                capture.start_contextual(
                    prepare_target,
                    threading.Event(),
                    ContextualWatcherTarget(new_target, new_target),
                )
            stop.assert_not_called()
        self.assertIs(worker, capture.worker)

        capture.worker = None
        current_start = threading.Event()
        capture._start_cancel = current_start
        capture._start_cancel_target = selected_target
        with mock.patch.object(capture, '_stop_previous_capture_for_start') as stop:
            with self.assertRaises(RuntimeError):
                capture.start_contextual(
                    prepare_target,
                    threading.Event(),
                    ContextualWatcherTarget(selected_target, selected_target),
                )
            stop.assert_not_called()
        self.assertFalse(current_start.is_set())
        prepare_target.assert_not_called()

        capture._start_cancel_available = True
        with self.assertRaises(RuntimeError):
            capture.start()
        self.assertFalse(current_start.is_set())

        capture._start_cancel = None
        capture._start_cancel_available = False
        capture._start_cancel_target = None
        waiting_start = threading.Event()
        capture._waiting_start_cancel = waiting_start
        capture._waiting_start_cancel_target = selected_target
        with mock.patch.object(capture, '_stop_previous_capture_for_start') as stop:
            with self.assertRaises(RuntimeError):
                capture.start_contextual(
                    prepare_target,
                    threading.Event(),
                    ContextualWatcherTarget(selected_target, selected_target),
                )
            stop.assert_not_called()
        self.assertFalse(waiting_start.is_set())
        prepare_target.assert_not_called()

    def test_dispatch_waits_for_consumed_marker_and_keeps_original_boundary(self) -> None:
        """Wait for the durable one-use marker before scanning after restart.

        Returns:
            None: Only accepted and post-restart screenshots dispatch; the
                original startup exclusion remains unchanged.
        """
        worker, events, dispatched = self.make_watcher()
        worker.start()
        wait_for_event_kind(events, 'watcher_start_ready')
        worker.upload_watched_file.assert_not_called()
        before = read_document(self.session_directory / 'watch-drain.json')
        self.assertEqual([str(self.pending_photo)], before['pending'])
        self.assertEqual([str(self.historical_photo)], before['initial'])

        new_photo = self.watch_folder / 'after-restart.png'
        new_photo.write_bytes(b'created while continuation awaited consent')
        consumed = replace(self.record, phase='consumed')
        consumed.save(self.lease)
        self.assertTrue(worker.admit_continuation())
        worker.join(TEST_WORKER_JOIN_SECONDS)

        self.assertFalse(worker.is_alive())
        self.assertCountEqual([self.pending_photo, new_photo], dispatched)
        self.assertNotIn(self.historical_photo, dispatched)
        final_queue = read_document(self.session_directory / 'watch-drain.json')
        self.assertEqual([], final_queue['pending'])
        self.assertEqual([str(self.historical_photo)], final_queue['initial'])
        self.assertEqual(self.session_id, SessionPlan.load(self.session_directory).session_id)

    def test_gate_timeout_and_stop_retain_queue_without_dispatch(self) -> None:
        """Timeout or explicit stop leaves the accepted queue undispatched.

        Returns:
            None: Both paths retain the exact pending source and leave its
                original scan boundary unfrozen.
        """
        with mock.patch.object(
            watcher_workers, 'WATCHER_CONTINUATION_ADMISSION_TIMEOUT_SECONDS',
            0.05,
        ):
            worker, events, dispatched = self.make_watcher()
            worker.start()
            wait_for_event_kind(events, 'watcher_start_ready')
            wait_for_event_kind(events, 'watcher_start_finished')
            worker.join(TEST_WORKER_JOIN_SECONDS)
        self.assertEqual([], dispatched)
        self.assertIn('confirmation timed out', worker.drain_error)
        timed_out = read_document(self.session_directory / 'watch-drain.json')
        self.assertEqual([str(self.pending_photo)], timed_out['pending'])
        self.assertFalse(timed_out['frozen'])

        timed_out['error'] = ''
        state_store.atomic_write_json(
            self.session_directory / 'watch-drain.json', timed_out,
        )
        self.record.save(self.lease)
        stopped_worker, stopped_events, stopped_dispatch = self.make_watcher()
        stopped_worker.start()
        wait_for_event_kind(stopped_events, 'watcher_start_ready')
        stopped_worker.stop()
        wait_for_event_kind(stopped_events, 'watcher_start_finished')
        stopped_worker.join(TEST_WORKER_JOIN_SECONDS)
        self.assertEqual([], stopped_dispatch)
        retained = read_document(self.session_directory / 'watch-drain.json')
        self.assertEqual([str(self.pending_photo)], retained['pending'])
        self.assertFalse(retained['frozen'])

    def test_ordinary_watcher_has_no_update_admission_gate(self) -> None:
        """Keep the update-only continuation barrier out of normal starts.

        Returns:
            None: An ordinary Watcher has no gate to block or release.
        """
        config = watcher_state.WatcherConfig(
            gallery_url='https://gallery.example.test',
            api_key='fixture-api-key',
            watched_folder=str(self.watch_folder),
            watch_recursive=False,
            delete_uploaded_files=False,
        )
        with (
            mock.patch.object(watch_common, 'FileStabilityTracker'),
            mock.patch.object(http_transport, 'RemoteInventorySession'),
            mock.patch.object(watcher_workers, 'SimConnectCameraClient') as simconnect,
        ):
            simconnect.return_value.diagnostics_snapshot.return_value = {}
            worker = watcher_workers.WatcherThread(config, queue.Queue())
        self.assertIsNone(worker._continuation_gate)
        worker.admit_continuation()
        self.assertIsNone(worker._continuation_gate)


class WatcherDirectStartResumeTests(unittest.TestCase):
    """Verify direct Start selects only the exact retained source queue."""

    def _build_open_session(
        self, root: Path, *, recursive: bool = False,
    ) -> tuple[Path, Path, SessionPlan, watch_queue.WatchQueueStore]:
        """Create one durable open capture with an acknowledged and pending item.

        Args:
            root (Path): Isolated fixture root for configuration, sessions and photos.
            recursive (bool): Original recursion policy persisted by the queue.
        Returns:
            tuple[Path, Path, SessionPlan, WatchQueueStore]: Flight workspace,
                original source, its plan and its writable fixture queue owner.
        """
        binding = 'b' * 64
        flight_root = root / 'config' / 'flights'
        session_id = 'e' * 32
        session = flight_root / session_id
        session.mkdir(parents=True)
        folder = root / 'screenshots'
        folder.mkdir()
        historical = folder / 'before-start.png'
        first = folder / 'first-accepted.png'
        second = folder / 'second-pending.png'
        historical.write_bytes(b'original startup baseline')
        first.write_bytes(b'confirmed upload')
        second.write_bytes(b'pending upload')
        plan = SessionPlan(session, binding, (), False)
        plan.save()
        queue_owner = watch_queue.WatchQueueStore(
            session / 'watch-drain.json', binding, folder, recursive,
        )
        queue_owner.initialize(None)
        queue_owner.capture_initial([
            watch_queue.observe_watch_source(historical, time.time()),
        ])
        queue_owner.reconcile([
            watch_queue.observe_watch_source(first, time.time()),
        ])
        confirmed = queue_owner.head()
        if confirmed is None:
            raise AssertionError('The fixture did not admit its first photograph.')
        queue_owner.update(
            confirmed, state='acknowledged',
            disposition='confirmed_by_receipt',
        )
        queue_owner.reconcile([
            watch_queue.observe_watch_source(second, time.time()),
        ])
        arm_active_capture_scope(
            root / 'config', session, binding, '', folder, recursive, session_id,
        )
        return flight_root, folder, plan, queue_owner

    def test_unique_compatible_session_resumes_original_queue_and_boundary(self) -> None:
        """Preserve receipt identity and append post-baseline photos in FIFO order.

        Returns:
            None: Read-only discovery retains the original journal; resumed
                reconciliation assigns the next sequence without a new baseline.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            flight_root, folder, plan, _owner = self._build_open_session(root)
            journal_path = plan.directory / 'watch-drain.json'
            before = journal_path.read_bytes()
            resume = watcher_desktop.inspect_direct_start_resume(
                flight_root, 'b' * 64, '', folder, False,
            )
            self.assertIsNotNone(resume)
            self.assertEqual(before, journal_path.read_bytes())
            self.assertEqual(plan.session_id, resume[0].session_id)
            resumed = resume[1]
            items = resumed.items()
            self.assertEqual([1, 2], [item.sequence for item in items])
            self.assertEqual('confirmed_by_receipt', items[0].disposition)
            self.assertEqual('acknowledged', items[0].state)
            self.assertEqual([str(folder / 'second-pending.png')], resumed.data['pending'])
            self.assertEqual([str(folder / 'before-start.png')], resumed.data['initial'])

            later = folder / 'arrived-after-original-baseline.png'
            later.write_bytes(b'new capture after the stalled interval')
            added = resumed.reconcile([
                watch_queue.observe_watch_source(later, time.time()),
            ])
            self.assertEqual(1, added)
            final = watch_queue.WatchQueueStore.read_journal(journal_path)
            self.assertEqual([1, 2, 3], [item['sequence'] for item in final['items']])
            self.assertEqual(str(later), final['pending'][-1])
            self.assertEqual([str(folder / 'before-start.png')], final['initial'])

    def test_incompatible_policy_and_stopped_history_refuse_without_mutation(self) -> None:
        """Keep conflicting and explicitly stopped queues untouched for review.

        Returns:
            None: The original bytes survive both recursion mismatch and Stop
                refusal; no replacement baseline or queue is created.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            flight_root, folder, plan, owner = self._build_open_session(root)
            journal_path = plan.directory / 'watch-drain.json'
            before = journal_path.read_bytes()
            with self.assertRaisesRegex(ValueError, 'folder policy'):
                watcher_desktop.inspect_direct_start_resume(
                    flight_root, 'b' * 64, '', folder, True,
                )
            self.assertEqual(before, journal_path.read_bytes())

            owner.stop_and_retain(time.time())
            stopped = journal_path.read_bytes()
            with self.assertRaisesRegex(ValueError, 'stopped or need review'):
                watcher_desktop.inspect_direct_start_resume(
                    flight_root, 'b' * 64, '', folder, False,
                )
            self.assertEqual(stopped, journal_path.read_bytes())
            self.assertNotEqual(before, stopped)

    def test_unrelated_folder_has_no_resume_candidate(self) -> None:
        """Leave a separate verified source eligible for an ordinary fresh start.

        Returns:
            None: A retained queue in another physical folder is not selected or
                changed by direct-start matching.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            flight_root, _folder, plan, _owner = self._build_open_session(root)
            separate = root / 'separate'
            separate.mkdir()
            before = (plan.directory / 'watch-drain.json').read_bytes()
            self.assertIsNone(watcher_desktop.inspect_direct_start_resume(
                flight_root, 'b' * 64, '', separate, False,
            ))
            self.assertEqual(before, (plan.directory / 'watch-drain.json').read_bytes())

    def test_missing_source_witness_blocks_resume_without_changing_queue(self) -> None:
        """Require durable physical source identity before restarting a journal.

        Returns:
            None: Missing active-scope evidence exposes Review and preserves the
                exact queue bytes instead of guessing that path equality is enough.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            flight_root, folder, plan, _owner = self._build_open_session(root)
            journal_path = plan.directory / 'watch-drain.json'
            before = journal_path.read_bytes()
            witness = (
                root / 'config' / 'active-capture-scopes'
                / (plan.session_id + '.json')
            )
            witness.unlink()
            with self.assertRaisesRegex(ValueError, 'history could not be verified'):
                watcher_desktop.inspect_direct_start_resume(
                    flight_root, 'b' * 64, '', folder, False,
                )
            self.assertEqual(before, journal_path.read_bytes())

    def test_different_gallery_binding_never_selects_retained_queue(self) -> None:
        """Keep old-gallery queue evidence bound during an explicit Photos switch.

        Returns:
            None: The verified new target cannot select or rewrite a retained
                session owned by the previous gallery binding.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            flight_root, folder, plan, _owner = self._build_open_session(root)
            journal_path = plan.directory / 'watch-drain.json'
            before = journal_path.read_bytes()
            self.assertIsNone(watcher_desktop.inspect_direct_start_resume(
                flight_root, 'c' * 64, '', folder, False,
            ))
            self.assertEqual(before, journal_path.read_bytes())

    def test_later_completed_gallery_capture_blocks_old_open_resume(self) -> None:
        """Reject an old zero-cutoff queue after a later gallery used its folder.

        Returns:
            None: Historical cross-gallery capture evidence blocks automatic
                resume without changing either gallery's durable queue.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            flight_root, folder, plan, _owner = self._build_open_session(root)
            old_path = plan.directory / 'watch-drain.json'
            old_bytes = old_path.read_bytes()
            old_row = watch_queue.WatchQueueStore.read_journal(old_path)
            later_time = float(old_row['capture_started_at']) + 10.0
            later_id = 'f' * 32
            later_directory = flight_root / later_id
            later_directory.mkdir()
            later_plan = SessionPlan(
                later_directory, 'c' * 64, (), False, completed=True,
            )
            later_plan.save()
            later_queue = watch_queue.WatchQueueStore(
                later_directory / 'watch-drain.json', 'c' * 64, folder, False,
                clock=lambda: later_time,
            )
            later_queue.initialize([])
            later_row = watch_queue.WatchQueueStore.read_journal(later_queue.path)
            later_row['cutoff'] = later_time
            later_row['frozen'] = True
            later_row['completed'] = True
            later_row['last_scan_at'] = later_time
            later_row['last_change_at'] = later_time
            state_store.atomic_write_json(later_queue.path, later_row)
            later_bytes = later_queue.path.read_bytes()

            with self.assertRaises(ValueError):
                watcher_desktop.inspect_direct_start_resume(
                    flight_root, 'b' * 64, '', folder, False,
                )
            self.assertEqual(old_bytes, old_path.read_bytes())
            self.assertEqual(later_bytes, later_queue.path.read_bytes())

    def test_failed_contextual_cutoff_keeps_old_owner_and_blocks_start(self) -> None:
        """Keep the old owner attached when retained cutoff publication fails.

        Returns:
            None: Contextual startup raises before clearing the old owner or
                allowing a replacement queue to be prepared.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            flight_root, folder, plan, _owner = self._build_open_session(root)
            journal_path = plan.directory / 'watch-drain.json'
            old_worker = SimpleNamespace(
                is_alive=mock.Mock(return_value=True),
                start_retained_stop_publication=mock.Mock(return_value=False),
                _retained_stop_cutoff=1234.0,
                _retained_stop_publishing=threading.Event(),
                _retained_stop_publication_done=threading.Event(),
                _retained_stop_durable=False,
                _retained_stop_publication_error='synthetic_write_failure',
                _queue=watch_queue.WatchQueueStore(
                    journal_path, 'b' * 64, folder, False,
                ),
                drain_manifest=journal_path,
            )
            old_worker._retained_stop_publication_done.set()
            capture = object.__new__(watcher_desktop.DesktopCapture)
            capture.worker = old_worker
            capture.recorder = None
            capture.finalizer = None
            capture._revocation_operation = None
            capture._worker_transition = threading.RLock()
            capture._start_cancel = None
            capture.utc = SimpleNamespace(stop=mock.Mock())

            with self.assertRaisesRegex(RuntimeError, 'not retained safely'):
                capture._stop_previous_capture_for_start()

            self.assertIs(old_worker, capture.worker)
            old_worker.start_retained_stop_publication.assert_called_once_with()
            capture.utc.stop.assert_not_called()

    def test_changed_retained_journal_keeps_old_owner_attached(self) -> None:
        """Refuse retirement when the journal identity changes after publication.

        Returns:
            None: A changed durable binding blocks contextual handoff and leaves
                the exact prior worker attached for recovery.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            flight_root, folder, plan, _owner = self._build_open_session(root)
            journal_path = plan.directory / 'watch-drain.json'
            queue_owner = watch_queue.WatchQueueStore(
                journal_path, 'b' * 64, folder, False,
            )
            row = watch_queue.WatchQueueStore.read_journal(journal_path)
            row.update(retained_stop=True, cutoff=1234.0)
            changed = dict(row, binding='c' * 64)
            old_worker = SimpleNamespace(
                # The worker exits after membership enters the initial owner
                # snapshot, before the retained journal identity is checked.
                is_alive=mock.Mock(side_effect=chain((True,), repeat(False))),
                start_retained_stop_publication=mock.Mock(return_value=True),
                _retained_stop_cutoff=1234.0,
                _retained_stop_publishing=threading.Event(),
                _retained_stop_publication_done=threading.Event(),
                _retained_stop_durable=True,
                _retained_stop_publication_error='',
                _queue=queue_owner, drain_manifest=journal_path,
            )
            old_worker._retained_stop_publication_done.set()
            capture = object.__new__(watcher_desktop.DesktopCapture)
            capture.worker = old_worker
            capture.recorder = None
            capture.finalizer = None
            capture._revocation_operation = None
            capture._worker_transition = threading.RLock()
            capture._start_cancel = None
            capture.utc = SimpleNamespace(stop=mock.Mock())

            with mock.patch.object(
                watcher_desktop.WatchQueueStore, 'read_journal',
                side_effect=(row, changed),
            ) as read_journal, self.assertRaisesRegex(
                RuntimeError, 'changed before its stop',
            ):
                capture._stop_previous_capture_for_start()

            self.assertIs(old_worker, capture.worker)
            old_worker.start_retained_stop_publication.assert_called_once_with()
            self.assertEqual(2, read_journal.call_count)
            self.assertEqual(
                [mock.call(journal_path), mock.call(journal_path)],
                read_journal.call_args_list,
            )


class DesktopCaptureRevocationTests(unittest.TestCase):
    """Exercise the shared Qt capture backend's authenticated key cleanup."""

    def test_mode_presentation_cache_does_not_wait_for_settings_lock(self) -> None:
        """Keep display reads responsive during a serialized Settings write.

        Returns:
            None: The immutable cached view is readable while the verified
                command view remains under its existing owner lock.
        """
        owner = object.__new__(GuiModeOwner)
        owner._lock = threading.Lock()
        cached = ModeView(state='legacy', record=None)
        owner._view = cached
        locked = threading.Event()
        release_lock = threading.Event()

        def hold_settings_lock() -> None:
            """Hold the owner lock as a slow configuration write would.

            Returns:
                None: Signals the test before waiting for fixture release.
            """
            with owner._lock:
                locked.set()
                release_lock.wait()

        writer = threading.Thread(target=hold_settings_lock, daemon=True)
        started = False
        try:
            writer.start()
            started = True
            self.assertTrue(locked.wait(TEST_EVENT_WAIT_SECONDS))
            self.assertIs(cached, owner.presentation_view())
        finally:
            release_lock.set()
            if started:
                writer.join(TEST_EVENT_WAIT_SECONDS)
        self.assertFalse(writer.is_alive())

    def test_snapshot_marks_only_the_real_initial_scan_as_watcher_starting(self) -> None:
        """Expose the existing worker's initial scan without confusing recovery.

        Returns:
            None: Startup is true only before capture admission; draining and
                stopped workers never project the startup activity state.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            (profile / 'flights').mkdir()
            store = watcher_state.ConfigStore(profile / 'config.json')
            config = store.load()
            mode = mock.MagicMock(spec=GuiModeOwner)
            mode.presentation_view.return_value = ModeView(
                state='legacy', record=None,
            )
            with mock.patch.object(watcher_state, 'CONFIG_DIR', profile):
                capture = watcher_desktop.DesktopCapture(
                    store, lambda: config, mode, lambda: None,
                )
                worker = SimpleNamespace(
                    is_alive=lambda: True, initial_captured=False,
                    drain_only=False, stop_event=threading.Event(),
                    drain_event=threading.Event(), linked_target=None,
                    drain_error='', _recovery_review_only=False,
                    _update_pause_requested=lambda: False,
                )
                capture.worker = worker
                self.assertTrue(capture.snapshot().watcher_starting)
                mode.view.assert_not_called()
                worker.initial_captured = True
                self.assertFalse(capture.snapshot().watcher_starting)
                worker.initial_captured = False
                worker.drain_only = True
                self.assertFalse(capture.snapshot().watcher_starting)
                worker.drain_only = False
                worker.stop_event.set()
                self.assertFalse(capture.snapshot().watcher_starting)

    def test_idle_revoke_uses_finalizer_and_refuses_stale_local_cleanup(self) -> None:
        """Require exact positive proof before the shared atomic key handoff.

        Returns:
            None: A current generation clears once; a stale generation retains
                the local key and the original retryable revoke ticket.
        """
        for stale in (False, True):
            with self.subTest(stale=stale), tempfile.TemporaryDirectory() as folder:
                profile = Path(folder)
                store = watcher_state.ConfigStore(profile / 'config.json')
                config = store.load()
                config.gallery_url = 'https://capture-revoke.example.test/index.php'
                config.api_key = 'synthetic revoke credential'
                store.save(config)
                mode = mock.MagicMock(spec=GuiModeOwner)
                mode.view.return_value.state = 'legacy'
                ticket = mock.Mock()
                ticket.kind = 'legacy_revoke'
                mode.acquire.return_value = ticket
                mode.save.side_effect = lambda save, **_options: save()
                positive = {'ok': True, 'action': 'revoke'}
                recorder_entered = threading.Event()
                utc_entered = threading.Event()
                optional_release = threading.Event()
                revoke_entered = threading.Event()

                def hold_optional_owner(entered: threading.Event) -> None:
                    """Hold an optional local reader until the test releases it.

                    Args:
                        entered (threading.Event): Signals physical owner entry.
                    Returns:
                        None: Waits for the explicit cleanup event.
                    """
                    entered.set()
                    # The observer's bounded wait cannot release the owner
                    # being tested. The case cleanup releases it explicitly.
                    optional_release.wait()

                def revoke_while_optional_owners_live(
                    upload_url: str, api_key: str, *,
                    before_request: Callable[[], None] | None = None,
                ) -> dict[str, JsonValue]:
                    """Record exact revoke dispatch while local readers remain held.

                    Args:
                        upload_url (str): Captured API endpoint.
                        api_key (str): Captured credential used by the finalizer.
                        before_request (Callable[[], None] | None): Captured ticket
                            checkpoint required immediately before dispatch.
                    Returns:
                        dict[str, JsonValue]: Positive exact-key revoke response.
                    """
                    if before_request is not None:
                        before_request()
                    if not (recorder_thread.is_alive() and utc_thread.is_alive()):
                        raise AssertionError('Optional owners ended before revoke dispatch.')
                    revoke_entered.set()
                    return positive

                recorder_thread = threading.Thread(
                    target=hold_optional_owner, args=(recorder_entered,), daemon=True,
                )
                utc_thread = threading.Thread(
                    target=hold_optional_owner, args=(utc_entered,), daemon=True,
                )
                self.addCleanup(optional_release.set)
                recorder_thread.start()
                utc_thread.start()
                self.assertTrue(recorder_entered.wait(TEST_EVENT_WAIT_SECONDS))
                self.assertTrue(utc_entered.wait(TEST_EVENT_WAIT_SECONDS))
                with (
                    mock.patch.object(watcher_state, 'CONFIG_DIR', profile),
                    mock.patch.object(watcher_state, 'STATE_PATH', profile / 'state.json'),
                    mock.patch.object(
                        watcher_desktop, 'revoke_upload_key',
                        side_effect=revoke_while_optional_owners_live,
                    ) as revoke,
                ):
                    desktop = watcher_configuration.DesktopConfiguration(store, config, mode)
                    capture = watcher_desktop.DesktopCapture(
                        store, desktop.current, mode, desktop.active,
                        persist_revoked_config=desktop.persist_revoked_config,
                    )
                    capture.recorder = SimpleNamespace(
                        is_alive=recorder_thread.is_alive, stop=mock.Mock(),
                        pause_event=threading.Event(), stop_event=threading.Event(),
                        telemetry_snapshot=lambda: None,
                        diagnostics_snapshot=lambda: {'sample_count': 0},
                    )
                    capture.utc = SimpleNamespace(
                        is_alive=utc_thread.is_alive, stop=mock.Mock(),
                        status=lambda: '',
                        ownership_snapshot=lambda: (1, 1, utc_thread.is_alive()),
                    )
                    try:
                        capture.revoke_legacy()
                        operation = capture.finalizer
                        self.assertIsNotNone(operation)
                        assert operation is not None
                        if not revoke_entered.wait(TEST_EVENT_WAIT_SECONDS):
                            progress = operation.snapshot()
                            self.fail(
                                'Idle revoke was not dispatched: '
                                f'stale={stale}, phase={progress.phase!r}, '
                                f'detail={progress.detail!r}, '
                                f'error={progress.error!r}, '
                                f'server_request_sent={operation.server_request_sent}, '
                                f'finalizer_alive={operation.is_alive()}, '
                                f'recorder_alive={recorder_thread.is_alive()}, '
                                f'utc_alive={utc_thread.is_alive()}.'
                            )
                        self.assertTrue(recorder_thread.is_alive())
                        self.assertTrue(utc_thread.is_alive())
                        operation.join(TEST_WORKER_JOIN_SECONDS)
                        self.assertFalse(operation.is_alive())
                        mode.acquire.assert_called_once()
                        self.assertEqual('legacy_revoke', mode.acquire.call_args.args[0])
                        event = wait_for_event_kind(capture.events, 'api_key_revoked')
                        self.assertTrue(operation.server_revocation_confirmed)
                        self.assertIs(operation, event['payload']['operation'])
                        revoke.assert_called_once()
                        if stale:
                            desktop.config = replace(config, api_key='changed synthetic key')
                        else:
                            mode.save.reset_mock()
                        result = capture.complete_legacy_revocation(operation)
                        if stale:
                            self.assertFalse(result)
                            self.assertTrue(capture.snapshot().revocation_cleanup_pending)
                            self.assertEqual('synthetic revoke credential', store.load().api_key)
                            mode.save.assert_not_called()
                        else:
                            self.assertTrue(result)
                            self.assertEqual('', store.load().api_key)
                            self.assertIs(
                                ticket, mode.save.call_args.kwargs['completed_work'],
                            )
                            ticket.close.assert_called_once()
                    finally:
                        optional_release.set()
                        recorder_thread.join(TEST_EVENT_WAIT_SECONDS)
                        utc_thread.join(TEST_EVENT_WAIT_SECONDS)
                        operation = capture.finalizer
                        if operation is not None and operation.is_alive():
                            operation.cancel.set()
                            operation.join(TEST_WORKER_JOIN_SECONDS)
                        if capture.lease is not None:
                            capture.lease.release()

    def test_stopped_legacy_abandon_preserves_files_and_retries_only_key_save(self) -> None:
        """Terminalize one exact retained plan before local credential removal.

        Returns:
            None: The shared close helper retains originals; a failed settings
                write retries without reopening or changing the terminal plan.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            flight_root = profile / 'flights'
            session_id = 'e' * 32
            session = flight_root / session_id
            session.mkdir(parents=True)
            config_root = profile / 'config.json'
            store = watcher_state.ConfigStore(config_root)
            config = store.load()
            config.gallery_url = 'https://capture-abandon.example.test/index.php'
            config.api_key = 'synthetic abandon credential'
            store.save(config)
            binding = connection_binding(
                http_transport.normalize_upload_url(config.gallery_url), config.api_key,
            )
            plan = SessionPlan(
                directory=session, binding=binding, languages=('en',),
                reports_enabled=True,
            )
            plan.save()
            screenshots = profile / 'screenshots'
            screenshots.mkdir()
            original = screenshots / 'kept.png'
            original.write_bytes(b'synthetic retained original')
            journal = watch_queue.WatchQueueStore(
                session / 'watch-drain.json', binding, screenshots, False,
            )
            journal.initialize([])
            journal.reconcile([
                watch_queue.observe_watch_source(original, time.time()),
            ])
            mode = mock.MagicMock(spec=GuiModeOwner)
            mode.view.return_value.state = 'legacy'
            mode.save.side_effect = lambda save, **_options: save()
            with (
                mock.patch.object(watcher_state, 'CONFIG_DIR', profile),
                mock.patch.object(watcher_state, 'STATE_PATH', profile / 'state.json'),
            ):
                desktop = watcher_configuration.DesktopConfiguration(store, config, mode)
                capture = watcher_desktop.DesktopCapture(
                    store, desktop.current, mode, desktop.active,
                    persist_abandoned_config=lambda proposed, captured: (
                        desktop.persist_abandoned_config(proposed, captured)
                    ),
                )
                try:
                    with mock.patch.object(
                        desktop, 'persist_abandoned_config',
                        side_effect=OSError('synthetic settings write failure'),
                    ):
                        self.assertFalse(capture.abandon_capture())
                    terminal = SessionPlan.load(session)
                    self.assertTrue(terminal.completed)
                    self.assertTrue(terminal.abandoned)
                    queue_row = watch_queue.WatchQueueStore.read_journal(
                        session / 'watch-drain.json',
                    )
                    self.assertTrue(queue_row['force_finished'])
                    self.assertEqual([str(original)], queue_row['pending'])
                    self.assertEqual(b'synthetic retained original', original.read_bytes())
                    saved = watcher_state.ConfigStore(config_root).load(read_only=True)
                    self.assertEqual('synthetic abandon credential', saved.api_key)
                    self.assertTrue(capture.snapshot().abandon_cleanup_pending)
                    self.assertTrue(capture.complete_legacy_abandon())
                    self.assertEqual('', store.load().api_key)
                    mode.save.assert_called_once()
                finally:
                    if capture.lease is not None:
                        capture.lease.release()

    def test_active_force_finish_publishes_before_stopping_exact_worker(self) -> None:
        """Hold the live worker fence until queue and plan abandonment read back.

        Returns:
            None: The original pending photo remains local and the running
            shared finalizer cannot advance to analysis during publication.
            A repeated request leaves the original publication and owner intact.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            flight_root = profile / 'flights'
            session_id = 'f' * 32
            session = flight_root / session_id
            session.mkdir(parents=True)
            store = watcher_state.ConfigStore(profile / 'config.json')
            config = store.load()
            config.gallery_url = 'https://capture-force-finish.example.test/index.php'
            config.api_key = 'synthetic force-finish credential'
            store.save(config)
            binding = connection_binding(
                http_transport.normalize_upload_url(config.gallery_url), config.api_key,
            )
            plan = SessionPlan(
                directory=session, binding=binding, languages=(),
                reports_enabled=False,
            )
            plan.save()
            screenshots = profile / 'screenshots'
            screenshots.mkdir()
            original = screenshots / 'accepted.png'
            original.write_bytes(b'accepted before force finish')
            journal = watch_queue.WatchQueueStore(
                session / 'watch-drain.json', binding, screenshots, False,
            )
            journal.initialize([])
            journal.reconcile([
                watch_queue.observe_watch_source(original, time.time()),
            ])
            mode = mock.MagicMock(spec=GuiModeOwner)
            mode.view.return_value.state = 'legacy'
            entered = threading.Event()

            def wait_for_worker(
                cancelled: threading.Event, _deadline: float,
            ) -> None:
                """Hold the actual finalizer until force-finish cancellation.

                Args:
                    cancelled (threading.Event): Shared operation cancel fence.
                    _deadline (float): Existing bounded finalization deadline.
                Returns:
                    None: Ends immediately after the cancellation request.
                """
                entered.set()
                cancelled.wait(TEST_EVENT_WAIT_SECONDS)
                raise InterruptedError('fixture force finish requested')

            operation = FinalizationWorker(
                [plan], '', '', wait_for_worker, lambda: None, False,
            )
            pipeline_native = SimpleNamespace(verify=mock.Mock())
            active_worker = SimpleNamespace(
                is_alive=mock.Mock(return_value=True),
                drain_manifest=session / 'watch-drain.json',
                _queue=journal,
                _retained_stop_publishing=threading.Event(),
                _pipeline_lease=SimpleNamespace(_native=pipeline_native),
                _linked_lease=None,
                _force_finish_lease_lock=threading.RLock(),
                _force_finish_publishing=threading.Event(),
                _force_finish_publication_done=threading.Event(),
                _force_finish_requested=threading.Event(),
                _force_stop_requested=threading.Event(),
                _keep_sources_after_stop=False,
                _producer_stop=threading.Event(),
                _producer_wake=threading.Event(),
                _producer_supervisor_wake=threading.Event(),
                _producer_control_lock=threading.Lock(),
                _diagnostic_phase='upload',
                _set_diagnostic_phase=mock.Mock(),
                _transport_active=threading.Event(),
                _pending_transport=None,
                stop=mock.Mock(),
                _lease_release_started=False,
            )
            active_worker._force_finish_durable = False
            active_worker._force_finish_publication_error = ''
            active_worker._force_finish_operation_id = 0
            active_worker._set_lifecycle_phase = mock.Mock()
            active_worker._publish_lifecycle_projection_safely = mock.Mock()
            active_worker._signal_producer_wake = (
                watcher_workers.WatcherThread._signal_producer_wake.__get__(
                    active_worker, watcher_workers.WatcherThread,
                )
            )
            active_worker.begin_force_finish_publication = (
                watcher_workers.WatcherThread.begin_force_finish_publication.__get__(
                    active_worker, watcher_workers.WatcherThread,
                )
            )
            active_worker.mark_force_finish_durable = (
                watcher_workers.WatcherThread.mark_force_finish_durable.__get__(
                    active_worker, watcher_workers.WatcherThread,
                )
            )
            active_worker.complete_force_finish_publication = (
                watcher_workers.WatcherThread.complete_force_finish_publication.__get__(
                    active_worker, watcher_workers.WatcherThread,
                )
            )
            active_worker._force_finish_publication_done.set()
            active_worker._transport_active.set()
            with (
                mock.patch.object(watcher_state, 'CONFIG_DIR', profile),
                mock.patch.object(watcher_state, 'STATE_PATH', profile / 'state.json'),
            ):
                capture = watcher_desktop.DesktopCapture(
                    store, lambda: config, mode, lambda: None,
                )
                capture.lease = WorkspaceLease(flight_root)
                capture.worker = active_worker
                capture.finalizer = operation
                try:
                    operation.start()
                    self.assertTrue(entered.wait(TEST_EVENT_WAIT_SECONDS))
                    self.assertTrue(capture.force_finish())
                    operation.join(TEST_WORKER_JOIN_SECONDS)
                    self.assertFalse(operation.is_alive())
                    pipeline_native.verify.assert_called_once()
                    self.assertTrue(active_worker._force_finish_requested.is_set())
                    self.assertTrue(active_worker._force_finish_publication_done.is_set())
                    active_worker.stop.assert_called_once()
                    self.assertTrue(operation.cancel.is_set())
                    saved_plan = SessionPlan.load(session)
                    self.assertTrue(saved_plan.completed)
                    self.assertTrue(saved_plan.abandoned)
                    saved_queue = watch_queue.WatchQueueStore.read_journal(
                        session / 'watch-drain.json',
                    )
                    self.assertTrue(saved_queue['force_finished'])
                    self.assertEqual([str(original)], saved_queue['pending'])
                    self.assertEqual(b'accepted before force finish', original.read_bytes())
                    saved_plan_bytes = (session / 'completion.json').read_bytes()
                    saved_queue_bytes = (session / 'watch-drain.json').read_bytes()
                    # The mocked projection does not deliver a completion callback.
                    with self.assertRaisesRegex(ValueError, 'pending-work identity changed'):
                        capture.force_finish()
                    self.assertEqual(saved_plan_bytes, (session / 'completion.json').read_bytes())
                    self.assertEqual(saved_queue_bytes, (session / 'watch-drain.json').read_bytes())
                    self.assertTrue(active_worker._transport_active.is_set())
                    self.assertEqual(b'accepted before force finish', original.read_bytes())
                    pipeline_native.verify.assert_called_once()
                    active_worker.stop.assert_called_once()
                finally:
                    if capture.lease is not None:
                        capture.lease.release()

    def test_active_linked_force_finish_keeps_the_captured_scope_and_target_lease(self) -> None:
        """Retain linked sources only under their original target ownership.

        Returns:
            None: A changed saved gallery is refused without mutation; restoring
                its approved scope and lease permits exact local terminalization.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            flight_root = profile / 'flights'
            session_id = 'e' * 32
            session = flight_root / session_id
            session.mkdir(parents=True)
            watch_folder = profile / 'screenshots'
            watch_folder.mkdir()
            original = watch_folder / 'linked-accepted.png'
            original.write_bytes(b'linked source retained after Force Finish')
            issuer = 'https://linked-fixture.example.test/Galerie'
            account_id = 29
            gallery_id = 83
            target_session = mock.Mock()
            target_session.can_upload.return_value = True
            target_session.matches_issuer.return_value = True
            target_session.approved_scope.return_value = UPLOAD_SCOPE
            target = LinkedUploadTarget(
                target_session, issuer, account_id, gallery_id,
                'Fixture linked gallery',
            )
            binding = linked_target_binding(issuer, account_id, gallery_id)
            self.assertEqual(binding, target.binding())
            self.assertEqual(UPLOAD_SCOPE, target_session.approved_scope())
            mode_record = SimpleNamespace(
                mode='linked', issuer=issuer, account_id=account_id,
                gallery_id=gallery_id, scope=UPLOAD_SCOPE,
            )
            mode = mock.MagicMock(spec=GuiModeOwner)
            mode.view.return_value = SimpleNamespace(
                state='linked_active', record=mode_record,
            )
            plan = SessionPlan(
                directory=session, binding=binding, languages=(),
                reports_enabled=False,
            )
            plan.save()
            journal = watch_queue.WatchQueueStore(
                session / 'watch-drain.json', binding, watch_folder, False,
            )
            journal.initialize([])
            journal.reconcile([
                watch_queue.observe_watch_source(original, time.time()),
            ])
            target_lease = linked_upload.LinkedTargetLease(profile, binding)
            target_lease.acquire()
            entered = threading.Event()

            def wait_for_worker(
                cancelled: threading.Event, _deadline: float,
            ) -> None:
                """Hold the original linked finalizer until terminalization wins.

                Args:
                    cancelled (threading.Event): Shared operation cancellation fence.
                    _deadline (float): Existing bounded finalization deadline.
                Returns:
                    None: Stops at the same drain boundary as the live worker.
                """
                entered.set()
                cancelled.wait(TEST_EVENT_WAIT_SECONDS)
                raise InterruptedError('fixture linked Force Finish requested')

            operation = FinalizationWorker(
                [plan], '', '', wait_for_worker, lambda: None, False,
                linked_target=target,
            )
            pipeline_native = SimpleNamespace(verify=mock.Mock())
            active_worker = SimpleNamespace(
                is_alive=mock.Mock(return_value=True),
                drain_manifest=session / 'watch-drain.json',
                _queue=journal,
                _retained_stop_publishing=threading.Event(),
                _pipeline_lease=SimpleNamespace(_native=pipeline_native),
                _linked_lease=target_lease,
                linked_target=target,
                _force_finish_lease_lock=threading.RLock(),
                _force_finish_publishing=threading.Event(),
                _force_finish_publication_done=threading.Event(),
                _force_finish_requested=threading.Event(),
                _force_stop_requested=threading.Event(),
                mark_force_finish_durable=mock.Mock(),
                complete_force_finish_publication=mock.Mock(),
                _keep_sources_after_stop=False,
                _producer_stop=threading.Event(),
                _producer_wake=threading.Event(),
                _producer_supervisor_wake=threading.Event(),
                _producer_control_lock=threading.Lock(),
                _diagnostic_phase='upload',
                _set_diagnostic_phase=mock.Mock(),
                _transport_active=threading.Event(),
                _pending_transport=None,
                stop=mock.Mock(),
                _lease_release_started=False,
            )
            active_worker._force_finish_durable = False
            active_worker._force_finish_publication_error = ''
            active_worker._force_finish_operation_id = 0
            active_worker._set_lifecycle_phase = mock.Mock()
            active_worker._publish_lifecycle_projection_safely = mock.Mock()
            active_worker._signal_producer_wake = (
                watcher_workers.WatcherThread._signal_producer_wake.__get__(
                    active_worker, watcher_workers.WatcherThread,
                )
            )
            active_worker.begin_force_finish_publication = (
                watcher_workers.WatcherThread.begin_force_finish_publication.__get__(
                    active_worker, watcher_workers.WatcherThread,
                )
            )
            active_worker._force_finish_publication_done.set()
            active_worker._transport_active.set()
            store = watcher_state.ConfigStore(profile / 'config.json')
            config = store.load()
            with (
                mock.patch.object(watcher_state, 'CONFIG_DIR', profile),
                mock.patch.object(watcher_state, 'STATE_PATH', profile / 'state.json'),
            ):
                capture = watcher_desktop.DesktopCapture(
                    store, lambda: config, mode, lambda: None,
                )
                capture.lease = WorkspaceLease(flight_root)
                capture.worker = active_worker
                capture.finalizer = operation
                try:
                    operation.start()
                    self.assertTrue(entered.wait(TEST_EVENT_WAIT_SECONDS))
                    plan_before = (session / 'completion.json').read_bytes()
                    queue_before = (session / 'watch-drain.json').read_bytes()
                    changed_record = SimpleNamespace(
                        mode='linked', issuer=issuer, account_id=account_id,
                        gallery_id=gallery_id + 1, scope=UPLOAD_SCOPE,
                    )
                    mode.view.return_value = SimpleNamespace(
                        state='linked_active', record=changed_record,
                    )
                    with self.assertRaisesRegex(ValueError, 'pending-work identity changed'):
                        capture.force_finish()
                    self.assertFalse(operation.cancel.is_set())
                    self.assertFalse(active_worker._force_finish_requested.is_set())
                    self.assertEqual(plan_before, (session / 'completion.json').read_bytes())
                    self.assertEqual(queue_before, (session / 'watch-drain.json').read_bytes())
                    self.assertEqual(
                        b'linked source retained after Force Finish', original.read_bytes(),
                    )

                    mode.view.return_value = SimpleNamespace(
                        state='linked_active', record=mode_record,
                    )
                    active_worker._lease_release_started = True
                    with self.assertRaisesRegex(RuntimeError, 'lease release'):
                        capture.force_finish()
                    self.assertFalse(operation.cancel.is_set())
                    self.assertFalse(active_worker._force_finish_requested.is_set())
                    self.assertEqual(0, active_worker._force_finish_operation_id)
                    self.assertFalse(active_worker._force_finish_publishing.is_set())
                    self.assertFalse(active_worker._producer_stop.is_set())
                    self.assertEqual(
                        0.0, getattr(operation, '_force_finish_cutoff', 0.0),
                    )
                    self.assertEqual(plan_before, (session / 'completion.json').read_bytes())
                    self.assertEqual(queue_before, (session / 'watch-drain.json').read_bytes())

                    active_worker._lease_release_started = False
                    self.assertTrue(capture.force_finish())
                    operation.join(TEST_WORKER_JOIN_SECONDS)
                    self.assertFalse(operation.is_alive())
                    pipeline_native.verify.assert_called_once()
                    active_worker.stop.assert_called_once()
                    self.assertTrue(operation.cancel.is_set())
                    self.assertTrue(target_lease._native is not None)
                    saved_plan = SessionPlan.load(session)
                    self.assertTrue(saved_plan.completed)
                    self.assertTrue(saved_plan.abandoned)
                    saved_queue = watch_queue.WatchQueueStore.read_journal(
                        session / 'watch-drain.json',
                    )
                    self.assertTrue(saved_queue['force_finished'])
                    active_worker.mark_force_finish_durable.assert_called_once_with()
                    active_worker.complete_force_finish_publication.assert_called_once_with('')
                    self.assertEqual([str(original)], saved_queue['pending'])
                    self.assertEqual(
                        b'linked source retained after Force Finish', original.read_bytes(),
                    )
                finally:
                    if capture.lease is not None:
                        capture.lease.release()
                    target_lease.release()

    def test_force_finish_refuses_after_finalizer_enters_report_analysis(self) -> None:
        """Do not cancel analysis once its finalizer has left the drain barrier.

        Returns:
            None: Analysis completes after refusal and the accepted
                source, queue journal and plan remain unchanged by Force Finish.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            flight_root = profile / 'flights'
            session_id = 'd' * 32
            session = flight_root / session_id
            session.mkdir(parents=True)
            recorder = FlightRecorder(
                flight_root,
                http_transport.normalize_upload_url(
                    'https://capture-analysis.example.test/index.php',
                ),
                '',
                lambda _level, _message: None,
                _session_id=session_id,
            )
            recorder._checkpoint()
            resumed_recorder = FlightRecorder.from_session(
                session, recorder.gallery_identity, '',
                lambda _level, _message: None,
            )
            self.assertEqual(session_id, resumed_recorder.session_id)
            watch_folder = profile / 'screenshots'
            watch_folder.mkdir()
            original = watch_folder / 'report-in-progress.png'
            original.write_bytes(b'report ownership remains with finalizer')
            store = watcher_state.ConfigStore(profile / 'config.json')
            config = store.load()
            config.gallery_url = 'https://capture-analysis.example.test/index.php'
            config.api_key = 'synthetic analysis barrier credential'
            store.save(config)
            binding = connection_binding(
                http_transport.normalize_upload_url(config.gallery_url), config.api_key,
            )
            plan = SessionPlan(
                directory=session, binding=binding, languages=('en',),
                reports_enabled=True,
            )
            plan.save()
            journal = watch_queue.WatchQueueStore(
                session / 'watch-drain.json', binding, watch_folder, False,
            )
            journal.initialize([])
            journal.reconcile([
                watch_queue.observe_watch_source(original, time.time()),
            ])
            analysis_entered = threading.Event()
            release_analysis = threading.Event()

            def wait_for_workers(
                _cancelled: threading.Event, _deadline: float,
            ) -> None:
                """Finish the drain before the report analysis phase begins.

                Args:
                    _cancelled (threading.Event): Unused shared cancel fence.
                    _deadline (float): Existing operation deadline.
                Returns:
                    None: Releases the finalizer into its next phase.
                """
                return None

            operation = FinalizationWorker(
                [plan], '', '', wait_for_workers, lambda: None, False,
            )
            analyze_session = flight_workflow_module.analyze_session

            def hold_analysis(directory: Path) -> FlightAnalysis:
                """Hold genuine finalizer ownership inside telemetry analysis.

                Args:
                    directory (Path): Exact flight folder being analyzed.
                Returns:
                    FlightAnalysis: Real analysis after the Event is released.
                """
                analysis_entered.set()
                if not release_analysis.wait(TEST_EVENT_WAIT_SECONDS):
                    raise TimeoutError('Fixture analysis owner was not released.')
                return analyze_session(directory)
            mode = mock.MagicMock(spec=GuiModeOwner)
            mode.view.return_value.state = 'legacy'
            active_worker = SimpleNamespace(
                is_alive=mock.Mock(return_value=True),
                drain_manifest=session / 'watch-drain.json',
                _queue=journal,
                _retained_stop_publishing=threading.Event(),
                _pipeline_lease=SimpleNamespace(
                    _native=SimpleNamespace(verify=mock.Mock()),
                ),
                _linked_lease=None,
                _force_finish_lease_lock=threading.RLock(),
                _force_finish_publishing=threading.Event(),
                _force_finish_publication_done=threading.Event(),
                _force_finish_requested=threading.Event(),
                _force_stop_requested=threading.Event(),
                _keep_sources_after_stop=False,
                _producer_stop=threading.Event(),
                _producer_wake=threading.Event(),
                _producer_supervisor_wake=threading.Event(),
                _producer_control_lock=threading.Lock(),
                _diagnostic_phase='upload',
                _set_diagnostic_phase=mock.Mock(),
                _transport_active=threading.Event(),
                _pending_transport=None,
                stop=mock.Mock(),
                _lease_release_started=False,
            )
            active_worker._force_finish_durable = False
            active_worker._force_finish_publication_error = ''
            active_worker._force_finish_operation_id = 0
            active_worker._set_lifecycle_phase = mock.Mock()
            active_worker._publish_lifecycle_projection_safely = mock.Mock()
            active_worker._signal_producer_wake = (
                watcher_workers.WatcherThread._signal_producer_wake.__get__(
                    active_worker, watcher_workers.WatcherThread,
                )
            )
            active_worker.begin_force_finish_publication = (
                watcher_workers.WatcherThread.begin_force_finish_publication.__get__(
                    active_worker, watcher_workers.WatcherThread,
                )
            )
            active_worker._force_finish_publication_done.set()
            active_worker._transport_active.set()
            with (
                mock.patch.object(watcher_state, 'CONFIG_DIR', profile),
                mock.patch.object(watcher_state, 'STATE_PATH', profile / 'state.json'),
            ):
                capture = watcher_desktop.DesktopCapture(
                    store, lambda: config, mode, lambda: None,
                )
                capture.lease = WorkspaceLease(flight_root)
                capture.worker = active_worker
                capture.finalizer = operation
                try:
                    with mock.patch.object(
                        flight_workflow_module, 'analyze_session', hold_analysis,
                    ):
                        operation.start()
                        self.assertTrue(
                            analysis_entered.wait(TEST_EVENT_WAIT_SECONDS),
                        )
                        self.assertEqual('analyzing', operation.snapshot().phase)
                        queue_before = (session / 'watch-drain.json').read_bytes()
                        plan_before = (session / 'completion.json').read_bytes()
                        with self.assertRaisesRegex(
                            RuntimeError, 'available only during the capture drain',
                        ):
                            capture.force_finish()
                        self.assertFalse(operation.cancel.is_set())
                        self.assertFalse(active_worker._force_finish_requested.is_set())
                        self.assertFalse(active_worker._force_finish_publishing.is_set())
                        self.assertFalse(active_worker._producer_stop.is_set())
                        self.assertEqual(0, active_worker._force_finish_operation_id)
                        self.assertEqual(
                            0.0, getattr(operation, '_force_finish_cutoff', 0.0),
                        )
                        active_worker.stop.assert_not_called()
                        self.assertEqual(queue_before, (session / 'watch-drain.json').read_bytes())
                        self.assertEqual(plan_before, (session / 'completion.json').read_bytes())
                        self.assertEqual(
                            b'report ownership remains with finalizer', original.read_bytes(),
                        )
                        release_analysis.set()
                        operation.join(TEST_WORKER_JOIN_SECONDS)
                        self.assertFalse(operation.is_alive())
                        self.assertEqual('completed', operation.snapshot().phase)
                        self.assertFalse(operation.cancel.is_set())
                        self.assertEqual(
                            b'report ownership remains with finalizer', original.read_bytes(),
                        )
                finally:
                    release_analysis.set()
                    if operation.is_alive():
                        operation.join(TEST_WORKER_JOIN_SECONDS)
                    if capture.lease is not None:
                        capture.lease.release()

    def test_force_finish_closes_all_accepted_queues_under_shared_leases(self) -> None:
        """Terminalize two accepted empty journals while the finalizer drains.

        Returns:
            None: Each accepted plan gets exact terminal queue and plan markers.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            flight_root = profile / 'flights'
            store = watcher_state.ConfigStore(profile / 'config.json')
            config = store.load()
            config.gallery_url = 'https://capture-empty-finish.example.test/index.php'
            config.api_key = 'synthetic empty-queue credential'
            store.save(config)
            binding = connection_binding(
                http_transport.normalize_upload_url(config.gallery_url), config.api_key,
            )
            screenshots = profile / 'screenshots'
            screenshots.mkdir()
            plans: list[SessionPlan] = []
            for session_id in ('a' * 32, 'b' * 32):
                session = flight_root / session_id
                session.mkdir(parents=True)
                plan = SessionPlan(
                    directory=session, binding=binding, languages=(),
                    reports_enabled=False,
                )
                plan.save()
                journal = watch_queue.WatchQueueStore(
                    session / 'watch-drain.json', binding, screenshots, False,
                )
                journal.initialize([])
                plans.append(plan)
            entered = threading.Event()

            def wait_for_worker(
                cancelled: threading.Event, _deadline: float,
            ) -> None:
                """Keep the exact finalizer in its draining phase for admission.

                Args:
                    cancelled (threading.Event): Shared cancellation fence.
                    _deadline (float): Existing finalization deadline.
                Returns:
                    None: Exits before the normal report phase can start.
                """
                entered.set()
                cancelled.wait(TEST_EVENT_WAIT_SECONDS)
                raise InterruptedError('fixture empty queue force finish')

            operation = FinalizationWorker(
                plans, '', '', wait_for_worker, lambda: None, False,
            )
            mode = mock.MagicMock(spec=GuiModeOwner)
            mode.view.return_value.state = 'legacy'
            with (
                mock.patch.object(watcher_state, 'CONFIG_DIR', profile),
                mock.patch.object(watcher_state, 'STATE_PATH', profile / 'state.json'),
            ):
                capture = watcher_desktop.DesktopCapture(
                    store, lambda: config, mode, lambda: None,
                )
                capture.lease = WorkspaceLease(flight_root)
                capture.finalizer = operation
                try:
                    operation.start()
                    self.assertTrue(entered.wait(TEST_EVENT_WAIT_SECONDS))
                    self.assertTrue(capture.force_finish())
                    operation.join(TEST_WORKER_JOIN_SECONDS)
                    self.assertFalse(operation.is_alive())
                    for plan in plans:
                        saved_plan = SessionPlan.load(plan.directory)
                        self.assertTrue(saved_plan.completed)
                        self.assertTrue(saved_plan.abandoned)
                        saved_queue = watch_queue.WatchQueueStore.read_journal(
                            plan.directory / 'watch-drain.json',
                        )
                        self.assertTrue(saved_queue['force_finished'])
                        self.assertEqual([], saved_queue['pending'])
                        self.assertEqual([], saved_queue['items'])
                finally:
                    if capture.lease is not None:
                        capture.lease.release()

class DesktopCaptureUtcPreferenceTests(unittest.TestCase):
    """Verify UTC opt-in persistence and active-manager ownership."""

    def test_shared_preference_uses_utc_owner_without_mode_transaction(self) -> None:
        """Publish UTC runtime intent without saving unrelated desktop settings.

        Returns:
            None: The immediate choice is owned independently of ConfigStore.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            (profile / 'flights').mkdir()
            store = watcher_state.ConfigStore(profile / 'config.json')
            config = store.load()
            mode = mock.MagicMock(spec=GuiModeOwner)
            with mock.patch.object(watcher_state, 'CONFIG_DIR', profile):
                capture = watcher_desktop.DesktopCapture(
                    store, lambda: config, mode, lambda: None,
                )
                capture.snapshot = mock.Mock(return_value=CaptureStatus())
                capture.utc = mock.Mock()
                capture.utc.ownership_snapshot.return_value = (0, 0, False)
                self.assertTrue(capture.set_utc_sync(True))
                self.assertTrue(capture.utc_preference.enabled)
                self.assertFalse(store.load().sync_utc_time)
                mode.save.assert_not_called()
                capture.utc_preference.poll()
                writer = capture.utc_preference._writer
                self.assertIsNotNone(writer)
                assert writer is not None
                writer.join(TEST_WORKER_JOIN_SECONDS)
                self.assertFalse(writer.is_alive())

    def test_profile_legacy_choice_migrates_to_independent_utc_owner(self) -> None:
        """Apply the immediate choice while retaining the legacy profile value.

        Returns:
            None: Runtime admission uses the new owner and profile remains untouched.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            flight_root = profile / 'flights'
            flight_root.mkdir()
            preferences = {
                'watched_folder': '', 'scan_interval_seconds': 10.0,
                'stable_seconds': 1.0, 'attach_sim_camera_metadata': False,
                'delete_uploaded_files': False, 'watch_recursive': False,
                'sync_utc_time': False,
            }
            lease = WorkspaceLease(flight_root)
            WatcherProfile(False, '', preferences).save(lease)
            lease.release()
            store = watcher_state.ConfigStore(profile / 'config.json')
            config = store.load()
            mode = mock.MagicMock(spec=GuiModeOwner)
            with mock.patch.object(watcher_state, 'CONFIG_DIR', profile):
                capture = watcher_desktop.DesktopCapture(store, lambda: config, mode, lambda: None)
                worker = SimpleNamespace(
                    config=SimpleNamespace(simconnect_dll_path='captured.dll'),
                    stop_event=threading.Event(), drain_event=threading.Event(),
                    is_alive=mock.Mock(return_value=True),
                    _update_pause_requested=mock.Mock(return_value=False),
                )
                capture.worker = worker
                capture.snapshot = mock.Mock(return_value=CaptureStatus(capturing=True))
                manager = mock.Mock()
                manager.ownership_snapshot.return_value = (0, 0, False)
                capture.utc = manager
                self.assertTrue(capture.set_utc_sync(True))
                manager.start.assert_called_once()
                self.assertEqual('captured.dll', manager.start.call_args.args[0])
                self.assertIs(worker, manager.start.call_args.kwargs['owner'])
                self.assertTrue(manager.start.call_args.args[1]())
                self.assertTrue(capture.utc_preference.enabled)
                self.assertFalse(WatcherProfile.load(flight_root).preferences['sync_utc_time'])
                capture.utc_preference.poll()
                writer = capture.utc_preference._writer
                self.assertIsNotNone(writer)
                assert writer is not None
                writer.join(TEST_WORKER_JOIN_SECONDS)
                self.assertFalse(writer.is_alive())
                lease = capture.lease
                if lease is not None:
                    lease.release()

    def test_off_ignores_mode_owner_and_survives_restart(self) -> None:
        """Keep OFF effective without entering the legacy mode transaction.

        Returns:
            None: OFF returns synchronously, stops UTC, and survives restart.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            flight_root = profile / 'flights'
            flight_root.mkdir()
            preferences = {
                'watched_folder': '', 'scan_interval_seconds': 10.0,
                'stable_seconds': 1.0, 'attach_sim_camera_metadata': False,
                'delete_uploaded_files': False, 'watch_recursive': False,
                'sync_utc_time': True,
            }
            lease = WorkspaceLease(flight_root)
            WatcherProfile(False, '', preferences).save(lease)
            lease.release()
            store = watcher_state.ConfigStore(profile / 'config.json')
            config = store.load()
            mode = mock.MagicMock(spec=GuiModeOwner)
            with mock.patch.object(watcher_state, 'CONFIG_DIR', profile):
                capture = watcher_desktop.DesktopCapture(store, lambda: config, mode, lambda: None)
                worker = SimpleNamespace(
                    config=SimpleNamespace(simconnect_dll_path='captured.dll'),
                    stop_event=threading.Event(), drain_event=threading.Event(),
                    is_alive=mock.Mock(return_value=True),
                    _update_pause_requested=mock.Mock(return_value=False),
                )
                capture.worker = worker
                capture.snapshot = mock.Mock(return_value=CaptureStatus(capturing=True))
                manager = mock.Mock()
                manager.ownership_snapshot.return_value = (0, 0, False)
                capture.utc = manager
                mode.save.side_effect = OSError('synthetic refusal')
                self.assertFalse(capture.set_utc_sync(False))
                manager.stop.assert_called_once()
                manager.start.assert_not_called()
                self.assertFalse(capture.utc_preference.enabled)
                mode.save.assert_not_called()
                capture.utc_preference.poll()
                writer = capture.utc_preference._writer
                self.assertIsNotNone(writer)
                assert writer is not None
                writer.join(TEST_WORKER_JOIN_SECONDS)
                self.assertFalse(writer.is_alive())
                restarted = watcher_desktop.DesktopCapture(
                    store, lambda: config, mode, lambda: None,
                )
                self.assertFalse(restarted.utc_preference.enabled)
                if restarted.lease is not None:
                    restarted.lease.release()
                if capture.lease is not None:
                    capture.lease.release()

    def test_finalization_refuses_utc_preference_change(self) -> None:
        """Keep UTC policy fixed while the existing finalizer owns the capture.

        Returns:
            None: No profile write or manager change is attempted.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            flight_root = profile / 'flights'
            flight_root.mkdir()
            preferences = {
                'watched_folder': '', 'scan_interval_seconds': 10.0,
                'stable_seconds': 1.0, 'attach_sim_camera_metadata': False,
                'delete_uploaded_files': False, 'watch_recursive': False,
                'sync_utc_time': False,
            }
            lease = WorkspaceLease(flight_root)
            WatcherProfile(False, '', preferences).save(lease)
            lease.release()
            store = watcher_state.ConfigStore(profile / 'config.json')
            config = store.load()
            mode = mock.MagicMock(spec=GuiModeOwner)
            with mock.patch.object(watcher_state, 'CONFIG_DIR', profile):
                capture = watcher_desktop.DesktopCapture(store, lambda: config, mode, lambda: None)
                capture.snapshot = mock.Mock(return_value=CaptureStatus(finishing=True))
                manager = mock.Mock()
                manager.ownership_snapshot.return_value = (0, 0, False)
                capture.utc = manager
                with self.assertRaises(RuntimeError):
                    capture.set_utc_sync(True)
                manager.start.assert_not_called()
                manager.stop.assert_not_called()
                self.assertFalse(capture.utc_preference.enabled)
