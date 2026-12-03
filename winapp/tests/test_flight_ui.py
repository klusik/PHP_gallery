# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_flight_ui.py
# Module Type: Windows Tooling Regression Test
# Purpose: Verify flight GUI adapter lifecycle and Finish escape actions.
# Responsibilities:
#   - Guard Stop/Revoke/Force Finish worker ownership, async dispatch and drain scope.
#   - Exercise late Revoke joining, fail-closed admission and terminal cleanup.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Behavior tests for the flight Tk adapter without constructing a Tk root."""

import queue
import tempfile
import threading
import time
import unittest
from pathlib import Path
from types import SimpleNamespace
from typing import Callable
from unittest.mock import Mock, patch

import uploader.flight_ui as flight_ui
import uploader.flight_workflow as flight_workflow
import uploader.flight.ui.dispatch as flight_ui_dispatch
import uploader.flight.ui.lifecycle as flight_ui_lifecycle
import uploader.flight.ui.progress as flight_ui_progress
import uploader.flight.ui.reports as flight_ui_reports
from uploader import flight_recorder as flight_recorder_module
from uploader.flight_recorder import FlightRecorder
from uploader.flight_jobs import (
    FlightPreferences, SavedFlight, SessionPlan, connection_binding,
    ImportBindings, ReportFileDetails,
)
from uploader.flight_report_translations import tr
from uploader.linked_upload import UploadPipelineLease
from uploader.flight_simbrief import DispatchPlan, load_dispatch
from uploader.game_context import GameContext
from uploader.models import ActivityEvent, ImportItem, ImportJob
from uploader.state_store import ActivityWriter, JobStateStore


# Purpose: Bound event barriers and worker joins in these synchronization tests.
# Type: float; Units: seconds; Scope: flight UI worker race tests.
# Consumers: event synchronization and thread joins below.
# Rationale: a broken background barrier must fail without a long suite hang.
EVENT_WAIT_SECONDS = 3.0


class FlightUITests(unittest.TestCase):
    """Exercise adapter behavior through unbound methods and fake app hosts."""

    def test_admitted_exit_blocks_new_flight_work(self) -> None:
        """Keep new flight writes outside an already accepted ordinary Exit.

        Returns:
            None: SimBrief, OFP, report, Finish and preference actions respect
                the shutdown fence before acquiring unrelated resources.
        """
        flight = SimpleNamespace(
            host=SimpleNamespace(exiting=True), restore_preferences=Mock(),
        )
        flight_ui.FlightUI.load_simbrief(flight)
        flight_ui.FlightUI.attach_ofp_file(flight)
        flight_ui.FlightUI.create_local_pdf(flight)
        flight_ui.FlightUI.begin(flight)
        self.assertFalse(flight_ui.FlightUI.save_preferences(flight))
        flight.restore_preferences.assert_called_once_with()

    def test_analysis_wait_requires_live_recorder_terminal_checkpoint(self) -> None:
        """Keep Tk report analysis behind the exact recorder readback proof.

        Returns:
            None: Failed recorder proof blocks reports and photo-only work skips it.
        """
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            recorder = Mock()
            recorder.directory = directory
            recorder.is_alive.return_value = False
            recorder.verify_terminal_checkpoint.return_value = False
            plan = SessionPlan(directory, "b" * 64, ("en",), True)
            operation = SimpleNamespace(plans=[plan], wants_revoke=False)
            state = SimpleNamespace(
                operation=operation, recorder=recorder, resume_workers=[],
                host=SimpleNamespace(worker=None, utc_sync=None),
                import_bindings=SimpleNamespace(entries=lambda: {}),
            )
            with self.assertRaisesRegex(RuntimeError, "checkpoint is not terminal"):
                flight_ui_progress.ProgressMixin.wait_for_workers(
                    state, threading.Event(), time.monotonic() + EVENT_WAIT_SECONDS,
                )
            recorder.verify_terminal_checkpoint.assert_called_once_with()
            plan.reports_enabled = False
            flight_ui_progress.ProgressMixin.wait_for_workers(
                state, threading.Event(), time.monotonic() + EVENT_WAIT_SECONDS,
            )
            recorder.verify_terminal_checkpoint.assert_called_once_with()

    def test_photo_only_finalization_skips_telemetry_analysis(self) -> None:
        """Complete no-report plans without opening retained telemetry.

        Returns:
            None: Photo-only and abandoned plans complete durably while their
                original files and prior error evidence remain untouched.
        """
        with tempfile.TemporaryDirectory() as temporary:
            cases = (
                ("photos-only", False, False, "retained earlier error"),
                ("abandoned", True, True, "Explicitly abandoned; local files retained."),
            )
            with patch.object(
                flight_workflow, "analyze_session",
                side_effect=AssertionError("No-report plans must skip analysis."),
            ) as analyze:
                for name, reports_enabled, abandoned, error in cases:
                    with self.subTest(name=name):
                        directory = Path(temporary) / name
                        directory.mkdir()
                        source = directory / "telemetry.json"
                        source.write_text("retained source", encoding="utf-8")
                        plan = SessionPlan(
                            directory, "b" * 64, ("en",), reports_enabled,
                            abandoned=abandoned, error=error,
                        )
                        worker = flight_workflow.FinalizationWorker(
                            [plan], "", "", Mock(), Mock(), False,
                        )
                        if name == "photos-only":
                            entered = threading.Event()
                            release = threading.Event()
                            original_save = SessionPlan.save

                            def held_save(plan_row: SessionPlan) -> None:
                                """Hold the durable completion write for phase proof.

                                Args:
                                    plan_row (SessionPlan): Exact plan being saved.
                                Returns:
                                    None: Persists after the test releases this owner.
                                """
                                entered.set()
                                if not release.wait(EVENT_WAIT_SECONDS):
                                    raise TimeoutError(
                                        "Held photo-only plan save was not released."
                                    )
                                original_save(plan_row)

                            with patch.object(SessionPlan, "save", held_save):
                                thread = threading.Thread(
                                    target=worker.finish_plan, args=(plan,), daemon=True,
                                )
                                thread.start()
                                try:
                                    self.assertTrue(entered.wait(EVENT_WAIT_SECONDS))
                                    self.assertEqual(
                                        "closing_session",
                                        worker.snapshot().phase,
                                    )
                                finally:
                                    release.set()
                                    thread.join(EVENT_WAIT_SECONDS)
                                self.assertFalse(thread.is_alive())
                        else:
                            worker.finish_plan(plan)
                        saved = SessionPlan.load(directory)
                        self.assertTrue(saved.completed)
                        self.assertEqual(error, saved.error)
                        self.assertTrue(source.is_file())
                analyze.assert_not_called()

    def _host(self) -> SimpleNamespace:
        """Create an app-shaped host with workers but no native Tk objects.

        Returns:
            SimpleNamespace: Fake host with saved config, observable workers
                and a root-shaped widget exposing its empty embedded panel stack.
        """
        root = SimpleNamespace(
            after=Mock(), focus_get=Mock(return_value=None), _embedded_panels=[],
        )
        root.winfo_toplevel = Mock(return_value=root)
        owner, port = Mock(), Mock()
        endpoint, key = "https://gallery.test/api", "test-key"
        return SimpleNamespace(
            root=root,
            config=SimpleNamespace(
                gallery_url="https://gallery.test/api",
                api_key="test-key",
                simconnect_dll_path="",
            ),
            events=queue.Queue(),
            worker=None,
            manual_worker=None,
            preflight_worker=None,
            ai_worker=None,
            utc_sync=Mock(),
            current_job=None,
            job_store=Mock(),
            connection_test_running=False,
            semantic_ai_install_running=False,
            ai_worker_stop_requested=False,
            api_key_revoke_running=False,
            api_key_revoke_thread=None,
            linking_manager=SimpleNamespace(
                linked_address=Mock(get=Mock(return_value="")),
                linked_upload_mode_selected=Mock(return_value=False),
                linked_upload_binding=Mock(return_value=None),
                selected_upload_target=Mock(return_value=None),
            ),
            status_var=Mock(),
            watcher_activity_var=Mock(),
            api_key_request_blockers=Mock(return_value=[]),
            refresh_connection_controls=Mock(),
            reconnect_upload_gallery=Mock(),
            forget_flight_connection=Mock(),
            capture_flight_admission=Mock(return_value=(
                owner, port, endpoint, key,
            )),
            watched_report_target=Mock(return_value=flight_ui.WatchedReportTarget(
                "Test gallery", upload_url=endpoint, api_key=key,
                gallery_folder="Flights/Test gallery", gui_admission=(owner, port),
            )),
            open_local_path=Mock(),
            open_log_file=Mock(),
            gallery_label_var=Mock(get=Mock(return_value="Target gallery: Test gallery")),
            simulator_presence=flight_ui.GamePresence(
                lambda: "", Path(tempfile.gettempdir())
            ),
        )

    def _ui(self, host: SimpleNamespace) -> flight_ui.FlightUI:
        """Create a controller without invoking Tk construction.

        Args:
            host (SimpleNamespace): Fake existing uploader host.

        Returns:
            FlightUI: Uninitialized Tk adapter with nonvisual dependencies set.
        """
        ui = flight_ui.FlightUI.__new__(flight_ui.FlightUI)
        host.utc_sync.is_alive.return_value = False
        ui.host = host
        ui.directory = Path(tempfile.gettempdir()) / "flight-ui-test"
        ui.normalize = lambda value: value
        ui.revoke_transport = Mock(return_value={"message": "revoked"})
        ui.resume_photos = Mock(return_value=None)
        ui.import_bindings = SimpleNamespace(entries=lambda: {})
        ui.operation = None
        ui.automatic_operation = None
        ui.abandon_previous = None
        ui._progress_generation = 0
        ui._force_finish_pending = False
        ui._capture_recovery_results = queue.Queue()
        ui._capture_recovery_worker = None
        ui._capture_recovery_restore_attempted = False
        ui._capture_recovery_restore_pending = False
        ui._capture_recovery_retry_at = None
        ui._retained_capture_results = queue.Queue()
        ui._inspecting_retained_capture = None
        ui._retained_capture = None
        ui._retained_capture_closing = False
        ui.text = lambda key: key
        ui.recorder = None
        ui.plan = None
        ui.dispatch = None
        ui.dispatch_results = queue.Queue()
        ui.dispatch_worker = None
        ui.dispatch_cancelled = False
        ui.active_dispatch = None
        ui.active_dispatch_directory = None
        ui.dispatch_loading = False
        ui.dispatch_loading_target = None
        ui.simbrief_button_var = Mock()
        ui.simbrief_status_var = Mock()
        ui.report_sort_column = "started"
        ui.report_sort_descending = True
        ui.dialog = None
        ui.report_dialog = None
        ui.report_tree = None
        ui.report_rows = {}
        ui.report_files = {}
        ui.report_versions = {}
        ui.report_group_files = {}
        ui.report_file_sort_keys = {}
        ui.report_button = None
        ui.report_upload_button = None
        ui.report_menu = None
        ui.report_flights_only = Mock(get=Mock(return_value=False))
        ui.report_target_var = Mock()
        ui.report_target_hint = Mock()
        ui.progress_actions = None
        ui.progress_buttons = {}
        ui.progress_detail_label = None
        ui.report_detail_var = Mock()
        ui.telemetry_var = Mock()
        ui._progress_local_mode = False
        ui._recovery_state = None
        ui.bar = None
        ui.lease = None
        ui.load_error = ""
        ui.preferences = FlightPreferences()
        ui.record_var = Mock()
        ui.record_var.get.return_value = True
        ui.report_var = Mock()
        ui.report_var.get.return_value = True
        ui.ui_language = Mock()
        ui.ui_language.get.return_value = "en"
        ui.language_vars = {code: Mock() for code in ("en", "cs", "de", "sv")}
        for variable in ui.language_vars.values():
            variable.get.return_value = True
        ui.manual_job_id = None
        ui.resume_workers = []
        ui.phase_var = Mock()
        ui.detail_var = Mock()
        ui.time_var = Mock()
        ui._last_terminal = ""
        ui.activity_bar = None
        ui.task_tree = None
        ui.task_frame = Mock()
        ui._animation_running = False
        ui._preparing_progress = False
        ui.pending = Mock(return_value=[])
        ui.binding = Mock(return_value=connection_binding(
            "https://gallery.test/api", "test-key"
        ))
        ui.busy = Mock(return_value=False)
        ui.stop = Mock()
        ui.wait_for_workers = Mock()
        ui.submit_revoke = Mock()
        ui.show_progress = Mock()
        ui._prepare_progress_view = Mock()
        ui.refresh_tasks = flight_ui.FlightUI.refresh_tasks.__get__(
            ui, flight_ui.FlightUI
        )
        return ui

    def test_finish_preparation_is_painted_before_pending_history(self) -> None:
        """Expose a populated busy phase before slow Finish preparation.

        Returns:
            None: The first history read observes the painted preparation view.
        """
        ui = self._ui(self._host())
        ui.dialog = Mock()
        ui.activity_bar = Mock()
        ui.bar = Mock()
        ui._prepare_progress_view = (
            flight_ui.FlightUI._prepare_progress_view.__get__(ui)
        )
        ui.begin = Mock()

        def inspect_pending() -> list[SessionPlan]:
            """Require actual preparation feedback before returning no plans.

            Returns:
                list[SessionPlan]: Empty fixture queue after the UI is painted.
            """
            ui.phase_var.set.assert_called_with("phase_preparing")
            ui.detail_var.set.assert_called_with("finish_preparing_detail")
            ui.activity_bar.start.assert_called_once_with(flight_ui.PROGRESS_TICK_MS)
            ui.dialog.update_idletasks.assert_called_once_with()
            return []

        ui.pending = Mock(side_effect=inspect_pending)
        ui.finish_report()
        ui.begin.assert_called_once_with(False, automatic=True)

    def test_primary_mission_finish_requests_revoke_explicitly(self) -> None:
        """Route only explicit primary mission Finish into key revocation.

        Returns:
            None: The report controls retain their default non-revoking path.
        """
        ui = self._ui(self._host())
        ui.begin = Mock()
        ui.finish_report(revoke=True)
        ui.begin.assert_called_once_with(True, automatic=True)

    def test_abandon_dialog_uses_cached_game_or_flight_wording(self) -> None:
        """Pass contextual translated text through the real confirmation adapter.

        Returns:
            None: The game/flight title and confirmation agree in every
                language; declining them never starts abandonment.
        """

        host = self._host()
        ui = self._ui(host)
        del ui.text  # Exercise the real adapter instead of the fixture label shim.
        for language in ("en", "cs", "de", "sv"):
            ui.ui_language.get.return_value = language
            for flight in (False, True, False):
                host.simulator_presence.context = (
                    GameContext("simconnect", "Flight Simulator", "flight")
                    if flight else None
                )
                with patch.object(flight_ui_progress, "messagebox") as dialogs:
                    dialogs.askyesno.return_value = False
                    ui.abandon()
                dialogs.askyesno.assert_called_once_with(
                    tr(language, "abandon" if flight else "abandon_game"),
                    tr(language, "confirm_abandon" if flight else "confirm_abandon_game"),
                    parent=host.root,
                )
                self.assertIsNone(ui.operation)

    def test_abandon_cancels_producers_without_resuming_delivery(self) -> None:
        """Stop active and failed-flight work before forgetting the saved key.

        Returns:
            None: Confirmation cancels predecessor revocation, stops producers
                and starts only local abandonment with no resume or transport.
        """
        host = self._host()
        ui = self._ui(host)
        previous = flight_workflow.FinalizationWorker(
            [], host.config.gallery_url, host.config.api_key, Mock(), Mock(), True,
        )
        ui.operation = previous
        ui.recorder = Mock()
        ui.resume_workers = [Mock()]
        for name in ("worker", "manual_worker", "preflight_worker", "ai_worker"):
            setattr(host, name, Mock(is_alive=Mock(return_value=True)))
        with (
            patch.object(flight_ui.messagebox, "askyesno", return_value=True),
            patch.object(flight_ui_progress, "FinalizationWorker") as factory,
        ):
            ui.abandon()
        self.assertTrue(previous.cancel.is_set())
        self.assertFalse(previous.wants_revoke)
        self.assertIs(previous, ui.abandon_previous)
        ui.stop.assert_called_once_with()
        host.utc_sync.stop.assert_called_once_with()
        for worker in (host.worker, host.manual_worker, host.preflight_worker,
                       host.ai_worker, *ui.resume_workers):
            worker.stop.assert_called_once_with()
        self.assertEqual(ui.wait_for_abandonment, factory.call_args.args[3])
        self.assertEqual(ui.submit_forget, factory.call_args.kwargs["forget"])
        self.assertTrue(host.api_key_revoke_running)
        ui.resume_photos.assert_not_called()
        ui.revoke_transport.assert_not_called()
        host.forget_flight_connection.assert_not_called()

    def test_abandon_declined_or_submitted_revoke_preserves_connection(self) -> None:
        """Refuse cleanup before confirmation or during submitted revocation.

        Returns:
            None: A declined choice has no effects; a pending server response
                keeps its worker and key and cannot become local abandonment.
        """
        ui = self._ui(self._host())
        with patch.object(flight_ui.messagebox, "askyesno", return_value=False):
            ui.abandon()
        self.assertIsNone(ui.operation)
        ui.stop.assert_not_called()
        previous = flight_workflow.FinalizationWorker(
            [], ui.host.config.gallery_url, ui.host.config.api_key, Mock(), Mock(), True,
        )
        previous.server_request_sent = True
        previous.update("revoking")
        ui.operation = previous
        ui.busy = flight_ui.FlightUI.busy.__get__(ui, flight_ui.FlightUI)
        with patch.object(flight_ui.messagebox, "askyesno", return_value=True):
            ui.abandon()
        self.assertIs(previous, ui.operation)
        self.assertFalse(previous.cancel.is_set())
        ui.host.forget_flight_connection.assert_not_called()

    def test_abandon_wait_requires_stopped_requests_but_not_delivery(self) -> None:
        """Wait through existing requests while retaining unresolved queues.

        Returns:
            None: The barrier tolerates pending photographs/imports, waits for
                prior work and fails on timeout before any local key cleanup.
        """
        ui = self._ui(self._host())
        ui.host.api_key_request_blockers.side_effect = [["upload"], []]
        cancel = Mock(is_set=Mock(return_value=False))
        ui.wait_for_abandonment(
            cancel, time.monotonic() + flight_workflow.FINALIZATION_DRAIN_SECONDS,
        )
        cancel.wait.assert_called_once_with(flight_ui.DRAIN_POLL_SECONDS)
        ui.pending.assert_not_called()
        ui.host.api_key_request_blockers.side_effect = None
        ui.host.api_key_request_blockers.return_value = ["upload"]
        with self.assertRaises(TimeoutError):
            ui.wait_for_abandonment(threading.Event(), time.monotonic())
        ui.host.forget_flight_connection.assert_not_called()

    def test_abandon_cleanup_is_bound_and_persistence_failure_is_retryable(self) -> None:
        """Resolve only captured imports and retain failed key cleanup for retry.

        Returns:
            None: Stale events cannot clear a key, unrelated import bindings
                remain untouched, and local save failure remains retryable.
        """
        with tempfile.TemporaryDirectory() as temporary:
            ui = self._ui(self._host())
            binding = ui.binding()
            ui.import_bindings = ImportBindings(Path(temporary) / "flights")
            job_store = JobStateStore(Path(temporary) / "upload_state.json")
            ui.job_store = job_store
            ui.host.job_store = job_store
            same_job = ImportJob.create("files", "same", "Gallery")
            other_job = ImportJob.create("files", "other", "Gallery")
            same_job.items = [ImportItem(
                "same-item", "/unused/same.jpg", "same.jpg",
            )]
            other_job.items = [ImportItem(
                "other-item", "/unused/other.jpg", "other.jpg",
            )]
            other = connection_binding("https://other.test/api", "other")
            job_store.save_job(same_job)
            job_store.save_job(other_job)
            ui.import_bindings.admit_job(job_store, same_job, binding)
            ui.import_bindings.admit_job(job_store, other_job, other)
            other_job = job_store.get_job(other_job.id)
            assert other_job is not None
            other_job.items[0].transition("skipped_duplicate")
            # Type: float; Units: Unix seconds; Scope: terminal fixture history.
            # Consumers: legacy revoke blocker checks. Rationale: represent a
            # persisted successful historical Import on another endpoint.
            other_job.finished_at = 2.0
            job_store.save_job(other_job)
            same_job = job_store.get_job(same_job.id)
            assert same_job is not None
            same_job.items[0].transition("confirmed")
            same_job.items[0].server_result = {"uploaded": 1, "scanned": 0}
            same_job.started_at = 1.0
            same_job.finished_at = 2.0
            job_store.save_job(same_job)
            worker = flight_workflow.FinalizationWorker(
                [], ui.host.config.gallery_url, ui.host.config.api_key,
                Mock(), Mock(), False, forget=Mock(),
            )
            worker.update("saving_key")
            ui.operation = worker
            ui.forgotten(other)
            ui.host.forget_flight_connection.assert_not_called()
            ui.host.forget_flight_connection.side_effect = OSError("disk full")
            ui.forgotten(binding)
            self.assertEqual("error", worker.snapshot().phase)
            self.assertEqual("disk full", worker.snapshot().error)
            self.assertEqual(
                [(binding,)],
                [call.args for call in ui.host.forget_flight_connection.call_args_list],
            )
            self.assertEqual({
                same_job.id: binding, other_job.id: other,
            }, ui.import_bindings.entries())
            self.assertEqual("test-key", ui.host.config.api_key)
            worker.update("saving_key")
            ui.host.forget_flight_connection.side_effect = None
            ui.forgotten(binding)
            self.assertEqual("completed", worker.snapshot().phase)
            self.assertEqual(
                [(binding,), (binding,)],
                [call.args for call in ui.host.forget_flight_connection.call_args_list],
            )
            self.assertEqual(worker.snapshot().total, worker.snapshot().done)

    def test_keep_local_retains_linked_mode_key_without_revoke_intent(self) -> None:
        """Complete local retention without inventing linked revoke consent.

        Returns:
            None: Keep Local confirms, starts ordinary finalization and retains
                the key; direct Revoke remains blocked by linked mode.
        """
        host = self._host()
        host.linking_manager.linked_upload_mode_selected.return_value = True
        ui = self._ui(host)
        worker = flight_workflow.FinalizationWorker(
            [], ui.host.config.gallery_url, ui.host.config.api_key,
            Mock(), Mock(), True,
        )
        worker.update("error", "delivery failed")
        ui.operation = worker
        ui.begin = Mock()
        with patch.object(flight_ui.messagebox, "askyesno", return_value=True) as confirm, \
                patch.object(flight_ui.messagebox, "showinfo") as unavailable:
            ui.keep_local()
        confirm.assert_called_once()
        unavailable.assert_not_called()
        ui.begin.assert_called_once_with(False)
        self.assertEqual("test-key", ui.host.config.api_key)

        ui.operation = None
        with patch.object(flight_ui.messagebox, "showinfo") as unavailable, \
                patch.object(flight_ui_progress, "FinalizationWorker") as factory:
            flight_ui.FlightUI.begin(ui, True, automatic=True)
        factory.assert_not_called()
        unavailable.assert_called_once()
        self.assertEqual("test-key", ui.host.config.api_key)

    def test_remote_stop_receives_captured_legacy_admission(self) -> None:
        """Bind remote flight finalization to the host's exact captured config.

        Returns:
            None: The worker receives the captured endpoint, key and owner port.
        """
        host = self._host()
        ui = self._ui(host)
        plan = SessionPlan(Path('fixture-flight'), ui.binding(), ('en',), True)
        ui.pending.return_value = [plan]
        owner, port, endpoint, key = host.capture_flight_admission.return_value
        with patch.object(flight_ui_progress, 'FinalizationWorker') as factory:
            ui.begin(False)
        self.assertEqual(endpoint, factory.call_args.args[1])
        self.assertEqual(key, factory.call_args.args[2])
        self.assertEqual((owner, port), factory.call_args.kwargs['gui_admission'])
        self.assertTrue(factory.call_args.kwargs['require_gui_admission'])
        factory.return_value.start.assert_called_once()

    def test_saved_pdf_upload_receives_the_same_captured_owner(self) -> None:
        """Carry one exact host capture to an explicitly approved PDF upload.

        Returns:
            None: The worker receives the captured endpoint and lease port.
        """
        host = self._host()
        ui = self._ui(host)
        ui.lease = Mock()
        row = SavedFlight(Path('fixture-flight'), recording_ended=True)
        plan = SessionPlan(row.directory, ui.binding(), ('en',), True)
        revision = flight_ui.ReportRevision('fixture-report', {'en': Path('fixture.pdf')})
        owner, port, endpoint, key = host.capture_flight_admission.return_value
        with patch.object(flight_ui.messagebox, 'askyesno', return_value=True), \
                patch.object(flight_ui.SessionPlan, 'load', return_value=plan), \
                patch.object(flight_ui_reports, 'FinalizationWorker') as factory:
            ui.start_saved_upload(row, revision)
        captured = factory.call_args.kwargs["watched_target"]
        self.assertEqual((endpoint, key), (captured.upload_url, captured.api_key))
        self.assertEqual((owner, port), captured.gui_admission)
        host.capture_flight_admission.assert_not_called()
        factory.return_value.start.assert_called_once()

    def test_local_stop_does_not_require_remote_admission(self) -> None:
        """Leave local-only flight Stop available without a vault or key.

        Returns:
            None: No remote config is captured for the local operation.
        """
        host = self._host()
        ui = self._ui(host)
        ui.pending.return_value = [SessionPlan(
            Path('fixture-flight'), ui.binding(), ('en',), True, local_only=True,
        )]
        with patch.object(flight_ui_progress, 'FinalizationWorker') as factory:
            ui.begin(False)
        host.capture_flight_admission.assert_not_called()
        self.assertIsNone(factory.call_args.kwargs['gui_admission'])
        self.assertFalse(factory.call_args.kwargs['require_gui_admission'])

    def test_retry_never_restores_cancelled_or_another_keys_revoke_consent(self) -> None:
        """Bind retained consent to the same process, endpoint and credential.

        Returns:
            None: Retry retains existing consent, but cancellation or a changed
                key causes ordinary completion with no implicit revocation.
        """
        ui = self._ui(self._host())
        worker = flight_workflow.FinalizationWorker(
            [], ui.host.config.gallery_url, ui.host.config.api_key,
            Mock(), Mock(), True,
        )
        worker.update("error", "delivery failed")
        ui.operation = worker
        ui.begin = Mock()
        ui.retry_finalization()
        ui.begin.assert_called_with(True)
        worker.cancel_revoke()
        ui.retry_finalization()
        ui.begin.assert_called_with(False)
        worker.wants_revoke = True
        ui.host.config.api_key = "replacement-key"
        ui.retry_finalization()
        ui.begin.assert_called_with(False)


    def test_automatic_finish_admits_fenced_legacy_revocation(self) -> None:
        """Capture exact legacy admission even without remote report plans.

        Returns:
            None: Finish creates a revoke worker bound to captured config.
        """
        host = self._host()
        host.config._snapshot_token = object()
        ui = self._ui(host)
        with patch.object(flight_ui_progress, "FinalizationWorker") as worker_factory:
            ui.begin(True, automatic=True)
        self.assertTrue(worker_factory.call_args.args[5])
        self.assertEqual(
            host.capture_flight_admission.return_value[:2],
            worker_factory.call_args.kwargs["gui_admission"],
        )
        self.assertTrue(worker_factory.call_args.kwargs["require_gui_admission"])
        self.assertIs(host.config._snapshot_token,
                      worker_factory.call_args.kwargs["config_generation"])
        self.assertIs(ui.automatic_operation, ui.operation)

    def test_automatic_finish_refuses_missing_legacy_admission(self) -> None:
        """Require captured owner evidence before starting key revocation.

        Returns:
            None: Missing admission reports an error without creating a worker.
        """
        host = self._host()
        host.capture_flight_admission.side_effect = RuntimeError(
            "legacy admission unavailable",
        )
        ui = self._ui(host)
        with (
            patch.object(flight_ui.messagebox, "showerror") as error,
            patch.object(flight_ui_progress, "FinalizationWorker") as worker_factory,
        ):
            ui.begin(True, automatic=True)
        error.assert_called_once()
        worker_factory.assert_not_called()
        self.assertFalse(host.api_key_revoke_running)
        self.assertIsNone(ui.operation)

    def test_automatic_progress_closes_only_after_successful_terminal_state(self) -> None:
        """Keep recovery visible while removing successful transient windows.

        Returns:
            None: Saving-key, failed and cancelled operations never hide their
                progress view; completed cleanup hides it after the announced
                three-second countdown rather than on its first terminal tick.
        """
        # These four lifecycle boundaries separate acknowledgement from success.
        for phase in ("saving_key", "error", "cancelled", "completed"):
            with self.subTest(phase=phase):
                ui = self._ui(self._host())
                now = time.monotonic()
                ui.operation = SimpleNamespace(
                    local_reports=True, saved_upload=False,
                    snapshot=lambda: SimpleNamespace(
                        phase=phase, detail="", error="", done=1, total=1,
                        bytes_done=0, bytes_total=0, started=now,
                        phase_started=now, eta_seconds=None,
                    ),
                )
                ui.automatic_operation = ui.operation
                ui.dialog = Mock()
                ui.refresh_tasks = Mock()
                ui.refresh_reports = Mock()
                ui.refresh_progress_actions = Mock()
                ui.autoclose_frame = Mock()
                ui.completion_var = Mock()
                ui.progress_actions = Mock()
                ui.tick()
                ui.dialog.withdraw.assert_not_called()
                if phase == "completed":
                    ui.completion_var.set.assert_called_once_with('progress_autoclose')
                    with patch.object(flight_ui.time, 'monotonic', return_value=now + 4):
                        ui.refresh_autoclose()
                    ui.dialog.withdraw.assert_called_once_with()
                else:
                    ui.completion_var.set.assert_not_called()

    def test_saved_pdf_upload_uses_current_key_without_stopping_live_flight(self) -> None:
        """Upload an old local revision with a new explicitly confirmed key.

        Returns:
            None: Captures destination and exact files without rewriting the
                old binding or stopping recorder, watcher, UTC or revoking.
        """
        with tempfile.TemporaryDirectory() as temporary:
            ui = self._ui(self._host())
            ui.lease = object()
            directory = Path(temporary) / "old-flight"
            directory.mkdir()
            plan = SessionPlan(directory, "a" * 64, ("en",), False, local_only=True)
            plan.save()
            original = (directory / "completion.json").read_bytes()
            revision = flight_ui.ReportRevision("manual-test", {"en": directory / "en.pdf"})
            ui.report_tree = Mock()
            ui.report_tree.selection.return_value = ("selected-pdf",)
            ui.report_files = {"selected-pdf": (directory.name, revision, "en")}
            ui.report_rows = {directory.name: SavedFlight(directory, recording_ended=True)}
            ui.recorder = Mock(directory=Path(temporary) / "current-flight")
            with (
                patch.object(flight_ui.messagebox, "askyesno", return_value=True),
                patch.object(flight_ui_reports, "FinalizationWorker") as factory,
            ):
                ui.upload_saved_pdf()
            target = factory.call_args.kwargs["watched_target"]
            self.assertEqual("test-key", target.api_key)
            self.assertEqual(revision.files, factory.call_args.kwargs["saved_revision"].files)
            self.assertEqual("Test gallery", target.label)
            self.assertFalse(factory.call_args.args[-1])
            ui.stop.assert_not_called()
            ui.host.utc_sync.stop.assert_not_called()
            ui.revoke_transport.assert_not_called()
            self.assertEqual(original, (directory / "completion.json").read_bytes())

    def test_upload_selects_exact_files_across_multiple_revisions(self) -> None:
        """Keep PDF edition selection separate from the flight's retained set.

        Returns:
            None: Two selected EN files from different versions upload together;
                an unselected CS edition is never added implicitly.
        """
        ui = self._ui(self._host())
        row = SavedFlight(Path("flight"), recording_ended=True)
        first = flight_ui.ReportRevision("first", {"en": Path("one-en.pdf"), "cs": Path("one-cs.pdf")})
        second = flight_ui.ReportRevision("second", {"en": Path("two-en.pdf")})
        ui.report_rows = {"flight": row}
        ui.report_files = {"one": ("flight", first, "en"), "two": ("flight", second, "en")}
        ui.report_tree = Mock()
        ui.report_tree.selection.return_value = ("one", "two")
        ui.start_saved_upload = Mock()
        ui.upload_saved_pdf()
        selected_row, selected, extra = ui.start_saved_upload.call_args.args
        self.assertIs(row, selected_row)
        self.assertEqual({"en": Path("one-en.pdf")}, selected.files)
        self.assertEqual({"en": Path("two-en.pdf")}, extra[0].files)

    def test_upload_selects_entire_versions_without_adding_unselected_editions(self) -> None:
        """Combine a full version with a language-specific edition selection.

        Returns:
            None: A selected revision contributes its full language set. A
                selected file contributes only that edition of its revision.
        """
        ui = self._ui(self._host())
        row = SavedFlight(Path("flight"), recording_ended=True)
        first = flight_ui.ReportRevision("first", {"en": Path("one-en.pdf"), "cs": Path("one-cs.pdf")})
        second = flight_ui.ReportRevision("second", {"en": Path("two-en.pdf"), "de": Path("two-de.pdf")})
        ui.report_rows = {"flight": row}
        ui.report_versions = {"version": ("flight", first)}
        ui.report_files = {"file": ("flight", second, "de")}
        ui.report_tree = Mock()
        ui.report_tree.selection.return_value = ("version", "file")
        ui.start_saved_upload = Mock()
        ui.upload_saved_pdf()
        selected_row, selected, extra = ui.start_saved_upload.call_args.args
        self.assertIs(row, selected_row)
        self.assertEqual(first.files, selected.files)
        self.assertEqual({"de": Path("two-de.pdf")}, extra[0].files)

    def test_selected_pdf_opens_in_default_viewer(self) -> None:
        """Open the selected PDF itself rather than a log or another session.

        Returns:
            None: The existing desktop owner receives exactly the chosen file.
        """
        with tempfile.TemporaryDirectory() as temporary:
            ui = self._ui(self._host())
            directory = Path(temporary) / "flight"
            pdf = directory / "reports" / "Flight EN v01.pdf"
            pdf.parent.mkdir(parents=True)
            pdf.write_bytes(b"%PDF-test")
            revision = flight_ui.ReportRevision("one", {"en": pdf})
            ui.report_rows = {"flight": SavedFlight(directory, recording_ended=True)}
            ui.report_files = {"selected": ("flight", revision, "en")}
            ui.report_tree = Mock()
            ui.report_tree.selection.return_value = ("selected",)
            ui.open_selected_pdf()
            ui.host.open_local_path.assert_called_once_with(pdf)

    def test_saved_upload_retry_uses_captured_revision_after_selection_changes(self) -> None:
        """Keep a failed upload's Retry tied to the exact originally chosen PDFs.

        Returns:
            None: Retry ignores a different currently selected history row.
        """
        ui = self._ui(self._host())
        plan = SessionPlan(Path("original"), ui.binding(), ("en",), False)
        row = SavedFlight(plan.directory, recording_ended=True)
        revision = flight_ui.ReportRevision("original-revision", {"en": Path("original.pdf")})
        ui.report_rows = {"original": row}
        ui.selected_saved_flight = Mock(return_value=SavedFlight(Path("another-flight")))
        target = ui.host.watched_report_target()
        ui.operation = SimpleNamespace(
            saved_upload=False, saved_revision=revision, saved_revisions=(revision,),
            plans=[plan], watched_target=target,
        )
        ui.start_saved_upload = Mock()
        ui.retry_saved_upload()
        ui.start_saved_upload.assert_called_once_with(
            row, revision, (), target=target, confirmed=True,
        )
        ui.selected_saved_flight.assert_not_called()

    def test_report_progress_discards_rows_from_previous_revision(self) -> None:
        """Show only current edition tasks when a progress dialog is reused.

        Returns:
            None: Stale language rows are removed while the selected revision's
                completed uploads remain visible.
        """
        ui = self._ui(self._host())
        plan = SessionPlan(Path("original"), ui.binding(), ("en",), False)
        ui.operation = SimpleNamespace(
            local_reports=False, saved_upload=True, plans=[plan],
            saved_revisions=(flight_ui.ReportRevision("original", {"en": Path("original-en.pdf")}),),
            snapshot=lambda: SimpleNamespace(done=2, detail="", phase="completed"),
        )
        ui.task_tree = Mock()
        ui.task_tree.get_children.return_value = ("original-en", "original-cs")
        ui.refresh_tasks()
        ui.task_tree.delete.assert_called_once_with("original-cs")

    def test_watcher_automatically_arms_one_shared_session(self) -> None:
        """Arm recording at watcher start, including a dormant opted-out worker.

        Returns:
            None: Assert one durable photo/flight directory and no extra action.
        """
        for recording in (True, False):
            with self.subTest(recording=recording), tempfile.TemporaryDirectory() as tmp:
                host = self._host()
                ui = self._ui(host)
                ui.directory = Path(tmp)
                ui.lease = object()
                ui.preferences = FlightPreferences(recording=recording)
                ui.save_preferences = Mock(return_value=True)
                recorder = Mock(directory=Path(tmp) / "shared-session")
                with patch.object(flight_ui_lifecycle, "FlightRecorder", return_value=recorder):
                    directory = flight_ui.FlightUI.start_session(ui)
                self.assertEqual(directory, recorder.directory)
                self.assertEqual(ui.plan.directory, directory)
                self.assertEqual(ui.plan.reports_enabled, recording)
                self.assertTrue((directory / "completion.json").exists())
                recorder.start.assert_called_once_with()
                if recording:
                    recorder.pause.assert_not_called()
                else:
                    recorder.pause.assert_called_once_with()
                    self.assertEqual(
                        [entry[0] for entry in recorder.method_calls],
                        ["pause", "start"],
                    )

    def test_verified_resume_reuses_single_pending_plan_and_saved_preferences(self) -> None:
        """Resume one caller-authorized session without replacing its plan.

        Returns:
            None: The same directory, plan bytes and binding survive; disabled
                recording pauses the existing recorder before it starts.
        """
        with tempfile.TemporaryDirectory() as temporary:
            host = self._host()
            ui = self._ui(host)
            ui.directory = Path(temporary)
            ui.lease = Mock()
            ui.is_alive = Mock(return_value=False)
            ui.preferences = FlightPreferences(recording=False)
            ui.binding.return_value = "b" * 64
            directory = ui.directory / ("a" * 32)
            directory.mkdir()
            plan = SessionPlan(
                directory, "b" * 64, ("en", "cs"), True,
                local_only=False,
            )
            plan.save()
            before = (directory / "completion.json").read_bytes()
            ui.pending.return_value = [plan]
            ui.refresh_dispatch_status = Mock()
            recorder = Mock()
            recorder.directory = directory
            dispatch = Mock()
            with patch.object(
                flight_ui.FlightRecorder, "from_session", return_value=recorder,
            ) as restore, patch.object(
                flight_ui_lifecycle, "load_dispatch", return_value=dispatch,
            ):
                result = flight_ui.FlightUI.resume_session(ui, plan)

            self.assertEqual(directory, result)
            self.assertEqual(plan, SessionPlan.load(directory))
            self.assertEqual(before, (directory / "completion.json").read_bytes())
            ui.lease.verify.assert_called()
            restore.assert_called_once()
            dispatch_loader = restore.call_args.args[0]
            self.assertEqual(directory, dispatch_loader)
            recorder.pause.assert_called_once_with()
            recorder.start.assert_called_once_with()
            self.assertIs(ui.active_dispatch, dispatch)
            self.assertEqual(directory, ui.active_dispatch_directory)

    def test_resume_refuses_multiple_pending_sessions_without_starting_recorder(self) -> None:
        """Reject ambiguous continuation instead of picking an old session.

        Returns:
            None: A caller-selected plan is insufficient when the current
                binding has more than one unfinished candidate.
        """
        with tempfile.TemporaryDirectory() as temporary:
            host = self._host()
            ui = self._ui(host)
            ui.directory = Path(temporary)
            ui.lease = Mock()
            ui.is_alive = Mock(return_value=False)
            directory = ui.directory / ("a" * 32)
            other_directory = ui.directory / ("c" * 32)
            directory.mkdir()
            other_directory.mkdir()
            plan = SessionPlan(directory, "b" * 64, ("en",), False)
            other = SessionPlan(other_directory, "b" * 64, ("en",), False)
            plan.save()
            other.save()
            ui.pending.return_value = [plan, other]
            with patch.object(flight_ui.FlightRecorder, "from_session") as restore:
                with self.assertRaisesRegex(ValueError, "no longer matches"):
                    flight_ui.FlightUI.resume_session(ui, plan)
            restore.assert_not_called()

    def test_recording_switch_pauses_and_resumes_without_stopping_photos(self) -> None:
        """Apply saved recording choices to the active shared flight session.

        Returns:
            None: Assert durable preferences, recorder gating and photo isolation.
        """
        with tempfile.TemporaryDirectory() as tmp:
            host = self._host()
            host.worker = Mock()
            ui = self._ui(host)
            ui.directory = Path(tmp)
            ui.recorder = Mock()
            ui.plan = SessionPlan(
                Path(tmp) / "shared-session", ui.binding(),
                ("en", "cs", "de", "sv"), True,
            )
            ui.plan.directory.mkdir()
            ui.record_var.get.return_value = False
            self.assertTrue(flight_ui.FlightUI.save_preferences(ui))
            self.assertFalse(FlightPreferences.load(ui.directory).recording)
            ui.recorder.pause.assert_called_once_with()
            self.assertTrue(ui.plan.reports_enabled)
            ui.record_var.get.return_value = True
            self.assertTrue(flight_ui.FlightUI.save_preferences(ui))
            self.assertTrue(FlightPreferences.load(ui.directory).recording)
            ui.recorder.resume.assert_called_once_with()
            host.worker.stop.assert_not_called()
            host.worker.request_drain.assert_not_called()

    def test_report_preferences_preserve_legacy_ui_language(self) -> None:
        """Keep report settings independent of the active app language.

        Returns:
            None: Report saves retain the prior language for older WinApp builds.
        """
        with tempfile.TemporaryDirectory() as tmp:
            host = self._host()
            ui = self._ui(host)
            ui.directory = Path(tmp)
            ui.preferences = FlightPreferences(ui_language="de")
            ui.ui_language.get.return_value = "cs"

            self.assertTrue(ui.save_preferences())
            self.assertTrue(ui.save_preferences())

            self.assertEqual(FlightPreferences.load(ui.directory).ui_language, "de")
            host.refresh_connection_controls.assert_not_called()

    def test_invalid_preferences_restore_switches_without_touching_recorder(self) -> None:
        """Reject reports with no selected language before applying acquisition.

        Returns:
            None: Assert controls return to saved settings and workers stay intact.
        """
        ui = self._ui(self._host())
        ui.recorder = Mock()
        ui.record_var.get.return_value = False
        for variable in ui.language_vars.values():
            variable.get.return_value = False
        with patch.object(flight_ui.messagebox, "showerror"):
            self.assertFalse(flight_ui.FlightUI.save_preferences(ui))
        ui.record_var.set.assert_called_once_with(True)
        for variable in ui.language_vars.values():
            variable.set.assert_called_once_with(True)
        ui.recorder.pause.assert_not_called()
        ui.recorder.resume.assert_not_called()

    def test_finalization_rejects_switch_changes_and_keeps_progress_available(self) -> None:
        """Keep accepted finalization immutable while restoring rejected controls.

        Returns:
            None: Assert no new recorder action during active finalization.
        """
        ui = self._ui(self._host())
        ui.busy.return_value = True
        ui.recorder = Mock()
        self.assertFalse(flight_ui.FlightUI.save_preferences(ui))
        ui.record_var.set.assert_called_once_with(True)
        ui.show_progress.assert_called_once_with()
        ui.recorder.pause.assert_not_called()

    def test_start_session_fails_closed_when_preferences_do_not_save(self) -> None:
        """Require durable preferences before starting any recorder or queue.

        Returns:
            None: Assert a failed save admits no session work.
        """
        host = self._host()
        ui = self._ui(host)
        ui.load_error = ""
        ui.lease = object()
        ui.save_preferences = Mock(return_value=False)
        with self.assertRaises(ValueError):
            flight_ui.FlightUI.start_session(ui)
        ui.save_preferences.assert_called_once_with()
        self.assertIsNone(ui.recorder)
        self.assertIsNone(ui.plan)

    def test_linked_binding_never_falls_back_to_saved_key_after_expiry(self) -> None:
        """Keep the selected gallery's binding when its session is unavailable.

        Returns:
            None: Expiry preserves target ownership or fails closed without it.
        """
        host = self._host()
        ui = self._ui(host)
        host.linking_manager.linked_upload_mode_selected.return_value = True
        host.linking_manager.linked_upload_binding.return_value = 'a' * 64
        host.linking_manager.selected_upload_target.return_value = None
        self.assertEqual('a' * 64, flight_ui.FlightUI.binding(ui))
        host.linking_manager.linked_upload_binding.return_value = None
        with self.assertRaises(ValueError):
            flight_ui.FlightUI.binding(ui)

    def test_linked_flight_report_is_delivered_and_target_bound(self) -> None:
        """Bind linked report delivery to the explicitly selected gallery.

        Returns:
            None: The actual persisted plan requires delivery to that target.
        """
        with tempfile.TemporaryDirectory() as temporary:
            host = self._host()
            ui = self._ui(host)
            ui.directory = Path(temporary)
            ui.lease = object()
            ui.save_preferences = Mock(return_value=True)
            ui.refresh_dispatch_status = Mock()
            host.linking_manager.linked_upload_mode_selected.return_value = True
            target = SimpleNamespace(
                issuer='https://gallery.example/Galerie', gallery_id=7,
                binding=Mock(return_value='b' * 64),
            )
            host.linking_manager.selected_upload_target.return_value = target
            host.linking_manager.linked_upload_binding.return_value = 'b' * 64
            recorder = Mock()
            recorder.directory = ui.directory / 'linked-flight'
            with patch.object(flight_ui_lifecycle, 'FlightRecorder', return_value=recorder):
                directory = flight_ui.FlightUI.start_session(ui)
            plan = SessionPlan.load(directory)
            self.assertEqual('b' * 64, plan.binding)
            self.assertFalse(plan.local_only)
            self.assertNotEqual(connection_binding(host.config.gallery_url,
                                                   host.config.api_key), plan.binding)
            recorder.start.assert_called_once_with()

    def test_linked_finish_never_passes_saved_key_to_report_worker(self) -> None:
        """Keep legacy credentials out of linked finalization and revocation.

        Returns:
            None: A linked finish uses local-only plans and empty credentials.
        """
        host = self._host()
        ui = self._ui(host)
        host.linking_manager.linked_upload_mode_selected.return_value = True
        plan = SessionPlan(Path('linked'), 'c' * 64, ('en',), True, local_only=True)
        ui.pending.return_value = [plan]
        operation = SimpleNamespace(
            wants_revoke=False, local_reports=False, saved_upload=False,
            abandonment=False, start=Mock(), update=Mock(),
        )
        with patch.object(flight_ui_progress, 'FinalizationWorker', return_value=operation) as factory:
            flight_ui.FlightUI.begin(ui, revoke=False)
        self.assertEqual('', factory.call_args.args[1])
        self.assertEqual('', factory.call_args.args[2])
        self.assertTrue(factory.call_args.args[0][0].local_only)
        host.forget_flight_connection.assert_not_called()

    def test_idle_linked_mode_refuses_upload_and_legacy_revoke(self) -> None:
        """Require a running Watcher or explicit legacy revoke authority.

        Returns:
            None: Selecting a linked gallery alone enables neither action.
        """
        host = self._host()
        ui = self._ui(host)
        ui.lease = Mock()
        ui.dialog_owner = Mock(return_value=None)
        host.linking_manager.linked_upload_mode_selected.return_value = True
        host.watched_report_target.return_value = None
        with patch.object(flight_ui.messagebox, 'showinfo') as info, patch.object(
            flight_ui_progress, 'FinalizationWorker',
        ) as factory:
            flight_ui.FlightUI.start_saved_upload(ui, Mock(), Mock())
            flight_ui.FlightUI.begin(ui, revoke=True)
        self.assertEqual(2, info.call_count)
        factory.assert_not_called()
        host.forget_flight_connection.assert_not_called()

    def test_contextual_game_finish_disables_saved_report_preferences(self) -> None:
        """Persist report suppression before the accepted photo queue drains.

        Returns:
            None: Finalization and any later retry see a photo-only plan.
        """
        with tempfile.TemporaryDirectory() as temporary:
            host = self._host()
            ui = self._ui(host)
            host.linking_manager.linked_upload_mode_selected.return_value = True
            directory = Path(temporary)
            plan = SessionPlan(directory, 'c' * 64, ('en',), True, local_only=True)
            plan.save()
            ui.pending.return_value = [plan]
            operation = SimpleNamespace(
                wants_revoke=False, local_reports=False, saved_upload=False,
                abandonment=False, start=Mock(), update=Mock(),
            )
            with patch.object(flight_ui_progress, 'FinalizationWorker', return_value=operation) as factory:
                flight_ui.FlightUI.begin(ui, photos_only=True)
            self.assertFalse(factory.call_args.args[0][0].reports_enabled)
            self.assertFalse(SessionPlan.load(directory).reports_enabled)

    def test_interrupted_linked_session_can_close_locally_after_restart(self) -> None:
        """Resolve a retained Watcher queue without any live upload credential.

        Returns:
            None: The same bound plan can become idle, preserving the pending
                file, queue evidence and unrelated saved legacy connection.
        """
        with tempfile.TemporaryDirectory() as temporary:
            host = self._host()
            host.linking_manager.linked_upload_mode_selected.return_value = True
            host.linking_manager.linked_upload_binding.return_value = 'd' * 64
            ui = self._ui(host)
            ui.directory = Path(temporary)
            ui.binding = flight_ui.FlightUI.binding.__get__(ui)
            ui.pending = flight_ui.FlightUI.pending.__get__(ui)
            directory = ui.directory / 'interrupted'
            directory.mkdir()
            source = ui.directory / 'original.jpg'
            source.write_bytes(b'original')
            plan = SessionPlan(directory, ui.binding(), ('en',), False, local_only=True)
            plan.save()
            manifest = directory / 'watch-drain.json'
            flight_ui.atomic_write_json(manifest, {
                'schema_version': 1, 'frozen': True, 'pending': [str(source)],
            })
            pending_read = ui.pending
            ui.pending = Mock(wraps=pending_read)
            self.assertEqual('unverified', ui.session_state())
            ui.pending.assert_not_called()
            self.assertEqual('pending', ui.session_state(inspect=True))
            ui.pending.assert_called_once_with(binding='d' * 64)
            with (
                patch.object(flight_ui.messagebox, 'askyesno', return_value=True),
                patch.object(flight_workflow.FinalizationWorker, 'start',
                             flight_workflow.FinalizationWorker.run),
            ):
                ui.abandon()
            self.assertEqual('completed', ui.operation.snapshot().phase)
            ui.tick()
            self.assertEqual('idle', ui.session_state(inspect=True))
            self.assertTrue(SessionPlan.load(directory).abandoned)
            self.assertEqual([str(source)], flight_ui.read_document(manifest)['pending'])
            self.assertEqual(b'original', source.read_bytes())
            self.assertEqual('test-key', host.config.api_key)
            ui.resume_photos.assert_not_called()
            host.forget_flight_connection.assert_not_called()

    def test_corrupt_recovery_state_refuses_new_session(self) -> None:
        """Fail closed when a durable plan cannot be safely recovered.

        Returns:
            None: Assert admission is denied and a warning is queued.
        """
        host = self._host()
        ui = self._ui(host)
        ui.pending.side_effect = ValueError("flight state needs recovery")
        admitted = flight_ui.FlightUI.can_start(ui)
        self.assertFalse(admitted)
        self.assertEqual(host.events.get_nowait()[0], "warning")

    def test_stop_stops_watcher_and_utc_but_leaves_ai_and_manual_alone(self) -> None:
        """Keep ordinary Stop within watcher and accepted-photo ownership.

        Returns:
            None: Assert recorder/watcher Stop while AI/import workers continue.
        """
        host = self._host()
        ui = self._ui(host)
        watcher = Mock()
        watcher.is_alive.return_value = True
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        plan = SessionPlan(
            Path(temporary.name) / "flight", ui.binding(), ("en",), False,
        )
        plan.directory.mkdir()
        manifest = plan.directory / "watch-drain.json"
        manifest.write_text("{}", encoding="utf-8")
        watcher.drain_manifest = manifest
        ui.pending.return_value = [plan]
        host.worker = watcher
        host.utc_sync.is_alive.return_value = True
        host.manual_worker = Mock()
        host.manual_worker.is_alive.return_value = True
        host.ai_worker = Mock()
        host.ai_worker.is_alive.return_value = True
        host.preflight_worker = Mock()
        host.preflight_worker.is_alive.return_value = True
        operation = SimpleNamespace(wants_revoke=False, local_reports=False,
                                    saved_upload=False, abandonment=False,
                                    start=Mock(), update=Mock())
        with patch.object(
            flight_ui_progress, "FinalizationWorker", return_value=operation
        ) as worker_factory:
            flight_ui.FlightUI.begin(ui, revoke=False)
            self.assertFalse(watcher.request_drain.called)
            cutoff_wait = worker_factory.call_args.args[3]
            cutoff_arrived = threading.Event()
            release_cutoff = threading.Event()
            drain_thread_ids: list[int] = []

            def hold_cutoff_on_worker_thread() -> None:
                """Hold the exact durable cutoff until the fixture releases it.

                Returns:
                    None: The caller observes a held journal operation.
                """
                drain_thread_ids.append(threading.get_ident())
                cutoff_arrived.set()
                release_cutoff.wait(EVENT_WAIT_SECONDS)

            watcher.request_drain.side_effect = hold_cutoff_on_worker_thread
            with patch.object(
                flight_ui_progress, "read_document",
                return_value={"cutoff": 1.0, "frozen": True},
            ):
                cutoff_thread = threading.Thread(
                    target=cutoff_wait,
                    args=(threading.Event(), time.monotonic() + EVENT_WAIT_SECONDS),
                )
                cutoff_thread.start()
                self.assertTrue(cutoff_arrived.wait(EVENT_WAIT_SECONDS))
                self.assertNotEqual(threading.get_ident(), drain_thread_ids[0])
                release_cutoff.set()
                cutoff_thread.join(EVENT_WAIT_SECONDS)
                self.assertFalse(cutoff_thread.is_alive())
        host.utc_sync.stop.assert_called_once()
        ui.stop.assert_called_once()
        watcher.request_drain.assert_called_once()
        host.ai_worker.stop.assert_not_called()
        host.preflight_worker.stop.assert_not_called()
        host.manual_worker.stop.assert_not_called()
        host.manual_worker.resume.assert_not_called()
        self.assertFalse(worker_factory.call_args.args[-1])
        operation.start.assert_called_once()
        ui.wait_for_workers.assert_called_once()
        ui.submit_revoke.assert_not_called()


    def test_revoke_guard_does_not_interrupt_existing_producers(self) -> None:
        """Refuse linked-mode Revoke before changing authenticated ownership.

        Returns:
            None: Existing producers remain uninterrupted by blocked revocation.
        """
        host = self._host()
        host.linking_manager.linked_upload_mode_selected.return_value = True
        ui = self._ui(host)
        watcher = Mock()
        watcher.is_alive.return_value = True
        watcher.request_drain = Mock()
        host.worker = watcher
        host.manual_worker = Mock()
        host.manual_worker.is_alive.return_value = True
        host.ai_worker = Mock()
        host.ai_worker.is_alive.return_value = True
        host.preflight_worker = Mock()
        host.preflight_worker.is_alive.return_value = True
        with (
            patch.object(flight_ui.messagebox, "askyesno") as confirm,
            patch.object(flight_ui.messagebox, "showinfo") as notice,
            patch.object(flight_ui_progress, "FinalizationWorker") as worker_factory,
        ):
            flight_ui.FlightUI.begin(ui, revoke=True)
        notice.assert_called_once()
        confirm.assert_not_called()
        worker_factory.assert_not_called()
        watcher.request_drain.assert_not_called()
        host.ai_worker.stop.assert_not_called()
        host.preflight_worker.stop.assert_not_called()
        host.manual_worker.resume.assert_not_called()
        self.assertFalse(host.ai_worker_stop_requested)
        self.assertFalse(host.api_key_revoke_running)
        ui.wait_for_workers.assert_not_called()
        ui.submit_revoke.assert_not_called()
        ui.revoke_transport.assert_not_called()

    def test_revoke_transport_uses_captured_fence_until_gui_acknowledges_cleanup(self) -> None:
        """Retain exact revoke work until positive transport and local cleanup.

        Returns:
            None: The worker queues itself after checkpointed confirmation and
                reaches completion only after the GUI cleanup acknowledgement.
        """
        host = self._host()
        ui = self._ui(host)
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        profile = Path(temporary.name)
        host.job_store = JobStateStore(profile / "upload_state.json")
        ui.import_bindings = ImportBindings(profile / "flights")
        config_generation = object()
        host.config._snapshot_token = config_generation
        work = Mock()
        work.kind = "legacy_revoke"
        owner = Mock()
        owner.acquire.return_value = work
        ui.submit_revoke = flight_ui.FlightUI.submit_revoke.__get__(
            ui, flight_ui.FlightUI,
        )

        def confirm_request(
            upload_url: str, api_key: str, *, before_request: Callable[[], None],
        ) -> dict[str, object]:
            """Run the supplied work fence before simulating server success.

            Args:
                upload_url (str): Captured endpoint from the worker.
                api_key (str): Captured credential from the worker.
                before_request (Callable[[], None]): Exact work checkpoint.

            Returns:
                dict[str, object]: Positive revoke acknowledgement.
            """
            self.assertEqual(host.config.gallery_url, upload_url)
            self.assertEqual(host.config.api_key, api_key)
            self.assertEqual(1, work.checkpoint.call_count)
            before_request()
            self.assertEqual(2, work.checkpoint.call_count)
            return {"ok": True, "action": "revoke"}

        ui.revoke_transport.side_effect = confirm_request
        worker = flight_workflow.FinalizationWorker(
            [], host.config.gallery_url, host.config.api_key,
            Mock(), ui.submit_revoke, True,
            gui_admission=(owner, object()), require_gui_admission=True,
            config_generation=config_generation,
        )
        ui.operation = worker
        worker.start()
        worker.join(EVENT_WAIT_SECONDS)
        self.assertFalse(worker.is_alive())
        ui.revoke_transport.assert_called_once()
        self.assertEqual(2, work.checkpoint.call_count)
        work.close.assert_not_called()
        event = host.events.get_nowait()
        self.assertEqual("api_key_revoked", event["kind"])
        self.assertIs(worker, event["payload"]["operation"])
        progress = worker.snapshot()
        self.assertEqual("saving_key", progress.phase)
        self.assertLess(progress.done, progress.total)
        self.assertEqual("test-key", host.config.api_key)

        worker.confirm_local_cleanup("fixture persistence failure", retryable=True)
        self.assertTrue(worker.local_cleanup_pending)
        self.assertEqual("fixture persistence failure", worker.snapshot().error)
        work.close.assert_not_called()
        ui.revoked()
        self.assertEqual("completed", worker.snapshot().phase)
        self.assertFalse(worker.local_cleanup_pending)
        self.assertEqual(worker.snapshot().total, worker.snapshot().done)
        work.close.assert_called_once_with()

    def test_revoke_transport_refuses_unconfirmed_response_and_foreign_thread(self) -> None:
        """Retain the key unless the exact worker thread gets a valid response.

        Returns:
            None: Invalid response fails the worker; a caller on Tk cannot send.
        """
        host = self._host()
        ui = self._ui(host)
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        profile = Path(temporary.name)
        host.job_store = JobStateStore(profile / "upload_state.json")
        ui.import_bindings = ImportBindings(profile / "flights")
        config_generation = object()
        host.config._snapshot_token = config_generation
        work = Mock()
        work.kind = "legacy_revoke"
        owner = Mock()
        owner.acquire.return_value = work
        ui.submit_revoke = flight_ui.FlightUI.submit_revoke.__get__(
            ui, flight_ui.FlightUI,
        )
        ui.revoke_transport.return_value = {"ok": True, "action": "upload"}
        worker = flight_workflow.FinalizationWorker(
            [], host.config.gallery_url, host.config.api_key,
            Mock(), ui.submit_revoke, True,
            gui_admission=(owner, object()), require_gui_admission=True,
            config_generation=config_generation,
        )
        ui.operation = worker
        worker.start()
        worker.join(EVENT_WAIT_SECONDS)
        self.assertFalse(worker.is_alive())
        self.assertEqual("error", worker.snapshot().phase)
        self.assertFalse(worker.server_revocation_confirmed)
        work.close.assert_called_once_with()
        self.assertTrue(host.events.empty())
        self.assertEqual("test-key", host.config.api_key)

    def test_legacy_revoke_refuses_while_profile_upload_owner_is_held(self) -> None:
        """Keep remote revocation behind the shared physical upload lease.

        Returns:
            None: A concurrent Import or Watcher owner prevents the HTTP request
                and leaves the operation's captured key unrevoked.
        """
        host = self._host()
        ui = self._ui(host)
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        profile = Path(temporary.name)
        host.job_store = JobStateStore(profile / "upload_state.json")
        ui.import_bindings = ImportBindings(profile / "flights")
        config_generation = object()
        host.config._snapshot_token = config_generation
        pipeline = UploadPipelineLease(profile)
        pipeline.acquire()
        self.addCleanup(pipeline.release)
        work = Mock()
        work.kind = "legacy_revoke"
        owner = Mock()
        owner.acquire.return_value = work
        ui.submit_revoke = flight_ui.FlightUI.submit_revoke.__get__(
            ui, flight_ui.FlightUI,
        )
        worker = flight_workflow.FinalizationWorker(
            [], host.config.gallery_url, host.config.api_key,
            Mock(), ui.submit_revoke, True,
            gui_admission=(owner, object()), require_gui_admission=True,
            config_generation=config_generation,
        )
        ui.operation = worker
        worker.start()
        worker.join(EVENT_WAIT_SECONDS)
        self.assertFalse(worker.is_alive())
        ui.revoke_transport.assert_not_called()
        self.assertEqual("error", worker.snapshot().phase)
        self.assertIn("Another upload is using this profile", worker.snapshot().error)
        self.assertEqual("test-key", host.config.api_key)

        foreign_work = Mock()
        foreign_work.kind = "legacy_revoke"
        foreign = flight_workflow.FinalizationWorker(
            [], host.config.gallery_url, host.config.api_key,
            Mock(), Mock(), True,
        )
        foreign._gui_work = foreign_work
        foreign.server_request_sent = True
        ui.operation = foreign
        ui.revoke_transport.reset_mock()
        with self.assertRaises(RuntimeError):
            ui.submit_revoke()
        ui.revoke_transport.assert_not_called()
        self.assertTrue(host.events.empty())
        self.assertEqual("test-key", host.config.api_key)

    def test_revoke_wait_adapter_observes_all_authenticated_blockers(self) -> None:
        """Wait for current auth blockers only when final revoke is requested.

        Returns:
            None: Assert Revoke waits and ordinary Stop omits auth blockers.
        """
        host = self._host()
        ui = self._ui(host)
        ui.operation = SimpleNamespace(
            wants_revoke=True,
            local_reports=False,
            saved_upload=False,
            plans=[],
            update=Mock(),
        )
        host.api_key_request_blockers.side_effect = [["manual upload"], []]
        cancel = threading.Event()
        flight_ui.FlightUI.wait_for_workers(
            ui,
            cancel,
            time.monotonic() + flight_workflow.FINALIZATION_DRAIN_SECONDS,
        )
        self.assertEqual(host.api_key_request_blockers.call_count, 2)

        host.api_key_request_blockers.reset_mock()
        ui.operation.wants_revoke = False
        flight_ui.FlightUI.wait_for_workers(
            ui,
            cancel,
            time.monotonic() + flight_workflow.FINALIZATION_DRAIN_SECONDS,
        )
        host.api_key_request_blockers.assert_not_called()

    def test_continue_uses_the_saved_gallery_before_opening_the_picker(self) -> None:
        """Recover a restarted Watcher with the original scoped gallery.

        Returns:
            None: Coalesces clicks, leaves failed work pending, and admits
                explicit Continue once after a fresh verification.
        """
        host = self._host()
        ui = self._ui(host)
        host.linking_manager.linked_upload_mode_selected.return_value = True
        binding = connection_binding('https://gallery.test/api', 'fixture')
        host.linking_manager.linked_upload_binding.return_value = binding
        ui.binding = flight_ui.FlightUI.binding.__get__(ui, flight_ui.FlightUI)
        host.restore_capture_upload_target = Mock()
        ui.show_recovery = Mock()
        ui.begin = Mock()

        ui.continue_watch()
        ui.continue_watch()
        host.restore_capture_upload_target.assert_called_once()
        self.assertEqual(binding, host.restore_capture_upload_target.call_args.args[0])
        verification = host.restore_capture_upload_target.call_args.args[1]
        verification(False)
        host.reconnect_upload_gallery.assert_called_once_with()
        ui.begin.assert_not_called()

        ui.continue_watch()
        retry = host.restore_capture_upload_target.call_args.args[1]
        verification(True)
        ui.begin.assert_not_called()
        retry(True)
        retry(True)
        ui.begin.assert_called_once_with(
            automatic=True, explicit_retry=True, continue_pending=True,
        )

    def test_retained_capture_summary_reads_saved_work_passively(self) -> None:
        """Show a saved queue head without starting a worker or changing data.

        Returns:
            None: A restart with no worker can inspect the next retained
                capture and prepare its exact plan for explicit closure.
        """
        host = self._host()
        ui = self._ui(host)
        ui.show_progress = Mock()
        ui.pending = flight_ui.FlightUI.pending.__get__(ui, flight_ui.FlightUI)
        with tempfile.TemporaryDirectory() as directory:
            ui.directory = Path(directory)
            session = ui.directory / 'fixture-session'
            session.mkdir()
            plan = SessionPlan(session, ui.binding(), (), False)
            plan.save()
            journal = session / 'watch-drain.json'
            # A legacy journal projects paths in its saved pending list.
            flight_ui.atomic_write_json(journal, {
                'schema_version': 1, 'pending': [str(session / 'pending.png')],
            })
            before = journal.read_bytes()
            with patch.object(flight_ui.threading, 'Thread') as worker:
                ui.show_recovery()
                ui.show_recovery()
                worker.assert_called_once()
                read = worker.call_args.kwargs['target']
            read()
            ui._accept_retained_capture()
            capture = ui._retained_capture
            self.assertIsNotNone(capture)
            self.assertEqual(plan, capture.plan)
            self.assertEqual(1, capture.photo_count)
            self.assertEqual('pending.png', capture.head_name)
            self.assertEqual(before, journal.read_bytes())
            self.assertFalse(SessionPlan.load(session).completed)

    def test_unavailable_capture_target_keeps_the_original_queue_pending(self) -> None:
        """Keep recoverable work when its original authority is unavailable.

        Returns:
            None: Off-Tk discovery leaves persisted bytes unchanged, without
                prompting for local retention or creating a terminal operation.
        """
        with tempfile.TemporaryDirectory() as directory:
            host = self._host()
            ui = self._ui(host)
            ui.directory = Path(directory)
            binding = ui.binding()
            folder = ui.directory / 'owned-capture'
            folder.mkdir()
            plan = SessionPlan(directory=folder, binding=binding, languages=(), reports_enabled=False)
            plan.save()
            before = {path.name: path.read_bytes() for path in folder.iterdir()}
            host.force_finish_flight = Mock()
            host.restore_capture_upload_target = Mock(side_effect=lambda _binding, callback: callback(False))
            with patch.object(flight_ui.messagebox, 'askyesno') as confirm:
                ui._recover_capture()
                worker = ui._capture_recovery_worker
                worker.join(EVENT_WAIT_SECONDS)
                self.assertFalse(worker.is_alive())
                self.assertIsNone(ui.operation)
                ui._accept_capture_recovery()
                self.assertIsNone(ui.operation)
                self.assertFalse(ui._force_finish_pending)
                ui.detail_var.set.assert_called_with('capture_recovery_paused')
            confirm.assert_not_called()
            host.restore_capture_upload_target.assert_called_once()
            host.force_finish_flight.assert_not_called()
            self.assertEqual(
                before, {path.name: path.read_bytes() for path in folder.iterdir()},
            )

    def test_same_target_restoration_retries_completion_without_prompting(self) -> None:
        """Prefer an existing approved upload target before retaining files.

        Returns:
            None: A verified same-target result starts one automatic completion
                attempt and does not invoke local abandonment or browser approval.
        """
        host = self._host()
        ui = self._ui(host)
        ui.begin = Mock()
        host.restore_capture_upload_target = Mock(side_effect=lambda _binding, callback: callback(True))
        host.force_finish_flight = Mock()
        ui._capture_recovery_results.put((ui._progress_generation, None, ui.binding(), ()))
        # A genuine pending plan distinguishes restoration from the no-work path.
        plan = SessionPlan(directory=ui.directory / 'pending', binding=ui.binding(), languages=(), reports_enabled=False)
        ui._capture_recovery_results.get_nowait()
        ui._capture_recovery_results.put((ui._progress_generation, None, ui.binding(), (plan,)))
        ui._accept_capture_recovery()
        ui.begin.assert_called_once_with(automatic=True, explicit_retry=True)
        host.force_finish_flight.assert_not_called()

    def test_capture_restoration_coalesces_and_leaves_failed_recovery_paused(self) -> None:
        """Keep one restore attempt and leave the queue intact on failure.

        Returns:
            None: Reopening progress cannot duplicate recovery. An unavailable
                target leaves the queue paused until the user continues.
        """
        host = self._host()
        ui = self._ui(host)
        callbacks: list[Callable[[bool], None]] = []
        host.restore_capture_upload_target = Mock(
            side_effect=lambda _binding, callback: callbacks.append(callback),
        )
        host.force_finish_flight = Mock()
        plan = SessionPlan(ui.directory / 'pending', ui.binding(), (), False)
        ui._capture_recovery_results.put((ui._progress_generation, None, ui.binding(), (plan,)))
        ui._accept_capture_recovery()
        self.assertTrue(ui._capture_recovery_restore_pending)
        ui._recover_capture()
        self.assertIsNone(ui._capture_recovery_worker)
        host.restore_capture_upload_target.assert_called_once()
        callbacks.pop()(False)
        self.assertIsNone(ui.operation)
        self.assertIsNone(ui._capture_recovery_retry_at)
        self.assertFalse(ui._force_finish_pending)
        ui.detail_var.set.assert_called_with('capture_recovery_paused')
        host.force_finish_flight.assert_not_called()

    def test_stale_capture_recovery_cannot_touch_a_new_operation_or_target(self) -> None:
        """Fence old local/network recovery results by operation and target.

        Returns:
            None: A newer operation or changed binding discards the old result
                without remote dispatch, local publication or a dialog.
        """
        host = self._host()
        ui = self._ui(host)
        host.force_finish_flight = Mock()
        host.restore_capture_upload_target = Mock()
        plan = SessionPlan(directory=ui.directory / 'pending', binding=ui.binding(), languages=(), reports_enabled=False)
        ui._capture_recovery_results.put((ui._progress_generation, None, ui.binding(), (plan,)))
        current = object()
        ui.operation = current
        ui._accept_capture_recovery()
        self.assertIs(current, ui.operation)
        ui.operation = None
        ui._capture_recovery_results.put((ui._progress_generation, None, 'changed-binding', (plan,)))
        ui._accept_capture_recovery()
        host.restore_capture_upload_target.assert_not_called()
        host.force_finish_flight.assert_not_called()
        callbacks: list[Callable[[bool], None]] = []
        host.restore_capture_upload_target.side_effect = lambda _binding, callback: callbacks.append(callback)
        ui.begin = Mock()
        ui._capture_recovery_results.put((ui._progress_generation, None, ui.binding(), (plan,)))
        ui._accept_capture_recovery()
        self.assertEqual(1, len(callbacks))
        # Starting/resuming another capture advances the generation even when
        # its gallery binding and absence of a Finish worker remain identical.
        ui._progress_generation += 1
        callbacks.pop()(True)
        ui.begin.assert_not_called()
        host.force_finish_flight.assert_not_called()

    def test_force_finish_waits_for_durable_result_and_clears_only_matching_operation(self) -> None:
        """Resolve logical Finish only after the host's durable result.

        Returns:
            None: Pending publication leaves Finish busy; accepted publication
                releases only its matching operation and preserves transport wording.
        """
        callbacks: list[Callable[[str], None]] = []
        cancel = threading.Event()
        operation = SimpleNamespace(cancel=cancel)
        status: list[str] = []
        details: list[str] = []
        withdrawn: list[bool] = []
        ui = SimpleNamespace(
            host=SimpleNamespace(
                force_finish_flight=lambda on_result: callbacks.append(on_result) or True,
                status_var=SimpleNamespace(set=status.append),
            ),
            operation=operation,
            automatic_operation=operation,
            _progress_generation=4,
            _preparing_progress=False,
            detail_var=SimpleNamespace(set=details.append),
            text=lambda key: key,
            refresh_progress_actions=Mock(),
            dialog=SimpleNamespace(
                winfo_exists=lambda: True,
                withdraw=lambda: withdrawn.append(True),
            ),
        )

        flight_ui.FlightUI.force_finish(ui)
        self.assertTrue(ui._force_finish_pending)
        self.assertEqual("force_finish_saving", details[-1])
        self.assertEqual([], withdrawn)
        callbacks[0]("pending_transport")

        self.assertFalse(ui._force_finish_pending)
        self.assertTrue(cancel.is_set())
        self.assertIsNone(ui.operation)
        self.assertIsNone(ui.automatic_operation)
        self.assertFalse(flight_ui.FlightUI.busy(ui))
        self.assertEqual("force_finish_transport_active", status[-1])
        self.assertEqual([True], withdrawn)

    def test_force_finish_late_callback_cannot_clear_a_new_operation(self) -> None:
        """Ignore a durable result from a progress generation already replaced.

        Returns:
            None: A stale result cannot cancel or hide the new operation's UI.
        """
        callbacks: list[Callable[[str], None]] = []
        old_cancel = threading.Event()
        old_operation = SimpleNamespace(cancel=old_cancel)
        new_operation = SimpleNamespace(cancel=threading.Event())
        status: list[str] = []
        withdrawn: list[bool] = []
        ui = SimpleNamespace(
            host=SimpleNamespace(
                force_finish_flight=lambda on_result: callbacks.append(on_result) or True,
                status_var=SimpleNamespace(set=status.append),
            ),
            operation=old_operation,
            automatic_operation=old_operation,
            _progress_generation=8,
            _preparing_progress=False,
            detail_var=SimpleNamespace(set=Mock()),
            text=lambda key: key,
            refresh_progress_actions=Mock(),
            dialog=SimpleNamespace(
                winfo_exists=lambda: True,
                withdraw=lambda: withdrawn.append(True),
            ),
        )
        flight_ui.FlightUI.force_finish(ui)
        ui.operation = new_operation
        ui._progress_generation += 1
        callbacks[0]("persisted")

        self.assertFalse(old_cancel.is_set())
        self.assertIs(ui.operation, new_operation)
        self.assertEqual([], status)
        self.assertEqual([], withdrawn)

    def test_empty_finish_ignores_an_unrelated_live_watcher(self) -> None:
        """Do not wait for the app-wide producer without a captured queue.

        Returns:
            None: An empty Finish completes its drain independently of an
                unrelated live Watcher with a different durable manifest.
        """
        with tempfile.TemporaryDirectory() as temporary:
            unrelated = Path(temporary) / "other" / "watch-drain.json"
            unrelated.parent.mkdir()
            ui = self._ui(self._host())
            ui.operation = SimpleNamespace(
                wants_revoke=False, plans=[], update=Mock(),
            )
            ui.host.worker = SimpleNamespace(
                is_alive=Mock(return_value=True), drain_manifest=unrelated,
            )
            flight_ui.FlightUI.wait_for_workers(
                ui, threading.Event(), time.monotonic(),
            )
            ui.host.worker.is_alive.assert_not_called()

    def test_photo_only_finish_does_not_wait_for_retired_recorder_or_utc(self) -> None:
        """Keep unrelated recorder and UTC owners out of a photo-only drain.

        Returns:
            None: Finish returns while both exact physical owners remain held,
                then the fixture releases and joins those owners explicitly.
        """
        recorder_entered = threading.Event()
        utc_entered = threading.Event()
        release = threading.Event()

        def hold_physical_owner(entered: threading.Event) -> None:
            """Hold one independent native reader until the fixture releases it.

            Args:
                entered (threading.Event): Signals this owner's physical entry.
            Returns:
                None: Signals entry and waits for explicit cleanup release.
            """
            entered.set()
            if not release.wait(EVENT_WAIT_SECONDS):
                raise TimeoutError("Held independent owner was not released.")

        recorder = threading.Thread(
            target=hold_physical_owner, args=(recorder_entered,), daemon=True,
        )
        recorder.directory = Path("photo-only-session")
        utc = threading.Thread(
            target=hold_physical_owner, args=(utc_entered,), daemon=True,
        )
        recorder.start()
        utc.start()
        try:
            self.assertTrue(recorder_entered.wait(EVENT_WAIT_SECONDS))
            self.assertTrue(utc_entered.wait(EVENT_WAIT_SECONDS))
            ui = self._ui(self._host())
            plan = SessionPlan(
                Path("photo-only-session"), "b" * 64, (), False,
            )
            ui.operation = SimpleNamespace(
                wants_revoke=False, plans=[plan], update=Mock(),
            )
            ui.recorder = recorder
            ui.host.utc_sync = utc
            flight_ui_progress.ProgressMixin.wait_for_workers(
                ui, threading.Event(), time.monotonic(),
            )
            self.assertTrue(recorder.is_alive())
            self.assertTrue(utc.is_alive())
            report_plan = SessionPlan(
                Path("photo-only-session"), "b" * 64, ("en",), True,
            )
            ui.operation.plans = [report_plan]
            with self.assertRaises(TimeoutError):
                flight_ui_progress.ProgressMixin.wait_for_workers(
                    ui, threading.Event(), time.monotonic(),
                )
            self.assertTrue(recorder.is_alive())
        finally:
            release.set()
            recorder.join(EVENT_WAIT_SECONDS)
            utc.join(EVENT_WAIT_SECONDS)

    def test_tk_photo_only_finish_and_import_activity_ignore_held_recorder_close(self) -> None:
        """Keep the Tk Finish owner independent from recorder close release.

        Returns:
            None: The exact FlightRecorder stays in its native-close retry while
                photo-only Finish, durable local Import and Activity succeed.
        """
        with tempfile.TemporaryDirectory() as temporary:
            profile = Path(temporary)
            flights = profile / 'flights'
            flights.mkdir()
            source = profile / 'import-source.jpg'
            source.write_bytes(b'local import fixture')
            close_entered = threading.Event()
            release_close = threading.Event()

            class HeldRecorderClient:
                """Stub only the provider-owned native close boundary."""

                def stop(self) -> None:
                    """Hold SimConnect release until independent work finishes.

                    Returns:
                        None: Releases when the test opens the barrier.
                    Raises:
                        TimeoutError: The explicit release did not arrive.
                    """
                    close_entered.set()
                    if not release_close.wait(EVENT_WAIT_SECONDS):
                        raise TimeoutError('Held recorder close was not released.')

            recorder = FlightRecorder(
                flights, 'fixture gallery', '', lambda _level, _message: None,
            )
            recorder.stop()
            plan = SessionPlan(recorder.directory, 'b' * 64, (), False)
            ui = self._ui(self._host())
            ui.recorder = recorder
            ui.operation = SimpleNamespace(
                plans=[plan], wants_revoke=False, update=Mock(),
            )
            state_path = profile / 'upload_state.json'
            store = JobStateStore(state_path)
            client = HeldRecorderClient()

            with patch.object(
                flight_recorder_module, 'SimConnectFlightClient',
                return_value=client,
            ):
                recorder.start()
                try:
                    self.assertTrue(close_entered.wait(EVENT_WAIT_SECONDS))
                    self.assertTrue(recorder.is_alive())
                    self.assertFalse(recorder.completed)

                    # This is the same worker barrier used by Tk Finish. A
                    # no-report plan has no dependency on the retired recorder.
                    flight_ui_progress.ProgressMixin.wait_for_workers(
                        ui, threading.Event(),
                        time.monotonic() + EVENT_WAIT_SECONDS,
                    )
                    self.assertTrue(recorder.is_alive())

                    job = ImportJob.create('files', str(source), 'fixture gallery')
                    job.items = [ImportItem.create(source)]
                    store.save_job(job)
                    saved_job = JobStateStore(state_path, read_only=True).get_job(job.id)
                    self.assertIsNotNone(saved_job)
                    assert saved_job is not None
                    self.assertEqual('discovered', saved_job.items[0].state)
                    self.assertEqual(0, saved_job.items[0].attempt_count)
                    self.assertFalse(saved_job.items[0].server_result)

                    writer = ActivityWriter(store)
                    event = ActivityEvent(
                        level='info', message='held recorder Activity fixture',
                        operation='system',
                    )
                    try:
                        self.assertTrue(writer.submit(event))
                    finally:
                        self.assertTrue(writer.close(EVENT_WAIT_SECONDS))
                    self.assertTrue(any(
                        row.message == event.message
                        for row in JobStateStore(
                            state_path, read_only=True,
                        ).list_events()
                    ))
                    self.assertTrue(recorder.is_alive())
                finally:
                    release_close.set()
                    recorder.join(EVENT_WAIT_SECONDS)

            self.assertFalse(recorder.is_alive())
            self.assertTrue(recorder.completed)

    def test_empty_exact_watcher_waits_for_cutoff_scan_completion(self) -> None:
        """Keep an exact captured Watcher blocked until scan completion persists.

        Returns:
            None: An empty but unfrozen queue remains an honest bounded blocker.
        """
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary) / "session"
            directory.mkdir()
            queue_path = directory / "watch-drain.json"
            queue_path.write_text(
                '{"frozen":false,"cutoff":0,"completed":false,"pending":[]}',
                encoding="utf-8",
            )
            ui = self._ui(self._host())
            ui.operation = SimpleNamespace(
                wants_revoke=False,
                plans=[SimpleNamespace(directory=directory, abandoned=False)],
                update=Mock(),
            )
            ui.host.worker = SimpleNamespace(
                is_alive=Mock(return_value=True), drain_manifest=queue_path,
            )
            with self.assertRaises(TimeoutError):
                flight_ui.FlightUI.wait_for_workers(
                    ui, threading.Event(), time.monotonic(),
                )

    def test_session_state_separates_durable_force_finish_from_live_transport(self) -> None:
        """Project durable Finish separately from active and unknown transports.

        Returns:
            None: A force-finished queue is no longer active capture, while a
                still-owned transport remains blocked and visible as pending.
        """
        with tempfile.TemporaryDirectory() as temporary:
            cases = (
                (False, "active"),
                (True, "blocked"),
            )
            for index, (force_finished, expected) in enumerate(cases):
                ui = self._ui(self._host())
                ui.directory = Path(temporary) / str(index)
                ui.directory.mkdir()
                transport = threading.Event()
                transport.set() if force_finished else None
                ui.host.worker = SimpleNamespace(
                    is_alive=lambda: True,
                    _queue=SimpleNamespace(force_finished=force_finished),
                    _transport_active=transport,
                    _pending_transport=None,
                    _force_finish_requested=threading.Event(),
                )
                if not force_finished:
                    ui.host.worker._force_finish_requested.set()
                self.assertEqual(expected, flight_ui.FlightUI.session_state(ui))
                ui.pending.assert_not_called()

            ui = self._ui(self._host())
            ui.directory = Path(temporary) / "completed"
            ui.directory.mkdir()
            ui.host.worker = SimpleNamespace(
                is_alive=lambda: True,
                _queue=SimpleNamespace(force_finished=True),
                _transport_active=threading.Event(),
                _pending_transport=None,
            )
            ui.pending = Mock(return_value=[])
            self.assertEqual("unverified", flight_ui.FlightUI.session_state(ui))
            ui.pending.assert_not_called()
            self.assertEqual("idle", flight_ui.FlightUI.session_state(
                ui, inspect=True,
            ))
            ui.pending.assert_called_once_with(binding=ui.binding())

    def test_late_revoke_join_runs_a_second_final_wait(self) -> None:
        """Recheck auth workers when Revoke joins an already draining Stop.

        Returns:
            None: Assert the late consent path re-enters the adapter drain.
        """
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary) / "flight-late-revoke"
            directory.mkdir()
            plan = SessionPlan(
                directory=directory,
                binding=connection_binding("https://gallery.test/api", "test-key"),
                languages=("en",),
                reports_enabled=True,
            )
            host = self._host()
            ui = self._ui(host)
            ui.pending = Mock(return_value=[plan])
            ui.wait_for_workers = flight_ui.FlightUI.wait_for_workers.__get__(
                ui, flight_ui.FlightUI
            )
            entered = threading.Event()
            release = threading.Event()

            def delayed_analysis(path: Path) -> SimpleNamespace:
                """Hold analysis so explicit Revoke joins after the first drain.

                Args:
                    path (Path): Session directory supplied by finalization.

                Returns:
                    SimpleNamespace: Empty analysis after the join is registered.
                """
                entered.set()
                if not release.wait(EVENT_WAIT_SECONDS):
                    raise TimeoutError("late-join analysis timed out")
                return SimpleNamespace(samples=[], landings=[])

            revoke = Mock()
            worker = flight_workflow.FinalizationWorker(
                [plan],
                "https://gallery.test/api",
                "test-key",
                ui.wait_for_workers,
                revoke,
                False,
            )
            ui.operation = worker
            with patch.object(
                flight_workflow, "analyze_session", side_effect=delayed_analysis
            ):
                worker.start()
                self.assertTrue(entered.wait(EVENT_WAIT_SECONDS))
                self.assertTrue(worker.request_revoke())
                release.set()
                worker.join(EVENT_WAIT_SECONDS)
            self.assertFalse(worker.is_alive())
            self.assertTrue(plan.completed)
            revoke.assert_called_once()
            self.assertGreaterEqual(
                host.api_key_request_blockers.call_count,
                1,
            )

    def test_unknown_eta_uses_activity_animation_without_percent_guess(self) -> None:
        """Show unknown ETA and animate only the indeterminate activity bar.

        Returns:
            None: Assert unknown duration never becomes a percentage estimate.
        """
        host = self._host()
        ui = self._ui(host)
        activity_bar = Mock()
        activity_bar.winfo_exists.return_value = True
        ui.activity_bar = activity_bar
        now = time.monotonic()
        progress = SimpleNamespace(
            phase="uploading",
            detail="",
            error="",
            done=1,
            total=4,
            bytes_done=12,
            bytes_total=0,
            started=now - 8,
            phase_started=now - 3,
            eta_seconds=None,
        )
        ui.operation = SimpleNamespace(snapshot=lambda: progress, local_reports=False, saved_upload=False)
        with patch.object(flight_ui.time, "monotonic", return_value=now):
            flight_ui.FlightUI.tick(ui)
        activity_bar.start.assert_called_once()
        self.assertTrue(ui._animation_running)
        timing = ui.time_var.set.call_args.args[0]
        self.assertIn("estimating", timing)
        self.assertEqual(ui.bar, None)
        host.root.after.assert_called_once()

    def test_terminal_cleanup_updates_existing_host_controls(self) -> None:
        """Clear adapter ownership flags only after its worker is terminal.

        Returns:
            None: Assert terminal progress refreshes existing connection UI.
        """
        host = self._host()
        ui = self._ui(host)
        activity_bar = Mock()
        activity_bar.winfo_exists.return_value = True
        ui.activity_bar = activity_bar
        ui._animation_running = True
        ui.operation = SimpleNamespace(
            local_reports=False,
            saved_upload=False,
            abandonment=False,
            snapshot=lambda: SimpleNamespace(
                phase="completed",
                detail="",
                error="",
                done=2,
                total=2,
                bytes_done=0,
                bytes_total=0,
                started=time.monotonic(),
                phase_started=time.monotonic(),
                eta_seconds=None,
            )
        )
        host.api_key_revoke_running = True
        host.api_key_revoke_thread = object()
        flight_ui.FlightUI.tick(ui)
        activity_bar.stop.assert_called_once()
        self.assertFalse(ui._animation_running)
        self.assertFalse(host.api_key_revoke_running)
        self.assertIsNone(host.api_key_revoke_thread)
        host.refresh_connection_controls.assert_called_once()
        host.root.after.assert_called_once()


    def test_one_click_finish_uses_loaded_ofp_and_enables_reports_without_questions(self) -> None:
        """Finish with four PDF editions after one explicit click.

        Returns:
            None: Loaded OFP is saved for the sole pending flight before worker
                admission, all editions are enabled and credentials stay
                configured; saved automatic preferences stay intact.
        """

        with tempfile.TemporaryDirectory() as temporary:
            ui = self._ui(self._host())
            directory = Path(temporary) / "flight"
            directory.mkdir()
            ui.preferences.reports = False
            plan = SessionPlan(directory, ui.binding(), ("en",), False)
            ui.pending.return_value = [plan]
            ui.dispatch = DispatchPlan("RKSS", "RJTT", "DCT", "A320", "120",
                "5000", "kgs", "2610", "2026-10-18")
            ui.begin = Mock()
            with patch.object(flight_ui.messagebox, "askyesno") as confirm:
                ui.finish_report()
            saved = SessionPlan.load(directory)
            self.assertTrue(saved.reports_enabled)
            self.assertEqual(("en", "cs", "de", "sv"), saved.languages)
            ui.begin.assert_called_once_with(False, automatic=True)
            confirm.assert_not_called()
            self.assertEqual(ui.dispatch, load_dispatch(directory))
            ui.revoke_transport.assert_not_called()
            self.assertEqual("test-key", ui.host.config.api_key)
            self.assertFalse(ui.preferences.reports)

    def test_compact_telemetry_converts_units_and_clears_missing_values(self) -> None:
        """Format one cached line without initiating any simulator acquisition.

        Returns:
            None: IAS, feet and signed vertical speed convert correctly; absent
                snapshots replace every value with a dash and stable polls
                leave the readout alone.
        """
        ui = self._ui(self._host())
        ui.recorder = Mock()
        ui.recorder.telemetry_snapshot.return_value = {
            "indicated_airspeed_mps": 100 * flight_ui.METRES_PER_SECOND_PER_KNOT,
            "altitude_m": 10000 * flight_ui.METRES_PER_FOOT,
            "vertical_speed_mps": -500 * flight_ui.METRES_PER_SECOND_PER_FPM,
        }
        ui.refresh_telemetry()
        ui.refresh_telemetry()
        self.assertEqual(
            "IAS 100 kt · ALT 10,000 ft · V/S -500 fpm",
            ui.telemetry_var.set.call_args.args[0],
        )
        ui.telemetry_var.set.assert_called_once()
        ui.recorder.telemetry_snapshot.return_value = None
        ui.refresh_telemetry()
        self.assertEqual(
            "IAS — kt · ALT — ft · V/S — fpm",
            ui.telemetry_var.set.call_args.args[0],
        )

    def test_local_pdf_does_not_block_recording_pause_preferences(self) -> None:
        """Allow active capture controls while an older local report renders.

        Returns:
            None: A local render keeps its captured languages while changing
                recording preferences still pauses the independent recorder.
        """
        with tempfile.TemporaryDirectory() as temporary:
            ui = self._ui(self._host())
            ui.directory = Path(temporary)
            ui.operation = SimpleNamespace(local_reports=True, saved_upload=False)
            ui.busy.return_value = True
            ui.recorder = Mock()
            ui.plan = SessionPlan(
                Path(temporary) / "current", ui.binding(), ("en",), True
            )
            ui.record_var.get.return_value = False
            self.assertTrue(ui.save_preferences())
            ui.recorder.pause.assert_called_once()
            ui.show_progress.assert_not_called()

    def test_local_report_retry_survives_closed_catalog_window(self) -> None:
        """Keep the last local report available after its history window closes.

        Returns:
            None: Retry/open resolve the captured session without querying a
                destroyed Tk Treeview or switching to another active flight.
        """
        ui = self._ui(self._host())
        plan = SessionPlan(Path("saved-flight"), ui.binding(), ("en",), True)
        row = SavedFlight(plan.directory, recording_ended=True)
        ui.report_rows = {plan.session_id: row}
        ui.report_tree = Mock()
        ui.report_tree.winfo_exists.return_value = False
        ui.operation = SimpleNamespace(local_reports=True, saved_upload=False, plans=[plan])
        self.assertIs(row, ui.selected_saved_flight())
        ui.report_tree.selection.assert_not_called()

    def test_local_pdf_action_never_stops_current_photos_or_reveals_key(self) -> None:
        """Render an older flight with empty transport credentials off Tk.

        Returns:
            None: The saved plan is copied, receipts remain unchanged, and no
                current recorder, watcher, UTC or revoke action is requested.
        """
        with tempfile.TemporaryDirectory() as temporary:
            ui = self._ui(self._host())
            ui.lease = object()
            directory = Path(temporary) / "older-flight"
            directory.mkdir()
            plan = SessionPlan(directory, ui.binding(), ("en",), False)
            plan.save()
            original = (directory / "completion.json").read_bytes()
            ui.report_tree = Mock()
            ui.report_tree.selection.return_value = (directory.name,)
            ui.report_rows = {
                directory.name: SavedFlight(directory, recording_ended=True)
            }
            ui.recorder = Mock(directory=Path(temporary) / "current-flight")
            ui.select_report = Mock()
            operation = Mock(local_reports=True)
            with patch.object(flight_workflow, "FinalizationWorker", return_value=operation) as factory:
                ui.create_local_pdf()
            self.assertEqual(("", ""), factory.call_args.args[1:3])
            self.assertTrue(factory.call_args.kwargs["local_reports"])
            self.assertEqual("local_report", operation.trigger_reason)
            self.assertEqual(ui._progress_generation, operation.flight_generation)
            self.assertEqual(original, (directory / "completion.json").read_bytes())
            operation.start.assert_called_once()
            ui.stop.assert_not_called()
            ui.host.utc_sync.stop.assert_not_called()
            ui.revoke_transport.assert_not_called()

    def test_local_pdf_completion_does_not_replace_live_watcher_status(self) -> None:
        """Keep report completion independent of running photo/recording state.

        Returns:
            None: Local completion leaves watcher status and credential flags
                untouched while refreshing the passive report catalog.
        """
        ui = self._ui(self._host())
        now = time.monotonic()
        ui.operation = SimpleNamespace(
            local_reports=True,
            saved_upload=False,
            snapshot=lambda: SimpleNamespace(
                phase="completed", detail="saved", error="", done=2, total=2,
                bytes_done=0, bytes_total=0, started=now, phase_started=now,
                eta_seconds=None,
            ),
        )
        ui.host.api_key_revoke_running = True
        ui.refresh_tasks = Mock()
        ui.refresh_reports = Mock()
        ui.tick()
        self.assertTrue(ui.host.api_key_revoke_running)
        ui.host.watcher_activity_var.set.assert_not_called()
        ui.host.status_var.set.assert_not_called()
        ui.refresh_reports.assert_called_once()
        ui.operation.local_reports = False
        ui.operation.saved_upload = True
        ui._last_terminal = ""
        ui.tick()
        self.assertTrue(ui.host.api_key_revoke_running)
        ui.host.watcher_activity_var.set.assert_not_called()
        ui.host.status_var.set.assert_not_called()

    def test_regeneration_uses_loaded_ofp_without_questions_before_worker_reads_session(self) -> None:
        """Generate four local editions using available OFP without extra dialogs.

        Returns:
            None: A loaded plan is stored before rendering starts, absence of
                one retains previous evidence, and neither path confirms or
                sends a network revoke. Each worker gets all four languages.
        """

        for loaded in (True, False):
            with self.subTest(loaded=loaded), tempfile.TemporaryDirectory() as temporary:
                directory = Path(temporary)
                ui = self._ui(self._host())
                ui.lease = object()
                SessionPlan(directory, ui.binding(), ("en",), False).save()
                previous = DispatchPlan("LKPR", "EDDF", "OLD", "A320", "100",
                    "5000", "kgs", "2610", "2026-10-18")
                previous.save(directory)
                staged = DispatchPlan("RKSS", "RJTT", "NEW", "A320", "120",
                    "6000", "kgs", "2610", "2026-10-18")
                ui.dispatch = staged if loaded else None
                ui.selected_saved_flight = Mock(return_value=SavedFlight(
                    directory, aircraft="A320", recording_ended=True,
                ))
                ui.select_report = Mock()
                seen = []
                operation = Mock(local_reports=True)
                operation.start.side_effect = lambda: seen.append(load_dispatch(directory))
                with patch.object(flight_ui.messagebox, "askyesno") as confirm, patch.object(
                    flight_workflow, "FinalizationWorker", return_value=operation,
                ) as factory:
                    ui.create_local_pdf()
                confirm.assert_not_called()
                self.assertIs(ui.dispatch, staged if loaded else None)
                self.assertEqual([staged if loaded else previous], seen)
                self.assertEqual(staged if loaded else previous, load_dispatch(directory))
                self.assertEqual(("en", "cs", "de", "sv"), factory.call_args.args[0][0].languages)
                self.assertIs(operation, ui.automatic_operation)
                ui.revoke_transport.assert_not_called()


    def test_dispatch_failure_does_not_save_identity(self) -> None:
        """Leave initial account setup pending when the provider rejects a fetch.

        Returns:
            None: No account or session file is written after an OFP failure.
        """
        ui = self._ui(self._host())
        ui.dispatch_results.put(("123", None, None, "No OFP"))
        with patch.object(flight_ui_dispatch, "atomic_write_json") as save, patch.object(
            flight_ui.messagebox, "showerror"
        ):
            ui.accept_simbrief()
            save.assert_not_called()
            self.assertIsNone(ui.dispatch)

    def test_new_explicit_dispatch_load_discards_cancelled_previous_results(self) -> None:
        """Permit another flight's OFP load after one-click Finish stops imports.

        Returns:
            None: A finished provider's cancelled response is discarded before
                starting the new fetch, so old evidence cannot be revived.
        """
        ui = self._ui(self._host())
        ui.lease = object()
        ui.dispatch_cancelled = True
        ui.dispatch_results.put(("previous", None, None, "cancelled response"))
        with patch.object(flight_ui_dispatch, "read_document", return_value={"identity": "123"}), patch.object(
            flight_ui.threading, "Thread",
        ) as factory:
            ui.load_simbrief()
        self.assertFalse(ui.dispatch_cancelled)
        self.assertTrue(ui.dispatch_results.empty())
        factory.return_value.start.assert_called_once_with()

    def test_late_dispatch_cannot_cross_active_sessions(self) -> None:
        """Reject a result admitted for a different flight before any attachment.

        Returns:
            None: The old and new session files remain unchanged.
        """

        ui = self._ui(self._host())
        plan = DispatchPlan("LKPR", "EDDF", "DCT", "A320", "120", "5000", "kgs", "2610", "2026-10-18")
        ui.dispatch_results.put(("123", plan, ui.directory / "old", ""))
        ui.recorder = SimpleNamespace(directory=ui.directory / "new", is_alive=lambda: True)
        with patch.object(flight_ui_dispatch, "atomic_write_json"), patch.object(
            plan, "save"
        ) as attach, patch.object(flight_ui.messagebox, "showinfo"):
            ui.accept_simbrief()
            attach.assert_not_called()
            self.assertIsNone(ui.dispatch)

    def test_historical_dispatch_uses_its_explicit_target_without_confirmation(self) -> None:
        """Accept a fetched OFP for the historical target selected at admission.

        Returns:
            None: The explicit fetch saves only its captured historical target,
                without a second route confirmation or success message window.
        """

        ui = self._ui(self._host())
        plan = DispatchPlan("LKPR", "EDDF", "DCT", "A320", "120", "5000", "kgs", "2610", "2026-10-18")
        ui.dispatch_results.put(("123", plan, ui.directory / "old", ""))
        with patch.object(flight_ui_dispatch, "atomic_write_json"), patch.object(
            plan, "save"
        ) as attach, patch.object(flight_ui.messagebox, "askyesno") as confirm, patch.object(
            flight_ui.messagebox, "showinfo"
        ) as info:
            ui.accept_simbrief()
            confirm.assert_not_called()
            info.assert_not_called()
            attach.assert_called_once_with(ui.directory / "old")


    def test_dispatch_indicator_follows_session_and_keeps_old_plan_on_failure(self) -> None:
        """Show a loaded route only for its staged or matching current session.

        Returns:
            None: Failed reloading preserves accepted evidence; another session
                cannot inherit the previous session's loaded indicator.
        """

        ui = self._ui(self._host())
        plan = DispatchPlan("LKPR", "EDDF", "DCT", "A320", "120", "5000", "kgs", "2610", "2026-10-18")
        ui.dispatch = plan
        ui.refresh_dispatch_status()
        ui.refresh_dispatch_status()
        ui.simbrief_button_var.set.assert_called_once_with("simbrief_unload")
        ui.simbrief_status_var.set.assert_called_once_with("simbrief_next_flight: LKPR → EDDF")
        ui.dispatch_results.put(("123", None, None, "offline"))
        with patch.object(flight_ui.messagebox, "showerror"):
            ui.accept_simbrief()
        self.assertIs(plan, ui.dispatch)
        ui.dispatch = None
        ui.active_dispatch = plan
        ui.active_dispatch_directory = ui.directory / "old"
        ui.recorder = SimpleNamespace(directory=ui.directory / "new")
        ui.refresh_dispatch_status()
        ui.simbrief_button_var.set.assert_called_with("simbrief_load")
        ui.simbrief_status_var.set.assert_called_with("")

    def test_unload_staged_dispatch_then_offer_explicit_loading(self) -> None:
        """Clear a staged route before recording without starting a fetch.

        Returns:
            None: Unloading restores the empty route and load action; only a
                subsequent explicit click calls the provider-loading owner.
        """
        ui = self._ui(self._host())
        ui.dispatch = Mock()
        ui.lease = Mock()
        with patch.object(ui, "load_simbrief") as load:
            ui.toggle_simbrief()
            self.assertIsNone(ui.dispatch)
            ui.simbrief_button_var.set.assert_called_with("simbrief_load")
            ui.simbrief_status_var.set.assert_called_with("")
            load.assert_not_called()
            ui.toggle_simbrief()
            load.assert_called_once_with()

    def test_unload_current_dispatch_preserves_history_and_reports(self) -> None:
        """Detach only current OFP evidence and prevent finish reattachment.

        Returns:
            None: Current simbrief.json disappears, historical OFP and PDF bytes
                survive, and finish cannot save the unloaded in-memory plan.
        """
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            current = directory / "current"
            current.mkdir()
            historical = directory / "old"
            historical.mkdir()
            for target in (current, historical):
                (target / "simbrief.json").write_text("saved OFP", encoding="utf-8")
            pdf = current / "report.pdf"
            pdf.write_bytes(b"retained PDF")
            ui = self._ui(self._host())
            ui.recorder = SimpleNamespace(directory=current, is_alive=lambda: True)
            ui.lease = Mock()
            plan = Mock(origin="LKPR", destination="EDDF")
            ui.active_dispatch = plan
            ui.active_dispatch_directory = current
            ui.refresh_dispatch_status()
            ui.simbrief_button_var.set.assert_called_with("simbrief_unload")
            ui.toggle_simbrief()
            self.assertFalse((current / "simbrief.json").exists())
            self.assertIsNone(ui.active_dispatch)
            self.assertIsNone(ui.active_dispatch_directory)
            ui.simbrief_status_var.set.assert_called_with("")
            ui.attach_loaded_dispatch(current)
            plan.save.assert_not_called()
            self.assertEqual("saved OFP", (historical / "simbrief.json").read_text())
            self.assertEqual(b"retained PDF", pdf.read_bytes())

    def test_unload_failure_and_busy_loading_preserve_dispatch(self) -> None:
        """Keep accepted evidence on unlink failure or while another owner works.

        Returns:
            None: Failed removal keeps the route; loading and finalization admit
                no dispatch changes and report no false successful unload.
        """
        ui = self._ui(self._host())
        ui.recorder = SimpleNamespace(directory=ui.directory, is_alive=lambda: True)
        ui.lease = Mock()
        plan = Mock()
        ui.active_dispatch = plan
        ui.active_dispatch_directory = ui.directory
        with patch.object(Path, "unlink", side_effect=OSError("locked")), \
                patch.object(flight_ui.messagebox, "showerror") as error:
            ui.toggle_simbrief()
        error.assert_called_once()
        self.assertIs(plan, ui.active_dispatch)
        for loading, busy in ((True, False), (False, True)):
            ui.dispatch_loading = loading
            with patch.object(ui, "busy", return_value=busy), \
                    patch.object(Path, "unlink") as unlink:
                ui.toggle_simbrief()
            unlink.assert_not_called()
            self.assertIs(plan, ui.active_dispatch)

    def test_stopped_dispatch_is_hidden_and_retained_when_loading_next(self) -> None:
        """Do not present a completed session's route as the next flight's OFP.

        Returns:
            None: Stopped evidence stays historical and the main action loads a
                new plan instead of deleting the completed session's snapshot.
        """
        ui = self._ui(self._host())
        ui.recorder = SimpleNamespace(directory=ui.directory, is_alive=lambda: False)
        ui.lease = Mock()
        plan = Mock()
        ui.active_dispatch = plan
        ui.active_dispatch_directory = ui.directory
        ui.refresh_dispatch_status()
        ui.simbrief_button_var.set.assert_called_with("simbrief_load")
        ui.simbrief_status_var.set.assert_called_with("")
        with patch.object(ui, "load_simbrief") as load, \
                patch.object(Path, "unlink") as unlink:
            ui.toggle_simbrief()
        load.assert_called_once_with()
        unlink.assert_not_called()
        self.assertIs(plan, ui.active_dispatch)

    def test_sorting_uses_utc_time_and_numeric_counts_without_rebuilding_tree(self) -> None:
        """Sort actual flight times and counts while preserving native tree state.

        Returns:
            None: Header toggles reorder existing items without deleting,
                collapsing or resetting the user's multi-selection.
        """
        ui = self._ui(self._host())
        ui.report_rows = {
            "a": SavedFlight(ui.directory / "a", "2026-10-18T12:00:00+02:00", "Zulu", 20),
            "b": SavedFlight(ui.directory / "b", "2026-10-18T11:00:00Z", "alpha", 3),
        }
        ui.report_tree = Mock()
        ui.report_tree.winfo_exists.return_value = True
        ui.report_tree.get_children.side_effect = lambda parent="": ("a", "b") if not parent else ()
        ui.apply_report_sort()
        self.assertEqual(["b", "a"], [call.args[0] for call in ui.report_tree.move.call_args_list])
        ui.report_tree.move.reset_mock()
        ui.sort_reports("started")
        self.assertEqual(["a", "b"], [call.args[0] for call in ui.report_tree.move.call_args_list])
        ui.report_tree.move.reset_mock()
        ui.sort_reports("samples")
        self.assertEqual(["b", "a"], [call.args[0] for call in ui.report_tree.move.call_args_list])
        ui.report_tree.move.reset_mock()
        ui.sort_reports("#0")
        self.assertEqual(["b", "a"], [call.args[0] for call in ui.report_tree.move.call_args_list])
        ui.report_tree.delete.assert_not_called()
        ui.report_tree.selection_set.assert_not_called()
        ui.report_tree.item.assert_not_called()

    def _history_tree(self) -> Mock:
        """Model the Treeview operations used by passive history refresh/sort.

        Returns:
            Mock: Tree with stable IDs, nested child order, open state, labels,
                column values and selection; no Tk window is constructed.
        """
        tree = Mock()
        children: dict[str, list[str]] = {"": []}
        parents: dict[str, str] = {}
        labels: dict[str, str] = {}
        expanded: set[str] = set()
        values_by_id: dict[str, tuple[str | int, ...]] = {}
        selected: list[str] = []

        def insert(
            parent: str, index: str, *, iid: str, text: str,
            open: bool = False, values: tuple[str | int, ...] = (),
        ) -> str:
            """Insert a leaf or expandable group at the current parent's end.

            Args:
                parent (str): Parent row ID or empty root ID.
                index (str): Treeview end position used by the controller.
                iid (str): Stable unique row ID.
                text (str): Display label.
                open (bool): Whether to restore expanded state.
                values (tuple[str | int, ...]): Six history column values.
            Returns:
                str: Inserted row ID.
            """
            children.setdefault(parent, []).append(iid)
            children[iid] = []
            parents[iid], labels[iid], values_by_id[iid] = parent, text, values
            if open:
                expanded.add(iid)
            return iid

        def item(
            identity: str, option: str | None = None, *,
            values: tuple[str | int, ...] | None = None,
            open: bool | None = None,
        ) -> str | bool | None:
            """Read labels/expansion or replace group column values.

            Args:
                identity (str): Existing row ID.
                option (str | None): Text/open query or None for updates.
                values (tuple[str | int, ...] | None): Replacement column tuple.
                open (bool | None): New expansion state when supplied.
            Returns:
                str | bool | None: Label/open state for a query, else None.
            """
            if values is not None:
                values_by_id[identity] = values
            if open is not None:
                expanded.discard(identity)
                if open:
                    expanded.add(identity)
            if option == "open":
                return identity in expanded
            return labels[identity] if option == "text" else None

        def delete(identity: str) -> None:
            """Remove a group and its descendants like Treeview.delete.

            Args:
                identity (str): Existing row ID to remove recursively.
            Returns:
                None: Removes descendants, parent link and expanded state.
            """
            for child in tuple(children[identity]):
                delete(child)
            children[parents.pop(identity)].remove(identity)
            del children[identity]
            expanded.discard(identity)

        def move(identity: str, parent: str, index: int) -> None:
            """Reorder an existing row without changing its ID or expansion.

            Args:
                identity (str): Row to move.
                parent (str): Existing destination parent.
                index (int): Zero-based destination position.
            Returns:
                None: Retains the row and all descendants.
            """
            children[parents[identity]].remove(identity)
            children[parent].insert(index, identity)
            parents[identity] = parent

        tree.get_children.side_effect = lambda parent="": tuple(children[parent])
        tree.exists.side_effect = lambda identity: identity in parents
        tree.insert.side_effect = insert
        tree.item.side_effect = item
        tree.delete.side_effect = delete
        tree.move.side_effect = move
        tree.selection.side_effect = lambda: tuple(selected)
        tree.selection_set.side_effect = lambda identities: selected.__setitem__(slice(None), identities)
        tree.set.side_effect = lambda identity, column: values_by_id[identity][-1]
        return tree

    def test_history_nests_only_multiple_versions_and_preserves_selection(self) -> None:
        """Reparent stable PDF rows into numeric descending expandable versions.

        Returns:
            None: Single editions stay directly below their flight; v10 precedes
                v2/v1 under every sort direction and refresh retains selection
                and expanded groups without touching any report files.
        """
        ui = self._ui(self._host())
        ui.report_tree = self._history_tree()
        ui.select_report = Mock()
        row = SavedFlight(ui.directory / "flight", "2026-10-18T12:00:00Z",
                          "A320", 20, report_count=1, recording_ended=True)
        revisions = [flight_ui.ReportRevision("first", {
            "en": row.directory / "reports" / "English - v1.pdf",
        }, number=1)]
        details = ReportFileDetails(3, "2026-10-18T12:00:00+00:00", False)
        with patch.object(flight_ui_reports, "saved_flights", return_value=[row]), \
                patch.object(flight_ui_reports, "report_revisions", return_value=revisions), \
                patch.object(flight_ui_reports, "report_file_details", return_value=details), \
                patch.object(flight_ui_reports, "load_dispatch", return_value=None):
            ui.refresh_reports()
            leaf = "pdf:flight:first:en"
            self.assertEqual((leaf,), ui.report_tree.get_children("flight"))
            self.assertEqual({}, ui.report_versions)
            ui.report_tree.selection_set((leaf,))
            ui.report_tree.item("flight", open=True)
            # Deliberately unsorted and crossing the lexical v10/v2 boundary.
            for number in (2, 10):
                revisions.append(flight_ui.ReportRevision("edition-" + str(number), {
                    "en": row.directory / "reports" / ("English - v" + str(number) + ".pdf"),
                }, number=number))
            ui.refresh_reports()
            groups = ui.report_tree.get_children("flight")
            self.assertEqual(["v10 · EN", "v2 · EN", "v1 · EN"],
                             [ui.report_tree.item(group, "text") for group in groups])
            self.assertEqual((leaf,), ui.report_tree.selection())
            self.assertEqual((leaf,), ui.report_tree.get_children(groups[-1]))
            self.assertTrue(ui.report_tree.item(groups[-1], "open"))
            ui.report_tree.item(groups[0], open=True)
            ui.sort_reports("#0")
            self.assertEqual(groups, ui.report_tree.get_children("flight"))
            ui.refresh_reports()
            self.assertTrue(ui.report_tree.item(groups[0], "open"))
            self.assertTrue(ui.report_tree.item("flight", "open"))
            self.assertEqual((leaf,), ui.report_tree.selection())
            ui.report_tree.selection_set((groups[0],))
            self.assertIs(row, ui.selected_saved_flight())
            ui.start_saved_upload = Mock()
            ui.upload_saved_pdf()
            selected_row, version, extra = ui.start_saved_upload.call_args.args
            self.assertIs(row, selected_row)
            self.assertEqual("edition-10", version.report_id)
            self.assertEqual(revisions[-1].files, version.files)
            self.assertEqual((), extra)
            ui.report_sort_column = "pages"
            self.assertEqual(9, ui.report_sort_key("flight")[0])

    def test_parallel_progress_uses_language_results_instead_of_position(self) -> None:
        """Display a later completed language while the first still renders.

        Returns:
            None: Czech is saved independently of English and the completed
                file remains visible after cancellation while queued work stops.
        """
        ui = self._ui(self._host())
        plan = SessionPlan(ui.directory / "flight", ui.binding(), ("en", "cs"), True)
        progress = flight_workflow.FlightProgress(
            phase="generating", render_session=plan.session_id,
            rendering_languages=("en",), rendered_languages=("cs",),
        )
        ui.operation = SimpleNamespace(local_reports=True, saved_upload=False,
                                       plans=[plan], snapshot=lambda: progress)
        ui.task_tree = Mock()
        ui.task_tree.exists.return_value = False
        ui.task_tree.get_children.return_value = ()
        ui.refresh_tasks()
        states = {call.kwargs["iid"]: call.kwargs["values"][0]
                  for call in ui.task_tree.insert.call_args_list}
        self.assertEqual("phase_generating", states["flight-en"])
        self.assertEqual("report_state_local", states["flight-cs"])
        progress.phase = "cancelled"
        ui.task_tree.insert.reset_mock()
        ui.refresh_tasks()
        states = {call.kwargs["iid"]: call.kwargs["values"][0]
                  for call in ui.task_tree.insert.call_args_list}
        self.assertEqual("phase_idle", states["flight-en"])
        self.assertEqual("report_state_local", states["flight-cs"])

    def test_dialog_is_placed_near_its_invoking_window(self) -> None:
        """Center secondary windows over their owner on a large desktop.

        Returns:
            None: Requested geometry remains beside a far-right parent window.
        """
        owner = Mock()
        parent = owner.winfo_toplevel.return_value
        parent.winfo_rootx.return_value = 3000
        parent.winfo_rooty.return_value = 1000
        parent.winfo_width.return_value = 1000
        parent.winfo_height.return_value = 600
        dialog = Mock()
        dialog.winfo_reqwidth.return_value = 400
        dialog.winfo_reqheight.return_value = 200
        flight_ui.place_dialog(dialog, owner)
        dialog.transient.assert_called_once_with(parent)
        dialog.geometry.assert_called_once_with("400x200+3300+1200")
        parent.winfo_rootx.return_value = -1000
        dialog.winfo_screenwidth.return_value = 1920
        dialog.geometry.reset_mock()
        flight_ui.place_dialog(dialog, owner)
        dialog.geometry.assert_called_once_with("400x200-2220+1200")


if __name__ == "__main__":
    unittest.main()
