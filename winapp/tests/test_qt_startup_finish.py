# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_qt_startup_finish.py
# Module Type: Windows Tooling Regression Test
# Purpose: Prove startup auto-resume accepts only one durable ordinary Finish.
# Responsibilities:
#   - Build isolated session plans and read-back-verified queue journals.
#   - Retain stopped, force-finished and ambiguous sessions for explicit review.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise the strict read-only Qt startup Finish admission witness."""

import sys
import tempfile
import threading
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest import mock

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from uploader.flight_jobs import SessionPlan
from uploader.linked_upload import linked_target_binding
from uploader.mode_admission import ModeView
from uploader.state_store import atomic_write_json
from uploader.upload_mode import ModeRecord
from uploader.watcher import configuration as watcher_configuration
from uploader.watcher import desktop as watcher_desktop
from uploader.watcher.capture_session import (
    StartupFinishCandidate, StartupFinishIntent, inspect_startup_finish,
)
from uploader.watcher.queue import WatchQueueStore, observe_watch_source

# Purpose: Keep the positive cutoff fixture stable and independent of wall time.
# Type: float. Units: Unix seconds. Scope: startup Finish eligibility fixture.
# Consumers: QtStartupFinishTests._make_finished_session.
# Rationale: A fixed positive durable value distinguishes Finish from checkpoint.
STARTUP_FINISH_CUTOFF_FIXTURE = 1_800_000_000.0

# Purpose: Provide a valid lower-case SHA-256-shaped binding for test plans.
# Type: str. Units: hexadecimal characters. Scope: startup admission fixtures.
# Consumers: QtStartupFinishTests.
# Rationale: SessionPlan requires the production connection fingerprint shape.
STARTUP_FINISH_BINDING_FIXTURE = 'a' * 64


class QtStartupFinishTests(unittest.TestCase):
    """Verify automatic startup eligibility without starting a worker."""

    def _make_finished_session(
        self, root: Path, session_id: str, *, retained_stop: bool = False,
        force_finished: bool = False, scope: str = 'photos:upload offline_access',
        binding: str = STARTUP_FINISH_BINDING_FIXTURE,
    ) -> None:
        """Persist one plan and ordinary Finish journal with requested flags.

        Args:
            root (Path): Isolated flight workspace.
            session_id (str): Stable session directory identity.
            retained_stop (bool): Persist Stop retention when true.
            force_finished (bool): Persist terminal force Finish when true.
            scope (str): Exact grant scope stored in the durable queue journal.
            binding (str): Exact saved destination identity for this session.
        Returns:
            None: Both plan and queue transitions are durable and read back.
        """
        folder = root.parent / 'watch'
        folder.mkdir(exist_ok=True)
        directory = root / session_id
        directory.mkdir(parents=True)
        SessionPlan(directory, binding, (), False).save()
        queue = WatchQueueStore(
            directory / 'watch-drain.json', binding,
            folder, False,
            scope=scope,
        )
        queue.initialize([])
        queue.finish(STARTUP_FINISH_CUTOFF_FIXTURE)
        if retained_stop:
            queue.stop_and_retain(STARTUP_FINISH_CUTOFF_FIXTURE)
        if force_finished:
            queue.force_finish(STARTUP_FINISH_CUTOFF_FIXTURE)

    def test_only_one_ordinary_durable_finish_is_eligible(self) -> None:
        """Return the exact persisted candidate and reject retained variants.

        Returns:
            None: Only one non-retained session with positive cutoff is admitted.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary) / 'flights'
            root.mkdir()
            self._make_finished_session(root, 'a' * 32)
            candidate = inspect_startup_finish(
                root, STARTUP_FINISH_BINDING_FIXTURE, threading.Event(),
            )
            self.assertIsNotNone(candidate)
            self.assertEqual('a' * 32, candidate.session_id)
            self.assertEqual(STARTUP_FINISH_CUTOFF_FIXTURE, candidate.cutoff)
            self.assertEqual('photos:upload offline_access', candidate.scope)
            self.assertEqual(candidate, inspect_startup_finish(
                root, STARTUP_FINISH_BINDING_FIXTURE, threading.Event(),
                expected_candidate=candidate,
            ))
            intent = StartupFinishIntent(candidate)
            self.assertIs(intent.expected_candidate, candidate)
            changed_cutoff = StartupFinishCandidate(
                candidate.binding, candidate.session_id, candidate.cutoff + 1,
            )
            self.assertIsNone(inspect_startup_finish(
                root, STARTUP_FINISH_BINDING_FIXTURE, threading.Event(),
                expected_candidate=changed_cutoff,
            ))
            changed_binding = StartupFinishCandidate(
                'b' * 64, candidate.session_id, candidate.cutoff,
            )
            self.assertIsNone(inspect_startup_finish(
                root, STARTUP_FINISH_BINDING_FIXTURE, threading.Event(),
                expected_candidate=changed_binding,
            ))
            changed_scope = StartupFinishCandidate(
                candidate.binding, candidate.session_id, candidate.cutoff,
                'photos:upload',
            )
            self.assertIsNone(inspect_startup_finish(
                root, STARTUP_FINISH_BINDING_FIXTURE, threading.Event(),
                expected_candidate=changed_scope,
            ))

            journal_path = root / ('a' * 32) / 'watch-drain.json'
            journal = WatchQueueStore.read_journal(journal_path)
            journal.pop('retained_stop')
            journal.pop('force_finished')
            atomic_write_json(journal_path, journal)
            self.assertIsNotNone(inspect_startup_finish(
                root, STARTUP_FINISH_BINDING_FIXTURE, threading.Event(),
            ))

            journal = WatchQueueStore.read_journal(journal_path)
            journal['retained_stop'] = True
            atomic_write_json(journal_path, journal)
            self.assertIsNone(inspect_startup_finish(
                root, STARTUP_FINISH_BINDING_FIXTURE, threading.Event(),
            ))

    def test_ambiguous_sessions_remain_review_only(self) -> None:
        """Decline automatic continuation when more than one plan matches.

        Returns:
            None: No candidate is selected by directory ordering.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary) / 'flights'
            root.mkdir()
            self._make_finished_session(root, 'a' * 32)
            self._make_finished_session(root, 'b' * 32)
            self.assertIsNone(inspect_startup_finish(
                root, STARTUP_FINISH_BINDING_FIXTURE, threading.Event(),
            ))

    def test_force_finished_session_remains_review_only(self) -> None:
        """Decline a durable force Finish even when its cutoff is positive.

        Returns:
            None: Terminally retained work is never auto-admitted.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary) / 'flights'
            root.mkdir()
            self._make_finished_session(
                root, 'c' * 32, force_finished=True,
            )
            self.assertIsNone(inspect_startup_finish(
                root, STARTUP_FINISH_BINDING_FIXTURE, threading.Event(),
            ))

    def test_command_repairs_only_the_plan_after_a_durable_force_cutoff(self) -> None:
        """Advance an exact torn closure without transport or original deletion.

        Returns:
            None: One published force cutoff survives a plan write failure,
                retry and duplicate startup observation.
        """
        with tempfile.TemporaryDirectory() as temporary:
            profile = Path(temporary)
            root = profile / 'flights'
            directory = root / ('d' * 32)
            directory.mkdir(parents=True)
            folder = profile / 'originals'
            folder.mkdir()
            source = folder / 'accepted.png'
            original = b'accepted original before interrupted Force Finish'
            source.write_bytes(original)
            binding = STARTUP_FINISH_BINDING_FIXTURE
            SessionPlan(directory, binding, (), False).save()
            journal_path = directory / 'watch-drain.json'
            queue = WatchQueueStore(journal_path, binding, folder, False)
            queue.initialize([])
            queue.reconcile([observe_watch_source(source, STARTUP_FINISH_CUTOFF_FIXTURE)])
            queue.force_finish(STARTUP_FINISH_CUTOFF_FIXTURE)
            before = journal_path.read_bytes()

            with mock.patch.object(watcher_desktop.watcher_state, 'CONFIG_DIR', profile):
                capture = watcher_desktop.DesktopCapture(
                    mock.Mock(), mock.Mock(), mock.Mock(), mock.Mock(),
                )
                capture._connection = mock.Mock(return_value=(None, None, None, binding))
                capture._finish = mock.Mock()
                try:
                    with mock.patch.object(SessionPlan, 'persist_abandoned', side_effect=OSError('Fixture disk refusal.')):
                        blocked = capture.resume_pending_finish(StartupFinishIntent())
                    self.assertFalse(blocked.admitted)
                    self.assertTrue(blocked.retry_io)
                    self.assertFalse(SessionPlan.load(directory).completed)
                    self.assertEqual(before, journal_path.read_bytes())

                    recovered = capture.resume_pending_finish(StartupFinishIntent(), binding)
                    self.assertTrue(recovered.admitted)
                    self.assertTrue(SessionPlan.load(directory).abandoned)
                    self.assertEqual(before, journal_path.read_bytes())
                    self.assertEqual(original, source.read_bytes())
                    self.assertFalse(capture.resume_pending_finish(StartupFinishIntent(), binding).admitted)
                    capture._finish.assert_not_called()
                finally:
                    if capture.lease is not None:
                        capture.lease.release()

    def test_startup_finish_claim_arbitrates_cancel_order(self) -> None:
        """Fence pre-claim cancellation and retain post-claim ownership.

        Returns:
            None: Both orderings report the winner without entering I/O.
        """
        cancelled_first = StartupFinishIntent()
        self.assertTrue(cancelled_first.cancel())
        self.assertTrue(cancelled_first.is_set())
        self.assertFalse(cancelled_first.claim())

        claimed_first = StartupFinishIntent()
        self.assertTrue(claimed_first.claim())
        self.assertFalse(claimed_first.claim())
        self.assertFalse(claimed_first.cancel())
        self.assertFalse(claimed_first.is_set())

    def test_cold_linked_finish_restores_only_exact_saved_authorization(self) -> None:
        """Restore a cold saved target only after exact Finish admission.

        Returns:
            None: Exact restore reactivates the saved record; replacement and
                cancellation leave the target unselected and session closed.
        """
        issuer = 'https://gallery.example'
        binding = linked_target_binding(issuer, 17, 29)
        record = ModeRecord(
            'a' * 32, 'b' * 32, 'linked', 'c' * 64,
            issuer, 17, 'photos:upload offline_access', 29,
        )
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary) / 'flights'
            root.mkdir()
            self._make_finished_session(
                root, 'd' * 32, binding=binding, scope=record.scope or '',
            )
            candidate = inspect_startup_finish(
                root, binding, threading.Event(),
            )
            self.assertIsNotNone(candidate)

            for replacement in ('record', 'scope', 'cancel'):
                with self.subTest(replacement=replacement):
                    original_view = ModeView('linked_disconnected', record)
                    replacement_view = ModeView('linked_disconnected', record)
                    mode = mock.Mock()
                    mode.view.return_value = original_view
                    mode.select_linked = mock.Mock()
                    target = mock.Mock()
                    target.binding.return_value = binding
                    target.session.approved_scope.return_value = record.scope
                    session = mock.Mock()
                    config = watcher_configuration.DesktopConfiguration.__new__(
                        watcher_configuration.DesktopConfiguration,
                    )
                    config._target_lock = threading.RLock()
                    config.mode = mode
                    config.target = None
                    config._verify_target_change = mock.Mock()
                    cancelled = threading.Event()
                    if replacement == 'record':
                        replacement_view = ModeView(
                            'linked_disconnected',
                            ModeRecord(
                                record.profile_id, 'e' * 32, 'linked',
                                record.profile_path_hash, issuer, 17,
                                record.scope, 29,
                            ),
                        )
                    elif replacement == 'scope':
                        target.session.approved_scope.return_value = 'photos:upload'
                    elif replacement == 'cancel':
                        cancelled.set()

                    config.saved = mock.Mock(return_value=record)
                    accepted_target = target
                    with (
                        mock.patch.object(
                            watcher_configuration, 'open_saved_upload_session',
                            return_value=session,
                        ) as open_session,
                        mock.patch.object(
                            watcher_configuration, 'verify_linked_upload_target',
                            side_effect=lambda *args: (
                                mode.view.configure_mock(return_value=replacement_view)
                                if replacement == 'record' else None
                            ) or accepted_target,
                        ),
                    ):
                        if replacement == 'cancel':
                            with self.assertRaises(ValueError):
                                config.restore_capture_access(
                                    expected_record=record,
                                    expected_binding=binding,
                                    expected_scope=record.scope,
                                    cancelled=cancelled,
                                )
                            open_session.assert_not_called()
                        else:
                            with self.assertRaises(ValueError):
                                config.restore_capture_access(
                                    expected_record=record,
                                    expected_binding=binding,
                                    expected_scope=record.scope,
                                    cancelled=cancelled,
                                )
                            open_session.assert_called_once()
                        mode.select_linked.assert_not_called()
                        self.assertIsNone(config.target)
                        if replacement == 'cancel':
                            session.close.assert_not_called()
                        else:
                            session.close.assert_called_once()

            mode_view = ModeView('linked_disconnected', record)
            mode = mock.Mock()
            mode.view.return_value = mode_view
            mode.select_linked = mock.Mock()
            target = mock.Mock()
            target.binding.return_value = binding
            target.session.approved_scope.return_value = record.scope
            session = mock.Mock()
            config = watcher_configuration.DesktopConfiguration.__new__(
                watcher_configuration.DesktopConfiguration,
            )
            config._target_lock = threading.RLock()
            config.mode = mode
            config.target = None
            config._verify_target_change = mock.Mock()
            config.saved = mock.Mock(return_value=record)
            with (
                mock.patch.object(
                    watcher_configuration, 'open_saved_upload_session',
                    return_value=session,
                ),
                mock.patch.object(
                    watcher_configuration, 'verify_linked_upload_target',
                    return_value=target,
                ),
            ):
                config.restore_capture_access(
                    expected_record=record, expected_binding=binding,
                    expected_scope=record.scope,
                )
            mode.select_linked.assert_called_once_with(target, expected=mode_view)
            self.assertIs(config.target, target)

    def test_finish_journal_replacement_blocks_credential_restore(self) -> None:
        """Require the original local Finish pin before opening saved credentials.

        Returns:
            None: Changed journal scope and cancellation never reach restore;
                an ordinary legacy connection keeps its direct path.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary) / 'flights'
            root.mkdir()
            self._make_finished_session(root, 'f' * 32, scope='photos:upload')
            original = inspect_startup_finish(
                root, STARTUP_FINISH_BINDING_FIXTURE, threading.Event(),
            )
            self.assertIsNotNone(original)
            journal_path = root / ('f' * 32) / 'watch-drain.json'
            journal = WatchQueueStore.read_journal(journal_path)
            journal['scope'] = 'photos:upload offline_access'
            atomic_write_json(journal_path, journal)

            capture = watcher_desktop.DesktopCapture.__new__(
                watcher_desktop.DesktopCapture,
            )
            capture.root = root
            capture.reset_completed = False
            capture.restart_record = None
            capture.restart_saved = False
            capture._context_cleanup_failed = False
            capture._context_cleanup_due = False
            capture._context_starting = False
            capture.snapshot = lambda: SimpleNamespace(alive=False)
            capture._workspace = mock.Mock()
            capture._connection = mock.Mock(side_effect=ValueError('cold link'))
            capture.startup_finish_restore = mock.Mock()
            capture._finish = mock.Mock(return_value=True)
            capture.owner = mock.Mock()
            capture.owner.view.return_value = SimpleNamespace(state='linked_disconnected')
            intent = watcher_desktop.StartupFinishIntent(original)
            attempt = capture.resume_pending_finish(intent)
            self.assertFalse(attempt.admitted)
            capture.startup_finish_restore.assert_not_called()
            capture._finish.assert_not_called()

            cancelled = watcher_desktop.StartupFinishIntent(original)
            cancelled.cancel()
            attempt = capture.resume_pending_finish(cancelled)
            self.assertFalse(attempt.admitted)
            capture.startup_finish_restore.assert_not_called()

    def test_command_lane_rechecks_restored_finish_and_keeps_legacy_path(self) -> None:
        """Reconfirm the candidate after restore before entering Finish.

        Returns:
            None: Exact linked restoration is re-read before Finish, changed
                journal evidence vetoes Finish, and legacy retains direct flow.
        """
        issuer = 'https://gallery.example'
        binding = linked_target_binding(issuer, 17, 29)

        def capture_for(
            root: Path, connection: mock.Mock, owner_state: str,
        ) -> watcher_desktop.DesktopCapture:
            """Build only the native command owner dependencies for this case.

            Args:
                root (Path): Isolated flight workspace with one durable Finish.
                connection (mock.Mock): Ordered outcomes for the command.
                owner_state (str): Initial saved mode state.
            Returns:
                watcher_desktop.DesktopCapture: Real command with mocked effects.
            """
            capture = watcher_desktop.DesktopCapture.__new__(
                watcher_desktop.DesktopCapture,
            )
            capture.root = root
            capture.reset_completed = False
            capture.restart_record = None
            capture.restart_saved = False
            capture._context_cleanup_failed = False
            capture._context_cleanup_due = False
            capture._context_starting = False
            capture.snapshot = lambda: SimpleNamespace(alive=False)
            capture._workspace = mock.Mock()
            capture._connection = connection
            capture._finish = mock.Mock(return_value=True)
            capture.owner = mock.Mock()
            capture.owner.view.return_value = SimpleNamespace(state=owner_state)
            capture.target = mock.Mock(return_value=None)
            return capture

        with tempfile.TemporaryDirectory() as temporary:
            linked_root = Path(temporary) / 'linked-flights'
            linked_root.mkdir()
            self._make_finished_session(
                linked_root, '1' * 32, binding=binding,
                scope='photos:upload offline_access',
            )
            linked_candidate = inspect_startup_finish(
                linked_root, binding, threading.Event(),
            )
            assert linked_candidate is not None
            linked_target = mock.Mock()
            linked_target.binding.return_value = binding
            linked_target.session.approved_scope.return_value = linked_candidate.scope
            linked_connection = mock.Mock(side_effect=(
                ValueError('cold linked target'),
                (None, None, linked_target, binding),
            ))
            linked_capture = capture_for(
                linked_root, linked_connection, 'linked_disconnected',
            )
            linked_capture.target.return_value = linked_target

            def restored(
                candidate: StartupFinishCandidate, cancelled: threading.Event,
            ) -> None:
                """Simulate the authorized native verification boundary.

                Args:
                    candidate (StartupFinishCandidate): Exact durable Finish pin.
                    cancelled (threading.Event): Command cancellation signal.
                Returns:
                    None: The saved linked target becomes active.
                """
                self.assertEqual(linked_candidate, candidate)
                self.assertFalse(cancelled.is_set())
                linked_capture.owner.view.return_value = SimpleNamespace(
                    state='linked_active',
                )

            linked_capture.startup_finish_restore = mock.Mock(side_effect=restored)
            with mock.patch.object(
                watcher_desktop, 'inspect_startup_finish',
                wraps=inspect_startup_finish,
            ) as inspect_again:
                attempt = linked_capture.resume_pending_finish(
                    StartupFinishIntent(linked_candidate),
                )
            self.assertTrue(attempt.admitted)
            self.assertEqual(2, inspect_again.call_count)
            linked_capture._finish.assert_called_once()

            replaced_root = Path(temporary) / 'replaced-flights'
            replaced_root.mkdir()
            self._make_finished_session(
                replaced_root, '2' * 32, binding=binding,
                scope='photos:upload offline_access',
            )
            replaced_candidate = inspect_startup_finish(
                replaced_root, binding, threading.Event(),
            )
            assert replaced_candidate is not None
            replaced_target = mock.Mock()
            replaced_target.binding.return_value = binding
            replaced_target.session.approved_scope.return_value = replaced_candidate.scope
            replaced_connection = mock.Mock(side_effect=(
                ValueError('cold linked target'),
                (None, None, replaced_target, binding),
            ))
            replaced_capture = capture_for(
                replaced_root, replaced_connection, 'linked_disconnected',
            )
            replaced_capture.target.return_value = replaced_target

            def changed_during_restore(
                candidate: StartupFinishCandidate, cancelled: threading.Event,
            ) -> None:
                """Replace durable authority before the command recheck.

                Args:
                    candidate (StartupFinishCandidate): Exact durable Finish pin.
                    cancelled (threading.Event): Command cancellation signal.
                Returns:
                    None: The changed journal will fail the post-restore check.
                """
                self.assertEqual(replaced_candidate, candidate)
                self.assertFalse(cancelled.is_set())
                journal_path = replaced_root / candidate.session_id / 'watch-drain.json'
                journal = WatchQueueStore.read_journal(journal_path)
                journal['scope'] = 'photos:upload'
                atomic_write_json(journal_path, journal)
                replaced_capture.owner.view.return_value = SimpleNamespace(
                    state='linked_active',
                )

            replaced_capture.startup_finish_restore = mock.Mock(
                side_effect=changed_during_restore,
            )
            replaced_attempt = replaced_capture.resume_pending_finish(
                StartupFinishIntent(replaced_candidate),
            )
            self.assertFalse(replaced_attempt.admitted)
            replaced_capture._finish.assert_not_called()

            legacy_root = Path(temporary) / 'legacy-flights'
            legacy_root.mkdir()
            self._make_finished_session(
                legacy_root, '3' * 32, scope='',
            )
            legacy_candidate = inspect_startup_finish(
                legacy_root, STARTUP_FINISH_BINDING_FIXTURE, threading.Event(),
            )
            legacy_connection = mock.Mock(return_value=(
                None, None, None, STARTUP_FINISH_BINDING_FIXTURE,
            ))
            legacy_capture = capture_for(
                legacy_root, legacy_connection, 'legacy',
            )
            legacy_capture.startup_finish_restore = mock.Mock()
            legacy_attempt = legacy_capture.resume_pending_finish(
                StartupFinishIntent(legacy_candidate),
            )
            self.assertTrue(legacy_attempt.admitted)
            legacy_capture.startup_finish_restore.assert_not_called()
            legacy_capture._finish.assert_called_once()
