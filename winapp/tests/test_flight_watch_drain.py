# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_flight_watch_drain.py
# Module Type: Regression Test
# Purpose: Verify durable Stop admission and safe recovery of accepted photographs.
# Responsibilities:
#   - Exercise the real .pyw watcher with isolated folders and upload-state files.
#   - Prevent unresolved photo queues from being treated as safe key revocation.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise the actual watcher queue without opening Tk or using a Gallery."""

import importlib.machinery
import importlib.util
import hashlib
import json
import logging
import queue
import sys
import tempfile
import threading
import time
import unittest
from watcher_test_support import initialize_watcher_fixture
from pathlib import Path
from types import ModuleType, SimpleNamespace
from typing import Iterator
from unittest import mock

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from uploader.flight_workflow import FinalizationWorker
from uploader import flight_recorder as flight_recorder_module
from uploader import flight_workflow
from uploader.flight_recorder import FlightRecorder
from uploader.flight_data import FlightSample
from uploader.flight_jobs import (
    FlightPreferences, SessionPlan, WorkspaceLease, connection_binding, pending_sessions,
    read_document,
)
from uploader.linked_upload import LinkedUploadTarget
from uploader import http_transport
from uploader.mode_admission import ModeView
from uploader.models import ImportItem, ImportJob
from uploader import discovery as watch_discovery
from uploader.watcher.workers import common as watch_common
from uploader.watcher.workers import watcher as watcher_worker
from uploader.watcher.ui import watcher as watcher_ui
from uploader.watcher.ui.settings import shutdown as watcher_shutdown
from uploader.watcher import state as watcher_state
from uploader.watcher import desktop as watcher_desktop
from uploader.watcher import queue as watcher_queue
from uploader.watcher.queue import WatchQueueStore, observe_watch_source
from uploader.watcher.capture_session import (
    CaptureEvent, CaptureEvents, start_capture_recorder,
    suppress_empty_capture_reports,
)
from uploader.watcher.profile import (
    WATCHER_PREFERENCE_TYPES, WatcherProfile,
    arm_active_capture_scope, record_capacity_handoff,
)
from uploader.simconnect_location import SimCameraLocation, SimConnectLocationClient

# Purpose: Bound completion of the synthetic initial-folder worker.
# Type: float. Units: seconds. Scope: bounded watcher lifecycle regressions.
# Consumers: startup, continuation and liveness worker regressions.
# Rationale: Three seconds expose a stuck worker without hanging discovery.
PREPARATION_WAIT_SECONDS = 3.0

# Purpose: Bound the held native-close report dependency regression.
# Type: float. Units: seconds. Scope: one report finalization fixture.
# Consumers: WatchDrainTests.test_report_finish_waits_for_real_recorder_checkpoint.
# Rationale: Deterministic owner barriers should fail promptly rather than hang CI.
REPORT_CHECKPOINT_FIXTURE_WAIT_SECONDS = 3.0

# Purpose: Trigger the durable item-count admission refusal in one source.
# Type: int. Units: generations. Scope: one queue capacity fixture.
# Consumers: WatchDrainTests.test_item_capacity_refusal_keeps_accepted_head_eligible.
# Rationale: One admitted source makes the next observation exercise hard capacity.
WATCH_QUEUE_ITEM_CAPACITY_FIXTURE = 1

# Purpose: Give the mocked Watcher a stable configured profile port.
# Type: int. Units: TCP port. Scope: one startup-failure fixture.
# Consumers: WatchDrainTests.test_watcher_start_error_cleans_prestart_only_and_retains_live_owner.
# Rationale: A valid unprivileged port keeps the fixture independent of sockets.
WATCHER_START_FAILURE_CONFIG_PORT = 8091

# Purpose: Satisfy the real post-cutoff completion grace without sleeping.
# Type: float. Units: seconds. Scope: the synthetic Finish barrier race fixture.
# Consumers: WatchDrainTests.test_partial_scan_in_progress_cannot_complete_finished_queue.
# Rationale: A past fixture cutoff makes scan generation, not elapsed test time,
#   control the held and released completion observations.
FINISH_BARRIER_PAST_CUTOFF_SECONDS = 60.0


def load_main_module() -> ModuleType:
    """Import the .pyw entry point without running its desktop application.

    Returns:
        ModuleType: Module exposing WatcherThread, WatcherConfig,
            UploadState, and read_document.
    """
    loader = importlib.machinery.SourceFileLoader(
        "gallery_flight_watch_drain_test",
        str(WINAPP_DIR / "gallery_watch_upload.pyw"),
    )
    spec = importlib.util.spec_from_loader(loader.name, loader)
    if spec is None:
        raise RuntimeError("Could not create the uploader source import spec.")
    module = importlib.util.module_from_spec(spec)
    loader.exec_module(module)
    return module


MAIN: ModuleType


class WatcherAppFixture(mock.Mock):
    """Supply class-dispatched Watcher helpers to a constructor-free test host."""

    _watch_start_pending = False
    _watch_start_dispatching = False
    _watch_start_cleanup_owner = None
    _watch_start_thread = None
    _watch_start_result = None
    _watch_start_mode_work = None
    _watch_start_stale_results = None
    _watcher_key_checking = False

    def watcher_reset_blocked(self) -> bool:
        """Use the production reset fence for contextual resume checks.

        Returns:
            bool: Whether reset state blocks new Watcher work.
        """
        return MAIN.WatcherApp.watcher_reset_blocked(self)

    def _watcher_start_owner_retained(self) -> bool:
        """Use the production predicate for physically retained preparation.

        Returns:
            bool: Whether Watcher startup work remains owned.
        """
        return MAIN.WatcherApp._watcher_start_owner_retained(self)

    def _watcher_connection_selected(self) -> bool:
        """Use the production saved-target binding predicate.

        Returns:
            bool: Whether this host still selects its captured Watcher target.
        """
        return MAIN.WatcherApp._watcher_connection_selected(self)

    def _show_watch_start_blocker(self, message: str) -> None:
        """Use the production feedback owner for a constructor-free app.

        Args:
            message (str): Localized reason the Watcher cannot start yet.

        Returns:
            None: Leaves the existing startup admission state intact.
        """
        return MAIN.WatcherApp._show_watch_start_blocker(self, message)


class WatchDrainTests(unittest.TestCase):
    """Keep accepted photograph work durable across Stop, errors and restart."""

    def test_start_manual_upload_defers_missing_source_probe_to_worker(self) -> None:
        """Avoid probing every accepted original from the Tk Start callback.

        Returns:
            None: The exact recoverable path reaches the existing worker owner,
                which performs source verification off the event loop.
        """
        with tempfile.TemporaryDirectory() as temporary:
            source = Path(temporary) / 'missing-original.jpg'
            item = ImportItem(
                id='fixture-item', path=str(source), source_label=str(source),
                state='failed_retryable',
            )
            job = ImportJob(
                id='fixture-job', source_kind='files', source_label=str(source),
                target_gallery_label='Fixture gallery', items=[item],
            )
            config = watcher_state.WatcherConfig()
            config.gallery_url = 'https://gallery.example.test/index.php'
            config.api_key = 'fixture-key'
            app = WatcherAppFixture()
            app._ordinary_restart_closing = False
            app.updates = None
            app.api_key_revoke_running = False
            app.manual_worker = None
            app.preflight_worker = None
            app._import_detail_request = None
            app.current_job = job
            app.current_config.return_value = config
            app.capture_linked_target.return_value = None
            app.connection_change_allowed.return_value = True
            app._save_owned_config.return_value = config
            app.config = config
            app.flights.session_state.return_value = 'idle'
            app.manual_local_thumbnails_var.get.return_value = False
            original_is_file = Path.is_file

            def reject_gui_probe(path: Path) -> bool:
                """Fail if the Tk action touches its selected original.

                Args:
                    path (Path): Filesystem entry whose kind is requested.
                Returns:
                    bool: Original result for unrelated paths.
                """
                if path == source:
                    raise AssertionError('Tk probed the import source.')
                return original_is_file(path)

            with mock.patch.object(
                Path, 'is_file', autospec=True, side_effect=reject_gui_probe,
            ):
                MAIN.WatcherApp.start_manual_upload(app)

            app.launch_manual_job.assert_called_once_with(
                job, [source], config, None,
            )

    def test_start_manual_upload_reports_live_restart_update_and_detail_fences(self) -> None:
        """Explain each live Start refusal in the Import status surface.

        Returns:
            None: Restart checkpoint, updater and pending detail owners each
                give the operator a localized next action without starting work.
        """
        cases = (
            (
                True, None, None,
                'Wait for the Watcher restart checkpoint to finish.',
            ),
            (
                False, mock.Mock(blocked=mock.Mock(return_value=True)), None,
                'An update operation is still in progress.',
            ),
            (
                False, None, (1, 'job-id', 'selected'),
                'Import details are still loading. Wait for them to finish before starting the upload.',
            ),
        )
        for restart_closing, updates, detail_request, message in cases:
            with self.subTest(message=message):
                app = WatcherAppFixture()
                app._ordinary_restart_closing = restart_closing
                app.updates = updates
                app._import_detail_request = detail_request
                app.api_key_revoke_running = False
                app.manual_worker = None
                app.preflight_worker = None
                app.manual_status_var = mock.Mock()
                MAIN.WatcherApp.start_manual_upload(app)
                app.manual_status_var.set.assert_called_once_with(
                    watcher_ui.gettext(message),
                )
                app.launch_manual_job.assert_not_called()

    def test_recoverable_import_review_defers_missing_source_probe_to_worker(self) -> None:
        """Keep missing recovered originals visible without Tk filesystem reads.

        Returns:
            None: Explicit recovery review retains the accepted path and leaves
                its physical availability check to the existing Import worker.
        """
        with tempfile.TemporaryDirectory() as temporary:
            source = Path(temporary) / 'missing-recovered.jpg'
            item = ImportItem(
                id='recovered-item', path=str(source), source_label=str(source),
                state='failed_retryable',
            )
            job = ImportJob(
                id='recovered-job', source_kind='files', source_label=str(source),
                target_gallery_label='Fixture gallery', items=[item],
            )
            app = WatcherAppFixture()
            app.exiting = False
            app.current_job = None
            app.job_store.recoverable_jobs.return_value = [job]
            app.manual_selection_var = mock.Mock()
            app.render_preflight_plan = mock.Mock()
            app.select_tab = mock.Mock()
            app.write_log = mock.Mock()
            original_is_file = Path.is_file

            def reject_gui_probe(path: Path) -> bool:
                """Fail if recovery review probes its accepted original.

                Args:
                    path (Path): Filesystem entry whose kind is requested.
                Returns:
                    bool: Original result for unrelated paths.
                """
                if path == source:
                    raise AssertionError('Tk probed the recovered source.')
                return original_is_file(path)

            with (
                mock.patch.object(
                    Path, 'is_file', autospec=True, side_effect=reject_gui_probe,
                ),
                mock.patch.object(
                    watcher_ui.runtime.messagebox, 'askyesno', return_value=True,
                ),
            ):
                MAIN.WatcherApp.offer_recoverable_jobs(app)

            self.assertEqual([source], app.manual_paths)
            self.assertEqual(job, app.current_job)
            app.render_preflight_plan.assert_called_once()
            app.select_tab.assert_called_once_with('import')

    def test_open_watched_folder_keeps_filesystem_wait_off_tk(self) -> None:
        """Keep a slow selected-folder stat outside the Tk callback.

        Returns:
            None: The action returns while its filesystem owner is held, then
                opens the exact folder and queues one terminal result.
        """
        with tempfile.TemporaryDirectory() as temporary:
            folder = Path(temporary)
            entered = threading.Event()
            release = threading.Event()
            original_is_dir = Path.is_dir
            app = WatcherAppFixture()
            app.watched_folder_var.get.return_value = str(folder)
            app.events = queue.Queue()
            app._watch_folder_open_generation = 0
            app._watch_folder_open_thread = None
            app._watch_folder_open_cancel = None

            def held_is_dir(path: Path) -> bool:
                """Hold only the selected directory check until released.

                Args:
                    path (Path): Filesystem entry whose kind is requested.
                Returns:
                    bool: Real directory result after explicit release.
                """
                if path == folder:
                    entered.set()
                    if not release.wait(PREPARATION_WAIT_SECONDS):
                        raise TimeoutError('Held folder check was not released.')
                return original_is_dir(path)

            with (
                mock.patch.object(
                    Path, 'is_dir', autospec=True, side_effect=held_is_dir,
                ),
                mock.patch.object(
                    watcher_state.os, 'startfile', create=True,
                ) as startfile,
            ):
                MAIN.WatcherApp.open_watched_folder(app)
                self.assertTrue(entered.wait(PREPARATION_WAIT_SECONDS))
                owner = app._watch_folder_open_thread
                self.assertIsNotNone(owner)
                self.assertTrue(owner.is_alive())
                release.set()
                assert owner is not None
                owner.join(PREPARATION_WAIT_SECONDS)
                self.assertFalse(owner.is_alive())
                startfile.assert_called_once_with(str(folder))

            event = app.events.get_nowait()
            self.assertEqual('watch_folder_open_complete', event['kind'])
            self.assertFalse(event['payload']['missing'])
            self.assertEqual('', event['payload']['error'])

    def test_open_watched_folder_cancels_stale_selection(self) -> None:
        """Avoid opening a previous folder after the selected path changes.

        Returns:
            None: Changing the selection while fallback resolution is held
                prevents the browser side effect and drops stale completion.
        """
        with tempfile.TemporaryDirectory() as temporary:
            folder = Path(temporary)
            entered = threading.Event()
            release = threading.Event()
            original_resolve = Path.resolve
            app = WatcherAppFixture()
            app.watched_folder_var.get.return_value = str(folder)
            app.watch_folder_display_var = mock.Mock()
            app.events = queue.Queue()
            app._watch_folder_open_generation = 0
            app._watch_folder_open_thread = None
            app._watch_folder_open_cancel = None

            def held_resolve(
                path: Path, strict: bool = False,
            ) -> Path:
                """Hold fallback URL resolution until its owner is fenced.

                Args:
                    path (Path): Captured folder being resolved.
                    strict (bool): Whether the underlying resolve requires existence.
                Returns:
                    Path: Resolved folder after explicit release.
                """
                if path == folder:
                    entered.set()
                    if not release.wait(PREPARATION_WAIT_SECONDS):
                        raise TimeoutError('Held fallback resolve was not released.')
                return original_resolve(path, strict=strict)

            with (
                mock.patch.object(
                    Path, 'resolve', autospec=True, side_effect=held_resolve,
                ),
                mock.patch.object(
                    watcher_state, 'os', SimpleNamespace(),
                ),
                mock.patch.object(watcher_shutdown.webbrowser, 'open') as browser_open,
            ):
                MAIN.WatcherApp.open_watched_folder(app)
                self.assertTrue(entered.wait(PREPARATION_WAIT_SECONDS))
                owner = app._watch_folder_open_thread
                self.assertIsNotNone(owner)
                app.watched_folder_var.get.return_value = str(folder / 'new-selection')
                MAIN.WatcherApp.update_watch_folder_display(app)
                self.assertTrue(app._watch_folder_open_cancel.is_set())
                release.set()
                assert owner is not None
                owner.join(PREPARATION_WAIT_SECONDS)
                self.assertFalse(owner.is_alive())
                browser_open.assert_not_called()

            result = app.events.get_nowait()
            self.assertEqual(result['kind'], 'watch_folder_open_complete')
            self.assertIs(result['payload']['owner'], owner)
            self.assertTrue(result['payload']['cancelled'])
            app.events.put(result)
            app.exiting = False
            app._event_drain_total_count = 0
            app._event_drain_last_count = 0
            app._take_watcher_publication_fallback = lambda: None
            MAIN.WatcherApp._drain_event_batch(app)
            self.assertIsNone(app._watch_folder_open_thread)
            self.assertIsNone(app._watch_folder_open_cancel)

    def test_open_watched_folder_start_error_retains_live_owner(self) -> None:
        """Retain an open-folder owner when Thread.start raises after entry.

        Returns:
            None: The physical filesystem owner stays supervised until it
                returns, and its terminal event remains available to Tk.
        """
        with tempfile.TemporaryDirectory() as temporary:
            folder = Path(temporary)
            entered = threading.Event()
            release = threading.Event()
            original_is_dir = Path.is_dir
            original_start = threading.Thread.start
            app = WatcherAppFixture()
            app.watched_folder_var.get.return_value = str(folder)
            app.status_var = mock.Mock()
            app.events = queue.Queue()
            app._watch_folder_open_generation = 0
            app._watch_folder_open_thread = None
            app._watch_folder_open_cancel = None

            def held_is_dir(path: Path) -> bool:
                """Hold the real folder check after its worker enters.

                Args:
                    path (Path): Filesystem entry whose folder kind is checked.
                Returns:
                    bool: Original directory status after explicit release.
                """
                if path == folder:
                    entered.set()
                    if not release.wait(PREPARATION_WAIT_SECONDS):
                        raise TimeoutError('Held folder check was not released.')
                return original_is_dir(path)

            def start_then_raise(thread: threading.Thread) -> None:
                """Raise after a real child thread has acquired physical work.

                Args:
                    thread (threading.Thread): Open-folder owner being started.
                Returns:
                    None: The child continues under the original Thread runtime.
                """
                original_start(thread)
                raise RuntimeError('Synthetic late start error.')

            with (
                mock.patch.object(
                    Path, 'is_dir', autospec=True, side_effect=held_is_dir,
                ),
                mock.patch.object(
                    watcher_state.os, 'startfile', create=True,
                ) as startfile,
                mock.patch.object(
                    threading.Thread, 'start', autospec=True,
                    side_effect=start_then_raise,
                ),
            ):
                MAIN.WatcherApp.open_watched_folder(app)
                self.assertTrue(entered.wait(PREPARATION_WAIT_SECONDS))
                owner = app._watch_folder_open_thread
                self.assertIsNotNone(owner)
                self.assertTrue(owner.is_alive())
                self.assertIsNotNone(app._watch_folder_open_cancel)
                app.status_var.set.assert_called_once_with(
                    watcher_ui.gettext(
                        'Wait for the current Watcher operation to finish.',
                    ),
                )
                release.set()
                assert owner is not None
                owner.join(PREPARATION_WAIT_SECONDS)
                self.assertFalse(owner.is_alive())
                startfile.assert_called_once_with(str(folder))

            event = app.events.get_nowait()
            self.assertEqual('watch_folder_open_complete', event['kind'])

    def test_tk_start_reports_existing_reset_restart_update_and_pending_fences(self) -> None:
        """Keep blocked Start actions visible without clearing accepted startup.

        Returns:
            None: Both Start entrypoints preserve each existing admission fence
                and show localized retry instructions for a live owner and the
                Photos contextual entry point.
        """
        cases = (
            (
                'reset', 'Wait for the current Watcher operation to finish.',
                {'_watcher_reset_running': True},
            ),
            (
                'restart', 'Wait for the Watcher restart checkpoint to finish.',
                {'_ordinary_restart_closing': True},
            ),
            (
                'update',
                'Wait for the update operation to finish before starting capture.',
                {'updates': SimpleNamespace(blocked=lambda: True)},
            ),
            (
                'pending', 'Wait for the current Watcher operation to finish.',
                {'_watch_start_pending': True},
            ),
        )
        entrypoints = ('start', '_start_watcher')
        for reason, message, overrides in cases:
            applicable = entrypoints if reason != 'pending' else ('start',)
            for entrypoint in applicable:
                with self.subTest(reason=reason, entrypoint=entrypoint):
                    app = WatcherAppFixture()
                    app._watcher_profile = None
                    app._watcher_reset_running = False
                    app._watcher_profile_invalid = False
                    app._ordinary_restart_closing = False
                    app._watch_start_pending = True
                    app.worker = None
                    app.status_var = mock.Mock()
                    app.updates = SimpleNamespace(blocked=lambda: False)
                    for name, value in overrides.items():
                        setattr(app, name, value)

                    getattr(self.main.WatcherApp, entrypoint)(app)

                    app.status_var.set.assert_called_once_with(
                        watcher_ui.gettext(message),
                    )
                    self.assertTrue(app._watch_start_pending)
                    self.assertIsNone(app.worker)

        for entrypoint in entrypoints:
            with self.subTest(reason='live_worker', entrypoint=entrypoint):
                app = WatcherAppFixture()
                app._watcher_profile = None
                app._watcher_reset_running = False
                app._watcher_profile_invalid = False
                app._ordinary_restart_closing = False
                app._watch_start_pending = False
                app._watch_start_dispatching = False
                app._watch_start_cleanup_owner = None
                app.worker = mock.Mock()
                app.worker.is_alive.return_value = True
                app.api_key_revoke_running = False
                app.status_var = mock.Mock()
                app.updates = SimpleNamespace(blocked=lambda: False)

                getattr(self.main.WatcherApp, entrypoint)(app)

                app.status_var.set.assert_called_once_with(
                    watcher_ui.gettext(
                        'Wait for the current Watcher operation to finish.',
                    ),
                )
                self.assertIsNotNone(app.worker)
                app.worker.is_alive.assert_called_once_with()

        app = WatcherAppFixture()
        app._watcher_profile = None
        app._watcher_reset_running = False
        app._watcher_profile_invalid = False
        app._watch_start_pending = True
        app.status_var = mock.Mock()
        app.updates = SimpleNamespace(blocked=lambda: False)
        app.linking_manager = mock.Mock()

        self.main.WatcherApp.open_gallery_watcher(
            app, mock.Mock(), mock.Mock(),
        )

        app.status_var.set.assert_called_with(
            watcher_ui.gettext(
                'Wait for the current Watcher operation to finish.',
            ),
        )
        app.linking_manager.start_photos_watcher.assert_not_called()

        app = WatcherAppFixture()
        app._watcher_profile = None
        app._watcher_reset_running = False
        app._watcher_profile_invalid = False
        app._ordinary_restart_closing = False
        app._watch_start_pending = False
        app._watch_start_generation = 0
        app._watch_start_cancel = None
        app.worker = None
        app.flights = SimpleNamespace(session_state=lambda: 'active')
        app.status_var = mock.Mock()
        app.updates = SimpleNamespace(blocked=lambda: False)
        app.refresh_watcher_header = mock.Mock()
        app.watcher_action_button = None
        app.watch_start_progress = None
        app._set_watch_start_activity = (
            self.main.WatcherApp._set_watch_start_activity.__get__(
                app, WatcherAppFixture,
            )
        )

        self.main.WatcherApp.open_gallery_watcher(
            app, mock.Mock(), mock.Mock(),
        )

        app.status_var.set.assert_called_with(
            watcher_ui.gettext(
                'Wait for the current Watcher operation to finish.',
            ),
        )
        self.assertFalse(app._watch_start_pending)
        self.assertIsNone(app.worker)

    def test_desktop_interrupt_uses_background_retention_publisher(self) -> None:
        """Avoid waiting on the photo journal in the capture command owner.

        Returns:
            None: The worker owns asynchronous cutoff publication while UTC and
                Flight stop independently and the desktop transition lock is free.
        """
        capture = object.__new__(watcher_desktop.DesktopCapture)
        capture.finalizer = None
        capture._worker_transition = threading.Lock()
        worker = mock.Mock()
        worker.is_alive.return_value = True
        worker.start_retained_stop_publication.return_value = True
        capture.worker = worker
        capture.utc = mock.Mock()
        capture.recorder = mock.Mock()
        capture.emit = mock.Mock()
        with mock.patch.object(
            watcher_worker, 'watch_recovery_owner_held', return_value=True,
        ):
            capture.interrupt()

        worker.start_retained_stop_publication.assert_called_once_with()
        worker.publish_retained_stop.assert_not_called()
        capture.utc.stop.assert_called_once_with()
        capture.recorder.stop.assert_called_once_with()
        self.assertTrue(capture._worker_transition.acquire(blocking=False))
        capture._worker_transition.release()

    def test_qt_start_rebinds_retained_capture_and_excludes_initial_files(self) -> None:
        """Start a real Qt Watcher over preserved same-folder history.

        Returns:
            None: Exact pending work and source-scope markers remain with the
                old session while the new worker completes its initial baseline.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            profile_root = root / 'profile'
            flights = profile_root / 'flights'
            folder = root / 'watch'
            profile_root.mkdir()
            flights.mkdir()
            folder.mkdir()
            historical = folder / 'old-target-pending.jpg'
            historical.write_bytes(b'old accepted screenshot')
            binding = connection_binding(
                http_transport.normalize_upload_url(
                    'https://gallery.example.test/upload',
                ),
                'fixture-key',
            )
            old_session = flights / 'capture-old'
            old_session.mkdir()
            old_plan = SessionPlan(old_session, binding, (), False)
            old_plan.save()
            old_queue = WatchQueueStore(
                old_session / 'watch-drain.json', binding, folder, False,
            )
            old_queue.initialize([])
            old_queue.capture_initial([])
            old_queue.reconcile(
                [observe_watch_source(historical, time.time())],
                scan_complete=True,
            )
            arm_active_capture_scope(
                profile_root, old_session, binding, '', folder, False,
                old_session.name,
            )
            record_capacity_handoff(
                profile_root, old_session, binding, '', folder, False,
                old_session.name,
            )
            self.assertEqual([old_plan.session_id], [
                plan.session_id for plan in pending_sessions(flights, binding)
            ])

            defaults = watcher_state.WatcherConfig().to_dict()
            profile = WatcherProfile(True, '', {
                key: defaults[key]
                for key in WATCHER_PREFERENCE_TYPES
            })
            lease = WorkspaceLease(flights)
            try:
                profile.save(lease)
            finally:
                lease.release()

            config = watcher_state.WatcherConfig(
                gallery_url='https://gallery.example.test/upload',
                api_key='fixture-key',
                watched_folder=str(folder),
                watch_recursive=False,
                scan_interval_seconds=0.1,
                stable_seconds=0.0,
            )
            capture = object.__new__(watcher_desktop.DesktopCapture)
            capture._contextual_target_generation = 0
            capture.contextual_target = None
            capture._context_starting = False
            capture._context_cleanup_due = False
            capture._context_cleanup_failed = False
            capture._worker_transition = threading.Lock()
            capture._start_cancel_lock = threading.Condition()
            capture._start_cancel = None
            capture._waiting_start_cancel = None
            capture._start_cancel_available = False
            capture.root = flights
            capture.lease = None
            capture.worker = None
            capture.recorder = None
            capture.finalizer = None
            capture._revocation_operation = None
            capture.events = queue.Queue()
            capture.owner = mock.MagicMock()
            capture.owner.view.return_value = ModeView('legacy_unmigrated', None)
            capture.utc = mock.Mock()
            capture.utc_preference = SimpleNamespace(enabled=False)
            capture.dispatch = None
            capture.active_dispatch = None
            capture.capture_closed = False
            capture.reset_completed = False
            capture.emit = mock.Mock()
            capture._connection = mock.Mock(return_value=(
                config, mock.Mock(), None, binding,
            ))
            worker = None
            try:
                with mock.patch.object(
                    watcher_state, 'CONFIG_DIR', profile_root,
                ), mock.patch.object(
                    watcher_state, 'STATE_PATH', profile_root / 'upload_state.json',
                ), mock.patch.object(
                    watcher_desktop, 'start_capture_recorder', return_value=False,
                ):
                    try:
                        capture.start()
                        worker = capture.worker
                        self.assertIsNotNone(worker)
                        deadline = time.monotonic() + PREPARATION_WAIT_SECONDS
                        ready = False
                        while not ready:
                            remaining = deadline - time.monotonic()
                            if remaining <= 0:
                                self.fail('The real Watcher did not complete its baseline.')
                            try:
                                event = capture.events.get(timeout=remaining)
                            except queue.Empty:
                                self.fail(worker.drain_error or 'Watcher startup timed out.')
                            if isinstance(event, tuple) and event[0] == 'error':
                                self.fail(event[1])
                            ready = (
                                isinstance(event, dict)
                                and event.get('kind') == 'watcher_start_ready'
                            )
                        self.assertTrue(worker.initial_captured)
                        self.assertEqual({historical}, worker.initial_paths)
                        self.assertEqual([], worker._queue.data['pending'])
                        self.assertEqual(b'old accepted screenshot', historical.read_bytes())
                        self.assertEqual(
                            [old_plan.session_id],
                            [plan.session_id for plan in pending_sessions(flights, binding)
                             if plan.session_id == old_plan.session_id],
                        )
                        self.assertTrue((
                            profile_root / 'capacity-handoffs'
                            / f"{folder.stat().st_dev}-{folder.stat().st_ino}.json"
                        ).is_file())
                        self.assertTrue((
                            profile_root / 'active-capture-scopes'
                            / f"{old_plan.session_id}.json"
                        ).is_file())
                        rebound = WatcherProfile.load(flights)
                        self.assertIsNotNone(rebound)
                        self.assertFalse(rebound.pending)
                        self.assertEqual(binding, rebound.binding)
                    finally:
                        if worker is not None and worker.is_alive():
                            worker.stop()
                            worker.join(PREPARATION_WAIT_SECONDS)
            finally:
                if capture.lease is not None:
                    capture.lease.release()

    def test_optional_recorder_prestart_failure_keeps_photo_owner_admissible(self) -> None:
        """Treat a fresh recorder pre-start failure as warning-only work.

        Returns:
            None: Confirms the shared capture owner reports the fault without
                inventing a recorder thread or propagating startup failure.
        """
        recorder = threading.Thread(target=lambda: None)
        warnings: list[tuple[str, str]] = []
        with mock.patch.object(
            recorder, 'start', side_effect=RuntimeError('synthetic pre-start'),
        ):
            started = start_capture_recorder(
                recorder, lambda level, message: warnings.append((level, message)),
                'localized recorder warning',
            )
        self.assertFalse(started)
        self.assertIsNone(recorder.ident)
        self.assertEqual(
            warnings, [('warning', 'localized recorder warning')],
        )

    def test_optional_recorder_start_error_preserves_started_thread(self) -> None:
        """Keep ownership when Thread.start raises after creating its thread.

        Returns:
            None: Confirms the shared owner recognizes the started thread and
                does not issue a false photos-only warning.
        """
        release = threading.Event()
        recorder = threading.Thread(target=release.wait)
        original_start = recorder.start
        warnings: list[tuple[str, str]] = []

        def start_then_raise() -> None:
            """Start the thread before simulating a late admission error.

            Returns:
                None: The genuine recorder thread remains owned by the test.
            Raises:
                RuntimeError: Simulates an error after the thread started.
            """
            original_start()
            raise RuntimeError('synthetic post-start')

        try:
            with mock.patch.object(recorder, 'start', side_effect=start_then_raise):
                started = start_capture_recorder(
                    recorder,
                    lambda level, message: warnings.append((level, message)),
                    'localized recorder warning',
                )
            self.assertTrue(started)
            self.assertTrue(recorder.is_alive())
            self.assertEqual(warnings, [])
        finally:
            release.set()
            if recorder.ident is not None:
                recorder.join(timeout=PREPARATION_WAIT_SECONDS)

    def test_watcher_start_error_cleans_prestart_only_and_retains_live_owner(self) -> None:
        """Preserve a worker that became live before its start wrapper failed.

        Returns:
            None: The current startup receipt admits exactly one physical
                start attempt and retains any owner that acquired an ident.
        """
        with tempfile.TemporaryDirectory() as temporary:
            folder = Path(temporary)
            target = LinkedUploadTarget(
                mock.Mock(), "https://gallery.example.test", 7, 9,
                "Screenshots", "synthetic watcher key",
            )
            config = self.main.WatcherConfig(
                gallery_url="https://gallery.example.test",
                api_key="fixture-key",
                watched_folder=str(folder),
                watch_recursive=False,
                delete_uploaded_files=False,
                scan_interval_seconds=0.0,
                stable_seconds=0.0,
            )
            for worker_started, became_live in (
                (False, False), (True, True), (True, False),
            ):
                with self.subTest(
                    worker_started=worker_started, became_live=became_live,
                ):
                    app = WatcherAppFixture()
                    app._watcher_profile = None
                    app._watcher_reset_running = False
                    app._watcher_profile_invalid = False
                    app._ordinary_restart_closing = False
                    app._watch_start_pending = True
                    app._watch_start_generation = 1
                    app._watch_start_completed_generation = -1
                    app._watch_start_cancel = None
                    app._watch_start_result_lock = threading.Lock()
                    app._watch_start_result = None
                    app._watch_start_stale_results = {}
                    app._watch_start_mode_work = None
                    app._watch_start_target = target
                    app.api_key_revoke_running = False
                    app.worker = None
                    app.manual_worker = None
                    app.updates = None
                    app.watched_folder_var.get.return_value = str(folder)
                    app.flights.can_start.return_value = True
                    app.flights.start_session.return_value = folder
                    app.capture_linked_target.return_value = target
                    app.current_watcher_config.return_value = config
                    app.connection_change_allowed.return_value = True
                    app._save_owned_config.return_value = config
                    app.config_store.mode_port.return_value = (
                        WATCHER_START_FAILURE_CONFIG_PORT
                    )
                    app.status_var = mock.Mock()
                    app.watch_start_progress = None
                    app.watcher_action_button = None
                    app.refresh_watcher_header = mock.Mock()
                    app._set_watch_start_activity = (
                        self.main.WatcherApp._set_watch_start_activity.__get__(
                            app, WatcherAppFixture,
                        )
                    )
                    app._watch_start_failed = (
                        self.main.WatcherApp._watch_start_failed.__get__(
                            app, WatcherAppFixture,
                        )
                    )
                    worker = object.__new__(self.main.WatcherThread)
                    threading.Thread.__init__(worker, daemon=True)
                    worker.config = config
                    worker.linked_target = target
                    target_lease = mock.Mock()
                    worker._linked_lease = target_lease
                    worker.start = mock.Mock(side_effect=RuntimeError(
                        "synthetic start error",
                    ))
                    if worker_started:
                        worker._ident = 7
                    worker.is_alive = mock.Mock(return_value=became_live)
                    app.events = queue.Queue()
                    app.root = mock.Mock()
                    app.status_var = mock.Mock()
                    app._set_watch_start_activity = mock.Mock()
                    app.refresh_watcher_action = mock.Mock()
                    app.refresh_utc_sync = mock.Mock()
                    app.refresh_activity_monitor_state = mock.Mock()
                    app.write_log = mock.Mock()
                    app.linking_manager = SimpleNamespace(
                        discard_photos_watcher_target=mock.Mock(),
                    )
                    payload = {
                        'generation': 1, 'cancelled': False, 'worker': worker,
                        'binding': 'binding', 'config': config, 'config_port': object(),
                        'profile': None, 'preferences': None, 'dispatch': None,
                        'recorder': None, 'plan': None, 'contextual_flight': False,
                        'contextual_target': target, 'error': '', 'error_kind': '',
                        'queue_ready': True, 'mode_work': None,
                        'lease_released': False, 'lease_cleanup_error': '',
                    }
                    app._schedule_unstarted_watcher_cleanup = (
                        self.main.WatcherApp._schedule_unstarted_watcher_cleanup.__get__(
                            app, WatcherAppFixture,
                        )
                    )
                    with (
                        mock.patch.object(watcher_ui.runtime.messagebox, "showerror") as showerror,
                    ):
                        self.main.WatcherApp.finish_watcher_start(app, payload)

                    if worker_started:
                        self.assertIs(app.worker, worker)
                        target_lease.release.assert_not_called()
                        app.flights.stop.assert_not_called()
                        expected_status = (
                            "still running" if became_live else "stopped after"
                        )
                        activity_message = app._set_watch_start_activity.call_args.args[1]
                        self.assertIn(expected_status, activity_message)
                        self.assertNotIn("synthetic start error", activity_message)
                        showerror.assert_not_called()
                    else:
                        cleanup_event = app.events.get(
                            timeout=PREPARATION_WAIT_SECONDS,
                        )
                        self.assertEqual(
                            'watch_start_lease_cleanup', cleanup_event['kind'],
                        )
                        self.assertIs(app.worker, worker)
                        target_lease.release.assert_called_once_with()
                        self.assertIsNone(worker._linked_lease)
                        self.assertIsNotNone(app._watch_start_cleanup_owner)
                        app.linking_manager.discard_photos_watcher_target.assert_not_called()
                        showerror.assert_called_once()

    @classmethod
    def setUpClass(cls) -> None:
        """Load production source once without creating its Tk application.

        Returns:
            None: Stores the imported module for isolated watcher fixtures.
        """
        global MAIN
        MAIN = load_main_module()
        cls.main = MAIN

    def make_watcher(self, folder: Path, workspace: Path) -> "MAIN.WatcherThread":
        """Build a real WatcherThread over isolated durable state.

        Args:
            folder (Path): Temporary watched folder owned by this test.
            workspace (Path): Temporary session folder for its drain manifest.

        Returns:
            MAIN.WatcherThread: Unstarted watcher with network and native
                work replaced.
        """
        config = self.main.WatcherConfig(
            gallery_url="https://gallery.example.test",
            api_key="fixture-key",
            watched_folder=str(folder),
            watch_recursive=False,
            delete_uploaded_files=False,
            scan_interval_seconds=0.0,
            stable_seconds=0.0,
        )
        watcher = object.__new__(self.main.WatcherThread)
        initialize_watcher_fixture(watcher, self.main, self)
        watcher.config = config
        watcher.linked_target = None
        watcher._linked_lease = None
        watcher.events = queue.Queue()
        watcher.stop_event = threading.Event()
        watcher.update_pause_event = threading.Event()
        watcher.state = self.main.UploadState(workspace / "upload-state.json")
        watcher.stability = mock.Mock()
        watcher.stability.stable.return_value = True
        watcher.remote_inventory = mock.Mock()
        watcher.remote_inventory.refresh.return_value = True
        watcher.remote_inventory.last_error = None
        watcher.remote_inventory.has_hash.return_value = False
        watcher.remote_inventory.confirm_after_failure.return_value = False
        watcher.remote_skipped_paths = set()
        watcher.initial_paths = set()
        watcher.initial_captured = False
        watcher._admission_lock = threading.RLock()
        watcher.accepted_paths = set()
        watcher.drain_event = threading.Event()
        watcher.drain_only = False
        watcher.drain_manifest = None
        watcher.drain_requested_at = 0.0
        watcher.drain_error = ""
        watcher._diagnostic_phase = "startup"
        watcher.simconnect_client = mock.Mock()
        watcher.simconnect_client.dll_resolution_message.return_value = (
            "Fixture SimConnect.dll unavailable"
        )
        watcher.simconnect_diagnostics = {}
        watcher.sim_camera_metadata_fields = mock.Mock(return_value={})
        watcher.upload_watched_file = mock.Mock(
            return_value={"uploaded": 1, "scanned": 1}
        )
        return watcher

    def test_watch_start_accepts_unmigrated_saved_api_mode(self) -> None:
        """Start a fresh capture with the same API mode as an upgraded profile.

        Returns:
            None: Real leased startup reaches the initial scan and capture-ready
                event without uploading files already in the folder.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / "watch"
            folder.mkdir()
            historical = folder / "existing.png"
            historical.write_bytes(b"already present at startup")
            watcher = self.make_watcher(folder, root)
            owner = mock.Mock()
            owner.view.return_value.state = 'legacy_unmigrated'
            config_port = mock.Mock()
            watcher._gui_admission = (owner, config_port)
            watcher.configure_drain(root, None)

            def stop_after_ready(level: str, message: str) -> None:
                """Stop this empty capture after production startup has finished.

                Args:
                    level (str): Watcher event severity.
                    message (str): Current worker status.
                Returns:
                    None: Requests stop after the original exclusions are saved.
                """
                if level == 'info' and message.startswith('Watching '):
                    watcher.stop_event.set()

            watcher.emit = mock.Mock(side_effect=stop_after_ready)
            watcher.run()

            owner.acquire.assert_called_once_with('legacy', config_port)
            owner.acquire.return_value.checkpoint.assert_called()
            self.assertEqual('', watcher.drain_error)
            self.assertTrue(watcher.initial_captured)
            self.assertEqual({historical}, watcher.initial_paths)
            self.assertEqual('watcher_start_ready', watcher.events.get_nowait()['kind'])
            watcher.upload_watched_file.assert_not_called()

    def test_update_continuation_keeps_original_exclusions_without_stop_cutoff(self) -> None:
        """Scan only new downtime arrivals under the original unfrozen boundary.

        Returns:
            None: Historical files remain excluded and the new file is ACKed
                without setting drain_event, freezing or inventing a cutoff.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / 'watch'
            profile = root / 'profile'
            workspace = profile / 'flights' / 'session'
            folder.mkdir()
            workspace.mkdir(parents=True)
            old_photo = folder / 'already-present.jpg'
            old_photo.write_bytes(b'historical screenshot')
            first = self.make_watcher(folder, workspace)
            first.configure_drain(workspace, {old_photo})
            new_photo = folder / 'arrived-during-update.jpg'
            new_photo.write_bytes(b'new screenshot')

            resumed = self.make_watcher(folder, workspace)
            resumed.configure_drain(
                workspace, None, resume=True, continuation=True,
            )
            self.assertTrue(resumed.initial_captured)
            manifest = read_document(workspace / "watch-drain.json")
            self.assertIs(manifest["initial_captured"], True)
            # Model the host's durable consumed-marker acknowledgement before
            # letting this continuation worker pass its admission gate.
            self.assertTrue(resumed.admit_continuation())
            self.assertFalse(resumed.drain_event.is_set())
            self.assertFalse(resumed.drain_only)
            self.assertEqual(0.0, resumed.drain_requested_at)
            resumed.upload_watched_file.side_effect = (
                lambda *_args: (
                    resumed.request_update_pause()
                    or {"uploaded": 1, "scanned": 1}
                )
            )

            worker = threading.Thread(
                target=resumed._run_owned,
                name="watch-continuation-regression",
                daemon=True,
            )
            worker.start()
            worker.join(PREPARATION_WAIT_SECONDS)
            if worker.is_alive():
                resumed.request_update_pause()
                resumed.stop_event.set()
                worker.join(PREPARATION_WAIT_SECONDS)
            self.assertFalse(
                worker.is_alive(),
                "Continuation worker exceeded its bounded test wait.",
            )

            resumed.upload_watched_file.assert_called_once()
            self.assertEqual(new_photo, resumed.upload_watched_file.call_args.args[1])
            self.assertTrue(old_photo.exists())
            self.assertFalse(new_photo in resumed.accepted_paths)
            row = read_document(workspace / 'watch-drain.json')
            self.assertEqual([str(old_photo)], row['initial'])
            self.assertEqual([], row['pending'])
            self.assertIs(row['frozen'], False)
            self.assertEqual(0.0, row['cutoff'])
            self.assertIs(resumed.drain_event.is_set(), False)

    def test_update_pause_waits_for_ack_then_blocks_next_photo_dispatch(self) -> None:
        """Let the active acknowledgement finish but admit no following upload.

        Returns:
            None: The first accepted photo is acknowledged and the second stays
                durable pending without a Stop cutoff or frozen drain.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / 'watch'
            workspace = root / 'session'
            folder.mkdir()
            workspace.mkdir()
            first = folder / '01-current.jpg'
            second = folder / '02-next.jpg'
            first.write_bytes(b'current upload')
            second.write_bytes(b'next upload')
            watcher = self.make_watcher(folder, workspace)
            watcher.configure_drain(workspace, set())

            def upload_and_pause(
                _url: str, path: Path, _metadata: dict[str, str],
                _digest: str, _size: int,
            ) -> dict[str, int]:
                """Request update pause during the first in-flight transfer.

                Args:
                    _url (str): Fixture upload endpoint.
                    path (Path): Current accepted source photo.
                    _metadata (dict[str, str]): Simulated capture metadata.
                    _digest (str): Captured fixture digest.
                    _size (int): Captured fixture byte size.

                Returns:
                    dict[str, int]: Confirmed fixture upload acknowledgement.
                """
                if path == first:
                    watcher.request_update_pause()
                return {"uploaded": 1, "scanned": 1}

            watcher.upload_watched_file.side_effect = upload_and_pause
            watcher._run_owned()

            watcher.upload_watched_file.assert_called_once()
            self.assertEqual(first, watcher.upload_watched_file.call_args.args[1])
            self.assertNotIn(first, watcher.accepted_paths)
            self.assertIn(second, watcher.accepted_paths)
            self.assertFalse(watcher.stop_event.is_set())
            self.assertFalse(watcher.drain_event.is_set())
            row = read_document(workspace / 'watch-drain.json')
            self.assertEqual([str(second)], row['pending'])
            self.assertIs(row['frozen'], False)
            self.assertEqual(0.0, row['cutoff'])

    def test_accepted_drain_progresses_when_capture_discovery_fails(self) -> None:
        """Drain already accepted work after a producer-only scan failure.

        Returns:
            None: An accepted original is acknowledged despite later discovery
                failure, while the original remains available to its owner.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / 'watch'
            workspace = root / 'session'
            folder.mkdir()
            workspace.mkdir()
            source = folder / 'accepted-before-failure.jpg'
            source.write_bytes(b'accepted original')
            watcher = self.make_watcher(folder, workspace)
            watcher.configure_drain(workspace, ())
            watcher._queue.reconcile([observe_watch_source(source, 1.0)])
            watcher.request_drain()
            uploaded = threading.Event()
            producer_failed = threading.Event()

            def confirm_upload(
                _url: str, path: Path, _metadata: dict[str, str],
                _digest: str, _size: int,
            ) -> dict[str, int]:
                """Acknowledge the accepted source and stop this fixture run.

                Args:
                    _url (str): Synthetic upload endpoint.
                    path (Path): Accepted source owned by the drain.
                    _metadata (dict[str, str]): Synthetic capture metadata.
                    _digest (str): Captured source digest.
                    _size (int): Captured source length.

                Returns:
                    dict[str, int]: Confirmed upload result for the fixture.
                """
                self.assertEqual(source, path)
                uploaded.set()
                watcher.stop_event.set()
                return {'uploaded': 1, 'scanned': 1}

            def record_discovery_error(level: str, message: str) -> None:
                """Observe the producer's published failure without replacing it.

                Args:
                    level (str): Original Watcher event severity.
                    message (str): Original human-readable Watcher status.

                Returns:
                    None: Forwards every event and signals after error state is set.
                """
                watcher.emit_original(level, message)
                producer_error = str(getattr(watcher, '_producer_error', ''))
                if level == 'error' and 'discover' in producer_error.casefold():
                    producer_failed.set()

            watcher.emit_original = watcher.emit
            watcher.emit = record_discovery_error
            watcher.upload_watched_file.side_effect = confirm_upload

            ensure_producer = watcher._ensure_capture_producer

            def start_producer_before_consumer(folder_path: Path) -> None:
                """Wait until the real producer publishes its injected failure.

                Args:
                    folder_path (Path): Captured folder passed to the producer.

                Returns:
                    None: The consumer starts only after the fault is observable.
                """
                ensure_producer(folder_path)
                if not producer_failed.wait(PREPARATION_WAIT_SECONDS):
                    raise TimeoutError('Producer failure was not published.')

            worker = threading.Thread(
                target=watcher._run_owned,
                name='watch-discovery-failure-drain-regression',
                daemon=True,
            )
            try:
                with mock.patch.object(
                    watcher_worker, 'discover_watch_sources_partial',
                    side_effect=OSError('synthetic discovery failure'),
                ), mock.patch.object(
                    watcher, '_ensure_capture_producer',
                    side_effect=start_producer_before_consumer,
                ):
                    worker.start()
                    worker.join(PREPARATION_WAIT_SECONDS)
            finally:
                watcher.stop_event.set()
                watcher._producer_stop.set()
                watcher._producer_wake.set()
                watcher._consumer_wake.set()
                if worker.ident is not None:
                    worker.join(PREPARATION_WAIT_SECONDS)

            self.assertFalse(worker.is_alive(), 'Drain fixture did not exit.')
            self.assertTrue(uploaded.is_set(), 'Accepted work did not drain.')
            self.assertTrue(source.exists(), 'Acknowledgement removed the original.')
            self.assertIsNone(watcher._queue.head())

    def test_item_capacity_refusal_keeps_accepted_head_eligible(self) -> None:
        """Keep admitted FIFO work draining when a new source hits item capacity.

        Returns:
            None: Capacity refusal remains an admission fault, accepted work is
                acknowledged, the overflow handoff blocks a new baseline, and
                both original source files remain available for review. A new
                empty root can baseline first and admit an exact original only
                after the explicit ready boundary.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / 'watch'
            profile = root / 'profile'
            workspace = profile / 'flights' / 'session'
            folder.mkdir()
            workspace.mkdir(parents=True)
            accepted = folder / 'accepted.png'
            accepted_bytes = b'accepted original bytes'
            accepted.write_bytes(accepted_bytes)
            watcher = self.make_watcher(folder, workspace)
            with mock.patch.object(
                watcher_queue, 'WATCH_QUEUE_MAX_ITEMS',
                WATCH_QUEUE_ITEM_CAPACITY_FIXTURE,
            ):
                binding = connection_binding(
                    http_transport.normalize_upload_url(watcher.config.gallery_url),
                    watcher.config.api_key.strip(),
                )
                SessionPlan(workspace, binding, (), False).save()
                with (
                    mock.patch.object(watcher_state, 'CONFIG_DIR', profile),
                    mock.patch.object(
                        watcher_worker, 'record_capacity_handoff',
                        side_effect=OSError('profile witness fault'),
                    ),
                    mock.patch.object(
                        watcher_worker, 'record_unverified_capacity_handoff',
                        side_effect=OSError('session witness fault'),
                    ),
                ):
                    # The active exact-root witness must predate both baseline
                    # capture and the injected post-refusal witness failures.
                    watcher.configure_drain(workspace, ())
                    watcher._queue.reconcile([observe_watch_source(accepted, 1.0)])
                    accepted_scan_generation = watcher._queue.scan_generation
                    refused = folder / 'refused.png'
                    refused_bytes = b'unadmitted original bytes'
                    refused.write_bytes(refused_bytes)
                    watcher.scan_once(
                        folder, 'https://gallery.example.test/upload',
                    )
                    self.assertTrue(
                        watcher_worker.capacity_handoff_overlaps(
                            profile, folder, False,
                        ),
                    )
                    separate = root / 'separate'
                    separate.mkdir()
                    self.assertFalse(
                        watcher_worker.capacity_handoff_overlaps(
                            profile, separate, False,
                        ),
                    )

            watcher.upload_watched_file.assert_called_once()
            self.assertEqual(
                accepted, watcher.upload_watched_file.call_args.args[1],
            )
            self.assertEqual('', watcher._queue_persistence_error)
            self.assertIn(
                'durable active-folder protection still blocks overlapping Watcher starts',
                watcher._producer_error,
            )
            self.assertEqual(
                accepted_scan_generation, watcher._queue.scan_generation,
            )
            items = watcher._queue.items()
            self.assertEqual(WATCH_QUEUE_ITEM_CAPACITY_FIXTURE, len(items))
            self.assertEqual('acknowledged', items[0].state)
            self.assertEqual(accepted_bytes, accepted.read_bytes())
            self.assertEqual(refused_bytes, refused.read_bytes())
            recovered = WatchQueueStore(
                workspace / 'watch-drain.json', binding, folder, False,
            )
            recovered.restore(read_only=True)
            self.assertIsNone(recovered.head())
            self.assertTrue(watcher_worker.capacity_handoff_overlaps(
                profile, folder, False,
            ), 'A new reader/target must not baseline the overlapping source root.')

            new_workspace = profile / 'flights' / 'separate-session'
            new_workspace.mkdir(parents=True)
            SessionPlan(new_workspace, binding, (), False).save()
            new_watcher = self.make_watcher(separate, new_workspace)
            ready_publisher = watcher_worker.publish_capture_control

            def stop_after_empty_baseline(
                events: CaptureEvents, event: CaptureEvent,
            ) -> None:
                """Stop only after production publishes the ready boundary.

                Args:
                    events (CaptureEvents): Watcher lifecycle mailbox owned by the fixture.
                    event (CaptureEvent): Exact startup control or other owner event.
                Returns:
                    None: Preserves event delivery and ends after empty baseline.
                """
                ready_publisher(events, event)
                if (isinstance(event, dict)
                        and event.get('kind') == 'watcher_start_ready'):
                    new_watcher.stop_event.set()

            with mock.patch.object(watcher_state, 'CONFIG_DIR', profile), mock.patch.object(
                    watcher_worker, 'publish_capture_control',
                    side_effect=stop_after_empty_baseline):
                new_watcher.configure_drain(new_workspace, None)
                new_watcher.run()
            self.assertTrue(new_watcher.initial_captured)
            self.assertEqual([], new_watcher._queue.data['initial'])
            startup_events: list[CaptureEvent] = []
            while not new_watcher.events.empty():
                startup_events.append(new_watcher.events.get_nowait())
            self.assertTrue(any(
                isinstance(event, dict)
                and event.get('kind') == 'watcher_start_ready'
                for event in startup_events
            ))
            admitted = separate / refused.name
            admitted.write_bytes(refused_bytes)
            new_watcher.stop_event.clear()
            new_watcher.scan_once(
                separate, 'https://gallery.example.test/upload',
            )
            self.assertEqual(1, new_watcher.upload_watched_file.call_count)
            self.assertEqual(admitted, new_watcher.upload_watched_file.call_args.args[1])
            self.assertEqual(refused_bytes, admitted.read_bytes())
            self.assertEqual('acknowledged', new_watcher._queue.items()[0].state)
            self.assertIsNone(new_watcher._queue.head())

    def test_slow_optional_simconnect_read_does_not_hold_screenshot_upload(self) -> None:
        """Keep FIFO upload moving while one native location read is stuck.

        Returns:
            None: The native reader keeps sole ownership after caller timeout;
                the photo uploads without stale or competing coordinates.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / 'watch'
            workspace = root / 'session'
            folder.mkdir()
            workspace.mkdir()
            source = folder / 'native-read-stall.jpg'
            source.write_bytes(b'accepted screenshot')
            watcher = self.make_watcher(folder, workspace)
            watcher.config.attach_sim_camera_metadata = True
            watcher.sim_camera_metadata_fields = (
                MAIN.WatcherThread.sim_camera_metadata_fields.__get__(
                    watcher, MAIN.WatcherThread,
                )
            )
            watcher.configure_drain(workspace, ())
            watcher._queue.reconcile([observe_watch_source(source, 1.0)])
            watcher.request_drain()
            native_entered = threading.Event()
            release_native = threading.Event()
            native_owner_finished = threading.Event()
            uploaded = threading.Event()
            native_calls = 0

            def hold_native_read() -> tuple[SimCameraLocation | None, str]:
                """Hold the synthetic native owner past its caller deadline.

                Returns:
                    tuple[SimCameraLocation | None, str]: Late coordinates that
                        must be discarded
                        because the original Watcher caller already timed out.
                """
                nonlocal native_calls
                native_calls += 1
                native_entered.set()
                release_native.wait()
                return SimCameraLocation(
                    latitude=1.0, longitude=2.0, altitude=3.0,
                    source='synthetic',
                ), 'late synthetic result'

            simconnect_client = SimConnectLocationClient()
            simconnect_client.current_location = hold_native_read

            def finish_native_diagnostics() -> dict[str, str]:
                """Signal that the process-owned read reached its final step.

                Returns:
                    dict[str, str]: Empty diagnostics for this synthetic read.
                """
                native_owner_finished.set()
                return {}

            simconnect_client.diagnostics_snapshot = finish_native_diagnostics
            watcher.simconnect_client = simconnect_client

            def confirm_upload(
                _url: str, path: Path, metadata: dict[str, str],
                _digest: str, _size: int,
            ) -> dict[str, int]:
                """Record metadata and stop after the accepted photo succeeds.

                Args:
                    _url (str): Synthetic upload endpoint.
                    path (Path): Accepted screenshot sent to the transport.
                    metadata (dict[str, str]): Optional simulator form fields.
                    _digest (str): Captured source digest.
                    _size (int): Captured source length.

                Returns:
                    dict[str, int]: Confirmed synthetic upload response.
                """
                self.assertEqual(source, path)
                self.assertEqual({}, metadata)
                uploaded.set()
                watcher.stop_event.set()
                return {'uploaded': 1, 'scanned': 1}

            watcher.upload_watched_file.side_effect = confirm_upload
            worker = threading.Thread(
                target=watcher._run_owned,
                name='watch-simconnect-read-isolation-regression',
                daemon=True,
            )
            try:
                with mock.patch.object(watcher_worker, 'msfs_running', return_value=True):
                    worker.start()
                    self.assertTrue(
                        native_entered.wait(PREPARATION_WAIT_SECONDS),
                        'Watcher never entered the optional native read.',
                    )
                    self.assertTrue(
                        uploaded.wait(PREPARATION_WAIT_SECONDS),
                        'Optional SimConnect read blocked screenshot upload.',
                    )
                    later_fields = MAIN.WatcherThread.sim_camera_metadata_fields(
                        watcher, source,
                    )
                    self.assertEqual({}, later_fields)
                    self.assertEqual(1, native_calls)
            finally:
                release_native.set()
                watcher.stop_event.set()
                watcher._producer_stop.set()
                watcher._producer_wake.set()
                watcher._consumer_wake.set()
                if worker.ident is not None:
                    worker.join(PREPARATION_WAIT_SECONDS)

            self.assertFalse(worker.is_alive(), 'Watcher did not leave the drain.')
            self.assertTrue(source.exists(), 'Optional metadata failure lost the source.')
            if native_entered.is_set():
                self.assertTrue(
                    native_owner_finished.wait(PREPARATION_WAIT_SECONDS),
                    'Synthetic native owner did not finish after release.',
                )

    def test_retired_utc_reader_does_not_hold_photo_report_drain(self) -> None:
        """Let photo/report finalization finish while an old clock read retires.

        Returns:
            None: A live UTC worker does not block this exact photo queue drain.
        """
        with tempfile.TemporaryDirectory() as temporary:
            plan = SimpleNamespace(
                directory=Path(temporary) / 'no-journal', binding='synthetic',
                reports_enabled=True, abandoned=False,
            )
            capture = SimpleNamespace(
                recorder=None,
                utc=SimpleNamespace(is_alive=lambda: True),
                worker=None,
            )
            watcher_desktop.DesktopCapture._wait_for_drain(
                capture, plan, None, threading.Event(),
                time.monotonic() + PREPARATION_WAIT_SECONDS,
            )

    def test_photo_only_qt_drain_ignores_retired_recorder_and_utc(self) -> None:
        """Keep unrelated recorder and UTC owners out of a Qt photo-only drain.

        Returns:
            None: The exact empty queue drain returns while both physical owners
                remain held, then cleanup releases and joins them.
        """
        recorder_entered = threading.Event()
        utc_entered = threading.Event()
        release = threading.Event()

        def hold_physical_owner(entered: threading.Event) -> None:
            """Hold an independent native owner until explicit release.

            Args:
                entered (threading.Event): Signals this owner's physical entry.
            Returns:
                None: Waits for the fixture's cleanup event.
            """
            entered.set()
            if not release.wait(PREPARATION_WAIT_SECONDS):
                raise TimeoutError('Held independent owner was not released.')

        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary) / 'photo-only'
            directory.mkdir()
            recorder = threading.Thread(
                target=hold_physical_owner, args=(recorder_entered,), daemon=True,
            )
            recorder.directory = directory
            utc = threading.Thread(
                target=hold_physical_owner, args=(utc_entered,), daemon=True,
            )
            recorder.start()
            utc.start()
            try:
                self.assertTrue(recorder_entered.wait(PREPARATION_WAIT_SECONDS))
                self.assertTrue(utc_entered.wait(PREPARATION_WAIT_SECONDS))
                capture = SimpleNamespace(
                    recorder=recorder, utc=utc, worker=None,
                )
                plan = SimpleNamespace(
                    directory=directory, binding='synthetic',
                    reports_enabled=False, abandoned=False,
                )
                watcher_desktop.DesktopCapture._wait_for_drain(
                    capture, plan, None, threading.Event(), time.monotonic(),
                )
                self.assertTrue(recorder.is_alive())
                self.assertTrue(utc.is_alive())
                report_plan = SimpleNamespace(
                    directory=directory, binding='synthetic',
                    reports_enabled=True, abandoned=False,
                )
                with self.assertRaises(TimeoutError):
                    watcher_desktop.DesktopCapture._wait_for_drain(
                        capture, report_plan, None, threading.Event(),
                        time.monotonic(),
                    )
                self.assertTrue(recorder.is_alive())
            finally:
                release.set()
                recorder.join(PREPARATION_WAIT_SECONDS)
                utc.join(PREPARATION_WAIT_SECONDS)

    def test_report_drain_requires_live_recorder_terminal_checkpoint(self) -> None:
        """Block report analysis when its live recorder lacks terminal proof.

        Returns:
            None: Photos-only sessions remain independent of recorder reports.
        """
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            recorder = mock.Mock()
            recorder.directory = directory
            recorder.is_alive.return_value = False
            recorder.verify_terminal_checkpoint.return_value = False
            capture = SimpleNamespace(recorder=recorder, utc=None)
            plan = SimpleNamespace(
                directory=directory, binding='synthetic', reports_enabled=True,
                abandoned=False,
            )
            with self.assertRaisesRegex(RuntimeError, 'checkpoint is not terminal'):
                watcher_desktop.DesktopCapture._wait_for_drain(
                    capture, plan, None, threading.Event(),
                    time.monotonic() + PREPARATION_WAIT_SECONDS,
                )
            recorder.verify_terminal_checkpoint.assert_called_once_with()
            photos_only = SimpleNamespace(
                directory=directory, binding='synthetic', reports_enabled=False,
                abandoned=False,
            )
            watcher_desktop.DesktopCapture._wait_for_drain(
                capture, photos_only, None, threading.Event(),
                time.monotonic() + PREPARATION_WAIT_SECONDS,
            )
            recorder.verify_terminal_checkpoint.assert_called_once_with()

    def test_report_finish_waits_for_real_recorder_checkpoint(self) -> None:
        """Keep report analysis behind one recorder's verified terminal readback.

        Returns:
            None: The exact Finish remains in its drain while native close is
                held, then completes through the real report owner after the
                recorder publishes and verifies its terminal checkpoint.
        """
        close_entered = threading.Event()
        release_close = threading.Event()
        sample_entered = threading.Event()

        class HeldCloseClient:
            """Represent the recorder's native sample and close boundary."""

            def __init__(self) -> None:
                """Initialize a connected synthetic SimConnect owner.

                Returns:
                    None: The recorder sees an open handle and no prior error.
                """
                self.handle = SimpleNamespace(value=object())
                self.last_error = ""
                self.running = True
                self.pause_flags = 0

            def sample(self) -> None:
                """Report an empty telemetry observation until Finish stops.

                Returns:
                    None: No telemetry row is fabricated for this lifecycle test.
                """
                sample_entered.set()
                return None

            def stop(self) -> None:
                """Hold native release before terminal checkpoint publication.

                Returns:
                    None: Returns after Finish releases this test barrier.
                Raises:
                    TimeoutError: Finish did not release the native owner.
                """
                close_entered.set()
                if not release_close.wait(REPORT_CHECKPOINT_FIXTURE_WAIT_SECONDS):
                    raise TimeoutError("Finish did not release held native close.")
                self.handle.value = None

        with tempfile.TemporaryDirectory() as temporary:
            recorder = FlightRecorder(
                Path(temporary), "fixture gallery", "", lambda _level, _message: None,
            )
            client = HeldCloseClient()
            binding = connection_binding('https://gallery.example.test', 'fixture-key')
            plan = SessionPlan(recorder.directory, binding, ("en",), True)
            self.assertTrue(plan.reports_enabled)
            self.assertEqual(binding, plan.binding)
            self.assertEqual(recorder.directory, plan.directory)
            capture = SimpleNamespace(recorder=recorder)
            drain_waiting = threading.Event()

            def wait_for_workers(cancelled: threading.Event, deadline: float) -> None:
                """Run the existing DesktopCapture report drain for this plan.

                Args:
                    cancelled (threading.Event): Finish cancellation gate.
                    deadline (float): Monotonic Finish drain deadline.
                Returns:
                    None: The exact recorder and report plan passed the drain.
                """
                watcher_desktop.DesktopCapture._wait_for_drain(
                    capture, plan, None, cancelled, deadline,
                )

            operation = FinalizationWorker(
                [plan], "", "", wait_for_workers, lambda: None, False,
            )
            wait = operation.cancel.wait

            def observe_drain_wait(timeout: float | None = None) -> bool:
                """Observe an actual drain poll while the recorder still owns close.

                Args:
                    timeout (float | None): The production event wait duration.
                Returns:
                    bool: Whether cancellation was set before the wait ended.
                """
                drain_waiting.set()
                return wait(timeout)

            analyze = mock.patch.object(
                flight_workflow, "analyze_session",
                wraps=flight_workflow.analyze_session,
            )
            with (
                mock.patch.object(
                    flight_recorder_module, "SimConnectFlightClient",
                    return_value=client,
                ),
                mock.patch.object(
                    flight_recorder_module, "msfs_running",
                    return_value=True,
                ),
                mock.patch.object(operation.cancel, 'wait', side_effect=observe_drain_wait),
                analyze as analyze_session,
            ):
                recorder.start()
                try:
                    self.assertTrue(
                        sample_entered.wait(REPORT_CHECKPOINT_FIXTURE_WAIT_SECONDS),
                    )
                    recorder.stop()
                    self.assertTrue(
                        close_entered.wait(REPORT_CHECKPOINT_FIXTURE_WAIT_SECONDS),
                    )
                    self.assertTrue(recorder.is_alive())
                    self.assertFalse(recorder.verify_terminal_checkpoint())

                    operation.start()
                    self.assertTrue(
                        drain_waiting.wait(REPORT_CHECKPOINT_FIXTURE_WAIT_SECONDS),
                    )
                    self.assertTrue(operation.is_alive())
                    self.assertEqual("draining", operation.snapshot().phase)
                    analyze_session.assert_not_called()

                    release_close.set()
                    recorder.join(REPORT_CHECKPOINT_FIXTURE_WAIT_SECONDS)
                    operation.join(REPORT_CHECKPOINT_FIXTURE_WAIT_SECONDS)
                finally:
                    recorder.stop()
                    release_close.set()
                    if recorder.ident is not None:
                        recorder.join(REPORT_CHECKPOINT_FIXTURE_WAIT_SECONDS)
                    if operation.ident is not None:
                        operation.join(REPORT_CHECKPOINT_FIXTURE_WAIT_SECONDS)

            self.assertFalse(recorder.is_alive())
            self.assertTrue(recorder.completed)
            self.assertTrue(recorder.verify_terminal_checkpoint())
            self.assertFalse(operation.is_alive())
            final = operation.snapshot()
            self.assertEqual("completed", final.phase, final.detail)
            analyze_session.assert_called_once_with(recorder.directory)

    def test_contextual_start_keeps_late_telemetry_report_eligible(self) -> None:
        """Keep contextual reports open until this recorder admits telemetry.

        Returns:
            None: A Photos start owns a temporary key and real recorder without
                blocking the photo worker; late samples remain eligible after
                simulator exit, and initial simulator detection keeps its
                existing report path.
        """
        for initially_running in (False, True):
            with self.subTest(initially_running=initially_running):
                with tempfile.TemporaryDirectory() as temporary:
                    root = Path(temporary)
                    profile_root = root / 'profile'
                    (profile_root / 'flights').mkdir(parents=True)
                    folder = root / 'watch'
                    folder.mkdir()
                    simulator_running = threading.Event()
                    sample_admitted = threading.Event()
                    sample_saved = threading.Event()
                    startup_checked = threading.Event()
                    if initially_running:
                        simulator_running.set()

                    class DelayedTelemetryClient:
                        """Return one real sample after the fixture admits it."""

                        def __init__(self) -> None:
                            """Initialize the simulated connection state.

                            Returns:
                                None: The client starts connected only when the
                                    simulator process was initially present.
                            """
                            self.handle = SimpleNamespace(
                                value=object() if initially_running else None,
                            )
                            self.last_error = ''
                            self.running = True
                            self.pause_flags = 0
                            self.sent = False

                        def sample(self) -> tuple[FlightSample, dict[str, str]] | None:
                            """Return valid airborne data after explicit release.

                            Returns:
                                tuple[FlightSample, dict[str, str]] | None: One
                                    admitted telemetry observation or no data.
                            """
                            if not simulator_running.is_set():
                                self.handle.value = None
                                return None
                            self.handle.value = object()
                            if not sample_admitted.is_set() or self.sent:
                                return None
                            self.sent = True
                            return (
                                FlightSample(
                                    session_elapsed_seconds=1.0,
                                    recorded_utc='2025-01-01T00:00:00+00:00',
                                    agl_m=50.0, vertical_speed_mps=-1.0,
                                    on_ground=False,
                                ),
                                {
                                    'simulator': 'Microsoft Flight Simulator',
                                    'simulator_build': 'fixture',
                                    'aircraft': 'Fixture Aircraft',
                                },
                            )

                        def stop(self) -> None:
                            """Release the test client's simulated handle.

                            Returns:
                                None: The recorder can publish terminal state.
                            """
                            self.handle.value = None

                    linked_session = mock.Mock()
                    linked_session.can_upload.return_value = True
                    linked_session.matches_issuer.return_value = True
                    linked_session.approved_scope.return_value = 'watcher:write'
                    target = LinkedUploadTarget(
                        linked_session, 'https://gallery.example.test', 7, 9,
                        'Original Photos gallery', 'temporary contextual key',
                    )
                    config = watcher_state.WatcherConfig(
                        gallery_url=target.issuer, api_key='fixture-key',
                        watched_folder=str(folder), watch_recursive=False,
                    )
                    owner = mock.MagicMock()
                    owner.view.return_value = ModeView('linked_active', None)
                    photo_worker = mock.MagicMock()
                    port = object()

                    def simulator_status() -> bool:
                        """Expose process detection to startup and recorder.

                        Returns:
                            bool: Whether MSFS is currently running.
                        """
                        startup_checked.set()
                        return simulator_running.is_set()

                    capture: watcher_desktop.DesktopCapture | None = None
                    try:
                        with (
                            mock.patch.object(watcher_state, 'CONFIG_DIR', profile_root),
                            mock.patch.object(
                                watcher_state, 'STATE_PATH',
                                profile_root / 'upload_state.json',
                            ),
                            mock.patch.object(
                                watcher_desktop, 'msfs_running',
                                side_effect=simulator_status,
                            ),
                            mock.patch.object(
                                flight_recorder_module, 'msfs_running',
                                side_effect=simulator_status,
                            ),
                            mock.patch.object(
                                flight_recorder_module, 'SimConnectFlightClient',
                                return_value=DelayedTelemetryClient(),
                            ),
                            mock.patch.object(
                                watcher_desktop, 'WatcherThread',
                                return_value=photo_worker,
                            ) as worker_factory,
                        ):
                            capture = watcher_desktop.DesktopCapture(
                                mock.Mock(), lambda: config, owner, lambda: target,
                                utc_preference=mock.Mock(enabled=False),
                            )
                            capture._connection = mock.Mock(return_value=(
                                config, port, target, target.binding(),
                            ))

                            def emit(level: str, message: str) -> None:
                                """Observe recorder persistence without replacing it.

                                Args:
                                    level (str): Recorder event severity.
                                    message (str): Recorder event text.
                                Returns:
                                    None: Signals after the first row is flushed.
                                """
                                if 'first telemetry sample saved' in message:
                                    sample_saved.set()
                                capture.events.put((level, message))

                            capture.emit = emit
                            capture.start_contextual(
                                lambda _cancelled: target, threading.Event(),
                            )
                            recorder = capture.recorder
                            worker = capture.worker
                            self.assertIsNotNone(recorder)
                            self.assertIs(photo_worker, worker)
                            self.assertIs(target, capture.contextual_target)
                            worker_factory.assert_called_once_with(
                                config, capture.events, target,
                                gui_admission=(owner, port),
                            )
                            worker.start.assert_called_once_with()
                            worker.configure_drain.assert_called_once_with(
                                recorder.directory, None, fresh_start=True,
                            )
                            plan = next(
                                plan for plan in pending_sessions(
                                    capture.root, target.binding(),
                                ) if plan.directory == recorder.directory
                            )
                            self.assertTrue(plan.reports_enabled)
                            self.assertEqual(target.binding(), plan.binding)
                            self.assertEqual(
                                'https://gallery.example.test #9',
                                recorder.gallery_identity,
                            )
                            self.assertTrue(
                                startup_checked.wait(PREPARATION_WAIT_SECONDS),
                            )
                            self.assertFalse(recorder.has_report_samples())
                            self.assertEqual(
                                not initially_running,
                                plan.reports_require_telemetry,
                            )
                            simulator_running.set()
                            sample_admitted.set()
                            self.assertTrue(sample_saved.wait(PREPARATION_WAIT_SECONDS))
                            simulator_running.clear()
                            self.assertTrue(recorder.has_report_samples())
                            recorder.stop()
                            recorder.join(PREPARATION_WAIT_SECONDS)
                            self.assertFalse(recorder.is_alive())
                            suppress_empty_capture_reports([plan], recorder)
                            self.assertTrue(plan.reports_enabled)
                            self.assertTrue(recorder.verify_terminal_checkpoint())
                    finally:
                        if capture is not None:
                            if capture.recorder is not None and capture.recorder.is_alive():
                                capture.recorder.stop()
                                capture.recorder.join(PREPARATION_WAIT_SECONDS)
                            if capture.lease is not None:
                                capture.lease.release()

        with tempfile.TemporaryDirectory() as temporary:
            recorder, opted_out = watcher_desktop.prepare_capture_recording(
                Path(temporary), FlightPreferences(reports=False), 'a' * 64,
                'Photos-only gallery', '', lambda _level, _message: None,
                reports_require_telemetry=True,
            )
            self.assertFalse(opted_out.reports_enabled)
            recorder, empty = watcher_desktop.prepare_capture_recording(
                Path(temporary), FlightPreferences(), 'a' * 64,
                'Photos-only gallery', '', lambda _level, _message: None,
                reports_require_telemetry=True,
            )
            self.assertTrue(empty.reports_enabled)
            recorder.stop()
            suppress_empty_capture_reports([empty], recorder)
            self.assertFalse(empty.reports_enabled)
            self.assertTrue(SessionPlan.load(empty.directory).reports_enabled)

    def test_update_continuation_rejects_changed_or_frozen_boundary(self) -> None:
        """Require the exact original folder, recursion and open cutoff state.

        Returns:
            None: Frozen, cut off, redirected-folder, changed-recursion and
                escaped-path manifests are refused before scan or upload.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / 'watch'
            workspace = root / 'session'
            folder.mkdir()
            workspace.mkdir()
            old_photo = folder / 'existing.jpg'
            old_photo.write_bytes(b'historical')
            first = self.make_watcher(folder, workspace)
            first.configure_drain(workspace, {old_photo})
            manifest = workspace / 'watch-drain.json'
            baseline = read_document(manifest)
            outside = root / 'outside.jpg'
            mutations = (
                ('frozen', True),
                ('cutoff', 123.0),
                ('folder', str(root)),
                ('recursive', True),
                ('initial', [str(outside)]),
            )
            for field, replacement in mutations:
                with self.subTest(field=field):
                    row = dict(baseline)
                    row[field] = replacement
                    self.main.atomic_write_json(manifest, row)
                    resumed = self.make_watcher(folder, workspace)
                    with self.assertRaises(ValueError):
                        resumed.configure_drain(
                            workspace, None, resume=True, continuation=True,
                        )
                    resumed.upload_watched_file.assert_not_called()
            self.main.atomic_write_json(manifest, baseline)

    def test_unexpected_worker_error_reports_source_without_exception_text(self) -> None:
        """Keep an unexpected failure actionable without retaining secrets.

        Returns:
            None: Durable recovery state and UI event contain phase, class and
                local source location but omit the exception's secret message.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / 'watch'
            folder.mkdir()
            watcher = self.make_watcher(folder, root)
            watcher._diagnostic_phase = 'inventory'
            secret = 'token=fixture-secret C:\\private\\photo.jpg'
            watcher._run_owned = mock.Mock(
                side_effect=ValueError(secret),
            )
            with mock.patch.object(logging, 'error') as log_error:
                MAIN.WatcherThread.run(watcher)

            diagnostic = watcher.drain_error
            self.assertIn('phase=inventory', diagnostic)
            self.assertIn('error_type=ValueError', diagnostic)
            self.assertIn(
                'source=winapp/uploader/watcher/workers/watcher.py:'
                'WatcherThread.run:',
                diagnostic,
            )
            self.assertNotIn(secret, diagnostic)
            self.assertNotIn('fixture-secret', diagnostic)
            self.assertNotIn('photo.jpg', diagnostic)
            event = watcher.events.get_nowait()
            self.assertEqual('error', event[0])
            self.assertEqual(diagnostic, event[1])
            self.assertIn(diagnostic, log_error.call_args.args[0])
            finished = watcher.events.get_nowait()
            self.assertEqual('watcher_start_finished', finished['kind'])

    def test_update_continuation_refuses_symlinked_history_path(self) -> None:
        """Reject a symlink even when its destination stays inside the folder.

        Returns:
            None: Continuation refuses redirected path identity before work.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / 'watch'
            workspace = root / 'session'
            folder.mkdir()
            workspace.mkdir()
            target = folder / 'target.jpg'
            target.write_bytes(b'photo')
            link = folder / 'linked.jpg'
            try:
                link.symlink_to(target)
            except OSError:
                self.skipTest('Symlink creation is unavailable on this runner.')
            first = self.make_watcher(folder, workspace)
            first.configure_drain(workspace, {target})
            manifest = workspace / 'watch-drain.json'
            row = read_document(manifest)
            row['initial'] = [str(link)]
            self.main.atomic_write_json(manifest, row)
            resumed = self.make_watcher(folder, workspace)

            with self.assertRaises(ValueError):
                resumed.configure_drain(
                    workspace, None, resume=True, continuation=True,
                )
            resumed.upload_watched_file.assert_not_called()

    def test_update_continuation_retains_linked_target_history_gate(self) -> None:
        """Do not let an unfrozen continuation bypass target-owned history.

        Returns:
            None: A different destination without preexisting linked state is
                refused and its acquired destination lease is released.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / 'watch'
            workspace = root / 'session'
            folder.mkdir()
            workspace.mkdir()
            first = self.make_watcher(folder, workspace)
            first.configure_drain(workspace, set())
            target = mock.Mock()
            target.binding.return_value = 'b' * 64
            resumed = self.make_watcher(folder, workspace)
            resumed.linked_target = target
            resumed._linked_lease = mock.Mock()
            state = mock.Mock(preexisting=False)
            with mock.patch.object(watcher_state, 'LinkedUploadState', return_value=state):
                with self.assertRaisesRegex(ValueError, 'history is missing'):
                    resumed.configure_drain(
                        workspace, None, resume=True, continuation=True,
                    )
            resumed._linked_lease.acquire.assert_called_once_with()
            resumed._linked_lease.release.assert_called_once_with()

    def test_interrupted_initial_scan_never_admits_historical_photos(self) -> None:
        """Keep startup exclusions safe when Stop arrives during folder reading.

        Returns:
            None: Preparation stays frozen until a background scan accepts nothing.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder, workspace = root / "watch", root / "session"
            folder.mkdir()
            workspace.mkdir()
            old = folder / "existing.jpg"
            old.write_bytes(b"preexisting screenshot")
            watcher = self.make_watcher(folder, workspace)
            owner_thread = threading.get_ident()
            scan_threads: list[int] = []

            def capture_initial(
                selected: Path, suffixes: set[str], recursive: bool,
            ) -> list[MAIN.WatchSource]:
                """Stop during the worker-owned initial directory observation.

                Args:
                    selected (Path): Exact fixture screenshot folder.
                    suffixes (set[str]): Production image extensions.
                    recursive (bool): Captured recursion preference.

                Returns:
                    list[MAIN.WatchSource]: Original observation, which stays excluded.
                """
                self.assertEqual(folder, selected)
                self.assertIn('.jpg', suffixes)
                self.assertFalse(recursive)
                scan_threads.append(threading.get_ident())
                watcher.request_drain()
                watcher.stop_event.set()
                return [observe_watch_source(old, time.time())]

            with mock.patch.object(watcher_worker, "discover_watch_sources", side_effect=capture_initial) as scan:
                watcher.configure_drain(workspace, None)
                before = read_document(watcher.drain_manifest)
                self.assertIs(before["initial_captured"], False)
                self.assertIs(before["frozen"], True)
                scan.assert_not_called()
                worker = threading.Thread(target=watcher._run_owned, daemon=True)
                worker.start()
                worker.join(PREPARATION_WAIT_SECONDS)
                self.assertFalse(worker.is_alive())

            self.assertEqual(1, len(scan_threads))
            self.assertNotEqual(owner_thread, scan_threads[0])
            self.assertEqual({old}, watcher.initial_paths)
            after = read_document(watcher.drain_manifest)
            self.assertIs(after["frozen"], True)
            self.assertEqual([], after["pending"])
            watcher.upload_watched_file.assert_not_called()
            self.assertTrue(old.exists())

    def test_cutoff_uses_saved_recursive_choice_after_config_changes(self) -> None:
        """Do not lose nested photos admitted by the original Stop cutoff.

        Returns:
            None: The resumed drain uploads its previously eligible nested file.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            watched = root / 'watch'
            watched.mkdir()
            nested = watched / 'nested'
            nested.mkdir()
            source = nested / 'photo.jpg'
            source.write_bytes(b'synthetic image')
            workspace = root / 'flight'
            workspace.mkdir()
            worker = self.make_watcher(watched, workspace)
            worker.config.watch_recursive = False
            worker._watch_folder_override = watched
            worker._watch_recursive_override = True
            worker.configure_drain(workspace, ())
            worker.request_drain()
            worker._run_owned()
            worker.upload_watched_file.assert_called_once()
            self.assertEqual(source, worker.upload_watched_file.call_args.args[1])
            saved = json.loads((workspace / 'watch-drain.json').read_text())
            self.assertTrue(saved['frozen'])
            self.assertEqual([], saved['pending'])
            self.assertTrue(saved['recursive'])

    def test_prior_worker_skip_is_not_repeated_in_the_same_session(self) -> None:
        """Do not requery one photograph already handled by this watcher.

        Returns:
            None: The next scan retains the same per-worker decision.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            watched = root / 'watch'
            watched.mkdir()
            source = watched / 'photo.jpg'
            source.write_bytes(b'synthetic image')
            worker = self.make_watcher(watched, root)
            worker.remote_inventory.refresh.return_value = True
            worker.remote_inventory.has_hash.return_value = True
            worker.scan_once(watched, 'https://gallery.example')
            worker.scan_once(watched, 'https://gallery.example')
            worker.remote_inventory.refresh.assert_called_once()
            worker.upload_watched_file.assert_not_called()

    def test_source_deletion_follows_confirmed_upload_but_not_inventory_match(self) -> None:
        """Delete requests belong only to a positively confirmed fresh upload.

        Returns:
            None: An inventory match remains on disk; fresh ACK uses the exact
                captured source snapshot for the Windows deletion owner.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / 'watch'
            folder.mkdir()
            workspace = root / 'session'
            workspace.mkdir()
            uploaded = folder / 'uploaded.jpg'
            uploaded.write_bytes(b'confirmed bytes')
            worker = self.make_watcher(folder, workspace)
            worker.config.delete_uploaded_files = True
            worker.upload_watched_file.return_value = {
                'ok': True, 'uploaded': 1, 'scanned': 0,
            }
            with mock.patch.object(
                watcher_worker, 'delete_verified_linked_source',
            ) as delete:
                worker.scan_once(folder, 'https://gallery.example.test/upload')
                delete.assert_called_once()
                snapshot = delete.call_args.args[0]
                self.assertEqual(uploaded, snapshot.path)
                self.assertEqual(
                    hashlib.sha256(b'confirmed bytes').hexdigest(),
                    snapshot.expected_sha256,
                )

                duplicate = folder / 'already-present.jpg'
                duplicate.write_bytes(b'existing bytes')
                worker.remote_inventory.refresh.return_value = True
                worker.remote_inventory.has_hash.return_value = True
                worker.initial_paths.clear()
                worker.scan_once(folder, 'https://gallery.example.test/upload')
                delete.assert_called_once()
                self.assertTrue(duplicate.exists())

    def test_existing_startup_files_are_never_admitted(self) -> None:
        """Preserve the rule that pre-existing photos are ignored on start.

        Returns:
            None: Existing files remain outside the accepted drain queue.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / "watch"
            workspace = root / "session"
            folder.mkdir()
            workspace.mkdir()
            old_photo = folder / "existing.png"
            old_photo.write_bytes(b"old image")
            watcher = self.make_watcher(folder, workspace)
            watcher.configure_drain(workspace, {old_photo})

            with mock.patch.object(
                watcher_worker, "discover_watch_sources_partial",
                return_value=watch_discovery.WatchDiscoveryResult(
                    sources=(observe_watch_source(old_photo, time.time()),),
                    complete=True, failure_counts={}, failure_details=(),
                ),
            ):
                watcher.scan_once(folder, "https://gallery.example.test/upload")

            watcher.upload_watched_file.assert_not_called()
            self.assertEqual(set(), watcher.accepted_paths)
            saved = read_document(workspace / "watch-drain.json")
            self.assertEqual([], saved["pending"])

    def test_linked_scan_rechecks_changed_bytes_but_not_acknowledged_photo(self) -> None:
        """Use fresh linked inventory for a change without polling known bytes.

        Returns:
            None: Each stable path/digest pair is checked once by the same
                worker and stays out of its accepted queue once acknowledged.
        """
        with tempfile.TemporaryDirectory() as temporary:
            folder = Path(temporary)
            workspace = folder / "session"
            workspace.mkdir()
            path = folder / "photo.jpg"
            path.write_bytes(b"original")
            worker = self.make_watcher(folder, workspace)
            worker.configure_drain(workspace, ())
            worker.linked_target = mock.Mock()
            worker.state = mock.Mock()
            worker.state.has_unresolved_upload.return_value = False
            worker.state.already_uploaded_hash.return_value = False
            worker.state.has_uncertain_source.return_value = False
            worker.remote_inventory.has_hash.return_value = True

            worker.scan_once(folder, "https://gallery.example.test")
            worker.scan_once(folder, "https://gallery.example.test")
            worker.remote_inventory.refresh.assert_called_once()
            self.assertEqual(set(), worker.accepted_paths)

            path.write_bytes(b"changed")
            worker.scan_once(folder, "https://gallery.example.test")
            self.assertEqual(2, worker.remote_inventory.refresh.call_count)
            worker.upload_watched_file.assert_not_called()
            self.assertEqual([], read_document(
                workspace / "watch-drain.json"
            )["pending"])

    def test_failed_linked_inventory_waits_with_a_recoverable_queue(self) -> None:
        """Wait automatically when a linked gallery temporarily cannot check the head.

        Returns:
            None: The worker retains capture, original cutoff and automatic retry
                evidence, with the source and no attempted transmission.
        """
        with tempfile.TemporaryDirectory() as temporary:
            folder = Path(temporary)
            workspace = folder / "session"
            workspace.mkdir()
            path = folder / "photo.jpg"
            path.write_bytes(b"original")
            worker = self.make_watcher(folder, workspace)
            worker.configure_drain(workspace, ())
            worker.linked_target = mock.Mock()
            worker.linked_target.session.can_upload.return_value = True
            worker.state = mock.Mock()
            worker.state.has_unresolved_upload.return_value = False
            worker.state.already_uploaded_hash.return_value = False
            worker.state.has_uncertain_source.return_value = False
            worker.remote_inventory.refresh.return_value = False

            worker.scan_once(folder, "https://gallery.example.test")
            self.assertFalse(worker.stop_event.is_set())
            row = read_document(workspace / "watch-drain.json")
            self.assertEqual([str(path)], row["pending"])
            self.assertEqual('retry_wait', row['items'][0]['state'])
            self.assertEqual(0.0, row['cutoff'])
            self.assertGreater(row['items'][0]['next_retry_at'], time.time())
            worker.upload_watched_file.assert_not_called()
            self.assertEqual(b"original", path.read_bytes())

    def test_persisted_cutoff_recovers_last_partial_file_after_restart(self) -> None:
        """Drain a file created before Stop even when stability completes later.

        Returns:
            None: Restart restores the cutoff and safely acknowledges the file.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / "watch"
            workspace = root / "session"
            folder.mkdir()
            workspace.mkdir()
            partial = folder / "last-photo.png"
            partial.write_bytes(b"partial at stop")

            first = self.make_watcher(folder, workspace)
            first.configure_drain(workspace, set())
            first.request_drain()
            saved = read_document(workspace / "watch-drain.json")
            cutoff = saved.get("cutoff")
            self.assertIsInstance(cutoff, (int, float))
            self.assertGreater(float(cutoff), 0.0)
            self.assertTrue(saved["frozen"])

            restarted = self.make_watcher(folder, workspace)
            restarted.configure_drain(workspace, set(), resume=True)
            self.assertEqual(float(cutoff), restarted.drain_requested_at)
            restarted.stability.stable.return_value = True

            with mock.patch.object(
                watcher_worker, "discover_watch_sources_partial",
                return_value=watch_discovery.WatchDiscoveryResult(
                    sources=(observe_watch_source(partial, time.time()),),
                    complete=True, failure_counts={}, failure_details=(),
                ),
            ):
                restarted.run()

            restarted.upload_watched_file.assert_called_once()
            final = read_document(workspace / "watch-drain.json")
            self.assertEqual([], final["pending"])
            self.assertTrue(final["frozen"])

    def test_app_resumes_empty_unfrozen_cutoff_and_finds_final_photo(self) -> None:
        """Resume a persisted Stop before its final cutoff scan completed.

        Returns:
            None: The last pre-cutoff photo is restored, admitted and uploaded.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / "watch"
            workspace = root / "session"
            folder.mkdir()
            workspace.mkdir()
            initial_photo = folder / "startup.png"
            final_photo = folder / "last-copy.png"
            initial_photo.write_bytes(b"pre-existing startup photo")
            final_photo.write_bytes(b"last copy completed before Stop cutoff")
            cutoff = final_photo.stat().st_ctime
            self.main.atomic_write_json(workspace / "watch-drain.json", {
                "schema_version": 1,
                "folder": str(folder),
                "recursive": False,
                "initial": [str(initial_photo)],
                "pending": [],
                "frozen": False,
                "cutoff": cutoff,
                "checkpoint": cutoff,
                "error": "",
            })

            app = object.__new__(self.main.WatcherApp)
            app.config = self.main.WatcherConfig(
                gallery_url="https://gallery.example.test",
                api_key="fixture-key",
                watched_folder=str(folder),
                watch_recursive=False,
                delete_uploaded_files=False,
            )
            app.config._snapshot_token = object()
            app.config_store = mock.Mock()
            app.mode_owner = mock.Mock()
            app.mode_owner.view.return_value.state = 'legacy'
            app.events = queue.Queue()
            app.linking_manager = mock.Mock()
            app.linking_manager.linked_upload_mode_selected.return_value = False
            app.flights = mock.Mock()
            app.flights.pending.return_value = [mock.Mock(directory=workspace)]
            state_factory = watcher_state.UploadState

            with (
                mock.patch.object(watcher_state, "CONFIG_DIR", root / "profile"),
                mock.patch.object(
                    watcher_worker.WatcherThread, "start"
                ) as start_worker,
                mock.patch.object(watcher_worker, "SimConnectCameraClient") as simconnect,
                mock.patch.object(
                    watcher_state,
                    "UploadState",
                    side_effect=lambda: state_factory(
                        workspace / "upload-state.json"
                    ),
                ),
                mock.patch.object(
                    watch_common, "FileStabilityTracker"
                ) as stability_factory,
                mock.patch.object(
                    http_transport, "RemoteInventorySession"
                ) as inventory_factory,
                mock.patch.object(
                    watcher_worker.WatcherThread,
                    "upload_watched_file",
                    return_value={"uploaded": 1, "scanned": 1},
                ) as upload_photo,
            ):
                simconnect.return_value.diagnostics_snapshot.return_value = {}
                stability_factory.return_value.stable.return_value = True
                inventory_factory.return_value.has_hash.return_value = False

                worker = app.resume_flight_photos(workspace)

                if worker is None:
                    self.fail("An unfrozen empty Stop queue must be resumed.")
                start_worker.assert_called_once_with()
                self.assertEqual(cutoff, worker.drain_requested_at)
                self.assertEqual({initial_photo}, worker.initial_paths)
                self.assertTrue(worker.drain_only)

                # start is mocked so run the real cutoff reconciliation inline.
                worker.run()

            upload_photo.assert_called_once()
            self.assertEqual(final_photo, upload_photo.call_args.args[1])
            self.assertNotIn(initial_photo, worker.accepted_paths)
            saved = read_document(workspace / "watch-drain.json")
            self.assertEqual([], saved["pending"])
            self.assertTrue(saved["frozen"])

    def test_file_created_after_stop_cutoff_is_excluded(self) -> None:
        """Exclude later folder arrivals while draining the frozen boundary.

        Returns:
            None: Only the pre-cutoff photo is uploaded and acknowledged.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / "watch"
            workspace = root / "session"
            folder.mkdir()
            workspace.mkdir()
            before = folder / "before-stop.png"
            late = folder / "after-stop.png"
            before.write_bytes(b"accepted image")
            watcher = self.make_watcher(folder, workspace)
            watcher.configure_drain(workspace, set())

            def upload_then_create_late_file(
                upload_url: str,
                path: Path,
                metadata_fields: dict[str, str],
                file_hash: str,
                expected_size: int | None,
            ) -> dict[str, int]:
                """Request Stop during one accepted upload, then add a later file.

                Args:
                    upload_url (str): Fixture endpoint unused by the mock.
                    path (Path): Accepted photo currently being uploaded.
                    metadata_fields (dict[str, str]): Empty metadata fixture.
                    file_hash (str): Captured source digest supplied by the watcher.
                    expected_size (int | None): Captured source byte count.

                Returns:
                    dict[str, int]: Successful acknowledgement for the first file.
                """
                watcher.request_drain()
                late.write_bytes(b"created after stop")
                return {"uploaded": 1, "scanned": 1}

            watcher.upload_watched_file.side_effect = upload_then_create_late_file
            watcher.config.scan_interval_seconds = 0.0
            watcher.initial_captured = True

            watcher.run()

            self.assertEqual(1, watcher.upload_watched_file.call_count)
            self.assertEqual(before, watcher.upload_watched_file.call_args.args[1])
            final = read_document(workspace / "watch-drain.json")
            self.assertNotIn(str(late), final["pending"])
            self.assertFalse(final["pending"])

    def test_upload_failure_keeps_the_accepted_photo_durable(self) -> None:
        """Keep a post-dispatch uncertain photo queued without a blind retry.

        Returns:
            None: Pending identity, ongoing capture and unknown outcome remain observable.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / "watch"
            workspace = root / "session"
            folder.mkdir()
            workspace.mkdir()
            photo = folder / "retry.png"
            photo.write_bytes(b"retry image")
            watcher = self.make_watcher(folder, workspace)
            watcher.configure_drain(workspace, set())
            watcher._reconcile_watch_queue(folder)
            def lose_response(
                upload_url: str, source: Path, fields: dict[str, str],
                expected_hash: str, expected_size: int,
            ) -> None:
                """Lose a reply after the original head's actual dispatch marker.

                Args:
                    upload_url (str): Synthetic captured endpoint.
                    source (Path): Exact fixture head source.
                    fields (dict[str, str]): Optional synthetic camera metadata.
                    expected_hash (str): Exact source SHA-256.
                    expected_size (int): Source byte size.

                Returns:
                    None: Always raises instead of returning an acknowledgement.

                Raises:
                    LegacyUploadResponseError: Synthetic post-dispatch reply loss.
                """
                watcher._mark_watch_dispatch()
                raise self.main.LegacyUploadResponseError(None)

            watcher.upload_watched_file.side_effect = lose_response

            watcher.scan_once(folder, "https://gallery.example.test/upload")

            saved = read_document(workspace / "watch-drain.json")
            self.assertEqual([str(photo)], saved["pending"])
            watcher.upload_watched_file.assert_called_once()
            self.assertFalse(watcher.stop_event.is_set())
            self.assertEqual('uncertain', saved['items'][0]['state'])
            self.assertNotIn(str(photo), watcher.state.data["failures"])

    def test_resume_rejects_a_path_outside_the_bound_watch_folder(self) -> None:
        """Refuse a tampered durable queue that names another folder's file.

        Returns:
            None: No outside path becomes accepted for the resumed worker.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / "watch"
            workspace = root / "session"
            outside = root / "other"
            folder.mkdir()
            workspace.mkdir()
            outside.mkdir()
            owned_photo = folder / "owned.png"
            outside_photo = outside / "foreign.png"
            owned_photo.write_bytes(b"owned")
            outside_photo.write_bytes(b"foreign")
            self.main.atomic_write_json(workspace / "watch-drain.json", {
                "schema_version": 1,
                "folder": str(folder),
                "recursive": False,
                "initial": [],
                "pending": [str(owned_photo), str(outside_photo)],
                "frozen": True,
                "cutoff": 1.0,
                "checkpoint": 1.0,
                "error": "",
            })
            watcher = self.make_watcher(folder, workspace)

            with self.assertRaises(ValueError):
                watcher.configure_drain(workspace, set(), resume=True)

            self.assertNotIn(outside_photo, watcher.accepted_paths)

    def test_unbound_upload_history_does_not_skip_another_gallery(self) -> None:
        """Do not treat old global history as evidence for this destination.

        Returns:
            None: The existing file still enters the current upload workflow.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / "watch"
            workspace = root / "session"
            folder.mkdir()
            workspace.mkdir()
            photo = folder / "known.png"
            payload = b"known uploaded photo"
            photo.write_bytes(payload)
            digest = self.main.sha256_file(photo)
            watcher = self.make_watcher(folder, workspace)
            watcher.state.mark_uploaded(photo, digest, len(payload), {
                "uploaded": 1,
                "scanned": 1,
            })
            watcher.configure_drain(workspace, set())
            watcher._reconcile_watch_queue(folder)

            watcher.scan_once(folder, "https://gallery.example.test/upload")

            watcher.upload_watched_file.assert_called_once()
            self.assertEqual(set(), watcher.accepted_paths)
            saved = read_document(workspace / "watch-drain.json")
            self.assertEqual([], saved["pending"])

    def test_resume_reuses_the_exact_contextual_watcher_key(self) -> None:
        """Retain the original keyed target for an in-process drain retry.

        Returns:
            None: A changed linked session refuses recovery before any worker starts.
        """
        with tempfile.TemporaryDirectory() as directory:
            workspace = Path(directory)
            self.main.atomic_write_json(workspace / "watch-drain.json", {
                "folder": directory,
                "recursive": False,
                "pending": ["retained-photo"],
                "frozen": True,
            })
            session = mock.Mock()
            issuer = "https://gallery.example.test"
            target = LinkedUploadTarget(session, issuer, 7, 9, "Screenshots")
            contextual = LinkedUploadTarget(
                session, issuer, 7, 9, "Screenshots", "synthetic watcher key",
            )
            app = WatcherAppFixture()
            app._contextual_watch_target = contextual
            app.capture_linked_target.return_value = target
            app.flights.pending.return_value = [mock.Mock(directory=workspace)]
            with (
                mock.patch.object(watcher_state, "capture_worker_config"),
                mock.patch.object(watcher_ui, "WatcherThread") as worker,
            ):
                result = self.main.WatcherApp.resume_flight_photos(app, workspace)
                self.assertIs(worker.return_value, result)
                self.assertIs(contextual, worker.call_args.args[2])
                app.capture_linked_target.return_value = LinkedUploadTarget(
                    mock.Mock(), issuer, 7, 9, "Screenshots",
                )
                with self.assertRaisesRegex(ValueError, "gallery changed"):
                    self.main.WatcherApp.resume_flight_photos(app, workspace)
                worker.assert_called_once()

    def test_cancellation_preserves_unfinished_queue(self) -> None:
        """Keep a queued photo when the watcher stops before processing it.

        Returns:
            None: Cancellation never removes an unacknowledged path.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / "watch"
            workspace = root / "session"
            folder.mkdir()
            workspace.mkdir()
            photo = folder / "cancelled.png"
            photo.write_bytes(b"cancelled upload")
            watcher = self.make_watcher(folder, workspace)
            watcher.configure_drain(workspace, set())
            watcher._reconcile_watch_queue(folder)
            watcher.stop_event.set()

            watcher.scan_once(folder, "https://gallery.example.test/upload")

            saved = read_document(workspace / "watch-drain.json")
            self.assertEqual([str(photo)], saved["pending"])

    def test_unresolved_queue_blocks_finalization_and_revoke(self) -> None:
        """Never call revoke or mark completion while a photo remains pending.

        Returns:
            None: The finalization worker records an error before revocation.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / "watch"
            workspace = root / "session"
            folder.mkdir()
            workspace.mkdir()
            photo = folder / "pending.png"
            photo.write_bytes(b"pending upload")
            watcher = self.make_watcher(folder, workspace)
            watcher.configure_drain(workspace, set())
            watcher._reconcile_watch_queue(folder)
            revoke_calls: list[str] = []

            def wait_for_workers(
                cancel: threading.Event, deadline: float
            ) -> None:
                """Fail the finalization barrier when a queued photo remains.

                Args:
                    cancel (threading.Event): Finalization cancellation event.
                    deadline (float): Monotonic operation deadline.

                Returns:
                    None: Raises before the revoke callback when the queue is pending.

                Raises:
                    RuntimeError: A durable accepted photo is unresolved.
                """
                saved = read_document(
                    workspace / "watch-drain.json"
                )
                if saved["pending"]:
                    raise RuntimeError("Accepted photographs remain pending.")

            def submit_revoke() -> None:
                """Record whether the finalization worker reached server revoke.

                Returns:
                    None: Appends a fixture marker after the revoke callback.
                """
                revoke_calls.append("sent")

            operation = FinalizationWorker(
                [],
                "https://gallery.example.test/upload",
                "fixture-key",
                wait_for_workers,
                submit_revoke,
                True,
            )
            operation.run()

            self.assertEqual("error", operation.snapshot().phase)
            self.assertFalse(operation.server_request_sent)
            self.assertEqual([], revoke_calls)

    def test_partial_recursive_scan_admits_safe_subtree_then_recovers_complete_scan(self) -> None:
        """Admit safe candidates but wait for full coverage before scan freshness.

        Returns:
            None: A later full pass admits the hidden subtree at its later FIFO position.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / 'watch'
            workspace = root / 'session'
            blocked = folder / 'blocked'
            safe = folder / 'safe'
            blocked.mkdir(parents=True)
            safe.mkdir()
            workspace.mkdir()
            hidden = blocked / 'hidden.png'
            visible = safe / 'visible.png'
            hidden.write_bytes(b'hidden candidate')
            visible.write_bytes(b'visible candidate')
            watcher = self.make_watcher(folder, workspace)
            watcher.config.watch_recursive = True
            watcher.configure_drain(workspace, set())
            real_scandir = watch_discovery.os.scandir

            def selective_scandir(
                path: str | os.PathLike[str],
            ) -> Iterator[os.DirEntry[str]]:
                """Make only one nested subtree unavailable to the producer.

                Args:
                    path (str | os.PathLike[str]): Directory passed by discovery.
                Returns:
                    Iterator[os.DirEntry[str]]: Native accessible directory entries.
                Raises:
                    PermissionError: The synthetic blocked subtree is inaccessible.
                """
                if Path(path) == blocked:
                    raise PermissionError('fixture subtree unavailable')
                return real_scandir(path)

            with mock.patch.object(
                watch_discovery.os, 'scandir', side_effect=selective_scandir,
            ):
                self.assertEqual(1, watcher._reconcile_watch_queue(folder))
            first = watcher._queue.items()
            self.assertEqual([str(visible)], [item.source.path for item in first])
            self.assertTrue(watcher._discovery_incomplete)
            self.assertEqual({'directory_unreadable': 1},
                             watcher._discovery_failure_counts)
            self.assertEqual(0, watcher._queue.scan_generation)
            self.assertIn('incomplete', watcher._producer_error)

            self.assertEqual(1, watcher._reconcile_watch_queue(folder))
            items = watcher._queue.items()
            self.assertEqual([str(visible), str(hidden)],
                             [item.source.path for item in items])
            self.assertEqual([1, 2], [item.sequence for item in items])
            self.assertFalse(watcher._discovery_incomplete)
            self.assertEqual({}, watcher._discovery_failure_counts)
            self.assertEqual(1, watcher._queue.scan_generation)
            self.assertEqual('', watcher._producer_error)

    def test_partial_scan_in_progress_cannot_complete_finished_queue(self) -> None:
        """Keep the final barrier closed across a partial producer publication.

        Returns:
            None: A held scan owner prevents queue completion until its incomplete
                state clears and a later reconciliation completes successfully.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / 'watch'
            workspace = root / 'session'
            folder.mkdir()
            workspace.mkdir()
            watcher = self.make_watcher(folder, workspace)
            watcher.configure_drain(workspace, set())
            watcher._queue.reconcile([], scan_complete=True)
            watcher._queue.finish(
                time.time() - FINISH_BARRIER_PAST_CUTOFF_SECONDS,
            )
            watcher._queue.reconcile([], scan_complete=True)
            watcher.drain_event.set()
            watcher._discovery_incomplete = True
            watcher._producer_error = ''
            original_complete = watcher._queue.complete
            watcher._queue.complete = mock.Mock(wraps=original_complete)
            scan_returned = threading.Event()
            consumer_waiting = threading.Event()
            restored_scan_recorded = False

            def no_op_scan(_folder: Path, _upload_url: str) -> None:
                """Represent scan work completed while producer owns its barrier.

                Args:
                    _folder (Path): Configured watched folder.
                    _upload_url (str): Captured endpoint passed by the owner.
                Returns:
                    None: Signals that the consumer reached its completion check.
                """
                nonlocal restored_scan_recorded
                if not restored_scan_recorded:
                    # _run_owned restores the journal after start. Establish the
                    # previously sufficient complete witness after that restore.
                    watcher._queue.reconcile([], scan_complete=True)
                    restored_scan_recorded = True
                scan_returned.set()

            watcher.scan_once = no_op_scan
            watcher._ensure_capture_producer = mock.Mock()
            original_wake_wait = watcher._consumer_wake.wait

            def observe_consumer_wait(timeout: float | None = None) -> bool:
                """Signal that incomplete evidence withheld the Finish attempt.

                Args:
                    timeout (float | None): Existing consumer poll interval.
                Returns:
                    bool: Delegates the ordinary wake event result.
                """
                consumer_waiting.set()
                return original_wake_wait(timeout)

            watcher._consumer_wake.wait = observe_consumer_wait
            watcher._scan_lock.acquire()
            self.addCleanup(watcher.stop)
            watcher.start()
            self.addCleanup(watcher.join, PREPARATION_WAIT_SECONDS)
            try:
                self.assertTrue(scan_returned.wait(PREPARATION_WAIT_SECONDS))
                self.assertTrue(consumer_waiting.wait(PREPARATION_WAIT_SECONDS))
                watcher._queue.complete.assert_not_called()
                self.assertTrue(watcher.is_alive())
                self.assertFalse(watcher._queue.data['completed'])
            finally:
                watcher._scan_lock.release()
                watcher._discovery_incomplete = False
                # The held scan can only clear its barrier with new complete
                # evidence; this is deliberately later than the consumer check.
                watcher._queue.reconcile([], scan_complete=True)
                watcher._consumer_wake.set()
            watcher.join(PREPARATION_WAIT_SECONDS)
            self.assertFalse(watcher.is_alive())
            watcher._queue.complete.assert_called_once()
            self.assertTrue(watcher._queue.data['completed'])

    def test_real_worker_keeps_initial_boundary_uninitialized_on_partial_scan(self) -> None:
        """Refuse startup when a recursive exclusion subtree is unavailable.

        Returns:
            None: No partial initial observation can become protected exclusions.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            folder = root / 'watch'
            workspace = root / 'session'
            blocked = folder / 'blocked'
            blocked.mkdir(parents=True)
            workspace.mkdir()
            (blocked / 'existing.png').write_bytes(b'existing startup photo')
            watcher = self.make_watcher(folder, workspace)
            watcher.config.watch_recursive = True
            watcher.configure_drain(workspace, None)
            real_scandir = watch_discovery.os.scandir

            def selective_scandir(
                path: str | os.PathLike[str],
            ) -> Iterator[os.DirEntry[str]]:
                """Fail the nested directory during the real startup scan.

                Args:
                    path (str | os.PathLike[str]): Directory passed by discovery.
                Returns:
                    Iterator[os.DirEntry[str]]: Native iterator for the root.
                Raises:
                    PermissionError: The startup exclusion boundary is unknown.
                """
                if Path(path) == blocked:
                    raise PermissionError('fixture startup boundary unavailable')
                return real_scandir(path)

            with mock.patch.object(
                watch_discovery.os, 'scandir', side_effect=selective_scandir,
            ):
                watcher._run_owned()
            self.assertFalse(watcher.initial_captured)
            self.assertFalse(watcher._queue.data['initial_captured'])
            self.assertEqual([], watcher._queue.data['initial'])
            self.assertTrue(watcher.stop_event.is_set())


if __name__ == "__main__":
    unittest.main()
