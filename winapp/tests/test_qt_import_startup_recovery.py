# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_qt_import_startup_recovery.py
# Module Type: Native Qt Import recovery regression
# Purpose: Keep late verified Import recovery modeless after Qt startup.
# Responsibilities:
#   - Verify paused review stays explicit and a bound running Import recovers once.
#   - Keep the current Photos page and selection while late recovery is held.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise late paused review and armed Import recovery in the Qt shell."""

from hashlib import sha256
from pathlib import Path
import tempfile
from threading import Event, Thread, current_thread
import time
from unittest import mock

import test_qt_backend as native_backend
from uploader.flight_jobs import ImportBindings
from uploader.gui_backend_profile import GuiProfileWork, inspect_gui_profile_work
from uploader.import_commands import ImportActions, ImportEvents
from uploader.import_ui_snapshot import new_worker_generation
from uploader.models import ImportItem, ImportJob
from uploader.state_store import JobStateStore
from uploader.watcher.queue import WatchQueueStore, observe_watch_source


class _ObservableImportWorker:
    """Expose exact GUI admission without starting a network operation."""

    def __init__(self, job_id: str, started: Event) -> None:
        """Capture the requested job and its one native start observation.

        Args:
            job_id (str): Exact recovered Import identity.
            started (Event): Set once when Qt admits this prepared worker.
        Returns:
            None: Creates an unstarted, immediately settled worker double.
        """
        self.import_job_id = job_id
        self.import_generation = new_worker_generation()
        self._started = started
        self.start_count = 0

    def start(self) -> None:
        """Record the exact GUI admission without external work.

        Returns:
            None: Publishes one deterministic start observation.
        """
        self.start_count += 1
        self._started.set()

    def is_alive(self) -> bool:
        """Report that this observation worker owns no physical activity.

        Returns:
            bool: Always False after the synchronous start marker.
        """
        return False

    def latest_import_retry_health(self) -> None:
        """Report that no retry delay is active in this UI fixture.

        Returns:
            None: No live network retry is present.
        """
        return None

    def latest_import_projection(self) -> None:
        """Report no saved progress patch for this focused admission test.

        Returns:
            None: The fixture observes admission through its exact start event.
        """
        return None

    def latest_import_completion(self) -> None:
        """Report that this admission fixture owns no completed upload.

        Returns:
            None: Observing the stopped worker cannot attest an Import result.
        """
        return None


class QtImportStartupRecoveryTests(native_backend._NativeQtAppFixture):
    """Qualify late read-only Import recovery in the native shell."""

    def test_late_paused_import_appears_without_switching_pages(self) -> None:
        """Keep Photos open while a previously unavailable paused Import returns.

        Returns:
            None: One background read mounts a visible Resume for the exact
                paused job, preserves its bytes and admits no upload worker.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder).resolve()
            source = profile / 'retained.jpg'
            source_bytes = b'paused Import original fixture bytes'
            source.write_bytes(source_bytes)
            flights = profile / 'flights'
            flights.mkdir()
            binding = 'a' * 64  # Structural digest length for one saved legacy target.
            store = JobStateStore(profile / 'upload_state.json')
            job = ImportJob.create('files', 'Retained Import', 'Exact gallery')
            job.items = [ImportItem(
                'first-original', str(source), source.name, state='queued',
                size=len(source_bytes), sha256=sha256(source_bytes).hexdigest(),
            )]
            job.bytes_total = len(source_bytes)
            store.save_job(job)
            bindings = ImportBindings(flights)
            bindings.admit_job(store, job, binding)
            job.started_at = time.time()
            store.save_job(job)
            job.paused = True
            job.pause_revision = 1  # First explicit committed pause in this fixture.
            job.pause_client_thumbnails = False
            store.save_job(job, expected_pause_revision=0)
            journal_path = profile / 'import-queues' / job.id / 'watch-drain.json'
            journal_path.parent.mkdir(parents=True)
            journal = WatchQueueStore(
                journal_path, binding, profile, False, allowed_paths=(str(source),),
            )
            journal.initialize([])
            self.assertEqual(1, journal.reconcile([observe_watch_source(source, time.time())]))
            journal_bytes = journal_path.read_bytes()
            state_bytes = store.path.read_bytes()
            enter, release, heartbeat = Event(), Event(), Event()
            readers: list[Thread] = []
            admit, retry, resume = mock.Mock(), mock.Mock(), mock.Mock()
            actions = ImportActions(
                mock.Mock(), admit, retry, mock.Mock(), False, resume=resume,
            )

            def read_saved_pause() -> native_backend.RecoveredQtStartupWork:
                """Passively recheck the production FIFO when local storage returns.

                Returns:
                    RecoveredQtStartupWork: Verified pause and current Import commands.
                Raises:
                    TimeoutError: The fixture did not release its local storage read.
                """
                readers.append(current_thread())
                enter.set()
                if not release.wait(native_backend.FIXTURE_CALLBACK_WAIT_SECONDS):
                    raise TimeoutError('The fixture did not release the Import profile read.')
                work = inspect_gui_profile_work(profile, legacy_import_binding=binding)
                self.assertFalse(work.blocked)
                self.assertEqual((job.id,), work.paused_imports)
                return native_backend.RecoveredQtStartupWork(
                    work, None, actions, mock.Mock(), recovery_kind='import_review',
                )

            window = native_backend.QtWindow(
                profile, native_backend.MAIN.APP_VERSION, '', 100, False,
                import_state_unverified=True,
            )
            recovery = native_backend.QtProfileRecovery(read_saved_pause)
            # Directly constructed windows do not own run_qt's activation timer.
            # Exercise the same presentation poll throughout this native case.
            poll = native_backend.QTimer(window)
            poll.setInterval(native_backend.OBSERVATION_MS)
            poll.timeout.connect(window.observe_profile_recovery)
            try:
                window.show()
                window.show_page('photos')
                photos_page = window.tabs.currentWidget()
                self.assertIsNone(window.import_flow)
                window.continue_profile_recovery(recovery, import_review=True)
                poll.start()
                self.wait_for(enter.is_set, 'The paused Import recheck never acquired its reader.')
                native_backend.QTimer.singleShot(0, heartbeat.set)
                self.wait_for(heartbeat.is_set, 'Qt stalled during the held Import verification.')
                self.assertIs(photos_page, window.tabs.currentWidget())
                self.assertIsNone(window.import_flow)
                diagnostic = window._current_live_support_report()
                self.assertIn('Local profile recheck: paused Import, reading, age ', diagnostic)
                self.assertIn('physical read: live, next check: after the current observation', diagnostic)
                self.assertNotIn(str(source), diagnostic)

                release.set()
                self.wait_for(
                    lambda: window.import_flow is not None,
                    'The released profile did not attach its verified Import page.',
                )
                self.assertIs(photos_page, window.tabs.currentWidget())
                self.assertIsNone(window.capture)
                self.assertIsNone(self.application.activeModalWidget())
                self.assertIn('Local profile recheck: idle', window._current_live_support_report())
                window.show_page('import')
                self.wait_for(
                    lambda: window.operator.selected_import_id() == job.id
                    and window.import_flow.resume_button.isEnabled()
                    and window.import_flow.resume_button.isVisible(),
                    'The verified original pause did not reach its visible Resume control.',
                )
                self.assertEqual(1, len(readers))
                self.assertIsNot(current_thread(), readers[0])
                self.assertEqual(journal_bytes, journal_path.read_bytes())
                self.assertEqual(state_bytes, store.path.read_bytes())
                self.assertEqual(source_bytes, source.read_bytes())
                admit.assert_not_called()
                retry.assert_not_called()
                resume.assert_not_called()
            finally:
                release.set()
                poll.stop()
                recovery.close()
                window.exit_window()
                self.wait_for(lambda: window._shutdown_done)
                activity = window._activity_writer
                if activity is not None:
                    self.wait_for(
                        lambda: activity.poll_close() is not None,
                        'The closed test window still owns an Activity write.',
                    )
                writer = window._layout_writer._thread
                if writer is not None:
                    self.wait_for(
                        lambda: not writer.is_alive(),
                        'The closed test window still owns a placement write.',
                    )

    def test_late_armed_import_recovers_once_without_leaving_current_page(self) -> None:
        """Run one armed job only after its late profile proof returns.

        Returns:
            None: Held preparation leaves Qt responsive and retains the current
                page, selection, and modal state through one worker admission.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder).resolve()
            enter, release, heartbeat, started = Event(), Event(), Event(), Event()
            recovery_threads: list[Thread] = []
            job_id = 'e' * 32
            worker = _ObservableImportWorker(job_id, started)
            actions = ImportActions(
                mock.Mock(), mock.Mock(), mock.Mock(), mock.Mock(), False,
                recover=mock.Mock(),
            )

            def recover_exact(
                requested: str, _events: ImportEvents, cancelled: Event | None,
            ) -> tuple[_ObservableImportWorker, int]:
                """Hold cancellable Import preparation off the GUI thread.

                Args:
                    requested (str): Exact durable Import selected by recovery.
                    _events (ImportEvents): Existing worker event queue.
                    cancelled (Event | None): View-lifetime cancellation signal.
                Returns:
                    tuple[_ObservableImportWorker, int]: One unstarted worker.
                Raises:
                    TimeoutError: The fixture did not release its preparation.
                """
                self.assertEqual(job_id, requested)
                recovery_threads.append(current_thread())
                enter.set()
                if not release.wait(native_backend.FIXTURE_CALLBACK_WAIT_SECONDS):
                    raise TimeoutError('The fixture did not release Import recovery.')
                if cancelled is not None and cancelled.is_set():
                    return worker, 0
                return worker, 0

            actions.recover.side_effect = recover_exact
            work = GuiProfileWork(
                blocked=False,
                recoverable_imports=(job_id,),
                running_imports=(job_id,),
            )

            def read_profile() -> native_backend.RecoveredQtStartupWork:
                """Return the exact late profile observation consumed by Qt.

                Returns:
                    RecoveredQtStartupWork: One current armed Import candidate.
                """
                return native_backend.RecoveredQtStartupWork(
                    work, None, actions, mock.Mock(), recovery_kind='import_review',
                )

            window = native_backend.QtWindow(
                profile, native_backend.MAIN.APP_VERSION, '', 100, False,
                import_state_unverified=True,
            )
            recovery = native_backend.QtProfileRecovery(read_profile)
            poll = native_backend.QTimer(window)
            poll.setInterval(native_backend.OBSERVATION_MS)
            poll.timeout.connect(window.observe_profile_recovery)
            try:
                window.show()
                window.show_page('photos')
                window.photos.quick.setFocus()
                self.application.processEvents()
                page = window.tabs.currentWidget()
                focus = native_backend.QApplication.focusWidget()
                selected_job = window.operator.selected_import_id()
                window.continue_profile_recovery(recovery, import_review=True)
                poll.start()
                self.wait_for(enter.is_set, 'The late Import preparation did not start.')
                native_backend.QTimer.singleShot(0, heartbeat.set)
                self.wait_for(heartbeat.is_set, 'Qt stalled during Import preparation.')
                self.assertIs(page, window.tabs.currentWidget())
                self.assertIs(focus, native_backend.QApplication.focusWidget())
                self.assertEqual(selected_job, window.operator.selected_import_id())
                self.assertIsNone(self.application.activeModalWidget())
                self.assertEqual(1, actions.recover.call_count)

                for _attempt in range(3):
                    window.observe_profile_recovery()
                self.assertEqual(1, actions.recover.call_count)
                self.assertEqual(0, worker.start_count)

                release.set()
                self.wait_for(started.is_set, 'The exact recovered Import did not start.')
                self.assertEqual(1, worker.start_count)
                self.assertIs(page, window.tabs.currentWidget())
                self.assertIs(focus, native_backend.QApplication.focusWidget())
                self.assertEqual(selected_job, window.operator.selected_import_id())
                self.assertIsNone(self.application.activeModalWidget())
                self.assertEqual(1, actions.recover.call_count)
                self.assertTrue(recovery_threads)
                self.assertIsNot(current_thread(), recovery_threads[0])
                self.wait_for(
                    lambda: window.import_flow is not None
                    and not window.import_flow.busy(),
                    'Qt did not observe the recovered worker terminal before Exit.',
                )
            finally:
                release.set()
                poll.stop()
                recovery.close()
                window.exit_window()
                self.wait_for(lambda: window._shutdown_done)
                activity = window._activity_writer
                if activity is not None:
                    self.wait_for(
                        lambda: activity.poll_close() is not None,
                        'The closed test window still owns an Activity write.',
                    )
                writer_thread = window._layout_writer._thread
                if writer_thread is not None:
                    self.wait_for(
                        lambda: not writer_thread.is_alive(),
                        'The closed test window still owns a placement write.',
                    )

    def test_quit_withdraws_late_armed_import_before_worker_start(self) -> None:
        """Prevent a prepared but unstarted recovery from dispatching at Quit.

        Returns:
            None: Exit cancels the exact preparation generation and its late
                worker result never reaches the native start callback.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder).resolve()
            enter, release, heartbeat, started, returned = (
                Event(), Event(), Event(), Event(), Event(),
            )
            recovery_threads: list[Thread] = []
            job_id = 'f' * 32
            worker = _ObservableImportWorker(job_id, started)
            actions = ImportActions(
                mock.Mock(), mock.Mock(), mock.Mock(), mock.Mock(), False,
                recover=mock.Mock(),
            )

            def recover_exact(
                requested: str, _events: ImportEvents, _cancelled: Event | None,
            ) -> tuple[_ObservableImportWorker, int]:
                """Hold the recovered worker result until after explicit Quit.

                Args:
                    requested (str): Exact locally verified Import identity.
                    _events (ImportEvents): UI event queue for the new worker.
                    _cancelled (Event | None): Cancellable preparation fence.
                Returns:
                    tuple[_ObservableImportWorker, int]: One unstarted worker.
                Raises:
                    TimeoutError: The fixture did not release its preparation.
                """
                self.assertEqual(job_id, requested)
                recovery_threads.append(current_thread())
                enter.set()
                if not release.wait(native_backend.FIXTURE_CALLBACK_WAIT_SECONDS):
                    raise TimeoutError('The fixture did not release Import recovery.')
                returned.set()
                return worker, 0

            actions.recover.side_effect = recover_exact
            work = GuiProfileWork(
                blocked=False,
                recoverable_imports=(job_id,),
                running_imports=(job_id,),
            )
            recovery = native_backend.QtProfileRecovery(lambda: native_backend.RecoveredQtStartupWork(
                work, None, actions, mock.Mock(), recovery_kind='import_review',
            ))
            window = native_backend.QtWindow(
                profile, native_backend.MAIN.APP_VERSION, '', 100, False,
                import_state_unverified=True,
            )
            poll = native_backend.QTimer(window)
            poll.setInterval(native_backend.OBSERVATION_MS)
            poll.timeout.connect(window.observe_profile_recovery)
            try:
                window.show()
                window.continue_profile_recovery(recovery, import_review=True)
                poll.start()
                self.wait_for(enter.is_set, 'The late Import preparation did not start.')
                native_backend.QTimer.singleShot(0, heartbeat.set)
                self.wait_for(heartbeat.is_set, 'Qt stalled during Import preparation.')
                window.exit_window()
                self.wait_for(lambda: window._shutdown_done, 'Qt did not complete explicit Quit.')
                release.set()
                self.wait_for(returned.is_set, 'The held worker result did not return.')
                if recovery_threads:
                    self.wait_for(
                        lambda: not recovery_threads[0].is_alive(),
                        'The cancelled Import preparation did not retire.',
                    )
                self.assertEqual(0, worker.start_count)
                self.assertEqual(1, actions.recover.call_count)
                self.assertIsNone(self.application.activeModalWidget())
            finally:
                release.set()
                poll.stop()
                recovery.close()
                if not window._shutdown_done:
                    window.exit_window()
                    self.wait_for(lambda: window._shutdown_done)
                activity = window._activity_writer
                if activity is not None:
                    self.wait_for(
                        lambda: activity.poll_close() is not None,
                        'The closed test window still owns an Activity write.',
                    )
                writer_thread = window._layout_writer._thread
                if writer_thread is not None:
                    self.wait_for(
                        lambda: not writer_thread.is_alive(),
                        'The closed test window still owns a placement write.',
                    )
