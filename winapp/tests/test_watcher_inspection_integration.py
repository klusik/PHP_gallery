# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_watcher_inspection_integration.py
# Module Type: Regression Test
# Purpose: Keep explicit Watcher folder inspection separate from live state.
# Responsibilities:
#   - Verify inspection runs independently of queue/UI status variables.
#   - Preserve a persisted queue byte-for-byte during the magnifier workflow.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Verify the Watcher inspection action is read-only and off the Tk thread."""

import hashlib
import importlib.machinery
import importlib.util
import queue
import sys
import tempfile
import threading
import unittest
from pathlib import Path
from types import ModuleType, SimpleNamespace
from typing import Iterable
from unittest import mock

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from uploader.watcher.queue import observe_watch_source
from uploader.watcher.queue import WatchQueueStore
from uploader.watcher.workers import watcher as watcher_worker
from uploader.flight_jobs import FlightPreferences, SessionPlan, connection_binding
from uploader.mode_coordinator import GuiModeOwner, ModeConfigPort
from uploader.mode_admission import ModeView
from uploader.upload_mode import ModeRecord
from uploader.linked_upload import LinkedUploadTarget
from uploader.watcher import state as watcher_state
from uploader.watcher.ui import photos_connection as photos_connection_ui
from uploader.watcher.ui import watcher as watcher_ui


def load_main_module() -> ModuleType:
    """Load the source launcher as an importable test module.

    Returns:
        ModuleType: Main uploader module with its Tk entrypoint unstarted.
    """
    loader = importlib.machinery.SourceFileLoader(
        'gallery_inspection_integration_test',
        str(WINAPP_DIR / 'gallery_watch_upload.pyw'),
    )
    spec = importlib.util.spec_from_loader(loader.name, loader)
    if spec is None:
        raise RuntimeError('Watcher test module could not be loaded.')
    module = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = module
    loader.exec_module(module)
    return module


MAIN = load_main_module()

# Purpose: Bound Event-held filesystem startup regressions without fixed sleeps.
# Type: float. Units: seconds. Scope: deterministic startup fault injection.
# Consumers: WatcherInspectionIntegrationTests startup admission regressions.
# Rationale: Five seconds gives hosted runners scheduling margin while failing boundedly.
WATCHER_START_EVENT_TIMEOUT_SECONDS = 5.0


class WatcherInspectionIntegrationTests(unittest.TestCase):
    """Ensure the folder magnifier never mutates capture admission state."""

    def test_inspection_does_not_change_live_status_or_persisted_journal(self) -> None:
        """Run read-only inspection while forbidden status writes fail loudly.

        Returns:
            None: Findings are event-queued and journal bytes remain identical.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / 'photos'
            folder.mkdir()
            (folder / 'one.jpg').write_bytes(b'image')
            journal_path = root / 'session' / 'watch-drain.json'
            journal = WatchQueueStore(journal_path, 'a' * 64, folder, False)
            journal.initialize([])
            for index in range(81):
                path = folder / f'{index:03}.jpg'
                path.write_bytes(f'image-{index}'.encode('ascii'))
            journal.reconcile([
                observe_watch_source(folder / f'{index:03}.jpg', float(index + 1))
                for index in range(81)
            ])
            self.assertEqual(81, len(journal.items()))
            head = journal.head()
            self.assertIsNotNone(head)
            journal.update(
                head, state='uncertain', phase='transport', http_status=503,
                reason='Proxy HTTP 503; dispatch may have begun.',
            )
            before = hashlib.sha256(journal_path.read_bytes()).digest()

            class ForbiddenStatusVariable:
                """Fail if inspection touches live Watcher status controls."""

                def set(self, value: str) -> None:
                    """Reject an attempted status update.

                    Args:
                        value (str): Unexpected proposed UI value.

                    Returns:
                        None: Always raises to expose forbidden coupling.
                    """
                    raise AssertionError('Inspection changed live Watcher status.')

            app = object.__new__(MAIN.WatcherApp)
            app.watched_folder_var = SimpleNamespace(get=lambda: str(folder))
            app.watch_recursive_var = SimpleNamespace(get=lambda: False)
            app.watch_ignored_var = ForbiddenStatusVariable()
            app.watch_last_scan_var = ForbiddenStatusVariable()
            app.events = queue.Queue()
            thread_spy = SimpleNamespace(start=lambda: None)
            with mock.patch.object(watcher_worker.threading, 'Thread', return_value=thread_spy) as start:
                MAIN.WatcherApp.dry_run_watch_folder(app)
                start.assert_called_once()
                start.call_args.kwargs['target']()

                event = app.events.get_nowait()
                self.assertEqual('watch_folder_inspection_complete', event['kind'])
                self.assertEqual(82, event['payload']['supported'])
                self.assertEqual(81, len(journal.items()))
                self.assertEqual(
                    before, hashlib.sha256(journal_path.read_bytes()).digest(),
                )

                unavailable = folder.with_name('photos-unavailable')
                folder.rename(unavailable)
                MAIN.WatcherApp.dry_run_watch_folder(app)
                self.assertEqual(2, start.call_count)
                start.call_args_list[-1].kwargs['target']()
                missing = app.events.get_nowait()
                self.assertEqual('watch_folder_inspection_complete', missing['kind'])
                self.assertEqual(
                    {'folder': str(folder), 'supported': 0, 'unsupported': 0,
                     'error': 'missing'},
                    missing['payload'],
                )
                self.assertEqual(81, len(journal.items()))
                self.assertEqual(
                    before, hashlib.sha256(journal_path.read_bytes()).digest(),
                )

    def _startup_host(self, folder: Path) -> SimpleNamespace:
        """Build a constructor-free Tk host for the real startup callback.

        Args:
            folder (Path): Existing temporary folder selected in Watcher.
        Returns:
            SimpleNamespace: Host with UI boundaries stubbed and real admission
                callbacks left available for the test.
        """
        config = MAIN.WatcherConfig(
            gallery_url='https://gallery.example.test',
            api_key='fixture-key',
            watched_folder=str(folder),
            watch_recursive=False,
            delete_uploaded_files=False,
            scan_interval_seconds=0.0,
            stable_seconds=0.0,
        )
        work = SimpleNamespace(close=lambda: None)
        app = object.__new__(MAIN.WatcherApp)
        mode_view = ModeView('legacy_unmigrated', None)
        app._watcher_reset_running = False
        app._watcher_profile_invalid = False
        app._watcher_profile = None
        app._ordinary_restart_closing = False
        app._watch_start_pending = False
        app._watch_start_generation = 0
        app._watch_start_completed_generation = -1
        app._watch_start_cancel = None
        app._watch_start_thread = None
        app._watch_start_target = None
        app._watch_start_mode_work = None
        app._watch_start_stale_results = {}
        app._watch_start_result_lock = threading.Lock()
        app._watch_start_result = None
        app.worker = None
        app.manual_worker = None
        app.api_key_revoke_running = False
        app.updates = None
        app.config = config
        app.current_config = lambda: config
        app.current_watcher_config = lambda: config
        app.config_store = SimpleNamespace(
            save=lambda value: None, mode_port=lambda value: object(),
        )
        app.mode_owner = SimpleNamespace(
            save=lambda write: write(),
            acquire=lambda kind, port: work,
            view=lambda: mode_view,
            presentation_view=lambda: mode_view,
        )
        app.watched_folder_var = SimpleNamespace(get=lambda: str(folder))
        app.watch_ignored_var = SimpleNamespace(set=lambda value: None)
        app.watch_last_scan_var = SimpleNamespace(set=lambda value: None)
        status_values: list[str] = []
        log_values: list[str] = []
        app.status_var = SimpleNamespace(set=status_values.append)
        app.startup_status_values = status_values
        app.startup_log_values = log_values
        app.root = SimpleNamespace(update_idletasks=lambda: None)
        app.watcher_action_button = None
        app.watch_start_progress = None
        app.refresh_watcher_header = lambda: None
        app.refresh_watcher_action = lambda: None
        app.refresh_utc_sync = lambda: None
        app.refresh_activity_monitor_state = lambda: None
        app.refresh_revoke_button_state = lambda: None
        app.write_log = lambda message, level='info': log_values.append(
            f'{level}: {message}',
        )
        app._set_watch_start_activity = lambda active, message='': setattr(
            app, '_watch_start_pending', active,
        )
        app._save_ui_layout_now = lambda: None
        app.connection_change_allowed = lambda config, **kwargs: True
        app.flights = SimpleNamespace(
            busy=lambda: False,
            capture_watcher_start_inputs=lambda: FlightPreferences(
                recording=False, reports=False, languages=(),
            ),
            dispatch=None,
            ui_language=SimpleNamespace(get=lambda: 'en'),
            binding=lambda: connection_binding(
                'https://gallery.example.test', 'fixture-key',
            ),
            load_error='',
            lease=object(),
            pending=lambda binding: [],
            prepare_watcher_start_session=lambda *args, **kwargs: (
                threading.Thread(target=lambda: None),
                SessionPlan(
                    folder / 'session', 'a' * 64, (), False,
                ),
            ),
            accept_watcher_start_session=lambda *args, **kwargs: None,
            remember_session_state=lambda binding, state: None,
            show_recovery=lambda: None,
            show_progress=lambda: None,
        )
        app.events = queue.Queue()
        app.linking_manager = SimpleNamespace(
            _active_upload_target=None,
            linked_upload_mode_selected=lambda: False,
            linked_upload_binding=lambda: None,
            selected_upload_target=lambda: None,
            cancel_photos_watcher_start=lambda: None,
            discard_photos_watcher_target=lambda target: None,
        )
        app.simbrief_available = lambda: False
        return app

    def test_primary_start_allows_cold_binding_to_reach_async_preflight(self) -> None:
        """Route an unverified cold binding to background startup admission.

        Returns:
            None: Primary Watcher action does not misroute a cache miss to
                recovery before the asynchronous filesystem preflight runs.
        """
        app = object.__new__(MAIN.WatcherApp)
        app._watch_start_pending = False
        app._watcher_reset_running = False
        app._watcher_profile_invalid = False
        app._watcher_profile = None
        app.worker = None
        app.flights = SimpleNamespace(
            session_state=lambda: 'unverified',
            binding=lambda: connection_binding(
                'https://gallery.example.test', 'fixture-key',
            ),
        )
        app.start = mock.Mock()
        app.stop = mock.Mock()
        app.connect_watcher = mock.Mock()
        app._retry_update_continuation = mock.Mock(return_value=False)
        MAIN.WatcherApp.toggle_watcher(app)
        app.start.assert_called_once_with()
        app.flights.continue_watch = mock.Mock()
        app.flights.continue_watch.assert_not_called()

    def test_startup_filesystem_wait_is_event_held_and_cancellable(self) -> None:
        """Keep folder and linked workspace checks off Tk.

        Returns:
            None: Start returns while filesystem checks are held, exact target
                cancellation admits no worker or uncommitted configuration
                draft.
        """
        with tempfile.TemporaryDirectory() as temporary:
            folder = Path(temporary)
            entered = threading.Event()
            release = threading.Event()
            original_is_dir = Path.is_dir

            def held_is_dir(path: Path) -> bool:
                """Hold the selected-folder stat until the test releases it.

                Args:
                    path (Path): Filesystem entry whose directory bit is queried.
                Returns:
                    bool: Original directory result after explicit release.
                """
                if path == folder:
                    entered.set()
                    if not release.wait(WATCHER_START_EVENT_TIMEOUT_SECONDS):
                        raise TimeoutError('Held Watcher folder stat was not released.')
                return original_is_dir(path)

            app = self._startup_host(folder)
            with (
                mock.patch.object(
                    watcher_state, 'capture_worker_config',
                    side_effect=lambda config: config,
                ),
                mock.patch.object(
                    watcher_ui, 'capacity_handoff_overlaps', return_value=False,
                ),
                mock.patch.object(Path, 'is_dir', autospec=True, side_effect=held_is_dir),
            ):
                MAIN.WatcherApp.start(app)
                self.assertTrue(
                    entered.wait(WATCHER_START_EVENT_TIMEOUT_SECONDS),
                    msg=(f'startup did not reach held folder stat; '
                         f'status={app.startup_status_values!r}; '
                         f'logs={app.startup_log_values!r}; '
                         f'events={list(app.events.queue)!r}'),
                )
                owner = app._watch_start_thread
                self.assertIsNotNone(owner)
                MAIN.WatcherApp.start(app)
                self.assertIs(owner, app._watch_start_thread)
                with self.assertRaises(RuntimeError):
                    MAIN.WatcherApp.prepare_update_checkpoint(
                        app, '9.9.9',
                    )
                with mock.patch.object(
                    watcher_ui.runtime.messagebox, 'showwarning',
                ) as showwarning:
                    MAIN.WatcherApp.close(app, restart=True)
                    showwarning.assert_not_called()
                self.assertTrue(app._deferred_close_active)
                self.assertTrue(app._watch_start_cancel.is_set())
                self.assertTrue(owner.is_alive())
                release.set()
                owner.join(WATCHER_START_EVENT_TIMEOUT_SECONDS)
                self.assertFalse(owner.is_alive())
                event = app.events.get_nowait()
                self.assertEqual('watch_start_prepared', event['kind'])
                payload = event['payload']
                MAIN.WatcherApp.finish_watcher_start(app, payload)

            app.close = mock.Mock()
            app._resume_deferred_close_if_ready()
            app.close.assert_called_once_with(restart=True)

            self.assertFalse(app._watch_start_pending)
            self.assertIsNone(app.worker)
            self.assertIsNone(payload['worker'])
            self.assertTrue(payload['cancelled'])

        with tempfile.TemporaryDirectory() as temporary:
            folder = Path(temporary)
            entered = threading.Event()
            release = threading.Event()
            app = self._startup_host(folder)
            issuer = 'https://gallery.example.test'
            approved_scope = 'link:identity galleries:list gallery:upload'
            session = SimpleNamespace(
                can_upload=lambda: True,
                matches_issuer=lambda candidate: candidate == issuer,
                approved_scope=lambda: approved_scope,
            )
            target = LinkedUploadTarget(
                session=session, issuer=issuer, user_id=7, gallery_id=9,
                title='Fixture gallery',
            )
            record = ModeRecord(
                profile_id='1' * 32, generation='2' * 32, mode='linked',
                profile_path_hash='3' * 64, issuer=issuer, account_id=7,
                scope=approved_scope, gallery_id=9,
            )
            mode_view = ModeView('linked_active', record)
            app.mode_owner.view = lambda: mode_view
            app.mode_owner.presentation_view = lambda: mode_view
            app.flights.binding = lambda: target.binding()
            app.linking_manager._active_upload_target = target
            app.linking_manager.linked_upload_mode_selected = lambda: True
            app.linking_manager.selected_upload_target = lambda: target
            app.current_config = lambda: watcher_state.replace(
                app.config, gallery_url='https://draft.example.test',
                api_key='uncommitted draft key',
            )
            app.current_watcher_config = lambda: watcher_state.replace(
                app.config, watch_recursive=True,
            )

            def hold_profile_check(directory: Path) -> None:
                """Hold the local linked workspace check until cancellation.

                Args:
                    directory (Path): Local profile path being validated.
                Returns:
                    None: Returns after the test releases the workspace check.
                """
                entered.set()
                if not release.wait(WATCHER_START_EVENT_TIMEOUT_SECONDS):
                    raise TimeoutError('Held linked workspace check was not released.')

            with (
                mock.patch.object(
                    photos_connection_ui, 'assert_local_windows_profile',
                    side_effect=hold_profile_check,
                ),
                mock.patch.object(
                    watcher_state, 'capture_worker_config',
                    side_effect=lambda config: config,
                ) as capture_config,
            ):
                committed_config = app.config
                MAIN.WatcherApp.start(app)
                self.assertTrue(
                    entered.wait(WATCHER_START_EVENT_TIMEOUT_SECONDS),
                    msg=(f'startup did not reach held linked workspace check; '
                         f'status={app.startup_status_values!r}; '
                         f'logs={app.startup_log_values!r}; '
                         f'events={list(app.events.queue)!r}'),
                )
                owner = app._watch_start_thread
                self.assertIsNotNone(owner)
                MAIN.WatcherApp.cancel_watcher_start(app)
                self.assertTrue(app._watch_start_cancel.is_set())
                self.assertTrue(owner.is_alive())
                release.set()
                owner.join(WATCHER_START_EVENT_TIMEOUT_SECONDS)
                self.assertFalse(owner.is_alive())
                event = app.events.get_nowait()
                self.assertEqual('watch_start_prepared', event['kind'])
                payload = event['payload']
                self.assertTrue(payload['cancelled'])
                self.assertIsNone(payload['config'])
                self.assertIsNone(payload['worker'])
                MAIN.WatcherApp.finish_watcher_start(app, payload)

            self.assertIs(committed_config, app.config)
            self.assertEqual('fixture-key', app.config.api_key)
            self.assertFalse(app.config.watch_recursive)
            capture_config.assert_not_called()
            self.assertIsNone(app.worker)

        with tempfile.TemporaryDirectory() as temporary:
            app = self._startup_host(Path(temporary))
            first_setup = ModeView('first_setup', None)
            app.mode_owner.view = lambda: first_setup
            app.mode_owner.presentation_view = lambda: first_setup
            app.connect_watcher = mock.Mock()
            prepare_session = mock.Mock()
            app.flights.prepare_watcher_start_session = prepare_session
            MAIN.WatcherApp.start(app)
            owner = app._watch_start_thread
            self.assertIsNotNone(owner)
            owner.join(WATCHER_START_EVENT_TIMEOUT_SECONDS)
            self.assertFalse(owner.is_alive())
            event = app.events.get_nowait()
            payload = event['payload']
            self.assertEqual('profile_binding_unselected', payload['error_kind'])
            self.assertIsNone(payload['config'])
            self.assertIsNone(payload['worker'])
            MAIN.WatcherApp.finish_watcher_start(app, payload)
            app.connect_watcher.assert_called_once_with()
            prepare_session.assert_not_called()

    def test_cancel_after_durable_startup_receipt_never_starts_watcher(self) -> None:
        """Retain prepared intent when cancellation races a terminal receipt.

        Returns:
            None: A held queue setup completes, cancellation before Tk receipt
                prevents recorder/Watcher start, and a duplicate receipt is inert.
        """
        with tempfile.TemporaryDirectory() as temporary:
            folder = Path(temporary)
            entered = threading.Event()
            release = threading.Event()
            worker_started: list[bool] = []

            class HeldWatcher(threading.Thread):
                """Represent the prepared native worker without starting it."""

                def __init__(
                    self, config: watcher_state.WatcherConfig,
                    events: queue.Queue[dict[str, object]],
                    linked_target: LinkedUploadTarget | None,
                    *, gui_admission: tuple[GuiModeOwner, ModeConfigPort],
                ) -> None:
                    """Capture the normal constructor shape for startup admission.

                    Args:
                        config (WatcherConfig): Captured test configuration.
                        events (Queue[dict[str, object]]): Thread-safe event queue.
                        linked_target (LinkedUploadTarget | None): Optional target.
                        gui_admission (tuple[GuiModeOwner, ModeConfigPort]):
                            Captured mode owner and config port.
                    Returns:
                        None: Initializes only state used by the UI callback.
                    """
                    super().__init__(daemon=True)
                    self._linked_lease = None

                def configure_drain(
                    self, directory: Path, initial: Iterable[Path] | None,
                ) -> None:
                    """Hold journal setup until explicit test release.

                    Args:
                        directory (Path): Prepared capture directory.
                        initial (Iterable[Path] | None): Initial accepted paths,
                            or None to capture the initial boundary in the worker.
                    Returns:
                        None: Returns only after the Event is released.
                    """
                    entered.set()
                    if not release.wait(WATCHER_START_EVENT_TIMEOUT_SECONDS):
                        raise TimeoutError('Held Watcher journal was not released.')

                def start(self) -> None:
                    """Record any forbidden physical start attempt.

                    Returns:
                        None: Marks a start that cancellation must prevent.
                    """
                    worker_started.append(True)

            app = self._startup_host(folder)
            plan = SessionPlan(folder / 'session', 'a' * 64, (), False)
            recorder = threading.Thread(target=lambda: None)
            app.flights.prepare_watcher_start_session = lambda *args, **kwargs: (
                recorder, plan,
            )
            accepted: list[bool] = []
            app.flights.accept_watcher_start_session = lambda *args, **kwargs: (
                accepted.append(kwargs.get('start_recorder', True)),
            )
            app.flights.remember_session_state = lambda binding, state: (
                accepted.append(state == 'pending'),
            )
            with (
                mock.patch.object(
                    watcher_state, 'capture_worker_config',
                    side_effect=lambda config: config,
                ),
                mock.patch.object(
                    watcher_ui, 'capacity_handoff_overlaps', return_value=False,
                ),
                mock.patch.object(watcher_ui, 'WatcherThread', HeldWatcher),
            ):
                MAIN.WatcherApp.start(app)
                self.assertTrue(
                    entered.wait(WATCHER_START_EVENT_TIMEOUT_SECONDS),
                    msg=(f'startup did not reach held journal setup; '
                         f'status={app.startup_status_values!r}; '
                         f'logs={app.startup_log_values!r}; '
                         f'events={list(app.events.queue)!r}'),
                )
                owner = app._watch_start_thread
                self.assertIsNotNone(owner)
                self.assertTrue(owner.is_alive())
                release.set()
                owner.join(WATCHER_START_EVENT_TIMEOUT_SECONDS)
                self.assertFalse(owner.is_alive())
                event = app.events.get_nowait()
                self.assertEqual('watch_start_prepared', event['kind'])
                recovered = MAIN.WatcherApp._take_watcher_publication_fallback(app)
                self.assertIsNotNone(recovered)
                self.assertEqual('watch_start_prepared', recovered['kind'])
                payload = recovered['payload']
                self.assertTrue(payload['queue_ready'])
                self.assertFalse(payload['cancelled'])
                MAIN.WatcherApp.cancel_watcher_start(app)
                MAIN.WatcherApp.finish_watcher_start(app, payload)
                self.assertIsNone(
                    MAIN.WatcherApp._take_watcher_publication_fallback(app),
                )
                MAIN.WatcherApp.finish_watcher_start(app, payload)

            self.assertEqual([False, True], accepted)
            self.assertEqual([], worker_started)
            self.assertIsNone(app.worker)
            self.assertFalse(app._watch_start_pending)

    def test_dead_worker_rebuilds_review_owner_for_same_journal(self) -> None:
        """Never reuse a stopped worker's released recovery leases.

        Returns:
            None: Review-only recovery resumes the original journal in a new owner.
        """
        directory = Path('C:/fixture/session')
        stale = SimpleNamespace(
            is_alive=lambda: False,
            recovery_coordinator=object(),
            drain_manifest=directory / 'watch-drain.json',
        )
        resumed = SimpleNamespace()
        scheduled: list[tuple[int, object]] = []
        calls: list[tuple[Path, bool]] = []
        app = object.__new__(MAIN.WatcherApp)
        app.worker = stale
        app.exiting = False
        app.root = SimpleNamespace(after=lambda delay, callback: scheduled.append(
            (delay, callback),
        ))
        app.write_log = lambda message, level='info': None
        app.resume_flight_photos = lambda path, review_only=False: (
            calls.append((path, review_only)) or resumed
        )
        MAIN.WatcherApp.open_watch_recovery_review(app)
        self.assertEqual([(directory, True)], calls)
        self.assertIs(resumed, app.worker)
        self.assertEqual(1, len(scheduled))
