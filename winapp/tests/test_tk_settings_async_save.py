# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_tk_settings_async_save.py
# Module Type: Windows Tk Settings Worker Tests
# Purpose: Guard responsive and owner-bound explicit Tk settings saves.
# Responsibilities:
#   - Verify authoritative persistence runs outside the Tk caller.
#   - Verify only current read-back results update GUI-owned state.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise the explicit Tk Settings save worker and a Tcl heartbeat."""

import os
import queue
import threading
import tkinter as tk
import unittest
from tkinter import ttk
from typing import Callable
from unittest import mock

from uploader.flight_jobs import connection_binding
from uploader.localization import gettext
from uploader.mode_admission import ModeView
from uploader.mode_coordinator import GuiModeOwner, ModeCoordinatorError
from uploader.upload_mode import ModeRecord
from uploader.watcher import runtime
from uploader.watcher import state as watcher_state
from uploader.watcher.ui.app import WatcherApp


# Purpose: Release all held Settings workers promptly in the hosted fixture.
# Type: float.
# Units: seconds.
# Scope: Settings save worker observation and joins.
# Consumers: TkSettingsAsyncSaveTests.
# Rationale: Five seconds covers bounded event scheduling and reports a hung owner.
SAVE_FIXTURE_WAIT_SECONDS = 5.0


class _ModePortFixture:
    """Represent the replacement mode port returned by a fake config owner."""

    pass


class _BlockingConfigStore:
    """Record config writes and hold one write for deterministic scheduling."""

    def __init__(self, entered: threading.Event, release: threading.Event) -> None:
        """Initialize worker observation barriers.

        Args:
            entered (threading.Event): Set when persistence begins.
            release (threading.Event): Releases persistence after the assertion.

        Returns:
            None: Prepares one blocking owner fixture.
        """
        self.entered = entered
        self.release = release
        self.writer_thread = None

    def save(self, config: watcher_state.WatcherConfig) -> None:
        """Hold a save and record the physical writer thread.

        Args:
            config (WatcherConfig): Exact captured settings object.

        Returns:
            None: Returns after the test releases the write barrier.
        """
        self.writer_thread = threading.get_ident()
        self.entered.set()
        if not self.release.wait(SAVE_FIXTURE_WAIT_SECONDS):
            raise TimeoutError("Test did not release the settings write.")
        config._snapshot_token = object()

    def mode_port(self, config: watcher_state.WatcherConfig) -> _ModePortFixture:
        """Return a harmless fake port for the coordinator fixture.

        Args:
            config (WatcherConfig): Saved config owned by the fixture.

        Returns:
            _ModePortFixture: Stable marker for the fake mode owner.
        """
        return _ModePortFixture()


class _ModeOwner:
    """Execute the selected config operation as a verified mode save."""

    def save(
        self, operation: Callable[[], _ModePortFixture], *,
        first_setup: bool = False,
    ) -> None:
        """Run the captured operation using the production callback contract.

        Args:
            operation (Callable[[], _ModePortFixture]): Captured config write callback.
            first_setup (bool): Explicit first-run permission forwarded by UI.

        Returns:
            None: Completes after the callback returns its replacement mode port.
        """
        self.first_setup = first_setup
        operation()


class TkSettingsAsyncSaveTests(unittest.TestCase):
    """Check worker isolation, exact delivery and failure draft retention."""

    def test_ai_worker_waits_for_the_async_settings_owner(self) -> None:
        """Start AI only from the verified asynchronous settings callback.

        Returns:
            None: Confirms the saved config and connection admission are handed
                to the shared worker owner before AI startup is permitted.
        """
        app = object.__new__(WatcherApp)
        config = watcher_state.WatcherConfig(
            gallery_url="https://gallery.example.test/index.php",
            api_key="fixture-key",
            ai_worker_enabled=True,
        )
        app.config = watcher_state.WatcherConfig()
        app._ordinary_restart_closing = False
        app.updates = mock.Mock()
        app.updates.blocked.return_value = False
        app.linking_manager = mock.Mock()
        app.linking_manager.linked_upload_mode_selected.return_value = False
        app.api_key_revoke_running = False
        app.ai_worker = None
        app.current_config = mock.Mock(return_value=config)
        app._launch_ai_worker = mock.Mock()
        app.ai_activity_var = mock.Mock()
        app.refresh_activity_monitor_state = mock.Mock()
        app.refresh_revoke_button_state = mock.Mock()

        with mock.patch.object(
            WatcherApp, "_start_settings_save", return_value=True,
        ) as start_save:
            WatcherApp.start_ai_worker(app)
            WatcherApp.start_ai_worker(app)

        self.assertEqual(1, start_save.call_count)
        self.assertIs(config, start_save.call_args.args[1])
        self.assertTrue(start_save.call_args.kwargs["check_connection"])
        self.assertTrue(callable(start_save.call_args.kwargs["on_success"]))
        self.assertTrue(callable(start_save.call_args.kwargs["on_failure"]))
        app._launch_ai_worker.assert_not_called()

        app.config = config
        start_save.call_args.kwargs["on_success"]()

        app._launch_ai_worker.assert_called_once_with(config)
        app._launch_ai_worker.reset_mock()
        app.config = watcher_state.WatcherConfig()
        with mock.patch.object(
            WatcherApp, '_start_settings_save', return_value=True,
        ) as stopped_save:
            WatcherApp.start_ai_worker(app)
            WatcherApp.stop_ai_worker(app)
        app.config = config
        stopped_save.call_args.kwargs['on_success']()
        app._launch_ai_worker.assert_not_called()

    def test_connection_editor_is_wired_to_readback_owned_save(self) -> None:
        """Keep the real Tk editor and Save & Test under verified readback.

        Returns:
            None: Failed publication keeps the editable draft. A held retry
                keeps the panel open and Tk responsive until exact delivery.
        """
        try:
            root = tk.Tk()
        except tk.TclError as exc:
            if os.environ.get('PHP_GALLERY_REQUIRE_WATCH_RECOVERY_TK') == '1':
                self.fail(f'Required native Tk display is unavailable: {exc}')
            self.skipTest(f'Tk display is unavailable: {exc}')
        self.addCleanup(root.destroy)
        # A normal desktop window leaves the embedded panel fully visible.
        root.geometry('960x620')
        entered = threading.Event()
        release = threading.Event()
        app = object.__new__(WatcherApp)
        app.events = queue.Queue()
        app.config = watcher_state.WatcherConfig(
            gallery_url='https://old.example.test/api/upload', api_key='saved-key',
        )
        original = app.config
        new_url = 'https://gallery.example.test/index.php'
        canonical_url = watcher_state.normalize_upload_url(new_url)
        draft = watcher_state.replace(
            original, gallery_url=canonical_url, api_key='dialog-draft-key',
        )
        store = _BlockingConfigStore(entered, release)
        app.config_store = store
        app.mode_owner = _ModeOwner()
        app.root = root
        app.gallery_url_var = tk.StringVar(root, original.gallery_url)
        app.api_key_var = tk.StringVar(root, original.api_key)
        app.connection_status_var = tk.StringVar(root)
        app.connection_detail_var = tk.StringVar(root)
        app.restore_from_tray = mock.Mock()
        app.updates = mock.Mock()
        app.updates.blocked.return_value = False
        app.linking_manager = mock.Mock()
        app.linking_manager.linked_upload_mode_selected.return_value = False
        app.api_key_revoke_running = False
        app._ordinary_restart_closing = False
        app.current_config = mock.Mock(return_value=draft)
        app.connection_change_allowed = lambda config, *, show_feedback: True
        app.apply_startup_registration = mock.Mock()
        app.refresh_connection_controls = mock.Mock()
        app.test_connection = mock.Mock()
        app.open_connection_dialog()
        root.update()
        dialog = root._embedded_panels[-1]
        controls = list(dialog.winfo_children())
        for control in controls:
            controls.extend(control.winfo_children())
        url_entry, key_entry = [
            control for control in controls if isinstance(control, ttk.Entry)
        ]
        save_test = next(
            control for control in controls
            if isinstance(control, ttk.Button)
            and control.cget('text') == gettext('✓  Save & Test')
        )
        url_entry.delete(0, tk.END)
        url_entry.insert(0, new_url)
        key_entry.delete(0, tk.END)
        key_entry.insert(0, draft.api_key)

        with mock.patch.object(store, 'save', side_effect=OSError('write refused')), \
                mock.patch.object(runtime.messagebox, 'showerror') as show_error:
            save_test.invoke()
            failed = app.events.get(timeout=SAVE_FIXTURE_WAIT_SECONDS)
            app._settings_save_worker.join(SAVE_FIXTURE_WAIT_SECONDS)
            app.finish_settings_save(failed['payload'])
        show_error.assert_called_once()
        self.assertTrue(dialog.winfo_exists())
        self.assertTrue(save_test.instate(['!disabled']))
        self.assertEqual(draft.api_key, key_entry.get())
        self.assertIs(app.config, original)
        app.test_connection.assert_not_called()

        caller_thread = threading.get_ident()
        try:
            save_test.invoke()
            self.assertTrue(entered.wait(SAVE_FIXTURE_WAIT_SECONDS))
            self.assertNotEqual(app.config_store.writer_thread, caller_thread)
            self.assertIs(app.config, original)
            self.assertEqual(original.api_key, app.api_key_var.get())
            self.assertTrue(save_test.instate(['disabled']))
            dialog._close()
            self.assertTrue(dialog.winfo_exists())
            app.test_connection.assert_not_called()
            heartbeat = threading.Event()
            root.after_idle(heartbeat.set)
            root.update()
            self.assertTrue(heartbeat.is_set())
        finally:
            release.set()
            worker = getattr(app, '_settings_save_worker', None)
            if worker is not None:
                worker.join(SAVE_FIXTURE_WAIT_SECONDS)
        self.assertIsNotNone(worker)
        assert worker is not None
        self.assertFalse(worker.is_alive())
        result = app.events.get_nowait()
        self.assertEqual(draft.to_dict(), result['payload']['config'].to_dict())
        app.finish_settings_save(result['payload'])
        self.assertFalse(dialog.winfo_exists())
        self.assertIsNot(app.config, original)
        self.assertEqual(draft.to_dict(), app.config.to_dict())
        self.assertEqual(draft.api_key, app.api_key_var.get())
        app.current_config.assert_called_with((canonical_url, draft.api_key))
        app.test_connection.assert_called_once_with(saved_config=app.config)

    def test_write_runs_off_tk_and_result_updates_only_on_delivery(self) -> None:
        """Keep the caller responsive until the worker publishes its result.

        Returns:
            None: Asserts worker thread ownership and Tk-side result delivery.
        """
        entered = threading.Event()
        release = threading.Event()
        app = object.__new__(WatcherApp)
        app.events = queue.Queue()
        app.config = watcher_state.WatcherConfig()
        previous = app.config
        draft = watcher_state.WatcherConfig()
        app.config_store = _BlockingConfigStore(entered, release)
        app.mode_owner = _ModeOwner()
        app.root = object()
        caller_thread = threading.get_ident()
        success = mock.Mock()
        preflight_threads: list[int] = []

        def verify_connection(config: watcher_state.WatcherConfig, *, show_feedback: bool) -> bool:
            """Record where the capture-bound connection preflight executes.

            Args:
                config (WatcherConfig): Exact draft that may change the saved connection.
                show_feedback (bool): Whether the caller may display a Tk message.
            Returns:
                bool: True when this fixture permits the durable owner to write.
            """
            self.assertIs(config, draft)
            self.assertFalse(show_feedback)
            preflight_threads.append(threading.get_ident())
            return True

        app.connection_change_allowed = verify_connection
        tcl = tk.Tcl()
        try:
            self.assertTrue(WatcherApp._start_settings_save(
                app, draft, first_setup=True, check_connection=True,
                on_success=success,
            ))
            self.assertTrue(entered.wait(SAVE_FIXTURE_WAIT_SECONDS))
            self.assertTrue(app._settings_save_pending)
            self.assertNotEqual(app.config_store.writer_thread, caller_thread)
            self.assertEqual(preflight_threads, [app.config_store.writer_thread])
            self.assertIs(app.config, previous)
            self.assertFalse(success.called)
            heartbeat = threading.Event()
            tcl.after_idle(heartbeat.set)
            tcl.eval('update')
            self.assertTrue(heartbeat.is_set())
            self.assertFalse(WatcherApp._start_settings_save(app, draft))
        finally:
            release.set()
            worker = app._settings_save_worker
            worker.join(SAVE_FIXTURE_WAIT_SECONDS)
        self.assertFalse(worker.is_alive())
        result = app.events.get_nowait()
        WatcherApp.finish_settings_save(app, result["payload"])

        self.assertFalse(app._settings_save_pending)
        self.assertTrue(app.config_store.writer_thread != caller_thread)
        self.assertIs(app.config, result["payload"]["config"])
        success.assert_called_once_with()

    def test_command_only_settings_owner_holds_mode_callback_and_close(self) -> None:
        """Keep a command-only mode switch off Tk under the Settings owner.

        Returns:
            None: One exact expected mode view reaches the worker, Tcl remains
                responsive, and ordinary close retains the physical generation.
        """
        tcl = tk.Tcl()
        entered = threading.Event()
        release = threading.Event()
        app = object.__new__(WatcherApp)
        app.events = queue.Queue()
        app.config = watcher_state.WatcherConfig(
            gallery_url='https://gallery.example.test/index.php',
            api_key='saved-key',
        )
        app.config_store = mock.Mock()
        app.mode_owner = mock.Mock()
        app.api_key_revoke_running = False
        app.linked_target_change_refusal = mock.Mock(return_value=None)
        saved = ModeRecord(
            'a' * 32, 'b' * 32, 'linked', 'c' * 64,
            'https://gallery.example.test', 4, 'photos:upload', 9,
        )
        expected_view = ModeView('linked_disconnected', saved)
        legacy_view = ModeView('legacy', None)
        app.mode_owner.presentation_view.return_value = expected_view
        observed_views: list[ModeView] = []
        worker_threads: list[int] = []

        def select_legacy(*, expected: ModeView) -> ModeView:
            """Hold the expected-view transition at its physical boundary.

            Args:
                expected (ModeView): Exact view captured by the explicit choice.
            Returns:
                ModeView: The verified legacy view after release.
            """
            observed_views.append(expected)
            worker_threads.append(threading.get_ident())
            entered.set()
            if not release.wait(SAVE_FIXTURE_WAIT_SECONDS):
                raise TimeoutError('Test did not release the mode transition.')
            return legacy_view

        app.mode_owner.select_legacy.side_effect = select_legacy
        app._deferred_close_active = False
        app._deferred_close_owners_current = mock.Mock(return_value=True)
        app._update_resume_generation = 4
        caller_thread = threading.get_ident()
        success = mock.Mock()
        refused = mock.Mock()

        try:
            self.assertTrue(WatcherApp.start_saved_api_key_selection(app, success))
            self.assertTrue(entered.wait(SAVE_FIXTURE_WAIT_SECONDS))
            worker = app._settings_save_worker
            self.assertIsNotNone(worker)
            self.assertTrue(app._settings_save_pending)
            self.assertNotEqual(caller_thread, worker_threads[0])
            self.assertEqual([expected_view], observed_views)
            app.config_store.save.assert_not_called()
            self.assertFalse(success.called)
            heartbeat = threading.Event()
            tcl.after_idle(heartbeat.set)
            tcl.eval('update')
            self.assertTrue(heartbeat.is_set())
            self.assertTrue(WatcherApp.start_saved_api_key_selection(app, refused))
            refused.assert_called_once_with(gettext('Wait for the current operation to finish.'))
            app.linked_target_change_refusal.assert_called_once_with(
                None, allow_saved_api_key_selection=True,
            )
            self.assertTrue(app._saved_api_key_selection_pending)
            self.assertTrue(WatcherApp._defer_ordinary_close(app, False))
            self.assertTrue(app._deferred_close_active)
            self.assertEqual(
                app._settings_save_generation,
                app._deferred_close_save_generation,
            )
        finally:
            release.set()
            worker = getattr(app, '_settings_save_worker', None)
            if worker is not None:
                worker.join(SAVE_FIXTURE_WAIT_SECONDS)
        assert worker is not None
        self.assertFalse(worker.is_alive())
        payload = app.events.get_nowait()['payload']
        newer_config = watcher_state.WatcherConfig(
            gallery_url='https://newer.example.test/index.php',
            api_key='newer-key',
        )
        app.config = newer_config
        WatcherApp.finish_settings_save(app, payload)
        self.assertFalse(app._settings_save_pending)
        self.assertFalse(app._saved_api_key_selection_pending)
        self.assertIs(app.config, newer_config)
        success.assert_called_once_with(None)
        self.assertEqual(caller_thread, threading.get_ident())

        owner = GuiModeOwner.__new__(GuiModeOwner)
        owner._lock = threading.RLock()
        owner._view = expected_view
        owner._coordinator = mock.Mock()
        owner._coordinator.select_legacy.return_value = legacy_view
        with self.assertRaises(ModeCoordinatorError):
            owner.select_legacy(expected=object())
        owner._coordinator.select_legacy.assert_not_called()
        self.assertIs(legacy_view, owner.select_legacy(expected=expected_view))
        owner._coordinator.select_legacy.assert_called_once_with(expected_view)

    def test_verified_connection_route_save_waits_for_readback(self) -> None:
        """Keep the explicit connection test and deferred close responsive.

        Returns:
            None: One save publishes only after verified route storage. A
                newer visible form edit survives that background completion.
        """
        route = 'https://gallery.example.test/mount/api/upload'
        saved = watcher_state.normalize_upload_url(route)
        self.assertNotEqual(saved, route)
        new_draft = 'https://other.example.test/'
        key = 'fixture-key'
        for edit_after_dispatch in (False, True):
            with self.subTest(edit_after_dispatch=edit_after_dispatch):
                tcl = tk.Tcl()
                entered = threading.Event()
                release = threading.Event()
                app = object.__new__(WatcherApp)
                app.events = queue.Queue()
                original = watcher_state.WatcherConfig(gallery_url=saved, api_key=key)
                app.config = original
                app.config_store = _BlockingConfigStore(entered, release)
                app.mode_owner = _ModeOwner()
                app.gallery_url_var = tk.StringVar(tcl, saved)
                app.api_key_var = tk.StringVar(tcl, key)
                app.write_log = mock.Mock()
                app.refresh_connection_controls = mock.Mock()
                app.connection_change_allowed = mock.Mock(return_value=True)
                app._deferred_close_active = True
                app._deferred_close_config = original
                # This is the settled settings generation before the route write.
                app._deferred_close_save_generation = app._settings_save_generation = 3

                try:
                    app._remember_verified_legacy_route('saved/gallery', 'Title', resolved_url=route)
                    self.assertTrue(entered.wait(SAVE_FIXTURE_WAIT_SECONDS))
                    self.assertNotEqual(threading.get_ident(), app.config_store.writer_thread)
                    self.assertEqual(app._settings_save_generation, app._deferred_close_save_generation)
                    self.assertIs(original, app.config)
                    self.assertEqual(saved, app.gallery_url_var.get())
                    heartbeat = threading.Event()
                    tcl.after_idle(heartbeat.set)
                    tcl.eval('update')
                    self.assertTrue(heartbeat.is_set())
                    if edit_after_dispatch:
                        app.gallery_url_var.set(new_draft)
                finally:
                    release.set()
                    worker = getattr(app, '_settings_save_worker', None)
                    if worker is not None:
                        worker.join(SAVE_FIXTURE_WAIT_SECONDS)

                self.assertIsNotNone(worker)
                assert worker is not None
                self.assertFalse(worker.is_alive())
                result = app.events.get_nowait()['payload']
                proposed = result['config']
                app.connection_change_allowed.assert_called_once_with(proposed, show_feedback=False)
                app.finish_settings_save(result)
                self.assertIs(app.config, proposed)
                self.assertEqual(route, app.config.gallery_url)
                self.assertEqual(new_draft if edit_after_dispatch else route, app.gallery_url_var.get())
                expected_gallery = (
                    None if edit_after_dispatch else (
                        proposed._snapshot_token, connection_binding(saved, key),
                        'saved/gallery', 'Title',
                    )
                )
                self.assertEqual(expected_gallery, app._verified_legacy_gallery)
                app.refresh_connection_controls.assert_called_once_with()

    def test_failure_retains_the_current_config_and_reports_on_delivery(self) -> None:
        """Keep the UI-owned saved config unchanged after a failed write.

        Returns:
            None: Confirms error presentation occurs only on Tk result delivery.
        """
        app = object.__new__(WatcherApp)
        app.events = queue.Queue()
        original = watcher_state.WatcherConfig()
        draft = watcher_state.WatcherConfig()
        app.config = original

        class FailingStore:
            """Raise a deterministic persistence failure."""

            def save(self, _config: watcher_state.WatcherConfig) -> None:
                """Fail the selected save.

                Args:
                    _config (WatcherConfig): Exact selected draft.

                Returns:
                    None: Always raises the injected failure.
                """
                raise OSError("readback refused")

            def mode_port(
                self, _config: watcher_state.WatcherConfig,
            ) -> _ModePortFixture:
                """Return a marker port for the fake owner.

                Args:
                    _config (WatcherConfig): Exact selected draft.

                Returns:
                    _ModePortFixture: Unused marker.
                """
                return _ModePortFixture()

        app.config_store = FailingStore()
        app.mode_owner = _ModeOwner()
        app.root = object()
        app.updates = None
        app.api_key_revoke_running = False
        app._ordinary_restart_closing = False
        app.connection_change_allowed = lambda _config, *, show_feedback: True
        failure = mock.Mock()
        self.assertTrue(WatcherApp.request_settings_save(
            app, draft=draft, on_failure=failure,
        ))
        worker = app._settings_save_worker
        worker.join(SAVE_FIXTURE_WAIT_SECONDS)
        result = app.events.get_nowait()
        WatcherApp.finish_settings_save(app, result["payload"])

        self.assertIs(app.config, original)
        failure.assert_called_once_with("readback refused")
