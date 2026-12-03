# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_watcher_continuation.py
# Module Type: Windows Tooling Regression Test
# Purpose: Verify safe Watcher continuation after updates and clean restarts.
# Responsibilities:
#   - Exercise the continuation host without starting Tk or network requests.
#   - Prove resumed dispatch waits for durable one-use consumption.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise update continuation admission with isolated local state only."""

import importlib.machinery
import importlib.util
from collections import deque
from dataclasses import replace
import gc
import json
import queue
import re
import sys
import tempfile
import threading
import time
import unittest
from pathlib import Path
from types import ModuleType, SimpleNamespace
from typing import Any, Callable
from unittest import mock

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from uploader import diagnostics, linked_upload, launcher, state_store, update_helper
from uploader.flight_jobs import (
    SessionPlan, WatcherContinuation, WorkspaceLease, connection_binding,
    pending_sessions, read_document,
)
from uploader import http_transport
import uploader.flight_workflow as flight_workflow_module
from uploader.flight_data import FlightAnalysis
from uploader.watcher.workers import common as watch_common, watcher as watcher_workers
from uploader.watcher import state as watcher_state
from uploader.watcher import configuration as watcher_configuration
from uploader.watcher import event_policy as watcher_event_policy
from uploader.watcher.ui import photos_connection as watcher_photos
from uploader.watcher.ui import watcher as watcher_ui
from uploader.watcher.ui.event_pump import TkEventPump
from uploader.watcher.ui.settings import updates as watcher_updates
from uploader.watcher import desktop as watcher_desktop
from uploader.watcher.profile import WatcherProfile, arm_active_capture_scope
from uploader.linking import (
    LinkingResponseError, LinkingSession, UPLOAD_OFFLINE_SCOPE, UPLOAD_SCOPE,
)
from uploader.flight_ui import FlightUI
from uploader.flight_workflow import FinalizationWorker
from uploader.models import JsonValue
import uploader.flight_ui as FLIGHT_UI_MODULE
from uploader.self_update import UpdateDiagnostic
from uploader.linked_upload import LinkedUploadTarget, linked_target_binding
from uploader.linking.ui import LinkingManager
from uploader.localization import gettext
from uploader.photos_workspace import (
    PHOTOS_DIAGNOSTIC_RECENT_LIMIT,
    PHOTOS_OBSERVATION_RECENT_LIMIT,
    PhotosWorkspace,
)
from uploader.update_ui import (
    UPDATE_DIAGNOSTIC_RECENT_LIMIT,
    UpdateController,
)
from uploader.flight_recorder import FlightRecorder
from uploader.mode_coordinator import GuiModeOwner
from uploader.mode_admission import ModeView
from uploader.watcher import queue as watch_queue
from uploader.watcher import runtime as watcher_runtime
from uploader.watcher.capture_session import CaptureStatus, inspect_startup_finish
from uploader.watcher.update_policy import (
    FINISH_INSPECTION_RETRY_SECONDS,
    UPDATE_CONTINUATION_LINK_SECONDS,
    UPDATE_CONTINUATION_TARGET_RETRY_MS,
)

# Purpose: Bound local event waits so a broken continuation cannot hang the hosted suite.
# Type: float; Units: seconds; Scope: one synthetic continuation test event.
# Consumers: wait_for_event_kind. Rationale: 3 seconds exposes a lost worker
# event without consuming the central suite's per-test timeout.
TEST_EVENT_WAIT_SECONDS = 3.0
# Purpose: Bound joins for synthetic watcher threads after release, cancel or timeout.
# Type: float; Units: seconds; Scope: one Watcher continuation worker fixture.
# Consumers: WatcherContinuationTests. Rationale: worker actions are local and
# should settle promptly; a stuck worker must fail visibly instead of hanging.
TEST_WORKER_JOIN_SECONDS = 3.0
# Purpose: Exercise gate-timeout refusal without waiting for the production 15-second window.
# Type: float; Units: seconds; Scope: continuation gate timeout regression.
# Consumers: test_gate_timeout_retains_every_pending_source. Rationale: this
# patch changes only the test opportunity, not the production timeout policy.
TEST_GATE_TIMEOUT_SECONDS = 0.05
# Purpose: Keep synthetic resume hosts inside the short verification window.
# Type: float; Units: seconds; Scope: linked resume host fixtures.
# Consumers: linked target verification tests. Rationale: the host only
# schedules work inside this window; no fixture waits for its deadline.
TEST_RESUME_DEADLINE_SECONDS = 30.0
# Purpose: Keep the synthetic queue retry visible as a future diagnostics deadline.
# Type: float; Units: seconds; Scope: one live queue snapshot regression.
# Consumers: test_live_queue_diagnostics_keep_retry_and_prior_failure.
# Rationale: a named future offset proves retry_at survives without waiting.
TEST_QUEUE_RETRY_DELAY_SECONDS = 30.0
# Purpose: Keep late Finish observation deterministic without wall-clock waits.
# Type: float. Units: seconds. Scope: one passive Finish inspection test.
# Consumers: test_pending_finish_continues_observation_for_pinned_capture.
# Rationale: A short original window lets the fixture cross its deadline by
# advancing only the injected monotonic clock.
TEST_FINISH_INSPECTION_WINDOW_SECONDS = 8.0


def load_main_module() -> ModuleType:
    """Import the .pyw host without constructing its desktop application.

    Returns:
        ModuleType: Main entry point exposing WatcherApp and WatcherThread.
    """
    loader = importlib.machinery.SourceFileLoader(
        "gallery_watcher_continuation_test",
        str(WINAPP_DIR / "gallery_watch_upload.pyw"),
    )
    spec = importlib.util.spec_from_loader(loader.name, loader)
    if spec is None:
        raise RuntimeError("Could not create the uploader source import spec.")
    module = importlib.util.module_from_spec(spec)
    loader.exec_module(module)
    return module


MAIN = load_main_module()


class WatcherRestartFixture(SimpleNamespace):
    """Provide the class-level reset fence for a synthetic Watcher host."""

    def watcher_reset_blocked(self) -> bool:
        """Delegate reset admission to the production Watcher predicate.

        Returns:
            bool: Whether real Watcher reset state blocks a restart.
        """
        return MAIN.WatcherApp.watcher_reset_blocked(self)

    def _watcher_start_owner_retained(self) -> bool:
        """Use the production predicate for physically retained preparation.

        Returns:
            bool: Whether Watcher startup work remains owned.
        """
        return MAIN.WatcherApp._watcher_start_owner_retained(self)

    def _watcher_connection_selected(self) -> bool:
        """Delegate destination selection to the production Watcher predicate.

        Returns:
            bool: Whether this fixture's existing Watcher destination is selected.
        """
        return MAIN.WatcherApp._watcher_connection_selected(self)

    def _finish_resume_current_authority(
        self, binding: str,
    ) -> tuple[ModeView, str] | None:
        """Delegate the current Finish view and scope check to Tk owner.

        Args:
            binding (str): Captured saved destination fingerprint.
        Returns:
            tuple[ModeView, str] | None: Exact owner-issued view and scope, or
                None when owner state changed.
        """
        return MAIN.WatcherApp._finish_resume_current_authority(self, binding)


def initialize_event_pump_fixture(app: MAIN.WatcherApp) -> None:
    """Bind constructor-bypassed tests to the real bounded event dispatcher.

    Args:
        app (MAIN.WatcherApp): Host fixture for event delivery or diagnostics.

    Returns:
        None: Pump counters are initialized and production batch dispatch is bound.
    """
    root = getattr(app, 'root', None)
    if root is None:
        root = mock.Mock()
        app.root = root
    app._drain_running = False
    app._event_pump = TkEventPump(root)
    app._event_drain_last_count = 0
    app._event_drain_total_count = 0
    app._event_drain_yield_count = 0
    app._event_drain_last_ms = 0.0
    app._event_drain_max_ms = 0.0
    app._activity_drawer_flush_count = 0
    app._update_resume_generation = getattr(app, '_update_resume_generation', 0)
    app._update_resume_cancelled = getattr(app, '_update_resume_cancelled', False)
    app._update_resume_inspecting = getattr(app, '_update_resume_inspecting', False)
    app._force_finished_workers = getattr(app, '_force_finished_workers', set())
    app._force_finished_operations = getattr(
        app, '_force_finished_operations', set(),
    )
    app._finish_resume_attempted_sessions = getattr(
        app, '_finish_resume_attempted_sessions', set(),
    )
    app._force_finish_failure_type = getattr(
        app, '_force_finish_failure_type', '',
    )
    app._drain_event_batch = MAIN.WatcherApp._drain_event_batch.__get__(
        app, MAIN.WatcherApp,
    )
    app.refresh_contextual_watcher_copy = mock.Mock()


def initialize_continuation_inspection_fixture(app: MAIN.WatcherApp) -> None:
    """Initialize the complete one-use inspection lifecycle for host fixtures.

    Args:
        app (MAIN.WatcherApp): Constructor-bypassed watcher under inspection.

    Returns:
        None: Startup readiness, retry ownership, deadline and generation are
            initialized exactly once for this isolated fixture.
    """
    app._update_resume_attempted = False
    app._update_resume_inspecting = False
    app._update_resume_cancelled = False
    app._update_resume_generation = 0
    app._update_resume_deadline = (
        time.monotonic() + UPDATE_CONTINUATION_LINK_SECONDS
    )
    app._gui_mode_ready = True


def wait_for_event_kind(
    events: queue.Queue[Any], kind: str,
) -> dict[str, Any]:
    """Read until one structured worker event of the requested kind arrives.

    Args:
        events (queue.Queue[Any]): Thread-safe worker event queue.
        kind (str): Exact event kind to return.

    Returns:
        dict[str, Any]: Event with a ``kind`` field equal to the requested key.

    Raises:
        AssertionError: No matching event arrived within the named fixture bound.
    """
    deadline = time.monotonic() + TEST_EVENT_WAIT_SECONDS
    while time.monotonic() < deadline:
        try:
            event = events.get(timeout=max(0.01, deadline - time.monotonic()))
        except queue.Empty:
            break
        if isinstance(event, dict) and event.get("kind") == kind:
            return event
    raise AssertionError(f"Worker did not emit {kind!r} within the fixture bound.")


class WatcherContinuationTests(unittest.TestCase):
    """Keep update resume bound to one durable session and confirmed nonce."""

    def test_pending_finish_retries_transient_inspection_without_a_second_click(self) -> None:
        """Resume the recorded Finish after the same owner's read recovers.

        Returns:
            None: One bounded automatic retry finds the same exact session and
                authorizes its existing Finish once, with original bytes intact.
        """
        journal_path = self.session_directory / 'watch-drain.json'
        journal_path.unlink()
        journal = watch_queue.WatchQueueStore(
            journal_path, self.binding, self.watch_folder, False,
        )
        journal.initialize([])
        self.assertEqual(1, journal.reconcile([
            watch_queue.observe_watch_source(self.pending_photo, time.time()),
        ]))
        journal.finish(time.time())
        original = self.pending_photo.read_bytes()
        before = journal_path.read_bytes()
        unavailable = journal_path.with_name('offline-fixture.bin')
        journal_path.replace(unavailable)
        self.assertIsNone(inspect_startup_finish(
            self.flight_root, self.binding, threading.Event(),
        ))
        unavailable.replace(journal_path)
        arm_active_capture_scope(
            self.flight_root.parent, self.session_directory, self.binding, '',
            self.watch_folder, False, self.session_id,
        )
        journal_path.replace(unavailable)
        with self.assertRaises(FileNotFoundError):
            inspect_startup_finish(self.flight_root, self.binding, threading.Event())
        self.assertFalse(journal_path.exists())

        app = WatcherRestartFixture(
            worker=None, exiting=False, events=queue.Queue(),
            _finish_resume_generation=0, _finish_resume_attempted_sessions=set(),
            updates=SimpleNamespace(gate=SimpleNamespace(active=False)),
            mode_owner=mock.Mock(view=mock.Mock(
                return_value=SimpleNamespace(state='legacy'),
            )),
            flights=SimpleNamespace(
                binding=lambda: self.binding, busy=lambda: False,
                pending=mock.Mock(side_effect=lambda *, binding: pending_sessions(
                    self.flight_root, binding,
                )),
                begin=mock.Mock(),
            ),
            write_log=mock.Mock(),
        )
        now = 0.0  # Synthetic monotonic origin.
        clock = mock.Mock(wraps=time)
        clock.monotonic.side_effect = lambda: now
        window_patch = mock.patch.object(
            watcher_ui, 'FINISH_INSPECTION_WINDOW_SECONDS',
            TEST_FINISH_INSPECTION_WINDOW_SECONDS,
        )
        window_patch.start()
        self.addCleanup(window_patch.stop)
        with mock.patch.object(watcher_state, 'time', clock):
            MAIN.WatcherApp.resume_pending_finish(app)
            failure = wait_for_event_kind(app.events, 'watch_finish_resume_failed')
            MAIN.WatcherApp._accept_pending_finish_inspection(
                app, failure['payload'], failed=True,
            )
            MAIN.WatcherApp.resume_pending_finish(app)
            app.flights.pending.assert_called_once_with(binding=self.binding)
            app.flights.begin.assert_not_called()

            # Cross the normal inspection deadline while this exact armed
            # session remains present and its journal is still unavailable.
            now = TEST_FINISH_INSPECTION_WINDOW_SECONDS + 0.1
            MAIN.WatcherApp.resume_pending_finish(app)
            late_failure = wait_for_event_kind(
                app.events, 'watch_finish_resume_failed',
            )
            MAIN.WatcherApp._accept_pending_finish_inspection(
                app, late_failure['payload'], failed=True,
            )
            self.assertIsNotNone(app._finish_resume_waiting_witness)
            self.assertGreater(app._finish_resume_retry_at, now)

            unavailable.replace(journal_path)
            now += FINISH_INSPECTION_RETRY_SECONDS
            MAIN.WatcherApp.resume_pending_finish(app)
            ready = wait_for_event_kind(app.events, 'watch_finish_resume_ready')
            self.assertEqual([self.session_id], ready['payload']['sessions'])
            MAIN.WatcherApp._accept_pending_finish_inspection(
                app, failure['payload'], failed=True,
            )
            self.assertTrue(app._finish_resume_inspecting)
            MAIN.WatcherApp._accept_pending_finish_inspection(
                app, ready['payload'], failed=False,
            )
            MAIN.WatcherApp._accept_pending_finish_inspection(
                app, ready['payload'], failed=False,
            )
        app.flights.begin.assert_called_once_with(
            False, automatic=True, startup_session_id=self.session_id,
        )
        self.assertEqual(original, self.pending_photo.read_bytes())
        self.assertEqual(before, journal_path.read_bytes())

    def ordinary_restart_admission_host(self) -> MAIN.WatcherApp:
        """Build the Tk state needed to test ordinary close admission.

        Returns:
            WatcherApp: Isolated app with UI callbacks and worker entry spied.
        """
        app = MAIN.WatcherApp.__new__(MAIN.WatcherApp)
        app._ordinary_restart_closing = False
        app._ordinary_restart_generation = 0
        app._ordinary_restart_thread = None
        app._prepare_ordinary_restart_close = mock.Mock()
        app.watcher_activity_var = SimpleNamespace(set=mock.Mock())
        app.status_var = SimpleNamespace(set=mock.Mock())
        app.refresh_watcher_header = mock.Mock()
        app.write_log = mock.Mock()
        return app

    def deferred_close_host(
        self, *, settings_pending: bool, connection_test_running: bool,
    ) -> MAIN.WatcherApp:
        """Build a host with only a Settings save or read-only test active.

        Args:
            settings_pending (bool): Whether the primary Settings owner is live.
            connection_test_running (bool): Whether its read-only test is live.

        Returns:
            WatcherApp: Isolated lifecycle host with stable config/mode evidence.
        """
        app = MAIN.WatcherApp.__new__(MAIN.WatcherApp)
        app.exiting = False
        app.api_key_revoke_running = False
        app._watcher_reset_running = False
        app._watcher_profile_invalid = False
        app._watcher_profile = None
        app._watch_start_pending = False
        app._watch_start_thread = None
        app._watch_start_result = None
        app._watch_start_mode_work = None
        app._watch_start_cleanup_owner = None
        app._watch_start_stale_results = {}
        app._watcher_key_checking = False
        app._watcher_key_closing = False
        app._ordinary_restart_closing = False
        app._update_resume_generation = 2
        app._update_resume_inspecting = False
        app._update_resume_preparing = False
        app._resume_retry_available = False
        app.semantic_ai_install_running = False
        app.worker = None
        app.manual_worker = None
        app.preflight_worker = None
        app.ai_worker = None
        app.flights = SimpleNamespace(
            busy=lambda: False, dispatch_worker=None,
        )
        app.updates = SimpleNamespace(
            busy=False, gate=SimpleNamespace(active=False),
        )
        app._force_finished_workers = []
        app._force_finished_operations = []
        app.config = SimpleNamespace()
        app.mode_owner = SimpleNamespace(
            presentation_view=mock.Mock(return_value=object()),
        )
        app._settings_save_pending = settings_pending
        app._settings_save_generation = 7 if settings_pending else 6
        app.connection_test_running = connection_test_running
        app.close = mock.Mock()
        return app

    def test_deferred_close_reenters_once_after_verified_settings_save(self) -> None:
        """Resume one explicit close after Settings and its test have settled.

        Returns:
            None: Save readback refreshes the captured authority, the optional
                connection test remains a blocker, and replacement Exit runs once.
        """
        app = self.deferred_close_host(
            settings_pending=True, connection_test_running=False,
        )
        with mock.patch.object(
                watcher_runtime.messagebox, 'showwarning',
        ) as warning:
            MAIN.WatcherApp.close(app, restart=True)
        warning.assert_not_called()
        self.assertTrue(app._deferred_close_active)

        saved_config = SimpleNamespace()
        saved_mode = object()
        app.config = saved_config
        app.mode_owner.presentation_view.return_value = saved_mode
        app.connection_test_running = True
        MAIN.WatcherApp._settle_deferred_close_settings(app, 7, False)
        app._settings_save_pending = False
        MAIN.WatcherApp._resume_deferred_close_if_ready(app)
        app.close.assert_not_called()

        self.assertTrue(MAIN.WatcherApp._defer_ordinary_close(app, False))
        app.connection_test_running = False
        MAIN.WatcherApp._resume_deferred_close_if_ready(app)
        MAIN.WatcherApp._resume_deferred_close_if_ready(app)
        app.close.assert_called_once_with(restart=False)
        self.assertFalse(app._deferred_close_active)

    def test_restart_waits_for_exact_ai_worker_release_and_latest_close(self) -> None:
        """Retain Restart through a live AI heartbeat and latest Exit choice.

        Returns:
            None: One exact worker may finish its non-interruptible heartbeat;
                no warning appears and the latest explicit close resumes once.
        """
        class BarrierAIWorker(threading.Thread):
            """Model an AI request that releases only at its heartbeat barrier."""

            def __init__(self) -> None:
                """Create deterministic stop and active-heartbeat barriers.

                Returns:
                    None: Initializes the physical worker and fixture events.
                """
                super().__init__(daemon=True)
                self.stop_requested = threading.Event()
                self.heartbeat_entered = threading.Event()
                self.release_heartbeat = threading.Event()

            def stop(self) -> None:
                """Request loop stop without interrupting the active heartbeat.

                Returns:
                    None: Signals the worker's next safe stop boundary.
                """
                self.stop_requested.set()

            def run(self) -> None:
                """Hold physical ownership until the fixture releases heartbeat.

                Returns:
                    None: Exits only after the current request owner is released.
                """
                self.stop_requested.wait()
                self.heartbeat_entered.set()
                self.release_heartbeat.wait()

        app = self.deferred_close_host(
            settings_pending=False, connection_test_running=False,
        )
        app.status_var = mock.Mock()
        app._ordinary_restart_closing = False
        app._watcher_reset_running = False
        app._watcher_profile_invalid = False
        app._watcher_profile = None
        app._watch_start_stale_results = {}
        app.api_key_revoke_running = False
        app._update_resume_inspecting = False
        app._update_resume_preparing = False
        app._resume_retry_available = False
        app.semantic_ai_install_running = False
        app.ai_worker_stop_requested = False
        app.worker = None
        app.manual_worker = None
        app.preflight_worker = None
        app.flights.busy = lambda: False
        app.flights.is_alive = lambda: False
        app.flights.dispatch_worker = None
        app.updates.request_close = lambda: False
        app._force_finished_workers = []
        app._force_finished_operations = []
        app._prune_force_finished_workers = mock.Mock()
        app._save_ui_layout_now = mock.Mock()
        app.close = mock.Mock()
        worker = BarrierAIWorker()
        app.ai_worker = worker
        worker.start()

        try:
            with mock.patch.object(
                    watcher_runtime.messagebox, 'showwarning') as warning:
                MAIN.WatcherApp.close(app, restart=True)
                self.assertTrue(worker.stop_requested.wait(TEST_EVENT_WAIT_SECONDS))
                self.assertTrue(worker.heartbeat_entered.wait(TEST_EVENT_WAIT_SECONDS))
                self.assertTrue(app._deferred_close_active)
                self.assertIs(app._deferred_close_ai_worker, worker)
                MAIN.WatcherApp._resume_deferred_close_if_ready(app)
                self.assertTrue(app._deferred_close_active)
                MAIN.WatcherApp.close(app, restart=False)
                self.assertFalse(app._deferred_close_restart)
                self.assertTrue(app._deferred_close_active)
                worker.release_heartbeat.set()
                worker.join(TEST_WORKER_JOIN_SECONDS)
                self.assertFalse(worker.is_alive())
                MAIN.WatcherApp._resume_deferred_close_if_ready(app)
        finally:
            worker.stop()
            worker.release_heartbeat.set()
            worker.join(TEST_WORKER_JOIN_SECONDS)
        warning.assert_not_called()
        app.close.assert_called_once_with(restart=False)
        self.assertFalse(app._deferred_close_active)

    def test_finish_close_waits_for_exact_context_key_detachment(self) -> None:
        """Keep the chosen close until contextual key cleanup is confirmed.

        Returns:
            None: Pending cleanup retains the close, an owner replacement
                withdraws it, and only exact target detachment resumes it.
        """
        app = self.deferred_close_host(
            settings_pending=False, connection_test_running=False,
        )
        app.status_var = mock.Mock()
        target = object()
        app._contextual_watch_target = target
        app._watcher_key_checking = False
        app._watcher_key_closing = False
        operation = mock.Mock(spec=FinalizationWorker)
        operation.wants_revoke = False
        operation.abandonment = False
        operation.local_reports = False
        operation.saved_upload = False
        operation.watched_target = None
        operation.plans = [SimpleNamespace(directory=Path('C:/accepted'))]
        operation.cancel = threading.Event()
        operation.is_alive.return_value = True
        operation.snapshot.return_value = SimpleNamespace(phase='draining')
        operation.is_ordinary_finish.return_value = True
        app.flights.operation = operation
        app.flights.recorder = None
        app.flights.busy = lambda: operation.is_alive()
        app.api_key_revoke_running = True
        app.api_key_revoke_thread = operation
        app.utc_sync = None
        app.worker = None

        MAIN.WatcherApp.close(app, restart=True)
        self.assertTrue(app._deferred_close_active)
        self.assertIs(app._deferred_close_contextual_target, target)
        operation.is_alive.return_value = False
        operation.snapshot.return_value = SimpleNamespace(phase='completed')

        app._watcher_key_checking = True
        MAIN.WatcherApp._resume_deferred_close_if_ready(app)
        self.assertTrue(app._deferred_close_active)
        app._watcher_key_checking = False
        app._watcher_key_closing = True
        MAIN.WatcherApp._resume_deferred_close_if_ready(app)
        self.assertTrue(app._deferred_close_active)
        app._watcher_key_closing = False
        MAIN.WatcherApp._resume_deferred_close_if_ready(app)
        self.assertTrue(app._deferred_close_active)
        app.close.assert_not_called()

        app.api_key_revoke_running = False
        app.api_key_revoke_thread = None
        app._contextual_watch_target = object()
        MAIN.WatcherApp._resume_deferred_close_if_ready(app)
        self.assertFalse(app._deferred_close_active)
        app.close.assert_not_called()

        app._contextual_watch_target = target
        MAIN.WatcherApp.close(app, restart=True)
        self.assertTrue(app._deferred_close_active)
        # Cleanup was already pending when the later Restart was requested.
        app._contextual_watch_target = None
        MAIN.WatcherApp._resume_deferred_close_if_ready(app)
        app.close.assert_called_once_with(restart=True)
        self.assertFalse(app._deferred_close_active)

    def test_deferred_close_is_cancelled_after_explicit_lifecycle_change(self) -> None:
        """Reject explicit cancellation or changed config authority on resume.

        Returns:
            None: Stop's generation and a replaced config both fence re-entry.
        """
        for change in ('explicit_stop', 'config_replaced'):
            with self.subTest(change=change):
                app = self.deferred_close_host(
                    settings_pending=False, connection_test_running=True,
                )
                self.assertTrue(MAIN.WatcherApp._defer_ordinary_close(app, True))
                if change == 'explicit_stop':
                    app._update_resume_generation += 1
                else:
                    app.config = SimpleNamespace()
                app.connection_test_running = False

                MAIN.WatcherApp._resume_deferred_close_if_ready(app)

                app.close.assert_not_called()
                self.assertFalse(app._deferred_close_active)

    def test_ordinary_close_continues_after_cancelled_watcher_start(self) -> None:
        """Retain one Exit or Restart through exact Tk startup cancellation.

        Returns:
            None: One request cancels preparation and returns control to Tcl.
                Current teardown resumes close once even after a full event
                batch and lost wake. A new start cancels the retained request.
        """
        for restart, replaced in ((False, False), (True, False), (True, True)):
            with self.subTest(restart=restart, replaced=replaced):
                app = self.deferred_close_host(
                    settings_pending=False, connection_test_running=False,
                )
                app.root = watcher_runtime.tk.Tcl()
                app.status_var = mock.Mock()
                app.refresh_watcher_header = mock.Mock()
                app._save_ui_layout_now = mock.Mock()
                app.linking_manager = SimpleNamespace(
                    cancel_photos_watcher_start=mock.Mock(),
                )
                generation = 1  # The first admitted startup in this fixture.
                app._watch_start_generation = generation
                app._watch_start_pending = True
                app._watch_start_cancel = threading.Event()
                app._watch_start_thread = object()

                with mock.patch.object(watcher_runtime.messagebox, 'showwarning') as warning:
                    MAIN.WatcherApp.close(app, restart=restart)
                warning.assert_not_called()
                self.assertTrue(app._watch_start_cancel.is_set())
                self.assertTrue(app._deferred_close_active)
                app.linking_manager.cancel_photos_watcher_start.assert_called_once()
                heartbeat = threading.Event()
                app.root.after_idle(heartbeat.set)
                app.root.after_idle(app._resume_deferred_close_if_ready)
                app.root.eval('update')
                self.assertTrue(heartbeat.is_set())
                app.close.assert_not_called()

                app._watch_start_pending = False
                app._watch_start_thread = None
                app._watch_start_cancel = None
                if replaced:
                    app._watch_start_generation = generation + 1
                app.root.after_idle(app._resume_deferred_close_if_ready)
                app.root.eval('update')
                app._resume_deferred_close_if_ready()
                if replaced:
                    app.close.assert_not_called()
                else:
                    app.close.assert_called_once_with(restart=restart)
                self.assertFalse(app._deferred_close_active)

        for restart in (False, True):
            with self.subTest(restart=restart, event_batch_budget=True):
                app = self.deferred_close_host(
                    settings_pending=False, connection_test_running=False,
                )
                scheduler = SimpleNamespace(pending=[])
                app.root = SimpleNamespace(
                    after=lambda delay, callback: (
                        scheduler.pending.append((delay, callback))
                        or f'event-{len(scheduler.pending)}'
                    ),
                    after_cancel=lambda callback_id: None,
                )
                app.status_var = mock.Mock()
                app.refresh_watcher_header = mock.Mock()
                app.refresh_watcher_action = mock.Mock()
                app._save_ui_layout_now = mock.Mock()
                app.linking_manager = SimpleNamespace(
                    cancel_photos_watcher_start=mock.Mock(),
                )
                generation = 1  # First admitted start in this isolated host.
                app._watch_start_generation = generation
                app._watch_start_completed_generation = 0
                app._watch_start_pending = True
                app._watch_start_cancel = threading.Event()
                app._watch_start_thread = object()
                app._watch_start_result_lock = threading.Lock()
                app._watch_start_mode_work = None
                app._watch_start_cleanup_owner = None
                app._watch_start_stale_results = {}
                payload = {
                    'generation': generation,
                    'cancelled': True,
                    'recorder': None,
                    'plan': None,
                    'preferences': None,
                    'dispatch': None,
                    'error': '',
                    'error_kind': '',
                    'mode_work': None,
                    'worker': None,
                    'queue_ready': False,
                }
                app._watch_start_result = payload
                app._watch_start_target = None
                app.events = queue.Queue()
                for _event_index in range(
                        watcher_event_policy.WATCHER_EVENT_BATCH_LIMIT):
                    app.events.put({
                        'kind': 'support_report_ready', 'payload': {},
                    })
                app._accept_support_report_result = mock.Mock()
                app.write_log = mock.Mock()
                app._flush_activity_footer = mock.Mock()
                app.refresh_activity_monitor_state = mock.Mock()
                app.refresh_revoke_button_state = mock.Mock()
                app._refresh_watcher_health_caption = mock.Mock()
                initialize_event_pump_fixture(app)

                # The worker retained its terminal result but the delivery
                # wake was lost. Queue saturation precedes the fallback.
                with (
                    mock.patch.object(
                        watcher_state.time, 'perf_counter', return_value=0.0,
                    ),
                    mock.patch.object(
                        MAIN.WatcherApp, '_flush_visible_log', mock.Mock(),
                    ),
                    mock.patch.object(
                        watcher_runtime.messagebox, 'showwarning',
                    ) as warning,
                ):
                    MAIN.WatcherApp.close(app, restart=restart)
                    warning.assert_not_called()
                    self.assertTrue(app._deferred_close_active)
                    self.assertTrue(app._watch_start_cancel.is_set())
                    app._schedule_event_drain(0)
                    first_delay, first_callback = scheduler.pending.pop(0)
                    self.assertEqual(0, first_delay)
                    first_callback()

                    self.assertEqual(
                        watcher_event_policy.WATCHER_EVENT_BATCH_LIMIT,
                        app._event_drain_last_count,
                    )
                    self.assertEqual(1, app._event_drain_yield_count)
                    self.assertIs(payload, app._watch_start_result)
                    self.assertIsNotNone(app._watch_start_thread)
                    app.close.assert_not_called()
                    self.assertEqual(
                        watcher_event_policy.WATCHER_EVENT_CONTINUATION_MS,
                        scheduler.pending[0][0],
                    )

                    _continuation_delay, continuation = scheduler.pending.pop(0)
                    continuation()

                self.assertIsNone(app._watch_start_result)
                self.assertIsNone(app._watch_start_thread)
                self.assertEqual(1, app._event_drain_last_count)
                app.close.assert_called_once_with(restart=restart)
                self.assertFalse(app._deferred_close_active)

    def test_ordinary_close_waits_for_exact_admitted_finish(self) -> None:
        """Retain one Exit or Restart behind the exact ordinary Finish owner.

        Returns:
            None: The latest close choice resumes after the finalizer and its
                draining Watcher physically stop; a changed or revoked owner
                withdraws the deferred intent.
        """
        for owner_change in ('none', 'replaced', 'revoke', 'failure', 'cancel', 'tray'):
            with self.subTest(owner_change=owner_change):
                app = self.deferred_close_host(
                    settings_pending=False, connection_test_running=False,
                )
                app.status_var = mock.Mock()
                operation = mock.Mock(spec=FinalizationWorker)
                operation.wants_revoke = False
                operation.abandonment = False
                operation.local_reports = False
                operation.saved_upload = False
                operation.watched_target = None
                operation.plans = [SimpleNamespace(
                    directory=Path('C:/watcher/accepted-session'),
                )]
                operation.cancel = threading.Event()
                operation.is_alive.return_value = True
                operation.snapshot.return_value = SimpleNamespace(phase='draining')
                operation.is_ordinary_finish.return_value = True
                recorder_live = True
                recorder = SimpleNamespace(is_alive=lambda: recorder_live)
                flights = SimpleNamespace(operation=operation, recorder=recorder)
                flights.busy = lambda: flights.operation.is_alive()
                app.flights = flights
                app.api_key_revoke_running = True
                app.api_key_revoke_thread = operation
                watcher_live = True
                app.worker = SimpleNamespace(
                    is_alive=lambda: watcher_live,
                    initial_captured=True,
                    stop_event=threading.Event(),
                    drain_event=threading.Event(),
                    drain_only=False,
                    drain_manifest=(
                        operation.plans[0].directory / 'watch-drain.json'
                    ),
                )
                app.utc_sync = None

                with mock.patch.object(
                        watcher_runtime.messagebox, 'showwarning') as warning:
                    MAIN.WatcherApp.close(app, restart=True)
                    app.status_var.set.assert_called_once_with(gettext(
                        'WinApp will restart when the current work is complete.',
                    ))
                    app.worker.drain_event.set()
                    MAIN.WatcherApp.close(app, restart=False)
                warning.assert_not_called()
                self.assertTrue(app._deferred_close_active)
                self.assertEqual(id(operation), app._deferred_close_finish_identity)
                app.status_var.set.assert_called_with(gettext(
                    'WinApp will exit when the current work is complete.',
                ))

                if owner_change == 'replaced':
                    replacement = mock.Mock(spec=FinalizationWorker)
                    flights.operation = replacement
                elif owner_change == 'revoke':
                    operation.wants_revoke = True
                    operation.is_ordinary_finish.return_value = False
                elif owner_change == 'tray':
                    app.tray_icon = mock.Mock()
                    app.close_to_tray_var = mock.Mock()
                    app.close_to_tray_var.get.return_value = True
                    app.hide_to_tray = mock.Mock()
                    MAIN.WatcherApp.request_window_close(app)
                    app.hide_to_tray.assert_called_once_with()
                elif owner_change in {'failure', 'cancel'}:
                    operation.is_alive.return_value = False
                    operation.snapshot.return_value = SimpleNamespace(
                        phase='error' if owner_change == 'failure' else 'cancelled',
                    )
                    if owner_change == 'cancel':
                        operation.cancel.set()
                        operation.is_ordinary_finish.return_value = False
                else:
                    operation.is_alive.return_value = False
                    operation.snapshot.return_value = SimpleNamespace(
                        phase='completed',
                    )
                    MAIN.WatcherApp._resume_deferred_close_if_ready(app)
                    self.assertTrue(app._deferred_close_active)
                    app.close.assert_not_called()
                    watcher_live = False
                    MAIN.WatcherApp._resume_deferred_close_if_ready(app)
                    self.assertTrue(app._deferred_close_active)
                    recorder_live = False
                    MAIN.WatcherApp._resume_deferred_close_if_ready(app)
                    self.assertTrue(app._deferred_close_active)
                    app.api_key_revoke_running = False
                    app.api_key_revoke_thread = None

                MAIN.WatcherApp._resume_deferred_close_if_ready(app)
                if owner_change == 'none':
                    app.close.assert_called_once_with(restart=False)
                    self.assertFalse(app._deferred_close_active)
                else:
                    app.close.assert_not_called()
                    self.assertFalse(app._deferred_close_active)

    def test_ordinary_checkpoint_worker_start_refusal_rejects_late_entry(self) -> None:
        """Clear the close fence only when no checkpoint worker entered.

        Returns:
            None: Constructor and pre-entry failures recover admission, while a
                delayed target cannot claim the rejected close generation.
        """
        for constructor_failure in (True, False):
            with self.subTest(constructor_failure=constructor_failure):
                app = self.ordinary_restart_admission_host()
                captured: dict[str, object] = {}
                thread = SimpleNamespace(
                    start=mock.Mock(side_effect=RuntimeError('start refused')),
                )

                def make_thread(
                    **kwargs: Callable[[], None] | str | bool,
                ) -> SimpleNamespace:
                    """Capture the admitted worker target for late entry.

                    Args:
                        kwargs (Callable[[], None] | str | bool): Thread
                            constructor target, name, and daemon flag.

                    Returns:
                        SimpleNamespace: Refusing fake thread with captured target.
                    """
                    captured.update(kwargs)
                    if constructor_failure:
                        raise RuntimeError('construction refused')
                    return thread

                with mock.patch.object(
                        watcher_state.threading, 'Thread', side_effect=make_thread), \
                        mock.patch.object(
                            watcher_runtime.messagebox, 'showwarning',
                        ) as warning:
                    MAIN.WatcherApp._start_ordinary_restart_checkpoint(app, False)
                self.assertFalse(app._ordinary_restart_closing)
                self.assertIsNone(app._ordinary_restart_thread)
                warning.assert_called_once()
                if not constructor_failure:
                    target = captured['target']
                    assert callable(target)
                    target()
                app._prepare_ordinary_restart_close.assert_not_called()

    def test_ordinary_checkpoint_start_raise_after_entry_keeps_owner(self) -> None:
        """Keep a close admitted when Thread.start raises after target entry.

        Returns:
            None: The entered worker remains the sole source of its terminal
                checkpoint result and the close fence stays held.
        """
        app = self.ordinary_restart_admission_host()
        captured: dict[str, object] = {}

        def start_then_raise() -> None:
            """Enter the worker before simulating a late start exception.

            Returns:
                None: Leaves the admitted checkpoint as the terminal owner.
            """
            target = captured['target']
            assert callable(target)
            target()
            raise RuntimeError('start reported late failure')

        thread = SimpleNamespace(start=start_then_raise)

        def make_thread(
            **kwargs: Callable[[], None] | str | bool,
        ) -> SimpleNamespace:
            """Capture the worker entry and return its late-failing thread.

            Args:
                kwargs (Callable[[], None] | str | bool): Thread constructor
                    target, name, and daemon flag.

            Returns:
                SimpleNamespace: Fake thread that enters before raising.
            """
            captured.update(kwargs)
            return thread

        with mock.patch.object(
                watcher_state.threading, 'Thread', side_effect=make_thread), \
                mock.patch.object(
                    watcher_runtime.messagebox, 'showwarning',
                ) as warning:
            MAIN.WatcherApp._start_ordinary_restart_checkpoint(app, True)
        self.assertTrue(app._ordinary_restart_closing)
        self.assertIs(thread, app._ordinary_restart_thread)
        app._prepare_ordinary_restart_close.assert_called_once_with(
            restart=True, generation=1,
        )
        warning.assert_not_called()
        app.watcher_activity_var.set.assert_called_once_with('Watch: finishing')

    def test_ordinary_ready_event_rejects_stale_generation(self) -> None:
        """Do not let an old ordinary close clear a newer close admission.

        Returns:
            None: A mismatched terminal generation leaves the current owner intact.
        """
        app = MAIN.WatcherApp.__new__(MAIN.WatcherApp)
        app._ordinary_restart_generation = 4
        stale = {
            'kind': 'ordinary_restart_ready', 'restart': True,
            'generation': 3,
        }
        current = dict(stale, generation=4)

        self.assertFalse(
            MAIN.WatcherApp._ordinary_restart_event_is_current(app, stale),
        )
        self.assertTrue(
            MAIN.WatcherApp._ordinary_restart_event_is_current(app, current),
        )

    def test_empty_checkpoint_cancellation_restores_only_current_utc_demand(self) -> None:
        """Restore UTC after gate refusal only for an active current capture.

        Returns:
            None: Stop, Finish, Exit, Reset and close fences never recreate a
                pending synchronization demand.
        """
        cases = (
            ({}, True),
            ({'stop': True}, False),
            ({'drain': True}, False),
            ({'finishing': True}, False),
            ({'exiting': True}, False),
            ({'close_pending': True}, False),
            ({'ordinary_closing': True}, False),
            ({'resetting': True}, False),
        )
        for overrides, should_refresh in cases:
            with self.subTest(overrides=overrides):
                stop_event = threading.Event()
                drain_event = threading.Event()
                if overrides.get('stop'):
                    stop_event.set()
                if overrides.get('drain'):
                    drain_event.set()
                worker = SimpleNamespace(
                    is_alive=lambda: True,
                    stop_event=stop_event,
                    drain_event=drain_event,
                )
                app = WatcherRestartFixture(
                    worker=worker,
                    flights=SimpleNamespace(
                        busy=lambda: overrides.get('finishing', False),
                    ),
                    exiting=overrides.get('exiting', False),
                    updates=SimpleNamespace(
                        close_pending=overrides.get('close_pending', False),
                    ),
                    _ordinary_restart_closing=overrides.get(
                        'ordinary_closing', False,
                    ),
                    _watcher_reset_running=overrides.get('resetting', False),
                    _watcher_profile_invalid=False,
                    _watcher_profile=None,
                    refresh_utc_sync=mock.Mock(),
                )

                MAIN.WatcherApp.cancel_update_checkpoint(app)

                if should_refresh:
                    app.refresh_utc_sync.assert_called_once_with()
                else:
                    app.refresh_utc_sync.assert_not_called()

    def test_recovery_review_poll_times_out_without_releasing_live_owner(self) -> None:
        """Bound passive readiness observation and preserve worker ownership.

        Returns:
            None: An expired current-generation poll logs an explicit retry,
                while stale-generation callbacks neither log nor reschedule.
        """
        worker = SimpleNamespace(
            recovery_coordinator=None,
            is_alive=lambda: True,
            stop_event=threading.Event(),
        )
        app = MAIN.WatcherApp.__new__(MAIN.WatcherApp)
        app.worker = SimpleNamespace()
        app.exiting = False
        app.root = mock.Mock()
        app.write_log = mock.Mock()
        expired_deadline = time.monotonic() - TEST_EVENT_WAIT_SECONDS

        MAIN.WatcherApp._open_recovery_when_ready(
            app, worker, expired_deadline,
        )
        app.root.after.assert_not_called()
        app.write_log.assert_not_called()

        app.worker = worker
        MAIN.WatcherApp._open_recovery_when_ready(
            app, worker, expired_deadline,
        )
        app.root.after.assert_not_called()
        app.write_log.assert_called_once()
        self.assertEqual('warning', app.write_log.call_args.args[1])
        self.assertIn('retry observation', app.write_log.call_args.args[0])
        self.assertTrue(worker.is_alive())
        self.assertFalse(worker.stop_event.is_set())

    def setUp(self) -> None:
        """Create one real lease, plan, checkpoint and retained photo queue.

        Returns:
            None: All fixture paths live in a fresh temporary workspace.
        """
        self.temporary = tempfile.TemporaryDirectory()
        self.addCleanup(self.temporary.cleanup)
        root = Path(self.temporary.name)
        self.flight_root = root / "flights"
        self.flight_root.mkdir()
        self.session_id = "c" * 32
        self.session_directory = self.flight_root / self.session_id
        self.session_directory.mkdir()
        self.lease = WorkspaceLease(self.flight_root)
        self.addCleanup(self.lease.release)
        self.watch_folder = root / "screenshots"
        self.watch_folder.mkdir()
        self.historical_photo = self.watch_folder / "existing.png"
        self.pending_photo = self.watch_folder / "accepted.png"
        self.historical_photo.write_bytes(b"pre-update historical screenshot")
        self.pending_photo.write_bytes(b"accepted before the update")
        self.binding = "a" * 64
        self.plan = SessionPlan(
            directory=self.session_directory,
            binding=self.binding,
            languages=(),
            reports_enabled=False,
        )
        self.plan.save()
        state_store.atomic_write_json(self.session_directory / "watch-drain.json", {
            "schema_version": 1,
            "folder": str(self.watch_folder),
            "recursive": False,
            "initial": [str(self.historical_photo)],
            "pending": [str(self.pending_photo)],
            "initial_captured": True,
            "frozen": False,
            "cutoff": 0,
            "checkpoint": time.time(),
            "error": "",
        })
        self.record = WatcherContinuation(
            session_id=self.session_id,
            binding=self.binding,
            profile_hash=WatcherContinuation.profile_digest(self.flight_root),
            source_version="1.0.0",
            target_version=watcher_runtime.APP_VERSION,
            update_session="d" * 32,
            mode="legacy",
            contextual=False,
            created=time.time(),
            phase="claimed",
        )
        self.record.save(self.lease)

    def make_watcher(self) -> tuple[MAIN.WatcherThread, queue.Queue[Any], list[Path]]:
        """Create a real continuation-mode worker with only transport seams mocked.

        Returns:
            tuple[MAIN.WatcherThread, queue.Queue[Any], list[Path]]: Unstarted
                worker, its event queue and paths successfully dispatched.
        """
        config = watcher_state.WatcherConfig(
            gallery_url="https://gallery.example.test",
            api_key="fixture-api-key",
            watched_folder=str(self.watch_folder),
            watch_recursive=False,
            delete_uploaded_files=False,
            scan_interval_seconds=0.0,
            stable_seconds=0.0,
        )
        events: queue.Queue[Any] = queue.Queue()
        with mock.patch.object(watch_common, "FileStabilityTracker") as stability_factory, \
                mock.patch.object(http_transport, "RemoteInventorySession") as inventory_factory, \
                mock.patch.object(watcher_workers, "SimConnectCameraClient") as simconnect_factory:
            simconnect_factory.return_value.diagnostics_snapshot.return_value = {}
            worker = MAIN.WatcherThread(config, events)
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
            """Record a synthetic accepted upload and stop after two sources.

            Args:
                _upload_url (str): Fixed fixture endpoint.
                path (Path): Immutable screenshot selected for dispatch.
                _metadata_fields (dict[str, str]): Captured image metadata.
                _file_hash (str): SHA-256 captured before request admission.
                _expected_size (int): Captured source size in bytes.

            Returns:
                dict[str, int]: Minimal acknowledged upload response.
            """
            dispatched.append(path)
            if len(dispatched) == 2:
                worker.stop_event.set()
            return {"uploaded": 1, "scanned": 1}

        worker.upload_watched_file = mock.Mock(side_effect=upload)
        worker.configure_drain(
            self.session_directory, (), resume=True, continuation=True,
        )
        return worker, events, dispatched

    def test_clean_ordinary_restart_marker_admits_only_matching_legacy_session(self) -> None:
        """Only a live mirror and its exact unfinished plan admit restart.

        Returns:
            None: Cancelled, mismatched and frozen candidates stay unoffered.
        """
        binding = connection_binding(
            http_transport.normalize_upload_url('https://gallery.example.test'),
            'fixture-api-key',
        )
        self.plan = SessionPlan(
            directory=self.session_directory, binding=binding, languages=(),
            reports_enabled=False,
        )
        self.plan.save()
        record = replace(
            self.record, binding=binding, source_version=watcher_runtime.APP_VERSION,
            target_version=watcher_runtime.APP_VERSION, phase='prepared',
        )

        def inspect_marker(
            marker: WatcherContinuation, *, frozen: bool = False,
        ) -> queue.Queue[Any]:
            """Run inspection inline for one exact disk marker combination.

            Args:
                marker (WatcherContinuation): Ordinary mirror to inspect.
                frozen (bool): Whether the durable queue has closed admission.

            Returns:
                queue.Queue[Any]: Events emitted by the isolated inspection.
            """
            record.save(self.lease)
            marker.save(self.lease, ordinary_restart=True)
            queue_row = json.loads(
                (self.session_directory / 'watch-drain.json').read_text(
                    encoding='utf-8',
                ),
            )
            queue_row['frozen'] = frozen
            state_store.atomic_write_json(
                self.session_directory / 'watch-drain.json', queue_row,
            )
            app = object.__new__(MAIN.WatcherApp)
            initialize_continuation_inspection_fixture(app)
            app._after_update_nonce = None
            app.events = queue.Queue()
            flight_owner = object.__new__(FlightUI)
            flight_owner._progress_generation = 0
            flight_owner._force_finish_pending = False
            flight_owner.lease = self.lease
            flight_owner.directory = self.flight_root
            flight_owner.load_error = ""
            app.flights = flight_owner
            app.mode_owner = SimpleNamespace(view=mock.Mock(return_value=SimpleNamespace(
                state='legacy', record=None,
            )))
            app.config = SimpleNamespace(
                gallery_url='https://gallery.example.test',
                api_key='fixture-api-key',
            )
            app.updates = SimpleNamespace(previous_version=watcher_runtime.APP_VERSION)
            with mock.patch.object(
                    watcher_workers.threading, 'Thread',
                    side_effect=lambda **kwargs: SimpleNamespace(
                        start=lambda: kwargs['target'](),
                    )):
                MAIN.WatcherApp._inspect_update_continuation(app)
            return app.events

        events = inspect_marker(record)
        event = events.get_nowait()
        self.assertTrue(event['payload']['automatic'])
        self.assertTrue(event['payload']['ordinary_restart'])
        self.assertEqual(record, event['payload']['continuation'])
        for unadmitted in (replace(record, phase='cancelled'),
                           replace(record, update_session='e' * 32)):
            events = inspect_marker(unadmitted)
            self.assertEqual('watcher_resume_inspection_no_offer', events.get_nowait()['kind'])
            self.assertTrue(events.empty())
        rejected = inspect_marker(record, frozen=True)
        failure = rejected.get_nowait()
        self.assertEqual('watcher_resume_failed', failure['kind'])
        self.assertEqual(
            'restart_queue_needs_review', failure['payload']['reason'],
        )
        self.assertTrue(rejected.empty())

    def test_ordinary_close_keeps_tcl_responsive_during_real_lease_verification(self) -> None:
        """Hold lease verification and continuation publication during Tk close.

        Returns:
            None: Tk keeps dispatching callbacks at both holds. Only the exact
                writer publishes the original session and nonce after release.
        """
        entered, release, heartbeat = (threading.Event() for _ in range(3))
        save_entered, save_release = threading.Event(), threading.Event()
        published: list[WatcherContinuation] = []
        live = threading.Event()
        live.set()
        worker = mock.Mock(linked_target=None, initial_captured=True, drain_error='')
        worker.stop_event.is_set.return_value = False
        worker.drain_event.is_set.return_value = False
        worker.is_alive.side_effect = live.is_set
        worker.request_update_pause.side_effect = live.clear
        flights = mock.Mock(plan=self.plan, lease=self.lease, directory=self.flight_root)
        flights.pending.side_effect = lambda: pending_sessions(self.flight_root, self.binding)
        flights.busy.return_value = False
        flights.is_alive.return_value = False
        utc_sync = mock.Mock()
        utc_sync.is_alive.return_value = False
        app = WatcherRestartFixture(
            events=queue.Queue(), worker=worker, flights=flights, utc_sync=utc_sync,
            api_key_revoke_running=False, manual_worker=None, ai_worker=None,
            preflight_worker=None, _update_resume_generation=0,
            mode_owner=mock.Mock(view=mock.Mock(
                return_value=SimpleNamespace(state='legacy_unmigrated', record=None),
            )),
            status_var=mock.Mock(), watcher_activity_var=mock.Mock(),
            refresh_watcher_header=mock.Mock(), _save_ui_layout_now=mock.Mock(),
        )
        for name in (
            '_prepare_ordinary_restart_close', 'prepare_update_checkpoint',
            'wait_for_update_checkpoint',
        ):
            setattr(app, name, getattr(MAIN.WatcherApp, name).__get__(app))
        original_verify = self.lease.verify
        journal = self.session_directory / 'watch-drain.json'
        original_journal = journal.read_bytes()
        original_photo = self.pending_photo.read_bytes()

        def verify_lease() -> None:
            """Hold the first real lease check before the original verification.

            Returns:
                None: Releases the production lease check after the Tk heartbeat.
            Raises:
                TimeoutError: The fixture did not release its bounded barrier.
            """
            if not entered.is_set():
                entered.set()
                if not release.wait(TEST_EVENT_WAIT_SECONDS):
                    raise TimeoutError('Fixture did not release the checkpoint lease.')
            original_verify()

        original_save = WatcherContinuation.save

        def save_checkpoint(
            record: WatcherContinuation, lease: WorkspaceLease,
            *, ordinary_restart: bool = False,
        ) -> None:
            """Hold the exact prepared checkpoint before the real replacement.

            Args:
                record (WatcherContinuation): Original continuation being published.
                lease (WorkspaceLease): Accepted flight workspace owner.
                ordinary_restart (bool): Whether the write targets the restart mirror.
            Returns:
                None: Releases the production save after the second Tk heartbeat.
            Raises:
                TimeoutError: The fixture did not release its bounded barrier.
            """
            if record.phase == 'prepared' and not ordinary_restart:
                published.append(record)
                save_entered.set()
                if not save_release.wait(TEST_EVENT_WAIT_SECONDS):
                    raise TimeoutError('Fixture did not release continuation publication.')
            original_save(record, lease, ordinary_restart=ordinary_restart)

        tcl = watcher_runtime.tk.Tcl()
        with mock.patch.object(self.lease, 'verify', side_effect=verify_lease), mock.patch.object(
            WatcherContinuation, 'save', new=save_checkpoint,
        ):
            MAIN.WatcherApp._start_ordinary_restart_checkpoint(app, True)
            checkpoint_worker = app._ordinary_restart_thread
            try:
                self.assertTrue(entered.wait(TEST_EVENT_WAIT_SECONDS))
                self.assertTrue(app._ordinary_restart_closing)
                MAIN.WatcherApp.close(app, restart=True)
                app._save_ui_layout_now.assert_not_called()
                self.assertIs(checkpoint_worker, app._ordinary_restart_thread)
                worker.request_update_pause.assert_not_called()
                tcl.after_idle(heartbeat.set)
                tcl.eval('update')
                self.assertTrue(heartbeat.is_set())
                release.set()
                self.assertTrue(save_entered.wait(TEST_EVENT_WAIT_SECONDS))
                self.assertTrue(app._ordinary_restart_closing)
                self.assertTrue(checkpoint_worker.is_alive())
                self.assertFalse((self.flight_root / 'watcher-restart.json').exists())
                MAIN.WatcherApp.close(app, restart=True)
                app._save_ui_layout_now.assert_not_called()
                self.assertIs(checkpoint_worker, app._ordinary_restart_thread)
                heartbeat.clear()
                tcl.after_idle(heartbeat.set)
                tcl.eval('update')
                self.assertTrue(heartbeat.is_set())
            finally:
                release.set()
                save_release.set()
                checkpoint_worker.join(TEST_EVENT_WAIT_SECONDS)
        self.assertFalse(checkpoint_worker.is_alive())
        event = wait_for_event_kind(app.events, 'ordinary_restart_ready')
        self.assertTrue(event['restart'])
        primary = WatcherContinuation.load(self.lease)
        self.assertIsNotNone(primary)
        assert primary is not None
        self.assertEqual(primary, WatcherContinuation.load(self.lease, ordinary_restart=True))
        self.assertEqual([primary], published)
        self.assertEqual(self.session_id, primary.session_id)
        self.assertEqual(self.binding, primary.binding)
        self.assertEqual('prepared', primary.phase)
        self.assertTrue(primary.update_session)
        worker.request_update_pause.assert_called_once_with()
        self.assertEqual(original_journal, journal.read_bytes())
        self.assertEqual(original_photo, self.pending_photo.read_bytes())

    def test_ordinary_close_publishes_same_version_primary_and_mirror(self) -> None:
        """A safe checkpoint publishes matching one-use restart records.

        Returns:
            None: Both records carry the current version and a fresh nonce.
        """
        record = replace(
            self.record, source_version=watcher_runtime.APP_VERSION,
            target_version=watcher_runtime.APP_VERSION, update_session='',
            binding=connection_binding(
                http_transport.normalize_upload_url('https://gallery.example.test'),
                'fixture-api-key',
            ),
            phase='preparing',
        )
        self.plan = replace(self.plan, binding=record.binding)
        self.plan.save()
        app = object.__new__(MAIN.WatcherApp)
        initialize_continuation_inspection_fixture(app)
        app.wait_for_update_checkpoint = mock.Mock()
        app._update_continuation = record
        app.flights = SimpleNamespace(lease=self.lease)
        app.events = queue.Queue()
        app._ordinary_restart_generation = 5
        app.prepare_update_checkpoint = mock.Mock()

        MAIN.WatcherApp._prepare_ordinary_restart_close(
            app, generation=5,
        )
        app.prepare_update_checkpoint.assert_called_once_with(
            watcher_runtime.APP_VERSION, ordinary=True,
        )

        primary = WatcherContinuation.load(self.lease)
        ordinary = WatcherContinuation.load(self.lease, ordinary_restart=True)
        self.assertIsNotNone(primary)
        self.assertEqual(primary, ordinary)
        self.assertEqual(watcher_runtime.APP_VERSION, primary.source_version)
        self.assertEqual(watcher_runtime.APP_VERSION, primary.target_version)
        self.assertEqual('prepared', primary.phase)
        self.assertNotEqual('', primary.update_session)
        pause_event = app.events.get_nowait()
        self.assertEqual('ordinary_restart_pausing', pause_event['kind'])
        self.assertEqual(5, pause_event['generation'])
        event = app.events.get_nowait()
        self.assertEqual('ordinary_restart_ready', event['kind'])
        self.assertEqual(5, event['generation'])

        self.lease.release()
        host = SimpleNamespace(
            root=SimpleNamespace(after=mock.Mock()),
            config=SimpleNamespace(
                gallery_url='https://gallery.example.test',
                api_key='fixture-api-key',
            ),
            simulator_presence=SimpleNamespace(
                text=lambda key, _language: key,
            ),
            linking_manager=SimpleNamespace(
                linked_upload_mode_selected=lambda: False,
            ),
            api_key_revoke_running=False,
        )

        def variable(
            master: object | None = None, value: str | bool = '',
        ) -> SimpleNamespace:
            """Create the minimal Tk variable contract for FlightUI startup.

            Args:
                master (object{} | None): Fake Tk parent with no inspected
                    properties, or None for the standard default root.
                value (str | bool): Initial value loaded from the temporary
                    flight preferences.

            Returns:
                SimpleNamespace: Isolated ``get()`` returning the initial
                    string/boolean and ``set(value)`` mock for UI values.
            """
            return SimpleNamespace(
                get=lambda: value, set=mock.Mock(),
            )

        with mock.patch.object(
                FLIGHT_UI_MODULE.tk, 'StringVar', side_effect=variable), \
                mock.patch.object(
                    FLIGHT_UI_MODULE.tk, 'BooleanVar', side_effect=variable,
                ):
            restarted_flights = FlightUI(
                host, self.flight_root, http_transport.normalize_upload_url,
                http_transport.revoke_upload_key, MAIN.WatcherApp.resume_flight_photos,
            )
        self.lease = restarted_flights.lease
        self.assertIsNotNone(restarted_flights.lease)
        self.addCleanup(restarted_flights.lease.release)

        startup = object.__new__(MAIN.WatcherApp)
        initialize_continuation_inspection_fixture(startup)
        startup._after_update_nonce = None
        startup.events = queue.Queue()
        startup.flights = restarted_flights
        startup.config = SimpleNamespace(
            gallery_url='https://gallery.example.test',
            api_key='fixture-api-key',
        )
        startup.mode_owner = SimpleNamespace(view=mock.Mock(return_value=(
            SimpleNamespace(state='legacy_unmigrated', record=None)
        )))

        with mock.patch.object(
                watcher_workers.threading, 'Thread',
                side_effect=lambda **kwargs: SimpleNamespace(
                    start=lambda: kwargs['target'](),
                )):
            MAIN.WatcherApp._inspect_update_continuation(startup)

        offered = startup.events.get_nowait()
        self.assertEqual('watcher_resume_available', offered['kind'])
        self.assertTrue(offered['payload']['ordinary_restart'])
        self.assertEqual(primary, offered['payload']['continuation'])

    def test_running_unmigrated_api_watcher_checkpoints_and_resumes_for_update(self) -> None:
        """Bind the active old-profile Watcher to a verified one-use update.

        Returns:
            None: The host keeps the original session, binding and journal on
                both sides of the helper, without a second confirmation.
        """
        config = watcher_state.WatcherConfig(
            gallery_url='https://gallery.example.test',
            api_key='fixture-api-key',
            watched_folder=str(self.watch_folder),
        )
        binding = connection_binding(
            http_transport.normalize_upload_url(config.gallery_url), config.api_key,
        )
        plan = replace(self.plan, binding=binding)
        plan.save()
        worker = mock.Mock(linked_target=None, initial_captured=True, drain_error='')
        worker.stop_event.is_set.return_value = False
        worker.drain_event.is_set.return_value = False
        worker.is_alive.return_value = True
        app = WatcherRestartFixture(
            config=config,
            exiting=False,
            worker=worker,
            manual_worker=None,
            ai_worker=None,
            preflight_worker=None,
            flights=mock.Mock(plan=plan, lease=self.lease, directory=self.flight_root),
            utc_sync=mock.Mock(),
            api_key_revoke_running=False,
            _ordinary_restart_closing=True,
            mode_owner=mock.Mock(),
            _update_resume_generation=0,
            _update_resume_preparing=False,
            _set_watcher_recording=mock.Mock(),
            status_var=mock.Mock(),
            _prepare_update_resume=mock.Mock(),
            _update_resume_failed=mock.Mock(),
        )
        app.flights.pending.return_value = [plan]
        app.flights.busy.return_value = False
        app.flights.is_alive.return_value = False
        app.utc_sync.is_alive.return_value = False
        app.mode_owner.view.return_value.state = 'legacy_unmigrated'
        manifest = plan.directory / 'watch-drain.json'
        before = manifest.read_bytes()
        ticket_path = self.flight_root / 'update-ticket.json'
        ticket = SimpleNamespace(
            session_id=self.record.update_session, target_version=watcher_runtime.APP_VERSION,
        )
        with (
            mock.patch(
                'uploader.update_helper.load_ticket', return_value=ticket,
            ),
            mock.patch('uploader.update_helper.bind_capture_resume') as bind,
            mock.patch.object(watcher_runtime.messagebox, 'askyesno') as confirm,
        ):
            with mock.patch.object(watcher_runtime, 'APP_VERSION', self.record.source_version):
                MAIN.WatcherApp.prepare_update_checkpoint(
                    app, ticket.target_version, ordinary=True,
                )
            worker.request_update_pause.assert_called_once_with()
            app._set_watcher_recording.assert_not_called()
            worker.is_alive.return_value = False
            MAIN.WatcherApp.wait_for_update_checkpoint(app)
            MAIN.WatcherApp.bind_update_checkpoint(app, ticket_path)
            bind.assert_called_once_with(ticket_path, True)
            prepared = WatcherContinuation.load(self.lease)
            self.assertEqual(plan.session_id, prepared.session_id)
            self.assertEqual(binding, prepared.binding)
            self.assertEqual(ticket.session_id, prepared.update_session)
            self.assertEqual(self.record.source_version, prepared.source_version)
            self.assertEqual(ticket.target_version, prepared.target_version)
            self.assertEqual('prepared', prepared.phase)
            app._resume_continuation = prepared
            MAIN.WatcherApp._continue_update_resume(app)
        confirm.assert_not_called()
        app._prepare_update_resume.assert_called_once_with(None)
        app._update_resume_failed.assert_not_called()
        self.assertEqual(before, manifest.read_bytes())

    def test_partial_ordinary_consumption_restores_both_unadmitted_markers(self) -> None:
        """Keep safe retry usable after only the mirror consumption commits.

        Returns:
            None: A transient primary-write failure restores both exact claims,
                keeps the gate closed and dispatches no accepted photograph.
        """
        record = replace(
            self.record, source_version=watcher_runtime.APP_VERSION,
            target_version=watcher_runtime.APP_VERSION,
        )
        record.save(self.lease)
        record.save(self.lease, ordinary_restart=True)
        worker, _events, dispatched = self.make_watcher()
        app = self.make_host(worker)
        app._resume_continuation = record
        app._ordinary_restart_resuming = True
        original_save = WatcherContinuation.save
        failure = {'injected': False}

        def save_once(
            candidate: WatcherContinuation, lease: WorkspaceLease,
            *, ordinary_restart: bool = False,
        ) -> None:
            """Refuse only the first primary consumption publication.

            Args:
                candidate (WatcherContinuation): Exact state being published.
                lease (WorkspaceLease): Existing fixture's exclusive workspace.
                ordinary_restart (bool): Whether this is the alternate mirror.
            Returns:
                None: Other writes use the real atomic persistence owner.
            Raises:
                OSError: The one injected primary-consumption write fails.
            """
            if (candidate.phase == 'consumed' and not ordinary_restart
                    and not failure['injected']):
                failure['injected'] = True
                raise OSError('fixture primary publication refusal')
            original_save(candidate, lease, ordinary_restart=ordinary_restart)

        with mock.patch.object(
            WatcherContinuation, 'save', autospec=True, side_effect=save_once,
        ), mock.patch.object(MAIN.WatcherApp, '_update_resume_failed') as failed:
            self.assertFalse(MAIN.WatcherApp._complete_update_resume(app))

        self.assertTrue(failure['injected'])
        failed.assert_called_once_with('continuation_consumption_unverified')
        self.assertEqual(record, WatcherContinuation.load(self.lease))
        self.assertEqual(
            record, WatcherContinuation.load(self.lease, ordinary_restart=True),
        )
        self.assertFalse(worker._continuation_gate.is_set())
        self.assertEqual([], dispatched)
        self.assertEqual({self.pending_photo}, worker.accepted_paths)

    def test_host_preparation_restores_native_slash_spelling(self) -> None:
        """Prepare the original worker and recorder from equivalent Windows paths.

        Returns:
            None: Forward-slash manifest spelling restores the exact folder,
                persisted queue and original recorder identity.
        """
        gallery_url = "https://gallery.example.test"
        api_key = "fixture-api-key"
        binding = connection_binding(
            http_transport.normalize_upload_url(gallery_url), api_key,
        )
        plan = replace(self.plan, binding=binding)
        plan.save()
        record = replace(
            self.record, binding=binding, mode="legacy", phase="prepared",
        )
        record.save(self.lease)
        manifest_path = self.session_directory / "watch-drain.json"
        row = read_document(manifest_path)
        row["folder"] = str(self.watch_folder).replace("\\", "/")
        state_store.atomic_write_json(manifest_path, row)
        config = watcher_state.WatcherConfig(
            gallery_url=gallery_url,
            api_key=api_key,
            watched_folder=str(self.watch_folder),
            watch_recursive=False,
            delete_uploaded_files=False,
        )
        config._snapshot_token = object()
        identity = http_transport.normalize_upload_url(gallery_url)
        saved_recorder = FlightRecorder(
            self.flight_root, identity, config.simconnect_dll_path,
            lambda _level, _message: None, _session_id=self.session_id,
        )
        saved_recorder._checkpoint()

        app = object.__new__(MAIN.WatcherApp)
        app._resume_continuation = record
        app._update_resume_preparing = False
        app._update_resume_context_target = None
        app._update_resume_context_key_closing = False
        app._update_resume_generation = 0
        app._update_resume_cancelled = False
        app._update_resume_inspecting = False
        app._ordinary_restart_resuming = False
        app.exiting = False
        app.worker = None
        app.config = config
        app.config_store = SimpleNamespace(
            mode_port=mock.Mock(return_value=mock.Mock()),
        )
        app.mode_owner = mock.Mock()
        app.events = queue.Queue()
        app.flights = SimpleNamespace(
            lease=self.lease, directory=self.flight_root,
            binding=mock.Mock(return_value=binding),
        )
        app._set_watch_start_activity = mock.Mock()

        def inline_thread(
            *, target: Callable[[], None], name: str, daemon: bool,
        ) -> SimpleNamespace:
            """Run saved-session preparation synchronously for this fixture.

            Args:
                target (Callable[[], None]): Host preparation callback.
                name (str): Fixed background worker name from the host.
                daemon (bool): Host daemon-thread setting.

            Returns:
                SimpleNamespace: Thread-shaped object whose start runs callback.
            """
            return SimpleNamespace(start=target)

        with mock.patch.object(watch_common, "FileStabilityTracker"), \
                mock.patch.object(http_transport, "RemoteInventorySession"), \
                mock.patch.object(watcher_workers, "SimConnectCameraClient") as simconnect_factory, \
                mock.patch.object(watcher_workers.threading, "Thread", side_effect=inline_thread):
            simconnect_factory.return_value.diagnostics_snapshot.return_value = {}
            self.assertTrue(MAIN.WatcherApp._prepare_update_resume(app, None))

        # The inline thread has already finished; preserve safe failure facts
        # instead of silently discarding them while waiting for a success.
        try:
            observed = [app.events.get(timeout=TEST_EVENT_WAIT_SECONDS)]
        except queue.Empty:
            self.fail('Inline preparation produced no event within the bound.')
        while not app.events.empty():
            observed.append(app.events.get_nowait())
        prepared = [item for item in observed if isinstance(item, dict)
                    and item.get('kind') == 'watcher_resume_prepared']
        safe_failures: list[str] = []
        for item in observed:
            if isinstance(item, dict) and item.get('kind') == 'watcher_resume_failed':
                payload = item.get('payload')
                if isinstance(payload, dict):
                    stage = payload.get('stage')
                    reason = payload.get('reason')
                    if (stage in ('read_watch_drain', 'create_watcher',
                                  'restore_watch_drain', 'restore_flight_recorder')
                            and reason == 'saved_session_needs_review'):
                        safe_failures.append(f'kind=watcher_resume_failed '
                                             f'operation={stage} reason={reason}')
            elif (isinstance(item, tuple) and len(item) == 2
                  and item[0] == 'warning' and isinstance(item[1], str)):
                match = re.search(
                    r'operation=(read_watch_drain|create_watcher|restore_watch_drain|'
                    r'restore_flight_recorder) error_type=([A-Za-z_][A-Za-z_0-9]*)\.',
                    item[1],
                )
                if match:
                    safe_failures.append(
                        f'operation={match.group(1)} error_type={match.group(2)}',
                    )
        self.assertEqual(1, len(prepared), '; '.join(safe_failures)
                         or 'Expected exactly one prepared event.')
        event = prepared[0]
        worker = event["payload"]["worker"]
        recorder = event["payload"]["recorder"]
        self.assertEqual(self.watch_folder, worker._watch_folder_override)
        self.assertTrue(worker.initial_captured)
        self.assertEqual({self.historical_photo}, worker.initial_paths)
        self.assertEqual({self.pending_photo}, worker.accepted_paths)
        self.assertEqual(self.session_id, recorder.session_id)
        self.assertEqual(self.session_directory, recorder.directory)
        self.assertEqual(
            [str(self.historical_photo)],
            read_document(manifest_path)["initial"],
        )

    def test_host_preparation_failure_diagnostic_omits_exception_text(self) -> None:
        """Report the failed preparation operation without private exception data.

        Returns:
            None: Fixed stage, operation and exception class are queued without
                the exception message or local path.
        """
        gallery_url = "https://gallery.example.test"
        api_key = "fixture-api-key"
        config = watcher_state.WatcherConfig(
            gallery_url=gallery_url,
            api_key=api_key,
            watched_folder=str(self.watch_folder),
        )
        config._snapshot_token = object()
        app = object.__new__(MAIN.WatcherApp)
        app._resume_continuation = self.record
        app._update_resume_preparing = False
        app._update_resume_context_target = None
        app.exiting = False
        app.worker = None
        app.config = config
        app.config_store = SimpleNamespace(
            mode_port=mock.Mock(return_value=mock.Mock()),
        )
        app.mode_owner = mock.Mock()
        app.events = queue.Queue()
        app.flights = SimpleNamespace(
            lease=self.lease, directory=self.flight_root,
            binding=mock.Mock(return_value=self.binding),
        )
        app._set_watch_start_activity = mock.Mock()
        secret = "secret credential C:\\private\\watch-drain.json"

        def inline_thread(
            *, target: Callable[[], None], name: str, daemon: bool,
        ) -> SimpleNamespace:
            """Run the failed preparation callback synchronously.

            Args:
                target (Callable[[], None]): Host preparation callback.
                name (str): Fixed background worker name from the host.
                daemon (bool): Host daemon-thread setting.

            Returns:
                SimpleNamespace: Thread-shaped object whose start runs callback.
            """
            return SimpleNamespace(start=target)

        with mock.patch.object(watcher_workers.threading, "Thread", side_effect=inline_thread), \
                mock.patch.object(watcher_updates, "read_document", side_effect=RuntimeError(secret)):
            self.assertTrue(MAIN.WatcherApp._prepare_update_resume(app, None))

        diagnostic = app.events.get_nowait()
        failure = app.events.get_nowait()
        self.assertEqual("warning", diagnostic[0])
        self.assertIn("stage=resume_prepare", diagnostic[1])
        self.assertIn("operation=read_watch_drain", diagnostic[1])
        self.assertIn("error_type=RuntimeError", diagnostic[1])
        self.assertNotIn(secret, diagnostic[1])
        self.assertNotIn("private\\watch-drain.json", diagnostic[1])
        self.assertEqual("watcher_resume_failed", failure["kind"])
        self.assertEqual(
            "saved_session_needs_review", failure["payload"]["reason"],
        )

    def make_host(self, worker: MAIN.WatcherThread) -> MAIN.WatcherApp:
        """Build only the host fields used by durable resume completion.

        Args:
            worker (MAIN.WatcherThread): Continuation worker waiting at its gate.

        Returns:
            MAIN.WatcherApp: Constructor-bypassed host with a real workspace lease.
        """
        app = object.__new__(MAIN.WatcherApp)
        app._resume_continuation = self.record
        app._update_resume_preparing = True
        app._resume_retry_available = True
        app._update_resume_status = "stage=resume; reason=waiting_for_worker"
        app._update_resume_context_target = None
        app._update_resume_context_key_closing = False
        app.exiting = False
        app.flights = SimpleNamespace(lease=self.lease, stop=mock.Mock())
        app.worker = worker
        app._set_watch_start_activity = mock.Mock()
        app.write_log = mock.Mock()
        initialize_event_pump_fixture(app)
        return app

    def test_dispatch_waits_for_consumed_marker_and_keeps_original_boundary(self) -> None:
        """Do not scan until the same session's one-use marker is consumed.

        Returns:
            None: Accepted and post-restart screenshots upload after durable
                consumption; the original startup exclusion stays excluded.
        """
        worker, events, dispatched = self.make_watcher()
        worker.start()
        wait_for_event_kind(events, "watcher_start_ready")
        worker.upload_watched_file.assert_not_called()
        before = read_document(self.session_directory / "watch-drain.json")
        self.assertEqual([str(self.pending_photo)], before["pending"])
        self.assertEqual([str(self.historical_photo)], before["initial"])

        new_photo = self.watch_folder / "after-restart.png"
        new_photo.write_bytes(b"created while continuation awaited consent")
        app = self.make_host(worker)
        self.assertTrue(MAIN.WatcherApp._complete_update_resume(app))
        self.assertEqual("consumed", WatcherContinuation.load(self.lease).phase)
        worker.join(TEST_WORKER_JOIN_SECONDS)

        self.assertFalse(worker.is_alive())
        self.assertCountEqual([self.pending_photo, new_photo], dispatched)
        self.assertNotIn(self.historical_photo, dispatched)
        final_queue = read_document(self.session_directory / "watch-drain.json")
        self.assertEqual([], final_queue["pending"])
        self.assertEqual([str(self.historical_photo)], final_queue["initial"])
        self.assertEqual(self.session_id, SessionPlan.load(self.session_directory).session_id)

    def test_gate_timeout_and_stop_retain_queue_without_dispatch(self) -> None:
        """A lost host acknowledgement or explicit stop cannot send a photo.

        Returns:
            None: Timeout records a safe reason and stop exits; both retain the
                exact accepted pending path without freezing its boundary.
        """
        with mock.patch.object(
            watcher_workers, "WATCHER_CONTINUATION_ADMISSION_TIMEOUT_SECONDS",
            TEST_GATE_TIMEOUT_SECONDS,
        ):
            worker, events, dispatched = self.make_watcher()
            worker.start()
            wait_for_event_kind(events, "watcher_start_ready")
            wait_for_event_kind(events, "watcher_start_finished")
            worker.join(TEST_WORKER_JOIN_SECONDS)
        self.assertEqual([], dispatched)
        self.assertIn("confirmation timed out", worker.drain_error)
        timed_out = read_document(self.session_directory / "watch-drain.json")
        self.assertEqual([str(self.pending_photo)], timed_out["pending"])
        self.assertFalse(timed_out["frozen"])

        timed_out["error"] = ""
        state_store.atomic_write_json(
            self.session_directory / "watch-drain.json", timed_out,
        )
        self.record.save(self.lease)
        stopped_worker, stopped_events, stopped_dispatch = self.make_watcher()
        stopped_worker.start()
        wait_for_event_kind(stopped_events, "watcher_start_ready")
        stopped_worker.stop()
        wait_for_event_kind(stopped_events, "watcher_start_finished")
        stopped_worker.join(TEST_WORKER_JOIN_SECONDS)
        self.assertEqual([], stopped_dispatch)
        retained = read_document(self.session_directory / "watch-drain.json")
        self.assertEqual([str(self.pending_photo)], retained["pending"])
        self.assertFalse(retained["frozen"])

    def test_ordinary_watcher_has_no_update_admission_gate(self) -> None:
        """Keep the new continuation barrier out of ordinary Watcher starts.

        Returns:
            None: A newly constructed normal watcher has no gate to wait for or
                release, so its existing startup contract remains unchanged.
        """
        config = watcher_state.WatcherConfig(
            gallery_url="https://gallery.example.test",
            api_key="fixture-api-key",
            watched_folder=str(self.watch_folder),
            watch_recursive=False,
            delete_uploaded_files=False,
        )
        with mock.patch.object(watch_common, "FileStabilityTracker"), \
                mock.patch.object(http_transport, "RemoteInventorySession"), \
                mock.patch.object(watcher_workers, "SimConnectCameraClient") as simconnect:
            simconnect.return_value.diagnostics_snapshot.return_value = {}
            worker = MAIN.WatcherThread(config, queue.Queue())
        self.assertIsNone(worker._continuation_gate)
        worker.admit_continuation()
        self.assertIsNone(worker._continuation_gate)

    def test_failed_consumption_save_pauses_before_first_dispatch(self) -> None:
        """A marker write failure blocks the gate and retains accepted work.

        Returns:
            None: No photo is sent when the consumed phase cannot be saved.
        """
        worker, events, dispatched = self.make_watcher()
        worker.start()
        wait_for_event_kind(events, "watcher_start_ready")
        app = self.make_host(worker)
        with mock.patch.object(MAIN.WatcherApp, "_update_resume_failed") as failed, \
                mock.patch.object(
                    WatcherContinuation, "save",
                    side_effect=OSError("fixture storage refusal"),
                ):
            self.assertFalse(MAIN.WatcherApp._complete_update_resume(app))
        failed.assert_called_once_with("continuation_consumption_unverified")
        wait_for_event_kind(events, "watcher_start_finished")
        worker.join(TEST_WORKER_JOIN_SECONDS)
        self.assertEqual([], dispatched)
        self.assertEqual("claimed", WatcherContinuation.load(self.lease).phase)
        retained = read_document(self.session_directory / "watch-drain.json")
        self.assertEqual([str(self.pending_photo)], retained["pending"])

    def test_stop_during_consumption_save_keeps_claimed_marker_and_closed_gate(self) -> None:
        """A timeout during durable consumption cannot strand consumed state.

        Returns:
            None: The claimed marker is restored while no source is dispatched;
                the timed-out queue remains explicitly marked for review.
        """
        worker, events, dispatched = self.make_watcher()
        worker.start()
        wait_for_event_kind(events, "watcher_start_ready")
        app = self.make_host(worker)
        original_save = WatcherContinuation.save

        def stop_after_consumed_save(
            record: WatcherContinuation, lease: WorkspaceLease,
        ) -> None:
            """Set the worker timeout immediately after consumed is durable.

            Args:
                record (WatcherContinuation): Marker being persisted.
                lease (WorkspaceLease): Exact test workspace lease.

            Returns:
                None: Writes the real marker and then blocks safe admission.
            """
            original_save(record, lease)
            if record.phase == "consumed":
                worker.drain_error = (
                    "Update resume confirmation timed out; pending photographs are retained."
                )
                worker.stop()

        with mock.patch.object(
            WatcherContinuation, "save", autospec=True,
            side_effect=stop_after_consumed_save,
        ):
            self.assertFalse(MAIN.WatcherApp._complete_update_resume(app))
        self.assertEqual("claimed", WatcherContinuation.load(self.lease).phase)
        self.assertFalse(worker._continuation_gate.is_set())
        self.assertEqual(
            "stage=resume; reason=saved_session_needs_review",
            app._update_resume_status,
        )
        wait_for_event_kind(events, "watcher_start_finished")
        worker.join(TEST_WORKER_JOIN_SECONDS)
        self.assertEqual([], dispatched)
        retained = read_document(self.session_directory / "watch-drain.json")
        self.assertIn("confirmation timed out", retained["error"])
        self.assertEqual([str(self.pending_photo)], retained["pending"])

    def test_stale_prepared_result_closes_its_owned_context_key(self) -> None:
        """A stale async result releases both queue and temporary key owners.

        Returns:
            None: A stale worker cannot start and the staged key closes exactly
                once before its temporary target selection is detached.
        """
        session = mock.Mock()
        session.can_upload.return_value = True
        session.matches_issuer.return_value = True
        target = LinkedUploadTarget(
            session, "https://gallery.example.test", 19, 73,
            "Fixture gallery", "temporary-watch-key",
        )
        app = object.__new__(MAIN.WatcherApp)
        app._resume_continuation = self.record
        app._update_resume_context_target = target
        app._update_resume_context_key_closing = False
        app.exiting = False
        app.events = queue.Queue()
        app.linking_manager = mock.Mock()
        target_lease = mock.Mock()
        worker = SimpleNamespace(
            _linked_lease=target_lease,
            start=mock.Mock(),
            stop=mock.Mock(),
        )
        recorder = mock.Mock()

        def inline_thread(
            *, target: Callable[[], None], name: str, daemon: bool,
        ) -> SimpleNamespace:
            """Run the isolated close worker inline for deterministic evidence.

            Args:
                target (Callable[[], None]): Close worker callback.
                name (str): Fixed background worker name.
                daemon (bool): Daemon-thread policy from the host.

            Returns:
                SimpleNamespace: Thread-shaped object with an inline start.
            """
            return SimpleNamespace(start=target)

        with mock.patch.object(watcher_workers.threading, "Thread", side_effect=inline_thread):
            MAIN.WatcherApp._start_prepared_update_resume(
                app, replace(self.record, update_session="e" * 32),
                worker, recorder, target,
            )
            MAIN.WatcherApp._finish_update_resume_context_key_close(
                app, target, True,
            )

        target_lease.release.assert_called_once_with()
        worker.start.assert_not_called()
        session.close_watch_key.assert_called_once_with(73, "temporary-watch-key")
        self.assertIsNone(app._update_resume_context_target)
        app.linking_manager.detach_photos_watcher_target.assert_called_once_with(target)

    def test_failed_resume_closes_transferred_context_key_once(self) -> None:
        """Async preparation failure revokes the key accepted by the host.

        Returns:
            None: The exact staged key is closed off the UI path and its
                temporary target is detached only after confirmed closure.
        """
        session = mock.Mock()
        session.can_upload.return_value = True
        session.matches_issuer.return_value = True
        target = LinkedUploadTarget(
            session, "https://gallery.example.test", 19, 73,
            "Fixture gallery", "temporary-watch-key",
        )
        app = object.__new__(MAIN.WatcherApp)
        app.exiting = False
        app._resume_continuation = self.record
        app._update_resume_preparing = True
        app._update_resume_context_target = target
        app._update_resume_context_key_closing = False
        app.events = queue.Queue()
        app.linking_manager = mock.Mock()
        app.status_var = mock.Mock()
        app._set_watch_start_activity = mock.Mock()
        app.write_log = mock.Mock()

        def inline_thread(
            *, target: Callable[[], None], name: str, daemon: bool,
        ) -> SimpleNamespace:
            """Provide deterministic completion for one local revoke worker.

            Args:
                target (Callable[[], None]): Worker callback supplied by host.
                name (str): Fixed background worker name.
                daemon (bool): Daemon-thread policy from the host.

            Returns:
                SimpleNamespace: Object whose start runs the worker inline.
            """
            return SimpleNamespace(start=target)

        with mock.patch.object(watcher_workers.threading, "Thread", side_effect=inline_thread):
            MAIN.WatcherApp._update_resume_failed(
                app, "saved_session_needs_review",
            )
            MAIN.WatcherApp._close_update_resume_context_key(app)

        session.close_watch_key.assert_called_once_with(73, "temporary-watch-key")
        event = wait_for_event_kind(app.events, "update_resume_context_key_closed")
        self.assertIs(target, event["payload"]["target"])
        MAIN.WatcherApp._finish_update_resume_context_key_close(
            app, target, event["payload"]["closed"],
        )
        self.assertIsNone(app._update_resume_context_target)
        app.linking_manager.detach_photos_watcher_target.assert_called_once_with(target)

    def test_unconfirmed_old_key_cannot_be_replaced_by_resume_retry(self) -> None:
        """A retry cannot overwrite a staged key before close confirmation.

        Returns:
            None: The existing owner remains attached and no new async
                preparation is accepted while revocation is outstanding.
        """
        old_session = mock.Mock()
        old_session.can_upload.return_value = True
        old_session.matches_issuer.return_value = True
        old_target = LinkedUploadTarget(
            old_session, "https://gallery.example.test", 19, 73,
            "Fixture gallery", "old-temporary-key",
        )
        new_session = mock.Mock()
        new_session.can_upload.return_value = True
        new_session.matches_issuer.return_value = True
        new_session.approved_scope.return_value = UPLOAD_SCOPE
        new_target = LinkedUploadTarget(
            new_session, "https://gallery.example.test", 19, 73,
            "Fixture gallery", "new-temporary-key",
        )
        app = object.__new__(MAIN.WatcherApp)
        app._resume_continuation = replace(
            self.record, binding=old_target.binding(), mode="linked",
            contextual=True, approved_scope=UPLOAD_SCOPE,
        )
        app._update_resume_context_target = old_target
        app._update_resume_context_key_closing = False
        app._update_resume_preparing = False
        app._resume_retry_available = False
        app.exiting = False
        app.linking_manager = mock.Mock()
        app.status_var = mock.Mock()
        app.refresh_watcher_action = mock.Mock()
        app.events = queue.Queue()

        def inline_thread(
            *, target: Callable[[], None], name: str, daemon: bool,
        ) -> SimpleNamespace:
            """Run the close request inline without external I/O.

            Args:
                target (Callable[[], None]): Close worker callback.
                name (str): Fixed background worker name.
                daemon (bool): Daemon-thread policy from the host.

            Returns:
                SimpleNamespace: Thread-shaped inline worker.
            """
            return SimpleNamespace(start=target)

        with mock.patch.object(watcher_workers.threading, "Thread", side_effect=inline_thread):
            MAIN.WatcherApp._accept_update_resume_target(app, new_target)

        self.assertIs(old_target, app._update_resume_context_target)
        self.assertTrue(app._update_resume_context_key_closing)
        old_session.close_watch_key.assert_called_once_with(73, "old-temporary-key")
        app.linking_manager.start_photos_watcher.assert_not_called()
        new_session.close_watch_key.assert_not_called()

    def test_context_key_transfers_only_after_consumed_gate_admission(self) -> None:
        """Keep the staged key available to cleanup until admission succeeds.

        Returns:
            None: A successful one-use marker and gate transfer the same key
                into the active contextual Watcher owner.
        """
        session = mock.Mock()
        session.can_upload.return_value = True
        session.matches_issuer.return_value = True
        target = LinkedUploadTarget(
            session, "https://gallery.example.test", 19, 73,
            "Fixture gallery", "temporary-watch-key",
        )
        record = replace(
            self.record, binding=target.binding(), mode="linked",
            contextual=True, approved_scope=UPLOAD_SCOPE, phase="claimed",
        )
        record.save(self.lease)
        worker, _events, _dispatched = self.make_watcher()
        worker.linked_target = target
        original_admit = worker.admit_continuation
        app = object.__new__(MAIN.WatcherApp)
        app._resume_continuation = record
        app._update_resume_context_target = target
        app._update_resume_context_key_closing = False
        app._update_resume_preparing = True
        app._resume_retry_available = True
        app.worker = worker
        app.flights = SimpleNamespace(
            lease=self.lease, stop=mock.Mock(), operation=None,
            plan=SimpleNamespace(reports_enabled=True),
        )
        app.write_log = mock.Mock()

        def admit_after_asserting_ownership() -> bool:
            """Assert staged ownership persists up to gate admission.

            Returns:
                bool: The underlying Watcher gate admission result.
            """
            self.assertIs(target, app._update_resume_context_target)
            return original_admit()

        worker.admit_continuation = admit_after_asserting_ownership

        self.assertTrue(MAIN.WatcherApp._complete_update_resume(app))
        self.assertTrue(worker._continuation_gate.is_set())
        self.assertIs(target, app._contextual_watch_target)
        self.assertIsNone(app._update_resume_context_target)
        self.assertTrue(app._contextual_watch_is_flight)

    def test_finished_resume_worker_clears_preparation_for_recovery(self) -> None:
        """A terminal worker event does not leave Resume permanently busy.

        Returns:
            None: The host clears its preparation reservation and retains a
                reviewable recovery state after the worker exits before REC.
        """
        worker, _events, _dispatched = self.make_watcher()
        app = self.make_host(worker)
        app.events = queue.Queue()
        app.events.put({
            "kind": "watcher_start_finished", "payload": {"worker": worker},
        })
        app.refresh_revoke_button_state = mock.Mock()
        app.refresh_activity_monitor_state = mock.Mock()
        app.refresh_watcher_action = mock.Mock()
        app._set_watch_start_activity = mock.Mock()
        app.status_var = mock.Mock()
        app.write_log = mock.Mock()
        app.utc_sync = SimpleNamespace(status=lambda: "idle", reconcile=mock.Mock())
        app.utc_sync_status_var = mock.Mock()
        app.root = SimpleNamespace(after=mock.Mock())
        worker.drain_error = "Update resume confirmation timed out; pending photographs are retained."
        worker.initial_captured = True
        worker.stop_event.set()

        MAIN.WatcherApp.drain_events(app)

        self.assertFalse(app._update_resume_preparing)
        self.assertIsNone(app._resume_continuation)
        self.assertEqual(
            "stage=resume; reason=saved_session_needs_review",
            app._update_resume_status,
        )
        self.assertIn(
            "needs review", app._set_watch_start_activity.call_args.args[1],
        )

    def test_explicit_quit_cancels_nonce_without_discarding_photo_history(self) -> None:
        """Quit revokes automatic continuation but keeps the same session data.

        Returns:
            None: The nonce phase becomes cancelled and the pending queue remains.
        """
        app = object.__new__(MAIN.WatcherApp)
        app._resume_continuation = self.record
        app._update_continuation = None
        app._resume_retry_available = True
        app.flights = SimpleNamespace(lease=self.lease)
        app.write_log = mock.Mock()
        MAIN.WatcherApp._discard_update_resume_intent(app)
        self.assertEqual("cancelled", WatcherContinuation.load(self.lease).phase)
        self.assertFalse(app._resume_retry_available)
        retained = read_document(self.session_directory / "watch-drain.json")
        self.assertEqual([str(self.pending_photo)], retained["pending"])
        marker = json.loads(
            (self.flight_root / "watcher-continuation.json").read_text(
                encoding="utf-8",
            ),
        )
        self.assertNotIn("api_key", marker)
        self.assertNotIn("watch_key", marker)

    def test_quit_after_failed_resume_cancels_only_the_offered_intent(self) -> None:
        """Quit cancels an offered retry without touching retained files.

        Returns:
            None: Offered current-profile intent is cancelled; ordinary startup
                without an offered retry leaves the marker unchanged.
        """
        gallery_url = "https://gallery.example.test"
        api_key = "fixture-api-key"
        binding = connection_binding(
            http_transport.normalize_upload_url(gallery_url), api_key,
        )
        offered = replace(
            self.record, binding=binding, mode="legacy", phase="prepared",
        )
        offered.save(self.lease)
        app = object.__new__(MAIN.WatcherApp)
        app._resume_continuation = None
        app._update_continuation = None
        app._resume_retry_available = True
        app._after_update_nonce = offered.update_session
        app.flights = SimpleNamespace(lease=self.lease)
        app.mode_owner = SimpleNamespace(
            view=mock.Mock(return_value=SimpleNamespace(
                state="legacy", record=None,
            )),
        )
        app.config = SimpleNamespace(gallery_url=gallery_url, api_key=api_key)
        app.write_log = mock.Mock()
        MAIN.WatcherApp._discard_update_resume_intent(app)

        self.assertEqual("cancelled", WatcherContinuation.load(self.lease).phase)
        self.assertTrue(self.pending_photo.is_file())
        retained = read_document(self.session_directory / "watch-drain.json")
        self.assertEqual([str(self.pending_photo)], retained["pending"])

        offered.save(self.lease)
        ordinary_startup = object.__new__(MAIN.WatcherApp)
        ordinary_startup._resume_continuation = None
        ordinary_startup._update_continuation = None
        ordinary_startup._resume_retry_available = False
        ordinary_startup.flights = SimpleNamespace(lease=self.lease)
        ordinary_startup._close_update_resume_context_key = mock.Mock()
        MAIN.WatcherApp._discard_update_resume_intent(ordinary_startup)
        self.assertEqual("prepared", WatcherContinuation.load(self.lease).phase)

    def test_inspection_rejects_wrong_nonce_profile_and_consumed_marker(self) -> None:
        """Only the current prepared nonce and this profile can offer resume.

        Returns:
            None: Wrong restart nonce, changed profile and already consumed
                records produce fixed safe failure events, never a resume offer.
        """
        cases = (
            (self.record, "e" * 32),
            (replace(self.record, phase="consumed"), self.record.update_session),
        )
        for record, requested_nonce in cases:
            with self.subTest(phase=record.phase, nonce=requested_nonce[:1]):
                record.save(self.lease)
                app = object.__new__(MAIN.WatcherApp)
                initialize_continuation_inspection_fixture(app)
                app._after_update_nonce = requested_nonce
                app.flights = SimpleNamespace(lease=self.lease)
                app.events = queue.Queue()
                MAIN.WatcherApp._inspect_update_continuation(app)
                event = wait_for_event_kind(app.events, "watcher_resume_failed")
                self.assertEqual(
                    "update_nonce_or_version_mismatch",
                    event["payload"]["reason"],
                )
                self.assertEqual(
                    "update_nonce_and_version", event["payload"]["stage"],
                )

        changed_profile = self.record.payload()
        changed_profile["profile_hash"] = "b" * 64
        state_store.atomic_write_json(
            self.flight_root / "watcher-continuation.json", changed_profile,
        )
        app = object.__new__(MAIN.WatcherApp)
        initialize_continuation_inspection_fixture(app)
        app._after_update_nonce = self.record.update_session
        app.flights = SimpleNamespace(lease=self.lease)
        app.events = queue.Queue()
        MAIN.WatcherApp._inspect_update_continuation(app)
        event = wait_for_event_kind(app.events, "watcher_resume_failed")
        self.assertEqual(
            "checkpoint_profile_mismatch", event["payload"]["reason"],
        )
        self.assertEqual("primary_checkpoint", event["payload"]["stage"])

    def test_inspection_does_not_consume_attempt_before_mode_readiness(self) -> None:
        """A delayed startup prerequisite leaves inspection available to retry.

        Returns:
            None: Unverified GUI mode does not consume the single inspection
                attempt or start checkpoint I/O.
        """
        app = object.__new__(MAIN.WatcherApp)
        initialize_continuation_inspection_fixture(app)
        app._gui_mode_ready = False
        app._after_update_nonce = self.record.update_session
        app.events = queue.Queue()
        app.flights = SimpleNamespace(lease=self.lease)

        MAIN.WatcherApp._inspect_update_continuation(app)

        self.assertFalse(app._update_resume_attempted)
        self.assertTrue(app.events.empty())
        app._gui_mode_ready = True
        with mock.patch.object(
                watcher_workers.threading, "Thread",
                side_effect=lambda **kwargs: SimpleNamespace(
                    start=lambda: kwargs["target"](),
                )):
            MAIN.WatcherApp._inspect_update_continuation(app)
        self.assertTrue(app._update_resume_attempted)
        self.assertEqual(
            "watcher_resume_available", app.events.get_nowait()["kind"],
        )

    def test_empty_profile_inspection_releases_the_gui_restart_guard(self) -> None:
        """Complete the ordinary startup check even with no Watcher checkpoint.

        Returns:
            None: The current GUI event clears the inspection guard without
                offering or claiming any operation.
        """
        app = object.__new__(MAIN.WatcherApp)
        initialize_continuation_inspection_fixture(app)
        initialize_event_pump_fixture(app)
        app._after_update_nonce = None
        app.events = queue.Queue()
        app.exiting = False
        app.flights = SimpleNamespace(lease=self.lease)
        app.updates = SimpleNamespace(previous_version=watcher_runtime.APP_VERSION)
        app._continue_update_resume = mock.Mock()

        with (mock.patch.object(WatcherContinuation, 'load', return_value=None),
              mock.patch.object(update_helper, 'find_legacy_update_ticket', return_value=None)):
            MAIN.WatcherApp._inspect_update_continuation(app)
            completion = wait_for_event_kind(app.events, 'watcher_resume_inspection_no_offer')
        self.assertTrue(app._update_resume_inspecting)
        app.events.put(completion)
        MAIN.WatcherApp._drain_event_batch(app)
        self.assertFalse(app._update_resume_inspecting)
        app._continue_update_resume.assert_not_called()

    def test_checkpoint_read_oserror_retries_real_primary_and_mirror_load(self) -> None:
        """A transient native read failure retries strict durable validation.

        Returns:
            None: One injected primary read OSError is retried through the real
                checkpoint loader and initialized FlightUI pending owner.
        """
        gallery_url = 'https://gallery.example.test'
        api_key = 'fixture-api-key'
        binding = connection_binding(
            http_transport.normalize_upload_url(gallery_url), api_key,
        )
        plan = replace(self.plan, binding=binding)
        plan.save()
        record = replace(
            self.record, binding=binding, source_version=watcher_runtime.APP_VERSION,
            target_version=watcher_runtime.APP_VERSION, phase='prepared',
        )
        record.save(self.lease)
        record.save(self.lease, ordinary_restart=True)

        flight_owner = object.__new__(FlightUI)
        flight_owner._progress_generation = 0
        flight_owner._force_finish_pending = False
        flight_owner.lease = self.lease
        flight_owner.directory = self.flight_root
        flight_owner.load_error = ''
        app = object.__new__(MAIN.WatcherApp)
        initialize_continuation_inspection_fixture(app)
        app._after_update_nonce = None
        app.events = queue.Queue()
        app.flights = flight_owner
        app.config = SimpleNamespace(gallery_url=gallery_url, api_key=api_key)
        app.mode_owner = SimpleNamespace(view=mock.Mock(return_value=SimpleNamespace(
            state='legacy', record=None,
        )))
        app._continue_update_resume = mock.Mock()
        app.exiting = False
        app.root = SimpleNamespace(after=mock.Mock(return_value='retry-id'))
        app.status_var = mock.Mock()
        initialize_event_pump_fixture(app)

        original_load = WatcherContinuation.load
        failed = {'once': False}

        def read_after_one_failure(
            cls: type[WatcherContinuation], lease: WorkspaceLease,
            *, ordinary_restart: bool = False,
        ) -> WatcherContinuation | None:
            """Inject one native primary-file read refusal only.

            Args:
                cls (type[WatcherContinuation]): Durable checkpoint owner.
                lease (WorkspaceLease): Actual temporary workspace lease.
                ordinary_restart (bool): Select the independent restart mirror.

            Returns:
                WatcherContinuation | None: Exact owner result after retry.

            Raises:
                OSError: The first primary read simulates transient sharing.
            """
            if not ordinary_restart and not failed['once']:
                failed['once'] = True
                raise OSError('fixture transient read refusal')
            return original_load(lease, ordinary_restart=ordinary_restart)

        with mock.patch.object(
                WatcherContinuation, 'load',
                classmethod(read_after_one_failure),
        ), mock.patch.object(
                watcher_workers.threading, 'Thread',
                side_effect=lambda **kwargs: SimpleNamespace(
                    start=lambda: kwargs['target'](),
                )):
            MAIN.WatcherApp._inspect_update_continuation(app)
            retry = app.events.get_nowait()
            self.assertEqual(
                'watcher_resume_inspection_retry', retry['kind'],
            )
            app.events.put(retry)
            MAIN.WatcherApp._drain_event_batch(app)
            self.assertFalse(app._update_resume_attempted)
            scheduled = app.root.after.call_args.args[1]
            scheduled()
            MAIN.WatcherApp._drain_event_batch(app)

        self.assertTrue(failed['once'])
        self.assertTrue(app._update_resume_attempted)
        self.assertEqual(record, app._resume_continuation)
        app._continue_update_resume.assert_called_once_with()
        self.assertEqual([str(self.pending_photo)], read_document(
            self.session_directory / 'watch-drain.json',
        )['pending'])

    def test_late_inspection_offer_after_stop_cannot_revive_checkpoint(self) -> None:
        """A queued result from an older startup attempt stays inadmissible.

        Returns:
            None: Stop advances the active generation and a stale availability
                event cannot start the Watcher or claim its checkpoint.
        """
        stale = replace(self.record, phase='prepared')
        stale.save(self.lease)
        app = object.__new__(MAIN.WatcherApp)
        initialize_event_pump_fixture(app)
        app._update_resume_generation = 2
        app._update_resume_cancelled = True
        app.exiting = False
        app.events = queue.Queue()
        app.events.put({
            'kind': 'watcher_resume_available',
            'payload': {
                'continuation': stale, 'automatic': True,
                'ordinary_restart': False, 'generation': 1,
            },
        })
        app._continue_update_resume = mock.Mock()

        MAIN.WatcherApp._drain_event_batch(app)

        app._continue_update_resume.assert_not_called()
        self.assertIsNone(getattr(app, '_resume_continuation', None))
        self.assertEqual('prepared', WatcherContinuation.load(self.lease).phase)

    def test_explicit_stop_cancels_both_restart_markers_before_late_offer(self) -> None:
        """Stop revokes the durable pair and invalidates already queued offers.

        Returns:
            None: Both profile-owned markers become cancelled while accepted
                photographs remain and a prior-generation offer is ignored.
        """
        record = replace(
            self.record, source_version=watcher_runtime.APP_VERSION,
            target_version=watcher_runtime.APP_VERSION, phase='prepared',
            binding=connection_binding(
                http_transport.normalize_upload_url('https://gallery.example.test'),
                'fixture-api-key',
            ),
        )
        record.save(self.lease)
        record.save(self.lease, ordinary_restart=True)
        app = object.__new__(MAIN.WatcherApp)
        app._update_resume_cancelled = False
        app._update_resume_generation = 0
        app._resume_continuation = None
        app._update_continuation = None
        app._resume_retry_available = False
        app._after_update_nonce = None
        app.flights = SimpleNamespace(lease=self.lease)
        app.mode_owner = SimpleNamespace(view=mock.Mock(return_value=SimpleNamespace(
            state='legacy', record=None,
        )))
        app.config = SimpleNamespace(
            gallery_url='https://gallery.example.test',
            api_key='fixture-api-key',
        )
        app._close_update_resume_context_key = mock.Mock()
        app.write_log = mock.Mock()
        MAIN.WatcherApp._cancel_ordinary_restart_for_action(app)

        self.assertEqual('cancelled', WatcherContinuation.load(self.lease).phase)
        self.assertEqual(
            'cancelled', WatcherContinuation.load(
                self.lease, ordinary_restart=True,
            ).phase,
        )
        self.assertTrue(self.pending_photo.is_file())
        app.exiting = False
        app.events = queue.Queue()
        app.events.put({
            'kind': 'watcher_resume_available',
            'payload': {
                'continuation': record, 'automatic': True,
                'ordinary_restart': True, 'generation': 0,
            },
        })
        app._continue_update_resume = mock.Mock()
        initialize_event_pump_fixture(app)

        MAIN.WatcherApp._drain_event_batch(app)

        app._continue_update_resume.assert_not_called()
        self.assertIsNone(getattr(app, '_resume_continuation', None))

    def test_event_pump_releases_prepared_worker_for_stale_generation(self) -> None:
        """Discard a late prepared worker without leaking its linked lease.

        Returns:
            None: Event generation filtering releases only that event's idle
                worker lease and dispatches no accepted photo.
        """
        worker, _events, dispatched = self.make_watcher()
        owned_lease = mock.Mock()
        worker._linked_lease = owned_lease
        app = object.__new__(MAIN.WatcherApp)
        app._update_resume_generation = 3
        app._update_resume_context_target = None
        app._close_update_resume_context_key = mock.Mock()
        app.exiting = False
        app.events = queue.Queue()
        app.events.put({
            'kind': 'watcher_resume_prepared',
            'payload': {
                'continuation': self.record, 'worker': worker,
                'recorder': mock.Mock(), 'target': None, 'generation': 2,
            },
        })
        initialize_event_pump_fixture(app)
        app._update_resume_generation = 3

        MAIN.WatcherApp._drain_event_batch(app)

        owned_lease.release.assert_called_once_with()
        self.assertFalse(worker.is_alive())
        self.assertEqual([], dispatched)
        app._close_update_resume_context_key.assert_not_called()

    def test_stale_prepared_worker_event_releases_without_starting_uploads(self) -> None:
        """A delayed result for an earlier claim cannot start its prepared worker.

        Returns:
            None: Stale async preparation is discarded and its owned linked
                lease is released without adopting a plan or dispatching a photo.
        """
        stale = replace(self.record, update_session="e" * 32)
        target_lease = mock.Mock()
        worker = SimpleNamespace(
            _linked_lease=target_lease,
            start=mock.Mock(),
            stop=mock.Mock(),
        )
        recorder = mock.Mock()
        app = object.__new__(MAIN.WatcherApp)
        app._resume_continuation = self.record
        app.exiting = False
        app.flights = mock.Mock()
        MAIN.WatcherApp._start_prepared_update_resume(
            app, stale, worker, recorder, None,
        )
        target_lease.release.assert_called_once_with()
        worker.start.assert_not_called()
        app.flights.resume_session.assert_not_called()

    def test_parser_accepts_only_an_exclusive_canonical_update_nonce(self) -> None:
        """Startup restart metadata has one fixed nonce shape and mode.

        Returns:
            None: A canonical nonce is parsed; malformed and mixed modes exit.
        """
        nonce = "f" * 32
        self.assertEqual(nonce, launcher.parse_args(["--after-update", nonce]).after_update)
        with self.assertRaises(SystemExit):
            launcher.parse_args(["--after-update", "not-a-nonce"])
        with self.assertRaises(SystemExit):
            launcher.parse_args(["--once", "--after-update", nonce])

    def test_legacy_bridge_waits_for_explicit_resume_but_nonce_is_automatic(self) -> None:
        """Only old-helper intent needs confirmation after restart.

        Returns:
            None: A legacy candidate exposes retry without starting it; a
                current nonce-bound update begins its verified resume path.
        """
        def make_event_host(
            automatic: bool, ordinary_restart: bool = False,
        ) -> MAIN.WatcherApp:
            """Create the small event-drain surface used by this policy check.

            Args:
                automatic (bool): Whether explicit nonce or ordinary consent
                    admits automatic continuation.
                ordinary_restart (bool): Whether clean Quit consent admitted this
                    same-version continuation.

            Returns:
                MAIN.WatcherApp: Constructor-bypassed host with only the
                    continuation event and drain tail dependencies.
            """
            app = object.__new__(MAIN.WatcherApp)
            app.exiting = False
            app.events = queue.Queue()
            app.events.put({
                "kind": "watcher_resume_available",
                "payload": {
                    "continuation": self.record, "automatic": automatic,
                    "ordinary_restart": ordinary_restart,
                },
            })
            app._resume_continuation = None
            app._ordinary_restart_resuming = False
            app._resume_retry_available = False
            app._continue_update_resume = mock.Mock()
            app.status_var = mock.Mock()
            app.refresh_watcher_action = mock.Mock()
            app.utc_sync = SimpleNamespace(status=lambda: "idle", reconcile=mock.Mock())
            app.utc_sync_status_var = mock.Mock()
            app.refresh_activity_monitor_state = mock.Mock()
            app.refresh_revoke_button_state = mock.Mock()
            app.root = SimpleNamespace(after=mock.Mock())
            initialize_event_pump_fixture(app)
            return app

        legacy_host = make_event_host(False)
        MAIN.WatcherApp.drain_events(legacy_host)
        legacy_host._continue_update_resume.assert_not_called()
        self.assertTrue(legacy_host._resume_retry_available)
        self.assertIn(
            "older version", legacy_host.status_var.set.call_args.args[0],
        )
        legacy_host.flights = SimpleNamespace(lease=self.lease)
        self.assertTrue(MAIN.WatcherApp._retry_update_continuation(legacy_host))
        legacy_host._continue_update_resume.assert_called_once_with()

        automatic_host = make_event_host(True)
        MAIN.WatcherApp.drain_events(automatic_host)
        automatic_host._continue_update_resume.assert_called_once_with()

        ordinary_host = make_event_host(True, ordinary_restart=True)
        MAIN.WatcherApp.drain_events(ordinary_host)
        ordinary_host._continue_update_resume.assert_called_once_with()
        self.assertTrue(ordinary_host._ordinary_restart_resuming)

    def test_linked_resume_refuses_a_changed_approved_scope_before_verification(self) -> None:
        """A live account with a different consent scope cannot resume the target.

        Returns:
            None: Scope drift stops before browser/key prompts or target requests.
        """
        issuer = "https://gallery.example.test/Galerie"
        account_id = 19
        gallery_id = 73
        binding = linked_target_binding(issuer, account_id, gallery_id)
        linked_record = replace(
            self.record, binding=binding, mode="linked",
            approved_scope=UPLOAD_SCOPE,
        )
        self.assertEqual(
            linked_record,
            WatcherContinuation.from_payload(
                linked_record.payload(), self.flight_root,
            ),
        )
        live_session = mock.Mock()
        live_session.approved_scope.return_value = UPLOAD_OFFLINE_SCOPE
        mode_record = SimpleNamespace(
            mode="linked", issuer=issuer, account_id=account_id,
            gallery_id=gallery_id, scope=UPLOAD_SCOPE,
        )
        app = object.__new__(MAIN.WatcherApp)
        app._resume_continuation = linked_record
        app._update_resume_preparing = False
        app._update_checkpoint_workers = ()
        app._update_resume_deadline = (
            time.monotonic() + TEST_RESUME_DEADLINE_SECONDS
        )
        app.exiting = False
        app.mode_owner = SimpleNamespace(
            view=mock.Mock(return_value=SimpleNamespace(
                state="linked_active", record=mode_record,
            )),
        )
        app.linking_manager = mock.Mock()
        app.linking_manager.resume_upload_session.return_value = live_session
        app.root = SimpleNamespace(after=mock.Mock())
        app._update_resume_failed = mock.Mock()
        app.events = queue.Queue()

        with mock.patch.object(watcher_workers.threading, "Thread") as thread_factory:
            MAIN.WatcherApp._continue_update_resume(app)

        app.linking_manager.resume_upload_session.assert_called_once_with(
            issuer, account_id,
        )
        live_session.approved_scope.assert_called_once_with()
        app._update_resume_failed.assert_called_once_with("saved_target_changed")
        thread_factory.assert_not_called()
        app.linking_manager.start_photos_watcher.assert_not_called()

    def test_linked_resume_verifies_and_queues_the_exact_saved_target(self) -> None:
        """Reverify the saved issuer, account, scope and gallery off the UI path.

        Returns:
            None: The exact freshly verified target is queued for host adoption.
        """
        issuer = "https://gallery.example.test/Galerie"
        account_id = 19
        gallery_id = 73
        binding = linked_target_binding(issuer, account_id, gallery_id)
        record = replace(
            self.record, binding=binding, mode="linked",
            approved_scope=UPLOAD_SCOPE,
        )
        session = mock.Mock()
        session.approved_scope.return_value = UPLOAD_SCOPE
        session.can_upload.return_value = True
        session.matches_issuer.return_value = True
        target = LinkedUploadTarget(
            session, issuer, account_id, gallery_id,
            "Fixture gallery",
        )
        mode_record = SimpleNamespace(
            mode="linked", issuer=issuer, account_id=account_id,
            gallery_id=gallery_id, scope=UPLOAD_SCOPE,
        )
        app = object.__new__(MAIN.WatcherApp)
        app._resume_continuation = record
        app._update_resume_preparing = False
        app._update_checkpoint_workers = ()
        app._update_resume_deadline = (
            time.monotonic() + TEST_RESUME_DEADLINE_SECONDS
        )
        app.exiting = False
        app.mode_owner = SimpleNamespace(
            view=mock.Mock(return_value=SimpleNamespace(
                state="linked_active", record=mode_record,
            )),
        )
        app.linking_manager = mock.Mock()
        app.linking_manager.resume_upload_session.return_value = session
        app.events = queue.Queue()
        app.root = SimpleNamespace(after=mock.Mock())
        app.status_var = mock.Mock()
        initialize_event_pump_fixture(app)

        def inline_thread(
            *, target: Callable[[], None], name: str, daemon: bool,
        ) -> SimpleNamespace:
            """Run only the verifier callback synchronously for this test.

            Args:
                target (Callable[[], None]): Verification worker callback.
                name (str): Fixed background worker name from the host.
                daemon (bool): Host daemon-thread setting.

            Returns:
                SimpleNamespace: Thread-shaped object whose start runs callback.
            """
            return SimpleNamespace(start=target)

        with mock.patch.object(watcher_workers.threading, "Thread", side_effect=inline_thread), \
                mock.patch.object(
                    watcher_updates, "verify_linked_upload_target", return_value=target,
                ) as verify_target:
            MAIN.WatcherApp._continue_update_resume(app)

        app.linking_manager.resume_upload_session.assert_called_once_with(
            issuer, account_id,
        )
        verify_target.assert_called_once_with(
            session, issuer, account_id, UPLOAD_SCOPE, gallery_id,
        )
        event = wait_for_event_kind(app.events, "watcher_resume_target")
        self.assertIs(target, event["payload"]["target"])
        self.assertTrue(app._update_resume_preparing)

    def test_linked_resume_verifier_diagnostic_excludes_exception_message(self) -> None:
        """Keep verifier failure useful without recording remote or secret text.

        Returns:
            None: Fixed operation and exception class are queued without message.
        """
        issuer = "https://gallery.example.test/Galerie"
        account_id = 19
        gallery_id = 73
        binding = linked_target_binding(issuer, account_id, gallery_id)
        record = replace(
            self.record, binding=binding, mode="linked",
            approved_scope=UPLOAD_SCOPE,
        )
        session = mock.Mock()
        session.approved_scope.return_value = UPLOAD_SCOPE
        mode_record = SimpleNamespace(
            mode="linked", issuer=issuer, account_id=account_id,
            gallery_id=gallery_id, scope=UPLOAD_SCOPE,
        )
        app = object.__new__(MAIN.WatcherApp)
        app._resume_continuation = record
        app._update_resume_preparing = False
        app._update_checkpoint_workers = ()
        app._update_resume_deadline = (
            time.monotonic() + TEST_RESUME_DEADLINE_SECONDS
        )
        app.exiting = False
        app.mode_owner = SimpleNamespace(
            view=mock.Mock(return_value=SimpleNamespace(
                state="linked_active", record=mode_record,
            )),
        )
        app.linking_manager = mock.Mock()
        app.linking_manager.resume_upload_session.return_value = session
        app.events = queue.Queue()
        app.root = SimpleNamespace(after=mock.Mock())
        app.status_var = mock.Mock()
        initialize_event_pump_fixture(app)

        def inline_thread(
            *, target: Callable[[], None], name: str, daemon: bool,
        ) -> SimpleNamespace:
            """Run the isolated verifier callback synchronously.

            Args:
                target (Callable[[], None]): Verification worker callback.
                name (str): Fixed background worker name from the host.
                daemon (bool): Host daemon-thread setting.

            Returns:
                SimpleNamespace: Thread-shaped object whose start runs callback.
            """
            return SimpleNamespace(start=target)

        with mock.patch.object(watcher_workers.threading, "Thread", side_effect=inline_thread), \
                mock.patch.object(
                    watcher_updates, "verify_linked_upload_target",
                    side_effect=RuntimeError("secret token and gallery URL"),
                ) as verify_target:
            MAIN.WatcherApp._continue_update_resume(app)

        verify_target.assert_called_once_with(
            session, issuer, account_id, UPLOAD_SCOPE, gallery_id,
        )
        safe_event = app.events.get_nowait()
        failure_event = app.events.get_nowait()
        self.assertEqual("warning", safe_event[0])
        self.assertIn("operation=verify_linked_upload_target", safe_event[1])
        self.assertIn("error_type=RuntimeError", safe_event[1])
        self.assertNotIn("secret token", safe_event[1])
        self.assertNotIn(issuer, safe_event[1])
        self.assertEqual("watcher_resume_failed", failure_event["kind"])
        self.assertEqual(
            "saved_gallery_access_unverified",
            failure_event["payload"]["reason"],
        )

    def test_linked_resume_retries_transient_gallery_read_without_losing_intent(self) -> None:
        """A temporary server failure keeps the exact restart intent retryable.

        Returns:
            None: HTTP 503 queues a bounded retry event and retains the same
                checkpoint without starting a watcher or discarding its queue.
        """
        issuer = "https://gallery.example.test/Galerie"
        account_id = 19
        gallery_id = 73
        binding = linked_target_binding(issuer, account_id, gallery_id)
        record = replace(
            self.record, binding=binding, mode="linked",
            approved_scope=UPLOAD_SCOPE,
        )
        session = mock.Mock()
        session.approved_scope.return_value = UPLOAD_SCOPE
        mode_record = SimpleNamespace(
            mode="linked", issuer=issuer, account_id=account_id,
            gallery_id=gallery_id, scope=UPLOAD_SCOPE,
        )
        app = object.__new__(MAIN.WatcherApp)
        app._resume_continuation = record
        app._update_resume_preparing = False
        app._update_checkpoint_workers = ()
        app._update_resume_deadline = (
            time.monotonic() + TEST_RESUME_DEADLINE_SECONDS
        )
        app.exiting = False
        app.mode_owner = SimpleNamespace(
            view=mock.Mock(return_value=SimpleNamespace(
                state="linked_active", record=mode_record,
            )),
        )
        app.linking_manager = mock.Mock()
        app.linking_manager.resume_upload_session.return_value = session
        app.events = queue.Queue()
        app.root = SimpleNamespace(after=mock.Mock())
        app.status_var = mock.Mock()
        initialize_event_pump_fixture(app)

        def inline_thread(
            *, target: Callable[[], None], name: str, daemon: bool,
        ) -> SimpleNamespace:
            """Run one isolated target verifier callback synchronously.

            Args:
                target (Callable[[], None]): Production verifier callback.
                name (str): Fixed worker name used by the host.
                daemon (bool): Host daemon-thread setting.

            Returns:
                SimpleNamespace: Thread-shaped object whose start runs callback.
            """
            return SimpleNamespace(start=target)

        temporary_error = LinkingResponseError(
            'linking', 'app_linking_galleries', 503, 'other', 'http_status',
        )
        with mock.patch.object(
                watcher_workers.threading, "Thread", side_effect=inline_thread), \
                mock.patch.object(
                    watcher_updates, "verify_linked_upload_target",
                    side_effect=temporary_error,
                ):
            MAIN.WatcherApp._continue_update_resume(app)

        self.assertTrue(app._update_resume_preparing)
        self.assertIs(record, app._resume_continuation)
        event = app.events.get_nowait()
        self.assertEqual("watcher_resume_retry", event["kind"])
        self.assertEqual(
            "temporary_target_verification_failure",
            event["payload"]["reason"],
        )
        self.assertEqual("target_verification", event["payload"]["stage"])
        app.events.put(event)
        MAIN.WatcherApp._drain_event_batch(app)
        self.assertFalse(app._update_resume_preparing)
        self.assertEqual(
            UPDATE_CONTINUATION_TARGET_RETRY_MS,
            app.root.after.call_args.args[0],
        )
        self.assertTrue(self.pending_photo.is_file())
        app.linking_manager.start_photos_watcher.assert_not_called()

    def test_linked_resume_does_not_retry_revoked_gallery_authority(self) -> None:
        """Authentication refusal remains terminal and cannot become a retry.

        Returns:
            None: HTTP 403 reports revoked access while retaining the queue and
                never starting another worker.
        """
        issuer = "https://gallery.example.test/Galerie"
        account_id = 19
        gallery_id = 73
        binding = linked_target_binding(issuer, account_id, gallery_id)
        record = replace(
            self.record, binding=binding, mode="linked",
            approved_scope=UPLOAD_SCOPE,
        )
        session = mock.Mock()
        session.approved_scope.return_value = UPLOAD_SCOPE
        mode_record = SimpleNamespace(
            mode="linked", issuer=issuer, account_id=account_id,
            gallery_id=gallery_id, scope=UPLOAD_SCOPE,
        )
        app = object.__new__(MAIN.WatcherApp)
        app._resume_continuation = record
        app._update_resume_preparing = False
        app._update_checkpoint_workers = ()
        app._update_resume_deadline = (
            time.monotonic() + TEST_RESUME_DEADLINE_SECONDS
        )
        app.exiting = False
        app.mode_owner = SimpleNamespace(
            view=mock.Mock(return_value=SimpleNamespace(
                state="linked_active", record=mode_record,
            )),
        )
        app.linking_manager = mock.Mock()
        app.linking_manager.resume_upload_session.return_value = session
        app.events = queue.Queue()

        def inline_thread(
            *, target: Callable[[], None], name: str, daemon: bool,
        ) -> SimpleNamespace:
            """Run one isolated target verifier callback synchronously.

            Args:
                target (Callable[[], None]): Production verifier callback.
                name (str): Fixed worker name used by the host.
                daemon (bool): Host daemon-thread setting.

            Returns:
                SimpleNamespace: Thread-shaped object whose start runs callback.
            """
            return SimpleNamespace(start=target)

        revoked = LinkingResponseError(
            'linking', 'app_linking_galleries', 403, 'json', 'http_status',
        )
        with mock.patch.object(
                watcher_workers.threading, "Thread", side_effect=inline_thread), \
                mock.patch.object(
                    watcher_updates, "verify_linked_upload_target", side_effect=revoked,
                ):
            MAIN.WatcherApp._continue_update_resume(app)

        failure = app.events.get_nowait()
        self.assertEqual("watcher_resume_failed", failure["kind"])
        self.assertEqual(
            "saved_gallery_access_revoked", failure["payload"]["reason"],
        )
        self.assertEqual(
            "target_authorization", failure["payload"]["stage"],
        )
        self.assertTrue(self.pending_photo.is_file())
        app.linking_manager.start_photos_watcher.assert_not_called()

    def test_close_retained_capture_retries_partial_local_publication(self) -> None:
        """Close a retained capture under the native leases without a live link.

        Returns:
            None: Refuses a busy pipeline, keeps the original photo and persists
                local closure on retry after an interrupted parent-plan write.
        """
        config_root = self.flight_root.parent
        app = object.__new__(MAIN.WatcherApp)
        app.exiting = False
        app.updates = mock.Mock(blocked=mock.Mock(return_value=False))
        app._queue_recovery_pending = False
        app.background_work_active = mock.Mock(return_value=False)
        app.worker = None
        app._finish_resume_generation = 0
        app._cancel_ordinary_restart_for_action = mock.Mock()
        app.events = queue.Queue()
        app.flights = SimpleNamespace(
            is_alive=mock.Mock(return_value=False), lease=self.lease,
            directory=self.flight_root, resume_workers=[],
            binding=mock.Mock(return_value=self.binding),
        )
        app.linking_manager = mock.Mock(
            linked_upload_mode_selected=mock.Mock(return_value=True),
        )
        callback = mock.Mock()
        journal_path = self.session_directory / 'watch-drain.json'
        journal_path.unlink()
        journal = watch_queue.WatchQueueStore(
            journal_path, self.binding, self.watch_folder, False, scope=UPLOAD_SCOPE,
        )
        journal.initialize([])
        # Admit this fixture generation after the original startup boundary.
        self.pending_photo.unlink()
        self.pending_photo.write_bytes(b'accepted before the update')
        admitted = journal.reconcile([
            watch_queue.observe_watch_source(self.pending_photo, time.time()),
        ])
        self.assertEqual(1, admitted)
        original = journal_path.read_bytes()
        pipeline = linked_upload.UploadPipelineLease(config_root)

        with mock.patch.object(watcher_state, 'CONFIG_DIR', config_root):
            pipeline.acquire()
            try:
                app.close_retained_watch(self.plan, callback)
                refused = wait_for_event_kind(app.events, 'retained_watch_closed')
            finally:
                pipeline.release()
            self.assertTrue(refused['payload']['error_type'])
            self.assertIn('reason=pipeline_lease_failed', refused['payload']['diagnostic'])
            self.assertEqual(original, journal_path.read_bytes())
            with mock.patch.object(SessionPlan, 'persist_abandoned', side_effect=OSError):
                app.close_retained_watch(self.plan, callback)
                partial = wait_for_event_kind(app.events, 'retained_watch_closed')
            self.assertEqual('OSError', partial['payload']['error_type'])
            self.assertIn('reason=plan_terminal_write_failed', partial['payload']['diagnostic'])
            self.assertFalse(SessionPlan.load(self.session_directory).completed)
            with self.assertRaisesRegex(ValueError, 'Finish closing'):
                app.resume_flight_photos(self.session_directory, continue_retained=True)
            app.close_retained_watch(self.plan, callback)
            result = wait_for_event_kind(app.events, 'retained_watch_closed')

        self.assertIs(result['payload']['on_result'], callback)
        self.assertEqual('', result['payload']['error_type'])
        saved = SessionPlan.load(self.session_directory)
        self.assertTrue(saved.completed)
        self.assertTrue(saved.abandoned)
        state = journal.read_journal(journal_path)
        self.assertTrue(state['force_finished'])
        self.assertFalse(state['completed'])
        self.assertEqual([str(self.pending_photo)], state['pending'])
        self.assertEqual(b'accepted before the update', self.pending_photo.read_bytes())

    def test_capture_target_admission_runs_off_tk_and_rejects_a_moved_mode(self) -> None:
        """Restore only the captured mode with admission outside the UI thread.

        Returns:
            None: Standard admission runs on the verifier thread, callbacks wait
                for the UI event owner, and a concurrent mode change refuses it.
        """
        # Prior GUI fixtures can leave Tcl Variable cycles. Release them on
        # their owning thread before the admission worker allocates objects.
        gc.collect()
        issuer = 'https://gallery.example.test/Galerie'
        account_id, gallery_id = 19, 73
        binding = linked_target_binding(issuer, account_id, gallery_id)
        session = mock.Mock()
        session.approved_scope.return_value = UPLOAD_SCOPE
        target = LinkedUploadTarget(session, issuer, account_id, gallery_id, 'Capture')
        original = SimpleNamespace(mode='linked', issuer=issuer,
                                   account_id=account_id, gallery_id=gallery_id, scope=UPLOAD_SCOPE)
        for changed in (False, True):
            with self.subTest(mode_changed=changed):
                app = object.__new__(MAIN.WatcherApp)
                app.events = queue.Queue()
                captured = SimpleNamespace(
                    state='linked_active', record=original,
                )
                app.mode_owner = SimpleNamespace(view=mock.Mock(return_value=captured),
                                                 select_linked=mock.Mock(return_value=captured))
                app.linking_manager = mock.Mock()
                app.linking_manager.selected_upload_target.return_value = None
                app.linking_manager.resume_upload_session.return_value = session
                threads: list[int] = []
                app.linked_workspace_ready = mock.Mock(return_value=True)
                app.linked_target_change_refusal = mock.Mock(
                    side_effect=lambda _binding: threads.append(threading.get_ident()) or None,
                )
                entered, release = threading.Event(), threading.Event()

                def verified(
                    session: LinkingSession, issuer: str, account_id: int,
                    scope: str, gallery_id: int,
                ) -> LinkedUploadTarget:
                    """Hold a synthetic authorized reply across a mode change.

                    Args:
                        session (LinkingSession): Captured already approved session.
                        issuer (str): Exact original installation address.
                        account_id (int): Original approved account identity.
                        scope (str): Captured approved upload scope.
                        gallery_id (int): Exact pending destination identity.
                    Returns:
                        LinkedUploadTarget: The exact original verified target.
                    """
                    entered.set()
                    if not release.wait(TEST_EVENT_WAIT_SECONDS):
                        raise RuntimeError('Capture verifier was not released.')
                    return target

                callback = mock.Mock()
                with mock.patch.object(watcher_photos, 'verify_linked_upload_target', side_effect=verified):
                    app.restore_capture_upload_target(binding, callback)
                    self.assertTrue(entered.wait(TEST_EVENT_WAIT_SECONDS))
                    callback.assert_not_called()
                    if changed:
                        app.mode_owner.view.return_value = SimpleNamespace(
                            state='legacy', record=SimpleNamespace(mode='legacy'),
                        )
                    release.set()
                    event = wait_for_event_kind(app.events, 'capture_target_restored')
                callback.assert_not_called()
                self.assertIs(event['payload']['on_result'], callback)
                if changed:
                    app.linked_target_change_refusal.assert_not_called()
                    app.mode_owner.select_linked.assert_not_called()
                    self.assertIsNone(event['payload']['target'])
                else:
                    app.linked_target_change_refusal.assert_called_once_with(binding)
                    app.mode_owner.select_linked.assert_called_once_with(target, expected=captured)
                    self.assertIs(event['payload']['target'], target)
                    self.assertEqual(1, len(threads))
                    self.assertNotEqual(threading.get_ident(), threads[0])

    def test_linked_manager_uses_only_the_same_restored_account_and_target(self) -> None:
        """Keep resume inside current approved account and saved target guards.

        Returns:
            None: Existing exact-account approval is reused; another issuer,
                account, binding or scope cannot publish an upload target.
        """
        issuer = "https://gallery.example.test/Galerie"
        account_id = 19
        gallery_id = 73
        binding = linked_target_binding(issuer, account_id, gallery_id)
        session = mock.Mock()
        session.available.return_value = True
        session.can_list_galleries.return_value = True
        session.can_upload.return_value = True
        session.approved_scope.return_value = UPLOAD_SCOPE
        site = SimpleNamespace(
            issuer=issuer, user_id=account_id, session=session,
        )
        manager = object.__new__(LinkingManager)
        manager._shutting_down = False
        manager._session = session
        manager._session_issuer = issuer
        manager._session_user_id = account_id
        manager._current_issuer = issuer
        manager._live_links = mock.Mock(return_value=[site])
        manager._show_link = mock.Mock()
        manager._saved_upload_identity = mock.Mock(return_value=(issuer, binding))
        manager._commit_linked_target = mock.Mock(return_value=True)
        manager._target_refusal = mock.Mock(return_value=None)
        manager._notify_target_changed = mock.Mock()
        target = SimpleNamespace(
            session=session, issuer=issuer, user_id=account_id,
            gallery_id=gallery_id, binding=lambda: binding,
        )

        self.assertIs(session, manager.resume_upload_session(issuer, account_id))
        self.assertIsNone(manager.resume_upload_session(issuer, account_id + 1))
        self.assertIsNone(manager.resume_upload_session(issuer + "/other", account_id))
        manager._show_link.assert_not_called()
        self.assertTrue(manager.activate_verified_resume_target(
            target, binding, UPLOAD_SCOPE,
        ))
        manager._commit_linked_target.assert_called_once_with(target)
        manager._commit_linked_target.reset_mock()
        manager._target_refusal.reset_mock()
        committed = mock.Mock(return_value=True)
        self.assertTrue(manager.activate_verified_resume_target(
            target, binding, UPLOAD_SCOPE, verify_committed=committed,
        ))
        manager._commit_linked_target.assert_not_called()
        manager._target_refusal.assert_not_called()
        committed.return_value = False
        self.assertFalse(manager.activate_verified_resume_target(
            target, binding, UPLOAD_SCOPE, verify_committed=committed,
        ))
        manager._saved_upload_identity.return_value = (issuer, "b" * 64)
        self.assertFalse(manager.activate_verified_resume_target(
            target, binding, UPLOAD_SCOPE,
        ))
        manager._saved_upload_identity.return_value = (issuer, binding)
        self.assertFalse(manager.activate_verified_resume_target(
            target, binding, UPLOAD_OFFLINE_SCOPE,
        ))
        manager._commit_linked_target.assert_not_called()

    def test_diagnostics_keep_safe_browser_runtime_and_update_context(self) -> None:
        """Copy safe updater, rendering and host context without API secrets.

        Returns:
            None: Browser, retained updater and Watcher failures, numeric
                rendering facts and runtime summaries exclude private data.
                A failed render-counter getter preserves the media failure.
        """
        app = object.__new__(MAIN.WatcherApp)
        app.root = mock.Mock()
        app.root.tk.call.return_value = "8.6.15"
        app.config = watcher_state.WatcherConfig()
        app.root.clipboard_clear = mock.Mock()
        app.root.clipboard_append = mock.Mock()
        app.current_job = None
        app.media_capabilities = {}
        app.activity_events = []
        app.worker = None
        app.flights = SimpleNamespace(recorder=None, operation=None)
        app.linking_manager = SimpleNamespace(
            diagnostics_snapshot=lambda: "stage=discovery; reason=server_unavailable",
        )
        updater = UpdateController.__new__(UpdateController)
        updater._diagnostic_latest = None
        updater._diagnostic_last_failure = None
        updater._diagnostic_recent = deque(
            maxlen=UPDATE_DIAGNOSTIC_RECENT_LIMIT,
        )
        updater._retain_diagnostic(UpdateDiagnostic(
            phase='download', stage='http_open', endpoint='installer_asset',
            host='github.com', outcome='failed', elapsed_ms=1200,
            http_status=504, category='http', error_type='HTTPError',
            source='self_update._open',
        ))
        updater._retain_diagnostic(UpdateDiagnostic(
            phase='discovery', stage='metadata_read', endpoint='release_manifest',
            host='github.com', outcome='succeeded', elapsed_ms=42,
            source='self_update._json',
        ))
        app.updates = updater
        photos = PhotosWorkspace.__new__(PhotosWorkspace)
        photos._photo_diagnostic_lock = threading.Lock()
        photos._photo_diagnostic_latest = None
        photos._photo_diagnostic_recent = deque(
            maxlen=PHOTOS_DIAGNOSTIC_RECENT_LIMIT,
        )
        photos._photo_observation_recent = deque(
            maxlen=PHOTOS_OBSERVATION_RECENT_LIMIT,
        )
        photos._diagnostic_callback = None
        photos._generation = 1
        photos._record_photo_diagnostic(
            1,
            'phase=media-fetch kind=thumbnail http=504 reason=http_status',
        )
        photos._record_photo_observation(
            1,
            'shortcut key=f state=0x8 widget=canvas visible=1 '
            'fullscreen=0->1 reason=toggled',
        )
        render_summary = (
            'Photos grid: viewport_events=20 viewport_updates=2 '
            'tk_images_created=8 tk_images_released=0 warm_cache_hits=8 '
            'batches=2 source_disk=4 source_network=4 source_revalidated=0 '
            'disk_ms=2.00 disk_write_ms=1.00 gate_wait_ms=0.50 '
            'renewal_ms=0.25 network_ms=15.00 network_reads=4 '
            'decode_ms=3.00 queue_wait_ms=1.00 tk_ms=2.00 '
            'peak_update_ms=3.25 visible=8 admitted=12 retained=8'
        )
        photos._viewer = SimpleNamespace(
            _gallery_viewer_controller=SimpleNamespace(
                render_diagnostics=lambda: render_summary,
            ),
        )
        app.photos_workspace = photos
        initialize_event_pump_fixture(app)
        app._update_resume_status = "stage=resume; reason=continuation_unverified"
        app.gallery_url_var = SimpleNamespace(get=lambda: "https://gallery.example.test")
        api_secret = "fixture-secret-key"
        app.api_key_var = SimpleNamespace(get=lambda: api_secret)
        app.connection_status_var = SimpleNamespace(get=lambda: "Connected")
        app.connection_detail_var = SimpleNamespace(get=lambda: "Ready")
        app.watcher_activity_var = SimpleNamespace(get=lambda: "Watch: stopped")
        app.utc_sync = SimpleNamespace(
            status=lambda: "UTC sync: unavailable", reconcile=mock.Mock(),
        )
        app.import_activity_var = SimpleNamespace(get=lambda: "Import: idle")
        app.ai_activity_var = SimpleNamespace(get=lambda: "AI: stopped")
        app.write_log = mock.Mock()
        error_marker = 'private-response-fixture'
        response = LinkingResponseError(
            'linking', 'app_linking_identity', 403, 'json', 'http_status',
        )
        response.args = (f'token={error_marker}',)
        with self.assertLogs(level='INFO') as records:
            MAIN.WatcherApp.write_log(app, diagnostics.format_watch_recovery_diagnostic(
                'target', 'gallery_verification_failed', error=response,
            ), 'warning')
            MAIN.WatcherApp.write_log(app, diagnostics.format_watch_recovery_diagnostic(
                'inspect', 'retained_queue_read', sessions=1, pending=2,
            ), 'info')
        self.assertNotIn(error_marker, '\n'.join(records.output))
        with tempfile.TemporaryDirectory() as directory, mock.patch.object(
            watcher_state, "LOG_PATH", Path(directory) / "absent.log",
        ):
            MAIN.WatcherApp.copy_diagnostics(app)
        copied = app.root.clipboard_append.call_args.args[0]
        for expected in (
            "Browser linking: stage=discovery; reason=server_unavailable",
            "Updater diagnostics:\nLatest: [updater] phase=discovery",
            "Last failure: [updater] phase=download",
            "http_status=504",
            "Photos diagnostics:\nLatest failure: phase=media-fetch",
            "http=504 reason=http_status",
            "Recent observations:",
            "shortcut key=f state=0x8",
            render_summary,
            "Update continuation: stage=resume; reason=continuation_unverified",
            'Watcher recovery: latest=[watcher-recovery] stage=inspect; '
            'reason=retained_queue_read; sessions=1; pending=2 | '
            'last_failure=[watcher-recovery] stage=target; '
            'reason=gallery_verification_failed; error_type=LinkingResponseError; '
            'route=app_linking_identity; http=403; link_reason=http_status',
            'Finish operation: {"generation": null, "trigger": "none", '
            '"phase": "idle", "error": "", "sessions": [], '
            '"worker_running": false, "automatic_retry_guard": 0, '
            '"force_finish_failure_type": ""}',
            'Upload queue: {}',
            "Runtime: source",
            "Tk: 8.6.15",
            "Pillow:",
        ):
            self.assertIn(expected, copied)
        self.assertNotIn(api_secret, copied)
        self.assertNotIn(error_marker, copied)
        photos._viewer._gallery_viewer_controller.render_diagnostics = mock.Mock(
            side_effect=ValueError('token=private-render-fixture'),
        )
        with self.assertLogs('uploader.photos_workspace', level='WARNING') as logs:
            snapshot = photos.diagnostics_snapshot()
        self.assertIn('Latest failure: phase=media-fetch', snapshot)
        self.assertIn('error_type=ValueError', '\n'.join(logs.output))
        self.assertNotIn('private-render-fixture', '\n'.join(logs.output))

    def test_live_queue_diagnostics_keep_retry_and_prior_failure(self) -> None:
        """Expose live retry timing separately from the retained failure.

        Returns:
            None: Current head reason and retry time coexist with the last
                durable failure after the producer error has cleared.
        """
        worker, _events, _dispatched = self.make_watcher()
        journal = worker._queue
        if journal is None:
            raise AssertionError('Watcher fixture did not restore its queue.')
        head = journal.head()
        if head is None:
            raise AssertionError('Watcher fixture has no pending queue head.')
        retry_at = time.time() + TEST_QUEUE_RETRY_DELAY_SECONDS
        head = journal.update(
            head, reason='current head reason', next_retry_at=retry_at,
        )
        journal.record_error('historical discovery failure')
        journal.record_error('')

        app = MAIN.WatcherApp.__new__(MAIN.WatcherApp)
        app.worker = worker
        snapshot = MAIN.WatcherApp._watch_diagnostic_snapshot(
            app,
        )

        self.assertEqual('current head reason', snapshot['reason'])
        self.assertIn('historical discovery failure', snapshot['last_failure'])
        self.assertEqual(retry_at, snapshot['retry_at'])

    def test_watch_diagnostic_uses_cached_health_while_journal_lock_is_held(self) -> None:
        """Keep support diagnostics responsive during a blocked journal write.

        Returns:
            None: Cached worker facts retain diagnostic identity and add machine
                health while the journal owner keeps its lock.
        """
        worker, _events, _dispatched = self.make_watcher()
        journal = worker._queue
        if journal is None:
            raise AssertionError('Watcher fixture did not restore its queue.')
        acquired = threading.Event()
        release = threading.Event()

        def hold_journal() -> None:
            """Hold the real journal lock until the assertion completes.

            Returns:
                None: Models a slow journal flush owned by another thread.
            """
            journal.lock.acquire()
            acquired.set()
            release.wait(TEST_QUEUE_RETRY_DELAY_SECONDS)
            journal.lock.release()

        holder = threading.Thread(target=hold_journal, daemon=True)
        holder.start()
        self.assertTrue(acquired.wait(TEST_QUEUE_RETRY_DELAY_SECONDS))
        try:
            app = MAIN.WatcherApp.__new__(MAIN.WatcherApp)
            app.worker = worker
            app._watch_queue_snapshot = {
                'head_id': 'cached-head', 'head_sequence': 7,
                'head_file': 'cached.png', 'queued_count': 1,
                'state': 'uploading', 'dispatch_active': True,
                'target_binding': self.binding,
            }
            snapshot = MAIN.WatcherApp._watch_diagnostic_snapshot(app)
            self.assertEqual('cached-head', snapshot['head_id'])
            self.assertEqual(7, snapshot['head_sequence'])
            self.assertFalse(snapshot['worker_running'])
            self.assertIn('health_status', snapshot)
            self.assertIn('health_reason_id', snapshot)
            self.assertIn('health_transport_state', snapshot)
            self.assertIn('health_transport_phase', snapshot)
            self.assertIn('health_transport_phase_age_seconds', snapshot)
            self.assertIn('health_receipt_state', snapshot)
            self.assertIn('health_active_conditions', snapshot)
            self.assertIn('health_available_actions', snapshot)
        finally:
            release.set()
            holder.join(TEST_QUEUE_RETRY_DELAY_SECONDS)

    def test_lifecycle_result_fallback_recovers_lost_publication_wake(self) -> None:
        """Recover exact-cohort terminal result after a missing queue wake.

        Returns:
        None: Force Finish retains its exact cohort, and Stop retries consume
            only their own callback after a duplicate wake is ignored.
        """
        app = MAIN.WatcherApp.__new__(MAIN.WatcherApp)
        app._watch_publication_results_lock = threading.Lock()
        operation = object()
        cohort = (object(), object())
        exact_event = {
            'kind': 'watch_force_finished',
            'payload': {
                'operation': operation,
                'workers': list(cohort),
                'result_key': id(operation),
            },
        }
        app._watch_force_finish_results = {id(operation): exact_event}
        app._watch_retained_stop_pending = {}

        recovered = MAIN.WatcherApp._take_watcher_publication_fallback(app)

        self.assertIs(exact_event, recovered)
        self.assertIs(operation, recovered['payload']['operation'])
        self.assertEqual(list(cohort), recovered['payload']['workers'])
        self.assertEqual({}, app._watch_force_finish_results)

        stop_worker, events, _dispatched = self.make_watcher()
        app.worker = stop_worker
        app.events = events
        app.exiting = False
        app.flights = SimpleNamespace(
            ui_language=SimpleNamespace(get=lambda: 'en'),
        )
        app.status_var = mock.Mock()
        app.write_log = mock.Mock()
        app.refresh_watcher_action = mock.Mock()
        app._event_drain_total_count = 0
        app._event_drain_last_count = 0
        first_result: list[bool] = []
        first_notify = mock.Mock(
            side_effect=lambda persisted: first_result.append(persisted),
        )
        first_callbacks: list[Callable[[bool], None]] = []
        app._watch_retained_stop_pending = {
            id(stop_worker): (stop_worker, first_callbacks, first_notify),
        }
        failed_event = {
            'kind': 'watch_stop_retained',
            'payload': {
                'worker': stop_worker, 'error': 'retention failed',
                'error_type': 'OSError', 'on_persisted': first_notify,
            },
        }
        events.put(failed_event)
        MAIN.WatcherApp._drain_event_batch(app)
        self.assertEqual([False], first_result)
        self.assertNotIn(id(stop_worker), app._watch_retained_stop_pending)

        retry_result: list[bool] = []
        retry_notify = mock.Mock(
            side_effect=lambda persisted: retry_result.append(persisted),
        )
        retry_callbacks: list[Callable[[bool], None]] = []
        app._watch_retained_stop_pending[id(stop_worker)] = (
            stop_worker, retry_callbacks, retry_notify,
        )
        stop_worker._retained_stop_publishing.set()
        stop_worker._retained_stop_publication_done.clear()
        events.put(failed_event)
        events.put(failed_event)

        MAIN.WatcherApp._drain_event_batch(app)

        self.assertEqual([False], first_result)
        self.assertEqual([], retry_result)
        self.assertIs(
            retry_notify,
            app._watch_retained_stop_pending[id(stop_worker)][2],
        )

        stop_worker._retained_stop_cutoff = time.time()
        stop_worker._retained_stop_durable = True
        stop_worker._retained_stop_publication_error = ''
        stop_worker._retained_stop_publishing.clear()
        stop_worker._retained_stop_publication_done.set()
        retry_event = MAIN.WatcherApp._take_watcher_publication_fallback(app)
        self.assertIsNotNone(retry_event)
        self.assertIs(retry_notify, retry_event['payload']['on_persisted'])
        events.put(retry_event)
        MAIN.WatcherApp._drain_event_batch(app)

        self.assertEqual([True], retry_result)
        self.assertNotIn(id(stop_worker), app._watch_retained_stop_pending)
        events.put(retry_event)
        MAIN.WatcherApp._drain_event_batch(app)
        self.assertEqual([False], first_result)
        self.assertEqual([True], retry_result)


class WatcherFactoryResetTests(unittest.TestCase):
    """Exercise the confirmed reset at the host and real profile boundaries."""

    def setUp(self) -> None:
        """Give the host real isolated persistence and controlled desktop I/O.

        Returns:
            None: Sets up an idle Watcher beside independent uploader state.
        """
        # Let earlier Tk fixtures release cyclic callbacks on their owning
        # thread before a reset worker acquires Windows workspace locks.
        gc.collect()
        temporary = self.enterContext(tempfile.TemporaryDirectory())
        self.profile_root = Path(temporary)
        self.lease = WorkspaceLease(self.profile_root / 'flights')
        self.addCleanup(self.lease.release)
        self.enterContext(mock.patch.object(watcher_state, 'CONFIG_DIR', self.profile_root))
        self.app = MAIN.WatcherApp.__new__(MAIN.WatcherApp)
        app = self.app
        app.config = watcher_state.WatcherConfig(watched_folder='old screenshots', watch_recursive=True)
        app.worker = None
        app._watcher_profile = None
        app._watcher_profile_invalid = False
        app._watcher_reset_running = False
        app._watcher_reset_waiting = ''
        app._watcher_reset_thread = None
        app._force_finished_workers = set()
        app._force_finished_operations = set()
        app._force_finish_callbacks = {}
        app._queue_recovery_pending = False
        app._ordinary_restart_thread = None
        app._finish_resume_attempted_sessions = set()
        app._finish_resume_generation = app._update_resume_generation = 0
        app._contextual_watch_target = app._update_resume_context_target = None
        app.exiting = False
        app.root = mock.Mock()
        app.events = queue.Queue()
        app.updates = mock.Mock()
        app.updates.blocked.return_value = False
        app.flights = mock.Mock()
        app.flights.lease = self.lease
        app.flights.resume_workers = []
        app.flights.binding.return_value = 'a' * 64
        app.flights.watcher_reset_writers_active.return_value = False
        app.manual_worker = mock.Mock()
        app.ai_worker = mock.Mock()
        for name in (
            'status_var', 'watch_queue_status_var', 'watcher_reset_button',
            'write_log', '_set_watch_start_activity', '_set_watcher_recording',
            'utc_sync', 'refresh_watcher_action', 'refresh_activity_monitor_state',
            'refresh_connection_controls', 'watched_folder_var', 'interval_var',
            'stable_var', 'watch_recursive_var', 'attach_sim_camera_metadata_var',
            'delete_uploaded_files_var', 'sync_utc_time_var', 'watch_ignored_var',
            'watch_last_scan_var', 'watcher_activity_var', 'refresh_watch_delete_warning',
        ):
            setattr(app, name, mock.Mock())

    def settle_reset(self) -> str:
        """Apply the posted production reset result as the GUI event owner.

        Returns:
            str: Fixed reset diagnostic received from the background publisher.
        """
        event = wait_for_event_kind(self.app.events, 'watcher_factory_reset')
        payload = event['payload']
        self.app._complete_watcher_reset(payload['profile'], payload['diagnostic'])
        return payload['diagnostic']

    def test_cancel_keeps_settings_and_does_not_stop_workers(self) -> None:
        """Cancel the default-No confirmation without mutating profile state.

        Returns:
            None: Verifies the warning and the absence of reset effects.
        """
        with mock.patch.object(watcher_runtime.messagebox, 'askyesno', return_value=False) as confirm:
            self.app.request_watcher_reset()
        self.assertEqual('no', confirm.call_args.kwargs['default'])
        self.assertIn('logs', confirm.call_args.args[1])
        self.assertIsNone(MAIN.WatcherProfile.load(self.lease.root))
        self.app.utc_sync.stop.assert_not_called()
        self.app.flights.stop_for_watcher_reset.assert_not_called()
        self.app.write_log.assert_not_called()

    def test_reset_waits_for_active_transport_and_only_retires_watcher(self) -> None:
        """Confirm reset while Watcher owns a late upload and two saved targets.

        Returns:
            None: Verifies admission fencing, all-scope retirement, unchanged
                unrelated bytes and logged default state after transport release.
        """
        app = self.app
        retained = self.lease.root / 'capture-one'
        another = self.lease.root / 'capture-two'
        once = self.profile_root / 'once-queues' / 'legacy-target'
        imported = self.profile_root / 'import-queues' / 'import-job'
        for directory in (retained, another, once, imported):
            directory.mkdir(parents=True)
            (directory / 'watch-drain.json').write_bytes(b'old queue contents')
        SessionPlan(retained, 'a' * 64, (), False).save()
        (another / 'completion.json').write_bytes(b'incomplete checkpoint')
        for name in ('watcher-restart.json', 'watcher-continuation.json'):
            (self.lease.root / name).write_bytes(b'old automatic intent')
        preserved = {
            imported / 'watch-drain.json': b'old queue contents',
            self.profile_root / 'watcher.log': b'previous diagnostic',
            self.profile_root / 'upload_state.json': b'Activity and Import',
            retained / 'flight.json': b'recorded data',
            retained / 'photo.jpg': b'original photograph',
            retained / 'report.pdf': b'local report',
        }
        for path, content in preserved.items():
            path.write_bytes(content)
        worker = MAIN.WatcherThread(app.config, app.events)
        app.worker = worker
        worker._transport_active.set()
        with (
            mock.patch.object(worker, 'is_alive', return_value=True) as is_alive,
            mock.patch.object(watcher_runtime.messagebox, 'askyesno', return_value=True),
        ):
            app.request_watcher_reset()
            self.assertTrue(worker.stop_event.is_set())
            self.assertTrue(worker._force_stop_requested.is_set())
            self.assertTrue(worker._keep_sources_after_stop)
            self.assertTrue(app.watcher_reset_blocked())
            self.assertTrue(MAIN.WatcherProfile.load(self.lease.root).pending)
            self.assertTrue((retained / 'watch-drain.json').exists())
            self.assertIsNone(app._watcher_reset_thread)
            is_alive.return_value = False
            worker._transport_active.clear()
            app._continue_watcher_reset()
            outcome = self.settle_reset()
        self.assertIn('reason=completed', outcome)
        app.write_log.assert_called_with(outcome, 'success')
        self.assertIn('connection=unset; folder=unset', outcome)
        self.assertIn('journals_removed=2; once_journals_removed=1', outcome)
        self.assertIn('utc_sync=false', outcome)
        self.assertTrue(SessionPlan.load(retained).abandoned)
        self.assertTrue(SessionPlan.load(another).abandoned)
        self.assertEqual(
            b'incomplete checkpoint',
            (another / 'completion.before-watcher-reset.json').read_bytes(),
        )
        for directory in (retained, another, once):
            self.assertFalse((directory / 'watch-drain.json').exists())
        for name in ('watcher-restart.json', 'watcher-continuation.json'):
            self.assertFalse((self.lease.root / name).exists())
        for path, content in preserved.items():
            self.assertEqual(content, path.read_bytes())
        app.manual_worker.stop.assert_not_called()
        app.ai_worker.stop.assert_not_called()
        self.assertEqual('old screenshots', app.config.watched_folder)
        self.assertEqual('', app._saved_watcher_config().watched_folder)
        self.assertFalse(app._watcher_connection_selected())
        app._remember_watcher_connection('a' * 64)
        self.assertTrue(app._watcher_connection_selected())
        app.flights.binding.return_value = 'b' * 64
        self.assertFalse(app._watcher_connection_selected())

    def test_failed_reset_is_retryable_after_persisted_intent(self) -> None:
        """Keep the fence after a failure and log safe source-specific reasons.

        Returns:
            None: Reopens the same operation and verifies completion on retry.
        """
        queue_path = self.lease.root / 'old-capture' / 'watch-drain.json'
        queue_path.parent.mkdir()
        queue_path.write_bytes(b'retained queue')
        save_profile = MAIN.WatcherProfile.save

        def fail_terminal_write(profile: WatcherProfile, lease: WorkspaceLease) -> None:
            """Allow the actual pending snapshot and fail the final publication.

            Args:
                profile (WatcherProfile): Pending or completed reset record.
                lease (WorkspaceLease): Fixture owner of the flight workspace.
            Returns:
                None: Publishes pending intent. A terminal write raises OSError.
            """
            if not profile.pending:
                raise OSError('private content')
            save_profile(profile, lease)

        with mock.patch.object(
            MAIN.WatcherProfile, 'save', autospec=True, side_effect=fail_terminal_write,
        ):
            self.app._begin_watcher_reset()
            failure = self.settle_reset()
        self.assertIn('reason=default_profile_readback_failed', failure)
        self.assertIn('error_type=OSError', failure)
        self.assertNotIn('private content', failure)
        self.assertFalse(queue_path.exists())
        self.assertTrue(MAIN.WatcherProfile.load(self.lease.root).pending)
        self.assertTrue(self.app.watcher_reset_blocked())
        self.app._begin_watcher_reset()
        self.assertIn('reason=completed', self.settle_reset())
        self.assertFalse(MAIN.WatcherProfile.load(self.lease.root).pending)

    def test_report_destination_comes_from_ready_watcher_in_both_modes(self) -> None:
        """Require active observation and retain the exact worker destination.

        Returns:
            None: Selected-but-idle, preparing, draining and expired states
                are refused while both live transports retain their authority.
        """
        app = MAIN.WatcherApp.__new__(MAIN.WatcherApp)
        app.worker = None
        app._watch_start_pending = False
        app._verified_legacy_gallery = None
        self.assertIsNone(app.watched_report_target())
        owner, port = object(), object()
        worker = SimpleNamespace(
            is_alive=lambda: True, initial_captured=False, drain_only=False,
            drain_event=threading.Event(), stop_event=threading.Event(),
            update_pause_event=threading.Event(), _recovery_review_only=False,
            _force_finish_requested=threading.Event(), linked_target=None,
            _gui_admission=(owner, port),
            config=watcher_state.WatcherConfig(
                gallery_url="https://gallery.test", api_key="worker-key",
            ),
        )
        app.worker = worker
        self.assertIsNone(app.watched_report_target())
        worker.initial_captured = True
        url = http_transport.normalize_upload_url(worker.config.gallery_url)
        app._verified_legacy_gallery = (
            object(), connection_binding(url, "worker-key"),
            "Flights/Current", "Current flights",
        )
        legacy = app.watched_report_target()
        self.assertEqual((url, "worker-key"), (legacy.upload_url, legacy.api_key))
        self.assertEqual((owner, port), legacy.gui_admission)
        self.assertEqual("Flights/Current", legacy.gallery_folder)
        self.assertEqual("Current flights", legacy.label)
        worker.drain_event.set()
        self.assertIsNone(app.watched_report_target())
        worker.drain_event.clear()
        session = SimpleNamespace(can_upload=mock.Mock(return_value=True))
        linked = SimpleNamespace(session=session, title="Linked flights")
        worker.linked_target = linked
        captured = app.watched_report_target()
        self.assertIs(linked, captured.linked_target)
        self.assertEqual(("", ""), (captured.upload_url, captured.api_key))
        session.can_upload.return_value = False
        self.assertIsNone(app.watched_report_target())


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
