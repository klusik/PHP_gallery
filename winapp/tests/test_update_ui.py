# Project: PHP Gallery
# Module Type: Windows Tooling
# Purpose: Verify updater admission and whole-process installer handoff.
# Responsibilities:
#   - Exercise installer refusal and helper readiness without desktop mutation.
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_update_ui.py
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Safe deterministic controller tests; no Tk windows, network or installer."""
from dataclasses import asdict
from collections import deque
import gc
import hashlib
import json
import os
from pathlib import Path
import queue
import sys
import tempfile
import threading
from types import SimpleNamespace
import unittest
from typing import Callable
from unittest.mock import MagicMock, Mock, patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from uploader.update_ui import (
    UPDATE_DIAGNOSTIC_RECENT_LIMIT,
    _UPDATE_DIALOG_SIZE,
    InstallGate,
    UpdateController,
    check_due,
)
import ast
from uploader.self_update import (
    UpdateCancelled, UpdateError, _record_download_file, create_download_session,
    retire_download_session, validated_release_asset,
)
from uploader.self_update import ReleaseAsset, UpdateDiagnostic

# Purpose: Bound synchronization with the admitted updater test worker.
# Type: float. Units: seconds. Scope: one fixture wait or join.
# Consumers: UpdateControllerTests worker-start ownership tests.
# Rationale: two seconds allows hosted scheduling without a long failed wait.
TEST_WORKER_WAIT_SECONDS = 2.0


class UpdateControllerTests(unittest.TestCase):
    """Admission remains closed until an acknowledged helper or explicit refusal."""

    def controller(self) -> UpdateController:
        """Build an isolated controller and app callback fixture.

        Returns:
            UpdateController: Controller with mocked Tk and persistent app hooks.
        """
        controller = UpdateController.__new__(UpdateController)
        controller.root = SimpleNamespace(after=Mock(), destroy=Mock())
        # Model the invoking window on a secondary monitor for place_dialog.
        controller.root.winfo_toplevel = Mock(return_value=controller.root)
        controller.root.winfo_rootx = Mock(return_value=3000)
        controller.root.winfo_rooty = Mock(return_value=1000)
        controller.root.winfo_width = Mock(return_value=900)
        controller.root.winfo_height = Mock(return_value=600)
        controller.app = SimpleNamespace(root=controller.root, exiting=False,
                                         stop_tray_icon=Mock(), write_log=Mock(),
                                         set_update_available=Mock(), close=Mock(),
                                         prepare_update_checkpoint=Mock(),
                                         wait_for_update_checkpoint=Mock(),
                                         bind_update_checkpoint=Mock(),
                                         cancel_update_checkpoint=Mock())
        controller.version = '1.0.0'
        controller.gate = InstallGate()
        controller.events = queue.Queue()
        controller.busy = False
        controller.close_pending = False
        controller.auto_install = False
        controller.cached_offer_loaded = False
        controller.window = None
        controller.action = SimpleNamespace(configure=Mock())
        controller.progress = SimpleNamespace(
            configure=Mock(), start=Mock(), stop=Mock(),
        )
        controller.status = SimpleNamespace(set=Mock())
        controller.cancel_button = SimpleNamespace(configure=Mock())
        controller.check_result_pending = False
        controller.worker = None
        controller.cancel = threading.Event()
        controller._diagnostic_latest = None
        controller._diagnostic_last_failure = None
        controller._diagnostic_recent = deque(
            maxlen=UPDATE_DIAGNOSTIC_RECENT_LIMIT,
        )
        controller.state_path = Path("updates") / "state.json"
        controller.installer = Path('setup.exe')
        controller.asset = SimpleNamespace(version='1.2.3', sha256='a' * 64, size=100)
        return controller

    def test_admission_until_helper_result(self) -> None:
        """Pause new work only until helper success or failure.

        Returns:
            None: Confirms admission has no worker-drain deadline.
        """
        gate = InstallGate()
        self.assertFalse(gate.active)
        gate.begin()
        self.assertTrue(gate.active)
        gate.cancel()
        self.assertFalse(gate.active)

    def test_worker_diagnostic_is_queued_without_exception_text(self) -> None:
        """Queue safe worker diagnostics and exclude arbitrary failure text.

        Returns:
            None: Tk logging receives the owned source site and exception class,
                while a secret-like exception message stays absent.
        """
        controller = self.controller()
        controller._diagnostic_phase = 'discovery'
        secret = 'https://private.example/path?token=secret-response-body'

        def inline_thread(
            target: Callable[[], None], name: str, daemon: bool,
        ) -> SimpleNamespace:
            """Return a test thread that executes only when started.

            Args:
                target (Callable[[], None]): Worker entrypoint under test.
                name (str): Existing updater thread name.
                daemon (bool): Existing daemon-thread policy.

            Returns:
                SimpleNamespace: Thread-shaped fixture whose start runs target.
            """
            return SimpleNamespace(start=Mock(side_effect=target))

        def fail_with_secret() -> None:
            """Raise a generic failure whose text must never be retained.

            Returns:
                None: Always raises for this deterministic diagnostic fixture.
            """
            raise RuntimeError(secret)

        with patch('uploader.update_ui.threading.Thread', side_effect=inline_thread):
            controller.run_worker(fail_with_secret)
        controller.poll()

        logged = '\n'.join(
            str(call.args[0]) for call in controller.app.write_log.call_args_list
        )
        self.assertIn('phase=discovery', logged)
        self.assertIn('stage=worker_operation', logged)
        self.assertIn('elapsed_ms=', logged)
        self.assertIn('error_type=RuntimeError', logged)
        self.assertIn('error_site=update_ui.py:run:', logged)
        self.assertNotIn(secret, logged)

    def test_worker_base_exception_reports_failure_and_disables_auto_install(self) -> None:
        """Settle a physically finished worker after an uncaught BaseException.

        Returns:
            None: One safe failure and terminal release the busy/preparing gates;
                the retained offer is unchanged and no installer is retried.
        """
        controller = self.controller()
        controller._diagnostic_phase = 'handoff'
        controller._checkpoint_prepare_started = True
        controller.gate.begin()
        controller.auto_install = True
        controller._set_preparing_indicator(True)
        controller.window = SimpleNamespace()
        retained_asset = controller.asset
        retained_installer = controller.installer
        controller.install = Mock()
        secret = 'private helper state that must not be logged'

        def terminate_worker() -> None:
            """Model a worker-only SystemExit after admitted entry.

            Returns:
                None: Always raises before any helper handoff is reported.
            """
            raise SystemExit(secret)

        controller.run_worker(terminate_worker)
        worker = controller.worker
        self.assertIsNotNone(worker)
        assert worker is not None
        worker.join(TEST_WORKER_WAIT_SECONDS)
        self.assertFalse(worker.is_alive())
        controller.poll()

        failures = [
            item for item in controller._diagnostic_recent
            if item.outcome == 'failed'
        ]
        self.assertEqual(1, len(failures))
        self.assertEqual('SystemExit', failures[0].error_type)
        self.assertFalse(controller.busy)
        self.assertFalse(controller.gate.active)
        self.assertFalse(controller.auto_install)
        self.assertFalse(controller._preparing_indicator_active)
        controller.progress.stop.assert_called_once_with()
        self.assertIn(
            'Update operation failed. See diagnostics.',
            controller.status.set.call_args.args[0],
        )
        self.assertIs(controller.asset, retained_asset)
        self.assertEqual(retained_installer, controller.installer)
        controller.install.assert_not_called()
        controller.app.bind_update_checkpoint.assert_not_called()
        controller.app.close.assert_not_called()
        controller.app.cancel_update_checkpoint.assert_called_once_with()
        logged = '\n'.join(
            str(call.args[0]) for call in controller.app.write_log.call_args_list
        )
        self.assertIn('error_type=SystemExit', logged)
        self.assertNotIn(secret, logged)
        self.assertTrue(controller.events.empty())

    def test_worker_exit_without_target_gets_one_safe_terminal(self) -> None:
        """Recover a dead started worker that never entered its target.

        Returns:
            None: Tk polling observes physical death with no queued result,
                clears the stale busy gate once and preserves the offer.
        """
        controller = self.controller()
        controller._diagnostic_phase = 'discovery'
        controller.auto_install = True
        controller.window = SimpleNamespace()
        retained_asset = controller.asset
        retained_installer = controller.installer
        operation = Mock()
        worker = SimpleNamespace(
            start=Mock(), is_alive=Mock(return_value=False),
        )
        with patch('uploader.update_ui.threading.Thread', return_value=worker):
            controller.run_worker(operation)

        self.assertTrue(controller.busy)
        self.assertTrue(controller.events.empty())
        controller.poll()

        operation.assert_not_called()
        self.assertEqual(1, len(controller._diagnostic_recent))
        diagnostic = controller._diagnostic_recent[-1]
        self.assertEqual('failed', diagnostic.outcome)
        self.assertEqual('worker_operation', diagnostic.stage)
        self.assertFalse(controller.busy)
        self.assertFalse(controller.auto_install)
        self.assertIn(
            'Update operation failed. See diagnostics.',
            controller.status.set.call_args.args[0],
        )
        self.assertIs(controller.asset, retained_asset)
        self.assertEqual(retained_installer, controller.installer)
        controller.app.close.assert_not_called()
        controller.app.bind_update_checkpoint.assert_not_called()
        self.assertTrue(controller.events.empty())

    def test_worker_start_failure_releases_prepared_gate(self) -> None:
        """Route construction and pre-start failures through normal cleanup.

        Returns:
            None: Verifies no operation, no helper launch, retained installer,
                one continuation recovery and a reusable controller.
        """
        secret = 'https://private.example/path?token=start-failure'
        for stage in ('construction', 'start'):
            with self.subTest(stage=stage):
                controller = self.controller()
                controller._diagnostic_phase = 'handoff'
                controller._checkpoint_prepare_started = True
                controller.gate.begin()
                controller.auto_install = True
                installer = controller.installer
                operation = Mock()
                worker = SimpleNamespace(
                    ident=None, start=Mock(side_effect=RuntimeError(secret)),
                )
                factory = Mock(return_value=worker)
                if stage == 'construction':
                    factory.side_effect = RuntimeError(secret)
                with patch('uploader.update_ui.threading.Thread', factory):
                    controller.run_worker(operation)
                self.assertTrue(controller.busy)
                self.assertTrue(controller.gate.active)
                controller.poll()
                operation.assert_not_called()
                self.assertFalse(controller.busy)
                self.assertFalse(controller.gate.active)
                self.assertFalse(controller.auto_install)
                self.assertIsNone(controller.worker)
                self.assertEqual(controller.installer, installer)
                controller.app.cancel_update_checkpoint.assert_called_once_with()
                controller.app.close.assert_not_called()
                logged = '\n'.join(
                    str(call.args[0])
                    for call in controller.app.write_log.call_args_list
                )
                self.assertIn('stage=worker_start', logged)
                self.assertIn('error_type=RuntimeError', logged)
                self.assertNotIn(secret, logged)

    def test_worker_start_exception_after_admission_keeps_owner(self) -> None:
        """Do not synthesize completion when the worker acquired ownership.

        Returns:
            None: Both a draining and an already completed start keep the
                admitted operation's sole terminal result.
        """
        original_start = threading.Thread.start
        for completed_before_raise in (False, True):
            with self.subTest(completed=completed_before_raise):
                controller = self.controller()
                controller._diagnostic_phase = 'discovery'
                entered = threading.Event()
                release = threading.Event()
                workers: list[threading.Thread] = []
                completed = Mock()
                if completed_before_raise:
                    release.set()

                def operation() -> None:
                    """Hold a real admitted updater phase before completion.

                    Returns:
                        None: Records exactly one completion after release.
                    """
                    entered.set()
                    if not release.wait(TEST_WORKER_WAIT_SECONDS):
                        raise TimeoutError('Fixture release was not observed.')
                    completed()

                def start_then_raise(thread: threading.Thread) -> None:
                    """Fail the start wrapper only after actual target entry.

                    Args:
                        thread (threading.Thread): Exact updater worker.
                    Returns:
                        None: Raises after entry or after physical completion.
                    """
                    workers.append(thread)
                    original_start(thread)
                    if not entered.wait(TEST_WORKER_WAIT_SECONDS):
                        raise RuntimeError('Fixture entry was not observed.')
                    if completed_before_raise:
                        thread.join(TEST_WORKER_WAIT_SECONDS)
                    raise RuntimeError('start wrapper failed after admission')

                try:
                    with patch(
                        'uploader.update_ui.threading.Thread.start',
                        start_then_raise,
                    ):
                        controller.run_worker(operation)
                    self.assertTrue(entered.is_set())
                    self.assertEqual(1, len(workers))
                    self.assertIs(controller.worker, workers[0])
                    if completed_before_raise:
                        self.assertFalse(workers[0].is_alive())
                    else:
                        controller.poll()
                        self.assertTrue(controller.busy)
                        completed.assert_not_called()
                        controller.app.cancel_update_checkpoint.assert_not_called()
                finally:
                    release.set()
                    for worker in workers:
                        worker.join(TEST_WORKER_WAIT_SECONDS)
                self.assertFalse(workers[0].is_alive())
                controller.poll()
                completed.assert_called_once_with()
                self.assertFalse(controller.busy)
                controller.app.cancel_update_checkpoint.assert_not_called()
                controller.app.close.assert_not_called()
                self.assertTrue(controller.events.empty())

    def test_worker_refused_start_fences_delayed_target(self) -> None:
        """Prevent a late refused worker from modifying a replacement phase.

        Returns:
            None: A delayed target never executes or publishes terminal state,
                even when a new real operation is already admitted.
        """
        controller = self.controller()
        controller._diagnostic_phase = 'handoff'
        controller._checkpoint_prepare_started = True
        controller.gate.begin()
        refused = Mock()
        factory = Mock()
        factory.return_value.start.side_effect = RuntimeError('start refused')
        with patch('uploader.update_ui.threading.Thread', factory):
            controller.run_worker(refused)
        controller.poll()
        self.assertFalse(controller.busy)
        self.assertFalse(controller.gate.active)
        controller.app.cancel_update_checkpoint.assert_called_once_with()
        controller.app.cancel_update_checkpoint.reset_mock()

        entered = threading.Event()
        release = threading.Event()

        def replacement() -> None:
            """Hold the newly admitted phase while the old target arrives.

            Returns:
                None: Returns after the fixture releases the new worker.
            """
            entered.set()
            if not release.wait(TEST_WORKER_WAIT_SECONDS):
                raise TimeoutError('Fixture release was not observed.')

        controller._diagnostic_phase = 'discovery'
        controller.run_worker(replacement)
        worker = controller.worker
        self.assertIsNotNone(worker)
        assert worker is not None
        try:
            self.assertTrue(entered.wait(TEST_WORKER_WAIT_SECONDS))
            factory.call_args.kwargs['target']()
            controller.poll()
            refused.assert_not_called()
            self.assertTrue(controller.busy)
            self.assertIs(controller.worker, worker)
            controller.app.cancel_update_checkpoint.assert_not_called()
            controller.app.close.assert_not_called()
        finally:
            release.set()
            worker.join(TEST_WORKER_WAIT_SECONDS)
        self.assertFalse(worker.is_alive())
        controller.poll()
        self.assertFalse(controller.busy)
        self.assertTrue(controller.events.empty())

    def test_diagnostic_snapshot_keeps_failure_after_later_success(self) -> None:
        """Keep the most useful updater failure after a successful phase.

        Returns:
            None: Snapshot reports the newest event, last failure and bounded
                recent phases without exposing arbitrary diagnostic payloads.
        """
        controller = self.controller()
        failed = UpdateDiagnostic(
            phase='download', stage='http_open', endpoint='installer_asset',
            host='github.com', outcome='failed', elapsed_ms=1200,
            http_status=504, category='http', error_type='HTTPError',
            source='self_update._open',
        )
        succeeded = UpdateDiagnostic(
            phase='discovery', stage='metadata_read', endpoint='release_manifest',
            host='github.com', outcome='succeeded', elapsed_ms=42,
            source='self_update._json',
        )

        controller._retain_diagnostic(failed)
        controller._retain_diagnostic(succeeded)
        snapshot = controller.diagnostics_snapshot()

        self.assertIn('Latest: [updater] phase=discovery', snapshot)
        self.assertIn('Last failure: [updater] phase=download', snapshot)
        self.assertIn('http_status=504', snapshot)
        self.assertIn('Recent phases:', snapshot)

    def test_install_hands_off_with_active_background_work(self) -> None:
        """Prepare the helper even with presence, uploads and API work active.

        Returns:
            None: An admitted Exit blocks installation, while other active
                work allows preparation without enumeration or form saving.
        """
        controller = self.controller()
        controller.run_worker = Mock()
        controller.app.simulator_presence = Mock()
        controller.app.manual_worker = Mock()
        controller.app.api_key_revoke_running = True
        controller.app.semantic_ai_install_running = True
        controller.app.current_config = Mock()
        controller.app.config_store = SimpleNamespace(save=Mock())
        controller.app.exiting = True
        controller.install()
        controller.run_worker.assert_not_called()
        self.assertFalse(controller.gate.active)
        controller.app.exiting = False
        with patch(
            'uploader.update_helper.installed_identity',
            return_value=Path('PHPGalleryUploader.exe'),
        ) as installed_identity, patch(
            'uploader.update_ui.threading.enumerate',
            side_effect=AssertionError('worker enumeration blocks updates'),
        ):
            controller.install()
            installed_identity.assert_not_called()
        controller.run_worker.assert_called_once_with(controller.prepare_handoff)
        controller.app.manual_worker.stop.assert_not_called()
        controller.app.simulator_presence.stop.assert_not_called()
        controller.app.current_config.assert_not_called()
        controller.app.config_store.save.assert_not_called()
        controller.app.close.assert_not_called()
        self.assertTrue(controller.gate.active)

    def test_checkpoint_prepare_failure_requests_continuation_cancellation(self) -> None:
        """Recover a continuation if background checkpointing fails midway.

        Returns:
            None: Admission reopens, the app remains visible and no helper or
                whole-process shutdown is requested.
        """
        controller = self.controller()
        controller.app.prepare_update_checkpoint.side_effect = RuntimeError(
            "checkpoint refused after partial preparation",
        )
        with patch(
            "uploader.update_helper.installed_identity",
            return_value=Path("PHPGalleryUploader.exe"),
        ):
            controller.install()
            controller.progress.configure.assert_called_once_with(
                mode='indeterminate', value=0,
            )
            controller.progress.start.assert_called_once_with()
            worker = controller.worker
            self.assertIsNotNone(worker)
            assert worker is not None
            worker.join(TEST_WORKER_WAIT_SECONDS)
            self.assertFalse(worker.is_alive())
            controller.poll()
        self.assertFalse(controller.gate.active)
        controller.progress.stop.assert_called()
        controller.progress.configure.assert_any_call(
            mode='determinate', value=0,
        )
        controller.app.cancel_update_checkpoint.assert_called_once_with()
        controller.app.close.assert_not_called()

    def test_checkpoint_preparation_does_not_block_updater_poll(self) -> None:
        """Keep Tk polling while exact Watcher checkpoint I/O is held.

        Returns:
            None: Install admission stays closed until preparation and handoff
                advance, while a GUI poll returns during the held operation.
        """
        controller = self.controller()
        identity_entered = threading.Event()
        identity_release = threading.Event()
        entered = threading.Event()
        release = threading.Event()
        controller.handoff = Mock()

        def verify_identity() -> Path:
            """Hold the installed-app identity read on the admitted worker.

            Returns:
                Path: The verified application identity after the fixture wakes.

            Raises:
                TimeoutError: The fixture did not release its held identity read.
            """
            self.assertIsNot(threading.current_thread(), threading.main_thread())
            identity_entered.set()
            if not identity_release.wait(TEST_WORKER_WAIT_SECONDS):
                raise TimeoutError('fixture did not release identity read')
            return Path('PHPGalleryUploader.exe')

        def prepare(target_version: str) -> None:
            """Hold the durable checkpoint until the fixture releases it.

            Args:
                target_version (str): Verified release selected by the update.

            Returns:
                None: Confirms checkpoint preparation runs on the updater worker.
            """
            self.assertEqual('1.2.3', target_version)
            entered.set()
            if not release.wait(TEST_WORKER_WAIT_SECONDS):
                raise TimeoutError('fixture did not release checkpoint')

        controller.app.prepare_update_checkpoint.side_effect = prepare
        with patch(
            'uploader.update_helper.installed_identity',
            side_effect=verify_identity,
        ) as installed_identity:
            controller.install()
            worker = controller.worker
            self.assertIsNotNone(worker)
            assert worker is not None
            try:
                self.assertTrue(identity_entered.wait(TEST_WORKER_WAIT_SECONDS))
                self.assertTrue(controller.gate.active)
                self.assertTrue(controller.busy)
                controller.poll()
                controller.app.prepare_update_checkpoint.assert_not_called()
                controller.handoff.assert_not_called()
                controller.app.close.assert_not_called()
                controller.root.after.assert_called_with(200, controller.poll)
                identity_release.set()
                self.assertTrue(entered.wait(TEST_WORKER_WAIT_SECONDS))
                controller.poll()
                self.assertTrue(controller.busy)
                controller.handoff.assert_not_called()
                controller.app.close.assert_not_called()
            finally:
                identity_release.set()
                release.set()
                worker.join(TEST_WORKER_WAIT_SECONDS)
        self.assertFalse(worker.is_alive())
        controller.poll()
        controller.handoff.assert_called_once_with()
        controller.app.prepare_update_checkpoint.assert_called_once_with('1.2.3')
        installed_identity.assert_called_once_with()
        self.assertTrue(controller.gate.active)
        self.assertFalse(controller.busy)
        controller.app.close.assert_not_called()

    def test_failed_handshake_leaves_app_open_and_reopens_gate(self) -> None:
        """Keep the application usable when helper preparation fails.

        Returns:
            None: Confirms failure reopens admission and never requests exit.
        """
        controller = self.controller()
        controller.gate.begin()
        controller.events.put(('error', 'Helper readiness timed out'))
        controller.poll()
        self.assertFalse(controller.gate.active)
        controller.root.destroy.assert_not_called()
        controller.app.close.assert_not_called()

    def test_only_ready_event_requests_whole_process_exit(self) -> None:
        """Delegate shutdown only after the helper readiness acknowledgement.

        Returns:
            None: Confirms the common exit owner receives the update intent.
        """
        controller = self.controller()
        controller.gate.begin()
        controller._set_preparing_indicator(True)
        controller.progress.start.assert_called_once_with()
        controller.events.put(('handoff_ready', None))
        controller.poll()
        controller.progress.stop.assert_called_once_with()
        controller.app.close.assert_called_once_with(for_update=True)
        controller.root.destroy.assert_not_called()

    def test_source_mode_offers_installer_without_draining(self) -> None:
        """Open the exact cached installer after worker-side source detection.

        Returns:
            None: Source mode releases admission on Tk without preparing or
                cancelling a Watcher checkpoint.
        """
        controller = self.controller()
        controller.app.open_local_path = Mock()
        with patch('uploader.update_helper.installed_identity', side_effect=RuntimeError('Source mode')):
            controller.install()
            worker = controller.worker
            self.assertIsNotNone(worker)
            assert worker is not None
            worker.join(TEST_WORKER_WAIT_SECONDS)
            self.assertFalse(worker.is_alive())
            controller.poll()
        self.assertFalse(controller.gate.active)
        controller.app.open_local_path.assert_called_once_with(controller.installer)
        controller.app.prepare_update_checkpoint.assert_not_called()
        controller.app.cancel_update_checkpoint.assert_not_called()

    def test_hourly_check_state_is_independent_and_handles_clock_reversal(self) -> None:
        """Keep updater check state independent and handle clock reversal.

        Returns:
            None: Confirms malformed, future and elapsed timestamps admit checks
                according to the existing hourly policy.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'state.json'
            self.assertTrue(check_due(path, 100))
            path.write_text('{"last_check": 100}', encoding='utf-8')
            self.assertFalse(check_due(path, 101))
            self.assertFalse(check_due(path, 3699))
            self.assertTrue(check_due(path, 3700))
            self.assertTrue(check_due(path, 99))
            path.write_text('broken', encoding='utf-8')
            self.assertTrue(check_due(path, 101))

    def test_successful_no_offer_clears_persistent_indicator(self) -> None:
        """A completed clean check removes the app-wide update indicator.

        Returns:
            None: Confirms the accepted no-offer transition clears the indicator.
        """
        controller = self.controller()
        controller.app.set_update_available.reset_mock()
        controller.window = object()
        controller.events.put(('checked', None))
        controller.poll()
        controller.app.set_update_available.assert_called_once_with(None)
        controller.action.configure.assert_any_call(
            state='disabled', text='Update', command=controller.download
        )
        self.assertIsNone(controller.asset)

    def test_checked_event_then_done_enables_offer_after_busy_clears(self) -> None:
        """Production checked-before-done ordering eventually enables the offer.

        Returns:
            None: Confirms completion reconciles the offer after busy becomes false.
        """
        controller = self.controller()
        controller.busy = True
        controller.show = Mock()
        controller.installer = None
        asset = ReleaseAsset(
            '1.2.3', 'PHPGalleryUploader-1.2.3-Setup.exe',
            'https://github.com/klusik/PHP_gallery/releases/download/v1/PHPGalleryUploader-1.2.3-Setup.exe',
            100, 'a' * 64, 1, 1,
        )
        controller.events.put(('checked', asset))
        controller.events.put(('done', None))
        controller.poll()
        self.assertFalse(controller.busy)
        self.assertIn(asset.version, controller.status.set.call_args.args[0])
        controller.action.configure.assert_any_call(
            state='normal', text='Update', command=controller.download
        )

    def test_error_then_done_keeps_failure_status_and_retained_offer(self) -> None:
        """Worker completion re-enables a retained offer without hiding failure text.

        Returns:
            None: Confirms the error remains visible and the old offer is usable.
        """
        controller = self.controller()
        controller.busy = True
        controller.window = object()
        controller.installer = None
        controller.events.put(('error', 'offline'))
        controller.events.put(('done', None))
        controller.poll()
        self.assertFalse(controller.busy)
        self.assertEqual(controller.status.set.call_args.args[0], 'Update stopped: offline')
        controller.action.configure.assert_any_call(
            state='normal', text='Update', command=controller.download
        )

    def test_later_keeps_offer_and_manual_open_does_not_recheck(self) -> None:
        """Hiding a known offer preserves it and reopening avoids network work.

        Returns:
            None: Confirms Later and open reuse the known offer.
        """
        controller = self.controller()
        controller.show = Mock()
        controller.check = Mock()
        controller.installer = None
        controller.later()
        controller.asset = SimpleNamespace(version='1.2.3')
        controller.open_updates()
        controller.show.assert_called_once_with()
        controller.check.assert_not_called()
        self.assertEqual(controller.asset.version, '1.2.3')

    def test_manual_open_checks_only_when_idle_without_known_offer(self) -> None:
        """Manual open schedules a check only when no offer or operation exists.

        Returns:
            None: Confirms the idle manual-check request.
        """
        controller = self.controller()
        controller.show = Mock()
        controller.installer = None
        controller.check = Mock()
        controller.asset = None
        controller.installer = None
        controller.open_updates()
        controller.check.assert_called_once_with(automatic=False)

    def test_close_permission_preserves_app_wide_update_indicator(self) -> None:
        """An allowed close decision leaves indicator cleanup to the app owner.

        Returns:
            None: Confirms updater admission does not mutate app-wide state.
        """
        controller = self.controller()
        controller.app.set_update_available('1.2.3')
        controller.app.set_update_available.reset_mock()
        self.assertFalse(controller.request_close())
        controller.app.set_update_available.assert_not_called()

    def test_gated_close_preserves_app_wide_update_indicator(self) -> None:
        """A refused close during install preparation preserves the indicator.

        Returns:
            None: Confirms install gating only presents the updater notice.
        """
        controller = self.controller()
        controller.app.set_update_available('1.2.3')
        controller.app.set_update_available.reset_mock()
        controller.gate.begin()
        controller.show = Mock()
        self.assertTrue(controller.request_close())
        controller.show.assert_called_once_with()
        controller.app.set_update_available.assert_not_called()

    def test_failed_recheck_preserves_cached_offer_and_advances_throttle(self) -> None:
        """An offline check updates last_check without discarding a verified offer.

        Returns:
            None: Confirms the failed I/O leaves verified offer metadata intact.
        """
        controller = self.controller()
        controller.show = Mock()
        controller.installer = None
        asset = ReleaseAsset(
            '1.2.3', 'PHPGalleryUploader-1.2.3-Setup.exe',
            'https://github.com/klusik/PHP_gallery/releases/download/v1/PHPGalleryUploader-1.2.3-Setup.exe',
            100, 'a' * 64, 1, 1,
        )
        controller.asset = asset
        controller.app.set_update_available(asset.version)
        controller.app.set_update_available.reset_mock()
        with tempfile.TemporaryDirectory() as directory:
            controller.state_path = Path(directory) / 'state.json'
            controller.state_path.write_text(json.dumps({
                'last_check': 1,
                'version': controller.version,
                'available': asdict(asset),
            }), encoding='utf-8')
            operations: list[Callable[[], None]] = []
            controller.run_worker = operations.append
            with patch('uploader.update_ui.time.time', return_value=200):
                controller.check(automatic=False)
            self.assertEqual(len(operations), 1)
            with patch('uploader.self_update.find_update', side_effect=OSError('offline')):
                with self.assertRaisesRegex(OSError, 'offline'):
                    operations[0]()
            saved = json.loads(controller.state_path.read_text(encoding='utf-8'))
            self.assertEqual(saved['last_check'], 200)
            self.assertEqual(saved['available'], asdict(asset))
            self.assertEqual(controller.asset, asset)
            controller.app.set_update_available.assert_not_called()

    def test_cache_write_failure_keeps_verified_installer(self) -> None:
        """A failed replacement cache write cannot retire the usable installer.

        Returns:
            None: Confirms cleanup follows successful metadata persistence.
        """

        controller = self.controller()
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            controller.state_path = root / 'state.json'
            session = create_download_session(root)
            installer = session / 'uploader-update-abcdefgh.exe'
            installer.write_bytes(b'verified setup')
            _record_download_file(session, installer.name)
            controller.installer = installer
            operations: list[Callable[[], None]] = []
            controller.run_worker = operations.append
            with patch('uploader.update_ui.time.time', return_value=4000):
                controller.check(automatic=True)
            asset = ReleaseAsset(
                '1.2.3', 'PHPGalleryUploader-1.2.3-Setup.exe',
                'https://github.com/klusik/PHP_gallery/releases/download/v1/PHPGalleryUploader-1.2.3-Setup.exe',
                100, 'a' * 64, 1, 1,
            )
            with patch('uploader.self_update.find_update', return_value=asset), \
                    patch('uploader.update_ui.atomic_write_json', side_effect=[None, OSError('cache write failed')]), \
                    patch('uploader.self_update.retire_download_session') as retire:
                with self.assertRaisesRegex(OSError, 'cache write failed'):
                    operations[0]()
            retire.assert_not_called()
            self.assertTrue(installer.exists())

    def test_cleanup_failure_still_accepts_check_and_clears_stale_installer(self) -> None:
        """Cleanup failure warns but does not reject the completed check result.

        Returns:
            None: Confirms metadata acceptance clears the stale installer reference.
        """

        controller = self.controller()
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            controller.state_path = root / 'state.json'
            session = create_download_session(root)
            installer = session / 'uploader-update-abcdefgh.exe'
            installer.write_bytes(b'verified setup')
            _record_download_file(session, installer.name)
            controller.installer = installer

            def capture(operation: Callable[[], None]) -> None:
                """Capture the worker body and mirror its busy state.

                Args:
                    operation (Callable[[], None]): Background check body.
                Returns:
                    None: Stores the operation for deterministic event ordering.
                """
                controller.busy = True
                operation()

            controller.run_worker = capture
            with patch('uploader.update_ui.time.time', return_value=4000), \
                    patch('uploader.self_update.find_update', return_value=None), \
                    patch('uploader.self_update.retire_download_session', side_effect=OSError('cleanup refused')):
                controller.check(automatic=True)
            controller.events.put(('done', None))
            controller.poll()
            saved = json.loads(controller.state_path.read_text(encoding='utf-8'))
        self.assertIsNone(controller.installer)
        self.assertIsNone(controller.asset)
        self.assertIsNone(saved['available'])
        controller.app.set_update_available.assert_called_once_with(None)
        controller.app.write_log.assert_any_call(
            'Previous installer cleanup refused; see updater diagnostics.',
            'warning',
        )

    def test_cached_offer_restores_after_restart_through_validator(self) -> None:
        """A new process restores only a cache matching its current version.

        Returns:
            None: Confirms the validator-approved cached release is published.
        """
        controller = self.controller()
        controller.installer = None
        asset = ReleaseAsset(
            '1.2.3', 'PHPGalleryUploader-1.2.3-Setup.exe',
            'https://github.com/klusik/PHP_gallery/releases/download/v1/PHPGalleryUploader-1.2.3-Setup.exe',
            100, 'a' * 64, 1, 1,
        )
        with tempfile.TemporaryDirectory() as directory:
            controller.state_path = Path(directory) / 'state.json'
            controller.state_path.write_text(json.dumps({
                'last_check': 100,
                'version': controller.version,
                'available': asdict(asset),
            }), encoding='utf-8')
            controller.restore_cached_offer()
        self.assertEqual(controller.asset, asset)
        controller.app.set_update_available.assert_called_once_with(asset.version)

    def test_cached_offer_after_offline_startup_opens_actionable_notice(self) -> None:
        """A restored offer remains usable after a failed fresh check.

        Returns:
            None: The centered card shows the cached version and download
                action without resizing the root or taking its own second grab.
        """
        controller = self.controller()
        controller.installer = None
        asset = ReleaseAsset(
            '1.2.3', 'PHPGalleryUploader-1.2.3-Setup.exe',
            'https://github.com/klusik/PHP_gallery/releases/download/v1/PHPGalleryUploader-1.2.3-Setup.exe',
            100, 'a' * 64, 1, 1,
        )
        with tempfile.TemporaryDirectory() as directory:
            controller.state_path = Path(directory) / 'state.json'
            controller.state_path.write_text(json.dumps({
                'last_check': 1,
                'version': controller.version,
                'available': asdict(asset),
            }), encoding='utf-8')
            controller.restore_cached_offer()
            operations: list[Callable[[], None]] = []
            controller.run_worker = lambda operation: (operations.append(operation), setattr(controller, 'busy', True))
            with patch('uploader.update_ui.time.time', return_value=4000):
                controller.check(automatic=True)
            with patch('uploader.self_update.find_update', side_effect=OSError('offline')):
                with self.assertRaisesRegex(OSError, 'offline'):
                    operations[0]()
            controller.events.put(('error', 'offline'))
            controller.events.put(('done', None))
            controller.poll()

            window = Mock()
            status = Mock()
            button = Mock()
            ttk_stub = SimpleNamespace(
                Label=Mock(return_value=Mock()),
                Progressbar=Mock(return_value=Mock()),
                Frame=Mock(side_effect=[Mock(), Mock()]),
                # Update, Cancel and Later are distinct native controls.
                Button=Mock(side_effect=[button, Mock(), Mock()]),
            )
            tkinter_stub = SimpleNamespace(
                Toplevel=Mock(return_value=window),
                StringVar=Mock(return_value=status),
                ttk=ttk_stub,
            )
            with (
                patch('uploader.update_ui.tk', tkinter_stub),
                patch('uploader.update_ui.ttk', ttk_stub),
                patch('uploader.update_ui.Button', ttk_stub.Button),
                patch('uploader.update_ui.EmbeddedWindow', return_value=window) as embedded,
            ):
                controller.open_updates()
            self.assertEqual(len(operations), 1)
            self.assertIs(controller.window, window)
            embedded.assert_called_once_with(controller.root, size=_UPDATE_DIALOG_SIZE)
            window.withdraw.assert_called_once_with()
            window.deiconify.assert_called_once_with()
            window.geometry.assert_not_called()
            window.grab_set.assert_not_called()
            tkinter_stub.Toplevel.assert_not_called()
            shown_text = str(status.set.call_args.args[0])
            self.assertIn(asset.version, shown_text)
            button.configure.assert_any_call(
                state='normal', text='Update', command=controller.download
            )

    def test_cold_start_fresh_check_completes_after_done_event(self) -> None:
        """A cold automatic check validates and presents its first release.

        Returns:
            None: Confirms fresh cache write and checked/done UI completion.
        """
        controller = self.controller()
        controller.installer = None
        controller.asset = None
        controller.show = Mock()
        asset = ReleaseAsset(
            '1.2.3', 'PHPGalleryUploader-1.2.3-Setup.exe',
            'https://github.com/klusik/PHP_gallery/releases/download/v1/PHPGalleryUploader-1.2.3-Setup.exe',
            100, 'a' * 64, 1, 1,
        )
        with tempfile.TemporaryDirectory() as directory:
            controller.state_path = Path(directory) / 'state.json'
            operations: list[Callable[[], None]] = []

            def capture(operation: Callable[[], None]) -> None:
                """Capture the worker operation and mirror its busy admission state.

                Args:
                    operation (Callable[[], None]): Background check body.
                Returns:
                    None: Stores the operation for deterministic execution.
                """
                operations.append(operation)
                controller.busy = True

            controller.run_worker = capture
            with patch('uploader.update_ui.time.time', return_value=4000):
                controller.automatic_check()
            self.assertTrue(controller.cached_offer_loaded)
            with patch('uploader.self_update.find_update', return_value=asset):
                operations[0]()
            controller.events.put(('done', None))
            controller.poll()
            stored = json.loads(controller.state_path.read_text(encoding='utf-8'))
        self.assertEqual(stored['available'], asdict(asset))
        self.assertFalse(controller.busy)
        self.assertIn(asset.version, controller.status.set.call_args.args[0])
        controller.action.configure.assert_any_call(
            state='normal', text='Update', command=controller.download
        )

    def test_actual_update_version_clears_old_cached_offer(self) -> None:
        """A newer installed app version invalidates its old-process offer cache.

        Returns:
            None: Confirms the stale cache is cleared for the current version.
        """
        controller = self.controller()
        controller.version = '1.2.3'
        old_asset = ReleaseAsset(
            '1.2.0', 'PHPGalleryUploader-1.2.0-Setup.exe',
            'https://github.com/klusik/PHP_gallery/releases/download/v1/PHPGalleryUploader-1.2.0-Setup.exe',
            100, 'a' * 64, 1, 1,
        )
        with tempfile.TemporaryDirectory() as directory:
            controller.state_path = Path(directory) / 'state.json'
            controller.state_path.write_text(json.dumps({
                'last_check': 100,
                'version': '1.0.0',
                'available': asdict(old_asset),
            }), encoding='utf-8')
            controller.restore_cached_offer()
            cached = json.loads(controller.state_path.read_text(encoding='utf-8'))
        self.assertIsNone(cached['available'])
        self.assertEqual(cached['version'], controller.version)
        controller.app.set_update_available.assert_called_once_with(None)

    def test_close_cancels_download_and_waits_for_done_event(self) -> None:
        """Shutdown waits for worker completion without changing the indicator.

        Returns:
            None: Confirms cancellation precedes close and preserves app-owned state.
        """
        controller = self.controller()
        controller.cancel = threading.Event()
        controller.busy = True
        controller.app.close = Mock()
        controller.app.set_update_available('1.2.3')
        controller.app.set_update_available.reset_mock()
        self.assertTrue(controller.request_close())
        self.assertTrue(controller.cancel.is_set())
        controller.app.close.assert_not_called()
        controller.events.put(('done', None))
        controller.poll()
        controller.app.close.assert_called_once()
        self.assertFalse(controller.auto_install)
        controller.app.set_update_available.assert_not_called()

    def test_handoff_does_not_emit_ready_before_helper_acknowledgment(self) -> None:
        """Keep the application open when the helper handshake fails.

        Returns:
            None: Confirms no ready event or window shutdown follows refusal.
        """
        controller = self.controller()
        with patch('uploader.update_helper.prepare_helper', return_value=Path('ticket.json')), patch('uploader.update_helper.launch_helper', side_effect=RuntimeError('not ready')):
            with self.assertRaisesRegex(RuntimeError, 'not ready'):
                controller.handoff()
        self.assertTrue(controller.events.empty())
        controller.root.destroy.assert_not_called()

    def test_checkpoint_precedes_helper_and_close_follows_acknowledged_launch(self) -> None:
        """Order checkpoint, nonce binding and helper readiness before shutdown.

        Returns:
            None: The original app remains open until the complete ordered
                checkpoint and helper handoff has succeeded.
        """
        controller = self.controller()
        order: list[str] = []
        controller.app.prepare_update_checkpoint.side_effect = (
            lambda _version: order.append("prepare_checkpoint")
        )
        controller.app.wait_for_update_checkpoint.side_effect = (
            lambda: order.append("checkpoint")
        )
        controller.app.bind_update_checkpoint.side_effect = (
            lambda _ticket: order.append("bind")
        )
        controller.app.close.side_effect = lambda *, for_update=False: order.append("close")

        def prepare(
            _installer: Path, _version: str, _sha256: str, _size: int,
        ) -> Path:
            """Record helper staging after durable Watcher checkpointing.

            Args:
                _installer (Path): Verified temporary installer path.
                _version (str): Selected release version.
                _sha256 (str): Expected installer content digest.
                _size (int): Expected installer byte count.

            Returns:
                Path: Fixture ticket passed to the nonce-binding callback.
            """
            order.append("prepare")
            return Path("ticket.json")

        def launch(_ticket: Path) -> None:
            """Record helper readiness after checkpoint nonce binding.

            Args:
                _ticket (Path): Prepared helper ticket path.

            Returns:
                None: Records successful readiness for the ordering assertion.
            """
            order.append("launch")

        with patch("uploader.update_helper.prepare_helper", side_effect=prepare), \
                patch("uploader.update_helper.launch_helper", side_effect=launch), \
                patch(
                    "uploader.update_helper.installed_identity",
                    return_value=Path("PHPGalleryUploader.exe"),
                ), \
                patch("uploader.self_update.retire_download_session"):
            controller.prepare_handoff()
            controller.poll()
        self.assertEqual(
            ["prepare_checkpoint", "checkpoint", "prepare", "bind", "launch", "close"], order,
        )

    def test_checkpoint_wait_failure_never_prepares_or_launches_helper(self) -> None:
        """An unsafe or timed-out checkpoint leaves app and installer untouched.

        Returns:
            None: The helper is not prepared and no shutdown event is published.
        """
        for failure in (ValueError("unsafe checkpoint"), TimeoutError("still busy")):
            with self.subTest(failure=type(failure).__name__):
                controller = self.controller()
                controller.app.wait_for_update_checkpoint.side_effect = failure
                with patch("uploader.update_helper.prepare_helper") as prepare, \
                        patch("uploader.update_helper.launch_helper") as launch:
                    with self.assertRaises(type(failure)):
                        controller.handoff()
                prepare.assert_not_called()
                launch.assert_not_called()
                self.assertTrue(controller.events.empty())
                controller.app.close.assert_not_called()

    def test_launcher_admission_guards_preserve_method_docstrings(self) -> None:
        """Every work-entry handler refuses new work during installation drain.

        Returns:
            None: Each entry point checks the update guard before work.
        """
        source_root = Path(__file__).resolve().parents[1] / 'uploader' / 'watcher' / 'ui'
        methods = {}
        for source_path in source_root.rglob('*.py'):
            tree = ast.parse(
                source_path.read_text(encoding='utf-8'), filename=str(source_path),
            )
            for node in ast.walk(tree):
                if isinstance(node, ast.ClassDef):
                    methods.update({
                        method.name: method for method in node.body
                        if isinstance(method, ast.FunctionDef)
                    })
        names = ('start', 'start_manual_upload', 'start_ai_worker', 'launch_manual_job', 'resume_manual_upload', 'retry_failed_import', 'rebuild_manual_preflight', 'test_connection', 'revoke_api_key', 'repair_dependencies', 'repair_semantic_ai_dependencies', 'save_config')
        for name in names:
            method = methods[name]
            self.assertIsNotNone(ast.get_docstring(method), name)
            leading_admission_tests = []
            for statement in method.body[1:]:
                if not isinstance(statement, ast.If):
                    break
                leading_admission_tests.append(ast.unparse(statement.test))
            self.assertTrue(
                any(
                    'self.updates.blocked()' in test
                    for test in leading_admission_tests
                ),
                name,
            )
        connection = methods['open_connection_dialog']
        callback = next(node for node in connection.body if isinstance(node, ast.FunctionDef) and node.name == 'apply_values')
        callback_admission_tests = []
        for statement in callback.body[1:]:
            if not isinstance(statement, ast.If):
                break
            callback_admission_tests.append(ast.unparse(statement.test))
        self.assertTrue(any(
            'self.updates.blocked()' in test
            for test in callback_admission_tests
        ))

    def test_nonfinite_and_oversized_throttle_state_recovers(self) -> None:
        """Recover from nonfinite timestamps and oversized throttle state.

        Returns:
            None: Confirms invalid or oversized cache data cannot suppress checks.
        """
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'state.json'
            for number in ('NaN', 'Infinity', '-Infinity', '"NaN"', '"inf"'):
                path.write_text('{"last_check": ' + number + '}', encoding='utf-8')
                self.assertTrue(check_due(path, 100), number)
            path.write_text('{"last_check": 100, "extra": "' + 'x' * 17000 + '"}', encoding='utf-8')
            self.assertTrue(check_due(path, 101))

    def test_download_session_preserves_unknown_content_and_unmarked_directory(self) -> None:
        """Keep unrelated data even inside correctly named directories.

        Returns:
            None: Asserts cleanup refuses unknown ownership and contents.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            unknown = root / ('download-' + 'a' * 32)
            unknown.mkdir()
            keep = unknown / 'precious.txt'
            keep.write_text('keep', encoding='utf-8')
            with self.assertRaises(UpdateError):
                retire_download_session(unknown, root)
            self.assertEqual(keep.read_text(encoding='utf-8'), 'keep')
            owned = create_download_session(root)
            extra = owned / 'uploader-update-abcdefgh.exe'
            extra.write_bytes(b'unregistered file')
            with self.assertRaises(UpdateError):
                retire_download_session(owned, root)
            self.assertTrue(extra.exists())
            self.assertTrue((owned / 'ownership.json').exists())

    def test_owned_download_session_retirement_is_precise(self) -> None:
        """Remove only registered download files and the ownership marker.

        Returns:
            None: Checks exact cleanup effects in the disposable owner.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            owned = create_download_session(root)
            installer = owned / 'uploader-update-abcdefgh.exe'
            installer.write_bytes(b'fixture')
            _record_download_file(owned, installer.name)
            retire_download_session(owned, root)
            self.assertFalse(owned.exists())
            self.assertTrue(root.exists())

    def test_reparse_ancestor_refuses_session_cleanup(self) -> None:
        """Check every cleanup ancestor for redirected storage.

        Returns:
            None: Asserts the redirected storage fails before deletion.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            owned = create_download_session(root)
            with patch('uploader.self_update.reject_reparse_path', side_effect=ValueError('reparse')):
                with self.assertRaises(UpdateError):
                    retire_download_session(owned, root)
            self.assertTrue((owned / 'ownership.json').exists())
            with self.assertRaises(UpdateError):
                retire_download_session(owned, root / 'other-owner')
            self.assertTrue(owned.exists())

    def test_invalid_cached_metadata_is_not_an_offer(self) -> None:
        """Apply release trust checks to cached update metadata.

        Returns:
            None: Rejects invalid URLs, versions, sizes and missing hashes.
        """
        payload = asdict(ReleaseAsset('1.2.3', 'PHPGalleryUploader-1.2.3-Setup.exe', 'https://github.com/klusik/PHP_gallery/releases/download/v1/PHPGalleryUploader-1.2.3-Setup.exe', 100, 'a' * 64, 1, 1))
        for field, value in (('download_url', 'https://example.invalid/setup.exe'), ('sha256', ''), ('size', float('nan')), ('version', '0.0.1')):
            changed = dict(payload)
            changed[field] = value
            with self.assertRaises(UpdateError, msg=field):
                validated_release_asset(changed, '1.0.0')

    def test_cancel_after_verification_retires_session(self) -> None:
        """Cancel a verified download before admitting installer readiness.

        Returns:
            None: Checks cleanup and the absence of a readiness event.
        """
        controller = self.controller()
        controller.run_worker = lambda operation: operation()
        def fixture_download(
            asset: ReleaseAsset,
            directory: Path,
            progress: Callable[[int, int], None],
            cancel: threading.Event,
        ) -> Path:
            """Create a registered harmless file inside the owned download session.

            Args:
                asset (ReleaseAsset): Verified installer metadata requested by the controller.
                directory (Path): Controller-owned download session directory.
                progress (Callable[[int, int], None]): Byte progress callback, unused by
                    this fixture because no transfer occurs.
                cancel (threading.Event): Cancellation event owned by the controller;
                    verification triggers it in this test after download returns.
            Returns:
                Path: Registered fixture file within the owned session.
            """
            path = directory / 'uploader-update-abcdefgh.exe'
            path.write_bytes(b'fixture')
            _record_download_file(directory, path.name)
            return path
        with tempfile.TemporaryDirectory() as directory:
            controller.state_path = Path(directory) / 'state.json'
            with patch('uploader.self_update.download_update', side_effect=fixture_download), patch('uploader.self_update.verify_installer', side_effect=lambda path, asset: controller.cancel.set()):
                with self.assertRaises(UpdateCancelled):
                    controller.download()
            self.assertEqual(list(Path(directory).iterdir()), [])
            self.assertFalse(any(kind == 'downloaded' for kind, value in list(controller.events.queue)))

    def test_cancel_before_processing_downloaded_does_not_install(self) -> None:
        """Late cancellation rejects installer handoff without clearing an offer.

        Returns:
            None: Confirms cancellation retires the download and retains the offer.
        """
        controller = self.controller()
        controller.install = Mock()
        with tempfile.TemporaryDirectory() as directory:
            controller.state_path = Path(directory) / 'state.json'
            owned = create_download_session(Path(directory))
            controller.cancel.set()
            existing_asset = controller.asset
            controller.events.put(('downloaded', owned / 'uploader-update-abcdefgh.exe'))
            controller.events.put(('done', None))
            controller.poll()
            controller.install.assert_not_called()
            self.assertFalse(controller.auto_install)
            self.assertIs(controller.asset, existing_asset)
            controller.app.set_update_available.assert_not_called()
            self.assertFalse(owned.exists())

    def test_cancel_while_download_fsync_is_held_waits_for_worker_completion(
        self,
    ) -> None:
        """Keep the real partial owned until held fsync and cancellation finish.

        Returns:
            None: Cancel and Tk polling return while the physical writer remains
                active; cleanup occurs only after fsync resumes and the worker exits.
        """
        # Release Tcl variables from preceding native UI cases on the Tk thread
        # before the held download worker can trigger cycle collection.
        gc.collect()
        controller = self.controller()
        body = b"verified installer bytes held at fsync"
        asset = ReleaseAsset(
            "1.2.3",
            "PHPGalleryUploader-1.2.3-Setup.exe",
            "https://github.com/klusik/PHP_gallery/releases/download/v1/"
            "PHPGalleryUploader-1.2.3-Setup.exe",
            len(body),
            hashlib.sha256(body).hexdigest(),
            1,
            1,
        )
        controller.asset = asset
        controller.installer = None
        controller.progress = {"value": 0.0}
        controller.status.get = Mock(return_value="")
        entered = threading.Event()
        release = threading.Event()
        observed_partials: list[Path] = []
        observed_bytes: list[bytes] = []
        original_fsync = os.fsync
        response = MagicMock()
        response.__enter__.return_value = response
        response.read1.side_effect = [body, b""]
        response.geturl.return_value = asset.download_url

        with tempfile.TemporaryDirectory() as directory:
            updates_root = Path(directory) / "updates"
            controller.state_path = updates_root / "state.json"

            def hold_fsync(descriptor: int) -> None:
                """Pause at real download fsync after observing its owned part.

                Args:
                    descriptor (int): Open descriptor for the active .part file.

                Returns:
                    None: Performs the real fsync only after the fixture releases it.

                Raises:
                    TimeoutError: The fixture did not release the physical write.
                """
                partials = list(updates_root.glob("download-*/uploader-update-*.part"))
                observed_partials.extend(partials)
                if partials:
                    observed_bytes.append(partials[0].read_bytes())
                entered.set()
                if not release.wait(TEST_WORKER_WAIT_SECONDS):
                    raise TimeoutError("fixture did not release held download fsync")
                original_fsync(descriptor)

            with patch(
                "uploader.self_update._open", return_value=response,
            ), patch(
                "uploader.self_update.os.fsync", side_effect=hold_fsync,
            ) as fsync_call, patch(
                "uploader.self_update.verify_installer",
            ) as verify, patch(
                "uploader.update_helper.launch_helper",
            ) as launch:
                controller.download()
                worker = controller.worker
                self.assertIsNotNone(worker)
                assert worker is not None
                try:
                    self.assertTrue(entered.wait(TEST_WORKER_WAIT_SECONDS))
                    self.assertEqual(1, len(observed_partials))
                    partial = observed_partials[0]
                    session = partial.parent
                    self.assertEqual(".part", partial.suffix)
                    self.assertEqual([body], observed_bytes)
                    self.assertTrue(partial.is_file())
                    self.assertTrue(worker.is_alive())
                    self.assertTrue(controller.busy)

                    controller.cancel.set()
                    controller.poll()
                    controller.install()

                    self.assertTrue(controller.cancel.is_set())
                    self.assertTrue(worker.is_alive())
                    self.assertTrue(controller.busy)
                    self.assertTrue(partial.is_file())
                    self.assertEqual(body, partial.read_bytes())
                    self.assertIsNone(controller.installer)
                    self.assertFalse(controller.auto_install)
                    self.assertTrue(controller.root.after.called)
                    verify.assert_not_called()
                    launch.assert_not_called()
                    controller.app.close.assert_not_called()
                finally:
                    release.set()
                    worker.join(TEST_WORKER_WAIT_SECONDS)

                self.assertFalse(worker.is_alive())
                self.assertFalse(partial.exists())
                self.assertFalse(session.exists())
                fsync_call.assert_called_once()
                verify.assert_not_called()
                launch.assert_not_called()
                controller.poll()
                self.assertEqual(
                    {'value': 100.0}, controller.progress,
                    "The download's byte meter reached 100% before fsync.",
                )
                self.assertFalse(getattr(controller, '_preparing_indicator_active', False))

        self.assertFalse(controller.busy)
        self.assertIsNone(controller.installer)
        self.assertFalse(controller.auto_install)
        self.assertFalse(controller.gate.active)
        controller.app.close.assert_not_called()

    def test_ready_handoff_retires_only_its_owned_download(self) -> None:
        """Retire an owned download after helper readiness.

        Returns:
            None: Checks the expected session is removed within its owner root.
        """
        controller = self.controller()
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            controller.state_path = root / 'state.json'
            owned = create_download_session(root)
            controller.installer = owned / 'uploader-update-abcdefgh.exe'
            controller.installer.write_bytes(b'fixture')
            _record_download_file(owned, controller.installer.name)
            with patch('uploader.update_helper.prepare_helper', return_value=Path('ticket.json')), patch('uploader.update_helper.launch_helper'):
                controller.handoff()
            self.assertFalse(owned.exists())
            self.assertTrue(root.exists())
            self.assertEqual(controller.events.get_nowait(), ('handoff_ready', None))


if __name__ == '__main__':
    unittest.main()
