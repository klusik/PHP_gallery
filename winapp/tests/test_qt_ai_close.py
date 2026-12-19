# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_qt_ai_close.py
# Module Type: Native Qt lifecycle regression
# Purpose: Keep Qt exit deferred while the real AI worker owns a heartbeat.
# Responsibilities:
#   - Exercise actual AI claim and heartbeat workers with deterministic barriers.
#   - Verify Qt remains responsive and exits only after terminal completion.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Verify native Qt close against a held AI claim and heartbeat."""

from collections.abc import Callable
from os import environ
from pathlib import Path
from queue import Queue
import tempfile
from threading import Event, Lock
import unittest
from unittest import mock

from native_qt_fixture import NativeQtTestCase, linux_qt_case_isolation_enabled
from uploader import http_transport
from uploader.ai import heartbeat as ai_heartbeat
from uploader.ai import worker as ai_worker
from uploader.models import JsonValue
from uploader.watcher.runtime import APP_VERSION
from uploader.watcher.state import WatcherConfig

QT_LOAD_ERROR: ImportError | OSError | None = None
try:
    from PySide6.QtCore import QEvent, QEventLoop, QTimer
    from PySide6.QtWidgets import QApplication
    from uploader.qt_application import QtWindow
    from uploader.qt_theme import apply_qt_theme
except (ImportError, OSError) as error:
    QT_LOAD_ERROR = error
    QApplication = None

# Purpose: Bound the held claim and heartbeat barriers in this native fixture.
# Type: float. Units: seconds. Scope: one Qt AI close lifecycle test.
# Consumers: QtAiWindowCloseTests and its worker/network cleanup.
# Rationale: Five seconds covers loaded native startup while failing a stuck owner.
AI_CLOSE_FIXTURE_WAIT_SECONDS = 5.0
# Purpose: Yield between Qt event-loop responsiveness observations.
# Type: int. Units: milliseconds. Scope: one Qt AI close lifecycle test.
# Consumers: QtAiWindowCloseTests.wait_for.
# Rationale: 25 ms checks timer progress without a busy loop.
AI_CLOSE_EVENT_POLL_MS = 25


@unittest.skipIf(
    QApplication is None and environ.get('PHP_GALLERY_REQUIRE_QT') != '1',
    'Optional Qt source dependencies are absent.',
)
class QtAiWindowCloseTests(NativeQtTestCase):
    """Run one isolated native scene with the actual AI transport owners."""

    @classmethod
    def setUpClass(cls) -> None:
        """Create the QApplication in the fixture-owned native child.

        Returns:
            None: The canonical fixture owns process isolation and test reporting.
        Raises:
            AssertionError: Required hosted Qt dependencies are unavailable.
        """
        if QApplication is None:
            raise AssertionError('The hosted Qt dependency set could not be loaded.') from QT_LOAD_ERROR
        if cls.delegate_native_cases():
            return
        cls.application = QApplication.instance() or QApplication([])
        cls.application.setQuitOnLastWindowClosed(False)
        apply_qt_theme(cls.application)

    @classmethod
    def tearDownClass(cls) -> None:
        """Release Qt application resources after the exact native case.

        Returns:
            None: Deletes deferred widgets. An isolated Linux child lets the
                interpreter retire the application.
        """
        if cls._native_report is not None:
            return
        application = cls.application
        application.closeAllWindows()
        application.sendPostedEvents(None, QEvent.Type.DeferredDelete.value)
        if linux_qt_case_isolation_enabled():
            application.quit()
            return
        application.shutdown()
        cls.application = None

    def setUp(self) -> None:
        """Add owner cleanup after each real Qt worker case.

        Returns:
            None: The test's barriers release before native widget teardown.
        """
        super().setUp()
        if self._native_report is None:
            self.addCleanup(self._close_owned_windows)

    def _close_owned_windows(self) -> None:
        """Close fixture-owned Qt windows after their workers have drained.

        Returns:
            None: Dispatches deferred widget deletion on the GUI thread.
        Raises:
            RuntimeError: A Qt window refused cleanup after its owners ended.
        """
        if self._native_report is not None:
            return
        for widget in tuple(self.application.topLevelWidgets()):
            if isinstance(widget, QtWindow):
                if not widget._shutdown_done:
                    widget.exit_window()
                if not widget._shutdown_done:
                    raise RuntimeError('A Qt AI fixture window remained active.')
            else:
                widget.close()
            widget.deleteLater()
        self.application.sendPostedEvents(None, QEvent.Type.DeferredDelete.value)

    def wait_for(self, condition: Callable[[], bool]) -> None:
        """Run Qt event turns until the requested worker/UI state is current.

        Args:
            condition (Callable[[], bool]): State predicate observed on GUI thread.
        Returns:
            None: Returns after the condition becomes true.
        Raises:
            AssertionError: The condition did not become true before the bound.
        """
        if condition():
            return
        loop = QEventLoop()
        observer = QTimer()
        observer.setInterval(AI_CLOSE_EVENT_POLL_MS)
        observer.timeout.connect(lambda: loop.quit() if condition() else None)
        deadline = QTimer()
        deadline.setSingleShot(True)
        deadline.timeout.connect(loop.quit)
        deadline.start(int(AI_CLOSE_FIXTURE_WAIT_SECONDS * 1000))
        observer.start()
        loop.exec()
        observer.stop()
        deadline.stop()
        self.assertTrue(condition())

    def test_close_waits_for_real_ai_heartbeat_and_claim_completion(self) -> None:
        """Defer Qt exit until the held claim and its heartbeat physically finish.

        Returns:
            None: The real AI owner keeps the claim and heartbeat active during
                close, then acknowledges exactly once before Qt exits.
        """
        claim_started = Event()
        heartbeat_entered = Event()
        release_heartbeat = Event()
        completion_entered = Event()
        release_completion = Event()
        state_lock = Lock()
        claim_active = Event()
        completion_payloads: list[dict[str, JsonValue]] = []
        heartbeat_payloads: list[dict[str, JsonValue]] = []
        workers: list[ai_worker.AIAnalysisWorkerThread] = []
        heartbeats: list[ai_heartbeat.PeriodicAIHeartbeat] = []
        mode_work = mock.Mock()
        mode_owner = mock.Mock()
        mode_owner.acquire.return_value = mode_work
        mode_port = mock.Mock()
        config = WatcherConfig(
            gallery_url='https://gallery.example.test',
            api_key='fixture-only-key', ai_worker_enabled=True,
        )
        job: dict[str, JsonValue] = {
            'job_id': 7,
            'claim_token': 'fixture-claim-token',
            'image': {'filename': 'fixture.jpg', 'mime_type': 'image/jpeg'},
        }

        def fake_post_json(
            _url: str,
            _key: str,
            payload: dict[str, JsonValue],
            timeout_seconds: float = http_transport.DEFAULT_TIMEOUT_SECONDS,
            before_request: Callable[[], None] | None = None,
        ) -> dict[str, JsonValue]:
            """Hold the real worker's heartbeat and final response independently.

            Args:
                _url (str): Synthetic Gallery endpoint supplied by the worker.
                _key (str): Fixture key supplied by the real AI worker.
                payload (dict[str, JsonValue]): Actual AI action and claim fields.
                timeout_seconds (float): Existing transport timeout argument.
                before_request (Callable[[], None] | None): Worker admission check.
            Returns:
                dict[str, JsonValue]: Synthetic accepted claim or terminal reply.
            Raises:
                TimeoutError: A bounded fixture barrier was not released.
            """
            del timeout_seconds
            if before_request is not None:
                before_request()
            action = payload.get('action')
            if action == 'ai_claim_status':
                raise http_transport.LegacyAIClaimRecoveryUnsupported(400)
            if action == 'ai_next_job':
                with state_lock:
                    claim_active.set()
                claim_started.set()
                return {'job': job}
            if action == 'ai_heartbeat':
                with state_lock:
                    heartbeat_payloads.append(dict(payload))
                heartbeat_entered.set()
                if not release_heartbeat.wait(AI_CLOSE_FIXTURE_WAIT_SECONDS):
                    raise TimeoutError('AI heartbeat fixture barrier expired.')
                return {'ok': True, 'job_id': 7}
            if action == 'ai_complete':
                completion_entered.set()
                if not release_completion.wait(AI_CLOSE_FIXTURE_WAIT_SECONDS):
                    raise TimeoutError('AI completion fixture barrier expired.')
                with state_lock:
                    completion_payloads.append(dict(payload))
                    claim_active.clear()
                return {'ok': True, 'job_id': 7, 'status': 'succeeded'}
            raise AssertionError(f'Unexpected AI request action: {action!r}')

        def fake_asset_download(
            _url: str,
            _key: str,
            fields: dict[str, str],
            target_path: Path,
            timeout_seconds: float = http_transport.DEFAULT_TIMEOUT_SECONDS,
            before_request: Callable[[], None] | None = None,
        ) -> tuple[str, int]:
            """Supply one assigned asset only after its real heartbeat is active.

            Args:
                _url (str): Synthetic Gallery endpoint supplied by the worker.
                _key (str): Fixture key supplied by the real AI worker.
                fields (dict[str, str]): Exact server-assigned asset request.
                target_path (Path): Temporary file owned by the AI worker.
                timeout_seconds (float): Existing transport timeout argument.
                before_request (Callable[[], None] | None): Worker admission check.
            Returns:
                tuple[str, int]: Synthetic MIME type and exact written byte count.
            Raises:
                TimeoutError: The real heartbeat did not reach its held request.
                AssertionError: The worker requested a different asset claim.
            """
            del timeout_seconds
            if before_request is not None:
                before_request()
            if fields != {'action': 'ai_asset', 'job_id': '7',
                          'claim_token': 'fixture-claim-token'}:
                raise AssertionError('Unexpected AI asset request fields.')
            if not heartbeat_entered.wait(AI_CLOSE_FIXTURE_WAIT_SECONDS):
                raise TimeoutError('AI heartbeat did not enter before its asset.')
            data = b'fixture image bytes'
            target_path.write_bytes(data)
            return 'image/jpeg', len(data)

        class FixtureAnalyzer:
            """Return deterministic internal metadata for the claimed asset."""

            def __init__(self, _config: WatcherConfig) -> None:
                """Accept the exact worker configuration without local inference.

                Args:
                    _config (WatcherConfig): Real worker configuration snapshot.
                Returns:
                    None: The test replaces only the optional analyzer provider.
                """
                return None

            def analyze(
                self, image_path: Path, image_job: dict[str, JsonValue],
            ) -> tuple[dict[str, JsonValue], str]:
                """Return stable metadata while preserving the worker call chain.

                Args:
                    image_path (Path): Temporary assigned asset path.
                    image_job (dict[str, JsonValue]): Exact server job envelope.
                Returns:
                    tuple[dict[str, JsonValue], str]: Internal metadata and text.
                Raises:
                    AssertionError: The worker lost its assigned image bytes.
                """
                if not image_path.is_file() or image_job.get('job_id') != 7:
                    raise AssertionError('AI analyzer received the wrong job.')
                return {'fixture': True}, 'fixture analysis'

        def create_heartbeat(
            upload_url: str,
            api_key: str,
            job_id: int,
            claim_token: str,
            lease_seconds: int,
            progress_callback: Callable[[], tuple[int, str]],
            emit: Callable[[str, str], None],
            before_request: Callable[[], None] | None = None,
            terminal_event: Event | None = None,
            uncertain_event: Event | None = None,
        ) -> ai_heartbeat.PeriodicAIHeartbeat:
            """Construct the production heartbeat with an immediate first tick.

            Args:
                upload_url (str): Existing worker endpoint.
                api_key (str): Existing worker credential.
                job_id (int): Claimed Gallery job ID.
                claim_token (str): Exact server-issued claim token.
                lease_seconds (int): Current server lease request.
                progress_callback (Callable[[], tuple[int, str]]): Worker snapshot.
                emit (Callable[[str, str], None]): Existing status event callback.
                before_request (Callable[[], None] | None): Worker mode checkpoint.
                terminal_event (Event | None): Shared terminal refusal signal.
                uncertain_event (Event | None): Shared uncertain-claim fence.
            Returns:
                PeriodicAIHeartbeat: Real heartbeat thread with no interval delay.
            """
            heartbeat = ai_heartbeat.PeriodicAIHeartbeat(
                upload_url, api_key, job_id, claim_token, lease_seconds,
                progress_callback, emit, before_request, terminal_event,
                uncertain_event,
            )
            # Only the first tick needs to run immediately before it is held.
            heartbeat.interval = 0.0
            heartbeats.append(heartbeat)
            return heartbeat

        def create_worker(
            events: Queue[tuple[str, str]],
        ) -> ai_worker.AIAnalysisWorkerThread:
            """Prepare the actual AI worker with its captured GUI mode owner.

            Args:
                events (Queue[tuple[str, str]]): Bounded Qt status event FIFO.
            Returns:
                AIAnalysisWorkerThread: Unstarted real worker for this test.
            """
            worker = ai_worker.AIAnalysisWorkerThread(
                config, events, (mode_owner, mode_port),
            )
            workers.append(worker)
            return worker

        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(
                Path(folder), APP_VERSION, '', config.activity_history_limit, False,
                ai_factory=create_worker,
            )
            self.addCleanup(self._close_one_window, window)
            try:
                with mock.patch.object(
                    ai_worker, 'ai_worker_id', return_value='fixture-worker',
                ), mock.patch.object(
                    ai_worker, 'PeriodicAIHeartbeat', side_effect=create_heartbeat,
                ), mock.patch.object(
                    ai_worker, 'AIImageAnalyzer', FixtureAnalyzer,
                ), mock.patch.object(
                    ai_worker, 'AIClaimJournal',
                    return_value=mock.Mock(load=mock.Mock(return_value=None)),
                ), mock.patch.object(
                    http_transport, 'post_json', side_effect=fake_post_json,
                ), mock.patch.object(
                    http_transport, 'post_binary_to_file', side_effect=fake_asset_download,
                ):
                    window.show()
                    window.ai.start()
                    self.wait_for(lambda: (
                        claim_started.is_set() and heartbeat_entered.is_set()
                    ))
                    worker = workers[0]
                    heartbeat = heartbeats[0]
                    self.assertTrue(worker.is_alive())
                    self.assertTrue(heartbeat.is_alive())
                    with state_lock:
                        self.assertTrue(claim_active.is_set())
                        self.assertEqual([], completion_payloads)
                        self.assertEqual(1, len(heartbeat_payloads))
                    self.assertEqual(7, heartbeat_payloads[0]['job_id'])
                    self.assertEqual(
                        'fixture-claim-token', heartbeat_payloads[0]['claim_token'],
                    )

                    window.exit_window()
                    self.assertTrue(window._exit_after_ai)
                    self.assertTrue(window.isVisible())
                    self.assertTrue(worker.stop_event.is_set())
                    self.assertTrue(worker.is_alive())
                    self.assertTrue(heartbeat.is_alive())
                    self.assertFalse(window._shutdown_done)
                    with state_lock:
                        self.assertTrue(claim_active.is_set())
                        self.assertEqual([], completion_payloads)

                    timer_advanced = Event()
                    QTimer.singleShot(0, timer_advanced.set)
                    self.wait_for(timer_advanced.is_set)
                    self.assertTrue(window.isVisible())
                    self.assertTrue(heartbeat.is_alive())

                    heartbeat.stop()
                    release_heartbeat.set()
                    self.wait_for(completion_entered.is_set)
                    with state_lock:
                        self.assertTrue(claim_active.is_set())
                        self.assertEqual([], completion_payloads)
                    self.assertTrue(worker.is_alive())
                    self.assertFalse(heartbeat.is_alive())
                    self.assertFalse(window._shutdown_done)
                    mode_work.close.assert_not_called()

                    timer_advanced.clear()
                    QTimer.singleShot(0, timer_advanced.set)
                    self.wait_for(timer_advanced.is_set)
                    self.assertTrue(window.isVisible())

                    release_completion.set()
                    self.wait_for(lambda: window._shutdown_done)
                    worker.join(AI_CLOSE_FIXTURE_WAIT_SECONDS)
                    heartbeat.join(AI_CLOSE_FIXTURE_WAIT_SECONDS)
                    self.assertFalse(worker.is_alive())
                    self.assertFalse(heartbeat.is_alive())
                    mode_owner.acquire.assert_called_once_with('legacy', mode_port)
                    mode_work.close.assert_called_once_with()
                    with state_lock:
                        self.assertEqual(1, len(completion_payloads))
                        self.assertFalse(claim_active.is_set())
            finally:
                release_completion.set()
                release_heartbeat.set()
                for worker in workers:
                    if worker.is_alive():
                        worker.stop()
                        worker.join(AI_CLOSE_FIXTURE_WAIT_SECONDS)
                for heartbeat in heartbeats:
                    if heartbeat.is_alive():
                        heartbeat.join(AI_CLOSE_FIXTURE_WAIT_SECONDS)

    def _close_one_window(self, window: 'QtWindow') -> None:
        """Close one test-owned window after the case releases worker barriers.

        Args:
            window (QtWindow): Window created by the current isolated test.
        Returns:
            None: Requests its normal final close when no worker still owns work.
        Raises:
            RuntimeError: The window remained open after worker cleanup.
        """
        if self._native_report is not None:
            return
        if not window._shutdown_done:
            self.wait_for(lambda: not window.ai.has_work())
            window.exit_window()
        if not window._shutdown_done:
            raise RuntimeError('A Qt AI fixture window remained active.')


if __name__ == '__main__':
    unittest.main()
