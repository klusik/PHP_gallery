# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/watcher_restart_qt_fixture.py
# Module Type: Hosted native Qt restart adapter
# Purpose: Exercise ordinary persisted Finish through a fresh Qt process owner.
# Responsibilities:
#   - Start the public Qt runner with an exact reconstructed Watcher scene.
#   - Use native navigation and Review/Skip controls while tracking prompts.
#   - Require the saved queue and flight plan to reach durable completion.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Drive one ordinary Watcher Finish restart through the native Qt shell."""

from contextlib import ExitStack
from concurrent.futures import Future, ThreadPoolExecutor
import hashlib
import sys
import time
from typing import TYPE_CHECKING, Literal
from unittest.mock import patch

from PySide6.QtCore import QTimer
from PySide6.QtWidgets import (
    QApplication, QDialog, QMessageBox, QPushButton, QSystemTrayIcon, QWidget,
)

from uploader.flight_jobs import FlightPreferences, SessionPlan
from uploader.config import load_ui_language
from uploader.flight_workflow import FinalizationWorker
from uploader.gui_backend_profile import inspect_gui_profile_work
from uploader.import_commands import ImportActions
from uploader.launcher import desktop_import_actions
from uploader.localization import configure_language
from uploader.models import JsonValue
from uploader.qt_application import RecoveredQtStartupWork, QtWindow, run_qt
from uploader.translation_catalog.watcher_translation_catalog import recovery_text
from uploader.watcher import runtime as watcher_runtime
from uploader.watcher.desktop import DesktopCapture
from uploader.watcher.configuration import DesktopConfiguration
from uploader.watcher.capture_session import (
    StartupFinishAttempt, StartupFinishIntent,
)
from watcher_restart_fixture import PROJECTION_SOURCE_NAMES, RestartDiagnostics, restart_error

if TYPE_CHECKING:
    from watcher_restart_fixture import RestartScene

# Purpose: Bound first-frame startup and all owned Qt actions in the child.
# Type: float. Units: seconds. Scope: one restarted native Qt event loop.
# Consumers: run_qt_restart. Rationale: Allows cold scene setup while remaining
# below the hosted restart fixture's 23-second child deadline.
RESTART_QT_LIFETIME_SECONDS = 20.0
# Purpose: Yield between passive queue and native-owner observations.
# Type: int. Units: milliseconds. Scope: one Qt child observation callback.
# Consumers: run_qt_restart. Rationale: Matches the existing Qt fixture cadence
# without busy-waiting or delaying a normal terminal observation.
RESTART_QT_OBSERVATION_INTERVAL_MS = 25
# Purpose: Keep passive journal and completion reads off the Qt GUI thread.
# Type: int. Units: workers. Scope: one restarted native Qt child.
# Consumers: run_qt_restart. Rationale: One serialized reader preserves exact
# journal order and avoids concurrent filesystem snapshots.
RESTART_QT_QUEUE_READERS = 1
# Purpose: Require two real event-loop observations on each restricted page.
# Type: int. Units: ticks. Scope: the late-recovery native GUI fixture.
# Consumers: run_qt_late_restart. Rationale: One rendered page transition and
# one later timer turn prove both visible controls and active event processing.
LATE_PAGE_RESPONSIVE_TICKS = 2


def run_qt_restart(scene: 'RestartScene') -> dict[str, JsonValue]:
    """Run the actual Qt startup Finish and explicit uncertain-head Skip.

    Args:
        scene (RestartScene): Fresh-process profile, exact persisted session,
            reconstructed saved authorization and passive queue reader.
    Returns:
        dict[str, JsonValue]: Actual UI actions, modal counts, blocked-head
            evidence, Activity reachability and bounded scope notes.
    Raises:
        RuntimeError: Qt startup or a required durable/UI state did not complete.
    """
    report: dict[str, JsonValue] = {
        'actions': [],
        'prompt_count': 0,
        'confirmation_count': 0,
        'retained_before_review': False,
        'receipt_confirmation_available': False,
        'activity_reachable': False,
        'decision_started_at': None,
        'scope_notes': [],
    }
    failures: list[str] = []
    owner = DesktopCapture(
        scene.store, lambda: scene.config, scene.mode, lambda: scene.target,
    )
    startup_finish_calls: list[bool] = []
    original_resume = owner.resume_pending_finish

    def tracked_resume(
        intent: StartupFinishIntent, expected_binding: str | None = None,
    ) -> StartupFinishAttempt:
        """Record actual automatic startup admission and preserve its result.

        Args:
            intent (StartupFinishIntent): Real startup cancellation fence.
            expected_binding (str | None): Binding pinned by an inspection retry.
        Returns:
            StartupFinishAttempt: The original owner's unmodified result.
        """
        startup_finish_calls.append(True)
        return original_resume(intent, expected_binding)

    owner.resume_pending_finish = tracked_resume
    window_holder: list[QtWindow] = []
    timer_holder: list[QTimer] = []
    queue_reader = ThreadPoolExecutor(
        max_workers=RESTART_QT_QUEUE_READERS,
        thread_name_prefix='QtRestartJournalRead',
    )
    queue_future: Future[tuple[dict[str, JsonValue], bool]] | None = None
    stage = {'name': 'waiting_for_startup'}
    finalizer: FinalizationWorker | None = None
    expect_review = scene.expect_review
    decision_started_at: float | None = None
    deadline = time.monotonic() + RESTART_QT_LIFETIME_SECONDS
    language = load_ui_language(scene.profile)
    configure_language(language)
    skip_caption = recovery_text(language, 'watch_recovery_skip')

    def reject_unexpected_prompt() -> QMessageBox.StandardButton:
        """Return the safe negative result for unexpected native prompts.

        Returns:
            QMessageBox.StandardButton: No, so no unexpected operation is
                accepted by the fixture.
        """
        return QMessageBox.StandardButton.No

    def guarded_question(
        parent: QWidget | None, title: str, text: str,
        buttons: QMessageBox.StandardButtons = QMessageBox.StandardButton.NoButton,
        default_button: QMessageBox.StandardButton = QMessageBox.StandardButton.NoButton,
    ) -> QMessageBox.StandardButton:
        """Count prompts and consent only to the scoped Skip confirmation.

        Args:
            parent (QWidget | None): Native owner requested by Qt.
            title (str): Prompt caption.
            text (str): Prompt details.
            buttons (QMessageBox.StandardButtons): Available native choices.
            default_button (QMessageBox.StandardButton): Qt default choice.
        Returns:
            QMessageBox.StandardButton: Yes only for the exact Skip decision;
                otherwise No rejects the prompt.
        """
        del parent, buttons, default_button
        report['prompt_count'] = int(report['prompt_count']) + 1
        if title == skip_caption and text == skip_caption:
            report['confirmation_count'] = int(report['confirmation_count']) + 1
            return QMessageBox.StandardButton.Yes
        failures.append('Unexpected QMessageBox question.')
        return reject_unexpected_prompt()

    def guarded_notice(
        parent: QWidget | None, title: str, text: str,
        buttons: QMessageBox.StandardButtons = QMessageBox.StandardButton.Ok,
        default_button: QMessageBox.StandardButton = QMessageBox.StandardButton.NoButton,
    ) -> QMessageBox.StandardButton:
        """Count and dismiss unexpected notices while failing the fixture.

        Args:
            parent (QWidget | None): Native owner requested by Qt.
            title (str): Prompt caption.
            text (str): Prompt details.
            buttons (QMessageBox.StandardButtons): Available native choices.
            default_button (QMessageBox.StandardButton): Qt default choice.
        Returns:
            QMessageBox.StandardButton: A safe negative choice where available.
        """
        del parent, title, text, default_button
        report['prompt_count'] = int(report['prompt_count']) + 1
        failures.append('Unexpected QMessageBox notice.')
        if buttons & QMessageBox.StandardButton.No:
            return QMessageBox.StandardButton.No
        if buttons & QMessageBox.StandardButton.Cancel:
            return QMessageBox.StandardButton.Cancel
        return QMessageBox.StandardButton.Ok

    def guarded_about(parent: QWidget | None, title: str, text: str) -> None:
        """Count and record an unexpected informational modal.

        Args:
            parent (QWidget | None): Native owner requested by Qt.
            title (str): Prompt caption.
            text (str): Prompt details.
        Returns:
            None: The non-mutating prompt is recorded as a fixture failure.
        """
        del parent, title, text
        report['prompt_count'] = int(report['prompt_count']) + 1
        failures.append('Unexpected QMessageBox about dialog.')

    def guarded_dialog_exec(dialog: QDialog) -> QDialog.DialogCode:
        """Reject and count any unexpected blocking native dialog execution.

        Args:
            dialog (QDialog): Dialog whose blocking exec was requested.
        Returns:
            QDialog.DialogCode: Rejected so no unrequested action proceeds.
        """
        del dialog
        report['prompt_count'] = int(report['prompt_count']) + 1
        failures.append('Unexpected blocking QDialog.')
        return QDialog.DialogCode.Rejected

    def items_from_queue(queue: dict[str, JsonValue]) -> list[dict[str, JsonValue]]:
        """Extract the journal's ordered concrete queue item rows.

        Args:
            queue (dict[str, JsonValue]): Complete persisted WatchQueueStore row.
        Returns:
            list[dict[str, JsonValue]]: Ordered journal items only.
        Raises:
            RuntimeError: The persisted row has no typed item collection.
        """
        raw_items = queue.get('items')
        if not isinstance(raw_items, list) or any(
            not isinstance(item, dict) for item in raw_items
        ):
            raise RuntimeError('Restart queue has no typed item collection.')
        return raw_items

    def read_saved_state() -> tuple[dict[str, JsonValue], bool]:
        """Read exact durable queue and terminal plan state off the GUI thread.

        Returns:
            tuple[dict[str, JsonValue], bool]: Current journal and verified
                SessionPlan completion when the queue has a terminal marker.
        """
        queue = scene.read_queue()
        plan_completed = (
            SessionPlan.load(scene.directory).completed
            if queue.get('completed') is True else False
        )
        return queue, plan_completed

    def finish_child() -> None:
        """Stop the real Qt event loop after terminal owners are quiescent.

        Returns:
            None: run_qt performs its normal aboutToQuit cleanup.
        """
        application = QApplication.instance()
        if application is not None:
            application.quit()

    def fail_child(reason: str) -> None:
        """Capture a safe fixture failure and leave the event loop promptly.

        Args:
            reason (str): Fixed local cause without credentials or paths.
        Returns:
            None: The caller raises after run_qt finishes native cleanup.
        """
        print(reason, file=sys.stderr, flush=True)
        failures.append(reason)
        finish_child()

    def observe() -> None:
        """Drive the actual Qt controls and observe durable completion.

        Returns:
            None: Advances one bounded native UI stage or records a failure.
        """
        if failures:
            finish_child()
            return
        nonlocal queue_future, decision_started_at, finalizer
        if time.monotonic() >= deadline:
            fail_child(f'Qt restart fixture deadline expired in {stage["name"]}.')
            return
        try:
            if not window_holder:
                windows = tuple(
                    widget for widget in QApplication.topLevelWidgets()
                    if isinstance(widget, QtWindow)
                )
                if not windows:
                    return
                window_holder.append(windows[0])
            window = window_holder[0]
            capture = window.capture
            if capture is None:
                fail_child('Qt restart window has no Watcher view.')
                return
            if stage['name'] == 'waiting_for_startup':
                if not startup_finish_calls or owner.finalizer is None:
                    return
                if finalizer is None:
                    finalizer = owner.finalizer
                if not expect_review:
                    stage['name'] = 'waiting_for_terminal'
                else:
                    worker = owner.worker
                    if (worker is None or worker._queue is None
                            or worker.recovery_coordinator is None or not worker.is_alive()):
                        return
                    # The verified projection already has durable readback.
                    # Opening the file for every GUI tick can block the Windows
                    # writer's next atomic replace. Read it strictly at exit.
                    items = items_from_queue(worker._queue.committed_snapshot())
                    if (len(items) < 2 or items[0].get('state') != 'uncertain'
                            or items[1].get('state') != 'observed'
                            or capture._busy):
                        return
                    report['retained_before_review'] = True
                    activity = window.findChild(QPushButton, 'rail-activity')
                    watcher = window.findChild(QPushButton, 'rail-watcher')
                    if activity is None or watcher is None:
                        fail_child('Qt navigation controls are unavailable.')
                        return
                    activity.click()
                    report['actions'].append('activity')
                    report['activity_reachable'] = (
                        window.tabs.currentWidget() is window._pages['activity']
                    )
                    watcher.click()
                    if not report['activity_reachable']:
                        fail_child('Native Activity navigation did not become active.')
                        return
                    report['actions'].append('watcher')
                    if window.tabs.currentWidget() is not window._pages['watcher']:
                        fail_child('Native Watcher navigation did not become active.')
                        return
                    stage['name'] = 'waiting_for_review_button'

            if stage['name'] == 'waiting_for_review_button':
                if not capture.review_button.isEnabled():
                    return
                capture.review_button.click()
                report['actions'].append('review')
                stage['name'] = 'waiting_for_review'
                return

            if stage['name'] == 'waiting_for_review':
                dialog = capture._review_dialog
                if dialog is None or not dialog.isVisible():
                    return
                receipt = dialog.findChild(QPushButton, 'watchRecovery-receipt')
                available = receipt is not None and receipt.isEnabled()
                report['receipt_confirmation_available'] = available
                if available:
                    fail_child('Unverified receipt confirmation became available.')
                    return
                skip = dialog.findChild(QPushButton, 'watchRecovery-skip')
                if skip is None or not skip.isEnabled():
                    return
                decision_started_at = time.monotonic()
                skip.click()
                report['decision_started_at'] = decision_started_at
                report['actions'].append('skip')
                stage['name'] = 'waiting_for_terminal'
                return

            if stage['name'] == 'waiting_for_terminal':
                if capture.busy() or owner.snapshot().alive:
                    return
                if queue_future is None:
                    queue_future = queue_reader.submit(read_saved_state)
                    return
                if not queue_future.done():
                    return
                queue, plan_completed = queue_future.result()
                if queue.get('completed') is not True or not plan_completed:
                    fail_child('The retired finalizer left an incomplete saved queue or plan.')
                    return
                items = items_from_queue(queue)
                if owner.finalizer is not finalizer:
                    fail_child('The original startup Finish had to be replaced.')
                    return
                report['same_startup_finalizer'] = True
                expected_first = 'skipped' if expect_review else 'acknowledged'
                if (len(items) < 2 or items[0].get('state') != expected_first
                        or any(item.get('state') != 'acknowledged' for item in items[1:])):
                    fail_child('Terminal FIFO dispositions do not match the scenario.')
                    return
                report['scope_notes'] = [
                    'Ordinary startup Finish used run_qt recoverable capture.',
                    'The lost-reply head received only its explicit Skip.'
                    if expect_review else
                    'All saved FIFO uploads completed without GUI decisions.',
                    'The following item completed after its server retry response.',
                ]
                finish_child()
        except Exception as error:
            fail_child(f'Qt restart observation failed: {type(error).__name__}.')

    def ready() -> None:
        """Start queued observations after run_qt admits the first frame.

        Returns:
            None: The ordinary persisted Finish branch runs before the timer.
        """
        timer = QTimer()
        timer.setInterval(RESTART_QT_OBSERVATION_INTERVAL_MS)
        timer.timeout.connect(observe)
        timer_holder.append(timer)
        timer.start()
        QTimer.singleShot(0, observe)

    with ExitStack() as patches:
        patches.enter_context(
            patch.object(
                QMessageBox, 'question', new=staticmethod(guarded_question),
            ),
        )
        for method_name in ('information', 'warning', 'critical'):
            patches.enter_context(
                patch.object(
                    QMessageBox, method_name, new=staticmethod(guarded_notice),
                ),
            )
        patches.enter_context(
            patch.object(
                QMessageBox, 'about', new=staticmethod(guarded_about),
            ),
        )
        patches.enter_context(
            patch.object(
                QDialog, 'exec', new=guarded_dialog_exec,
            ),
        )
        patches.enter_context(
            patch.object(
                QSystemTrayIcon, 'isSystemTrayAvailable', return_value=False,
            ),
        )
        try:
            run_qt(
                profile=scene.profile, version=watcher_runtime.APP_VERSION,
                gallery_address=scene.config.gallery_url,
                history_limit=scene.config.activity_history_limit,
                close_to_tray=False, start_minimized=False,
                activation_requested=lambda: False, ready=ready,
                capture=owner, recoverable_capture=True, resume_capture=False,
            )
        finally:
            queue_reader.shutdown(wait=True, cancel_futures=True)

    if failures:
        raise RuntimeError('; '.join(failures))
    if not window_holder:
        raise RuntimeError('Qt did not publish its native window.')
    if timer_holder and timer_holder[0].isActive():
        timer_holder[0].stop()
    if owner.snapshot().alive:
        raise RuntimeError('Qt exited while a physical Watcher owner remained.')
    expected_actions = (
        ['activity', 'watcher', 'review', 'skip'] if expect_review else []
    )
    if report['actions'] != expected_actions:
        raise RuntimeError('Native Qt action sequence did not match the scene.')
    expected_prompts = 1 if expect_review else 0
    if (report['prompt_count'] != expected_prompts
            or report['confirmation_count'] != expected_prompts):
        raise RuntimeError('Native Qt prompt count did not match the scene.')
    return report


def run_qt_late_restart(
    scene: 'RestartScene', *, diagnostics: RestartDiagnostics | None = None,
) -> dict[str, JsonValue]:
    """Restore an exact journal only after restricted Qt pages respond.

    Args:
        scene (RestartScene): Fresh profile and exact loopback-backed session.
        diagnostics (RestartDiagnostics | None): Optional owned lifecycle recorder.
    Returns:
        dict[str, JsonValue]: Page probes, exact Finish identity, and durable
            terminal queue evidence from one unchanged Qt window.
    Raises:
        RuntimeError: Startup recovery, UI responsiveness, or exact completion
            did not meet the bounded fixture contract.
    """
    report: dict[str, JsonValue] = {
        'actions': [], 'probe_actions': [], 'prompt_count': 0,
        'confirmation_count': 0, 'receipt_confirmation_available': False,
        'retained_before_review': False,
        'photos_probe_count': 0, 'activity_probe_count': 0,
        'photos_responsive': False, 'activity_responsive': False,
        'restricted_shell_observed': False, 'restored_exact_bytes': False,
        'same_window': False, 'same_page_after_recovery': False,
        'finish_call_count': 0, 'finish_candidate_exact': False,
        'same_startup_finalizer': False,
    }
    failures: list[str] = []
    journal_path = scene.directory / 'watch-drain.json'
    held_path = scene.directory.parent / 'watch-drain.fixture-held'
    original_bytes = journal_path.read_bytes()
    if held_path.exists():
        raise RuntimeError('The private late-recovery marker already exists.')
    journal_path.replace(held_path)
    original_digest = hashlib.sha256(original_bytes).hexdigest()
    binding = scene.target.binding()
    scope = scene.target.session.approved_scope()
    initial = inspect_gui_profile_work(
        scene.profile, capture_binding=binding, capture_scope=scope,
        restart_version=watcher_runtime.APP_VERSION,
        linked_history_recovery=True,
    )
    retry_target = initial.retry_target
    if (not initial.blocked or retry_target is None
            or retry_target.session_directory != scene.directory):
        held_path.replace(journal_path)
        raise RuntimeError('The missing journal did not produce its exact retry target.')

    if diagnostics is not None:
        diagnostics.mark('missing_journal_retry_target_verified', 'qt_readiness')
    desktop = DesktopConfiguration(scene.store, scene.config, scene.mode)
    desktop.target = scene.target
    startup_owner: list[DesktopCapture] = []
    startup_finish_calls: list[bool] = []

    def verify() -> RecoveredQtStartupWork | Literal[False] | None:
        """Reinspect the production profile contract for the exact retry target.

        Returns:
            RecoveredQtStartupWork | Literal[False] | None: Exact usable commands, False
                for a terminal refusal, or None while the primary is absent.
        """
        work = inspect_gui_profile_work(
            scene.profile, capture_binding=binding, capture_scope=scope,
            restart_version=watcher_runtime.APP_VERSION,
            linked_history_recovery=True,
            expected_retry_target=retry_target,
        )
        if work.retryable_io:
            return None
        if (work.blocked or work.retry_target != retry_target
                or not work.retry_target_verified):
            if (work.blocked and work.retry_target == retry_target
                    and not work.retry_target_verified):
                return None
            return False
        candidate = work.retry_finish
        if candidate is None or candidate.binding != binding:
            return False
        mode_snapshot = scene.mode.view()
        config_snapshot = desktop.current()
        values = desktop.settings.load()
        flight_preferences = FlightPreferences.load(scene.profile / 'flights')
        capture = DesktopCapture(
            scene.store, desktop.current, scene.mode, desktop.active,
            desktop.restore_capture_access, desktop.persist_revoked_config,
            desktop.persist_abandoned_config,
        )
        original_resume = capture.resume_pending_finish

        def tracked_resume(
            intent: StartupFinishIntent, expected_binding: str | None = None,
        ) -> StartupFinishAttempt:
            """Prove the mounted Finish keeps the exact inspected candidate.

            Args:
                intent (StartupFinishIntent): Qt cancellation and candidate fence.
                expected_binding (str | None): Expected startup destination.
            Returns:
                StartupFinishAttempt: Unchanged result from DesktopCapture.
            """
            startup_finish_calls.append(intent.expected_candidate is candidate)
            return original_resume(intent, expected_binding)

        capture.resume_pending_finish = tracked_resume
        startup_owner.append(capture)

        def is_current() -> bool:
            """Keep the verified mode, config object, and live target unchanged.

            Returns:
                bool: True only while every captured admission owner is current.
            """
            return (
                scene.mode.presentation_view() is mode_snapshot
                and desktop.current() is config_snapshot
                and desktop.target is scene.target
            )

        imports = desktop_import_actions(
            scene.store, desktop.current, lambda: scene.mode, desktop.active,
        )
        if not isinstance(imports, ImportActions):
            return False
        return RecoveredQtStartupWork(
            work, capture, imports, desktop.settings,
            is_current=is_current, settings_values=values,
            flight_preferences=flight_preferences,
        )

    window_holder: list[QtWindow] = []
    timer_holder: list[QTimer] = []
    queue_reader = ThreadPoolExecutor(
        max_workers=RESTART_QT_QUEUE_READERS,
        thread_name_prefix='QtLateRestartJournalRead',
    )
    queue_future: Future[tuple[dict[str, JsonValue], bool]] | None = None
    stage = {'name': 'waiting_for_window'}
    phase_ticks = 0
    observation_error: Exception | None = None
    finalizer: FinalizationWorker | None = None
    deadline = time.monotonic() + RESTART_QT_LIFETIME_SECONDS
    if diagnostics is not None:
        diagnostics.observed['qt_deadline_monotonic'] = deadline

    def reject_question(
        parent: QWidget | None, title: str, text: str,
        buttons: QMessageBox.StandardButtons = QMessageBox.StandardButton.NoButton,
        default_button: QMessageBox.StandardButton = QMessageBox.StandardButton.NoButton,
    ) -> QMessageBox.StandardButton:
        """Reject every prompt; this unattended recovery must be silent.

        Args:
            parent (QWidget | None): Prompt's native parent.
            title (str): Prompt title.
            text (str): Prompt contents.
            buttons (QMessageBox.StandardButtons): Available choices.
            default_button (QMessageBox.StandardButton): Suggested choice.
        Returns:
            QMessageBox.StandardButton: Safe negative response.
        """
        del parent, title, text, buttons, default_button
        report['prompt_count'] = int(report['prompt_count']) + 1
        failures.append('Unexpected Qt recovery prompt.')
        return QMessageBox.StandardButton.No

    def reject_notice(
        parent: QWidget | None, title: str, text: str,
        buttons: QMessageBox.StandardButtons = QMessageBox.StandardButton.Ok,
        default_button: QMessageBox.StandardButton = QMessageBox.StandardButton.NoButton,
    ) -> QMessageBox.StandardButton:
        """Count and dismiss an unexpected native message.

        Args:
            parent (QWidget | None): Prompt's native parent.
            title (str): Prompt title.
            text (str): Prompt contents.
            buttons (QMessageBox.StandardButtons): Available choices.
            default_button (QMessageBox.StandardButton): Suggested choice.
        Returns:
            QMessageBox.StandardButton: Safe negative response when available.
        """
        del parent, title, text, default_button
        report['prompt_count'] = int(report['prompt_count']) + 1
        failures.append('Unexpected Qt recovery notice.')
        if buttons & QMessageBox.StandardButton.No:
            return QMessageBox.StandardButton.No
        if buttons & QMessageBox.StandardButton.Cancel:
            return QMessageBox.StandardButton.Cancel
        return QMessageBox.StandardButton.Ok

    def reject_dialog(dialog: QDialog) -> QDialog.DialogCode:
        """Reject and count any blocking native dialog execution.

        Args:
            dialog (QDialog): Dialog whose blocking execution was requested.
        Returns:
            QDialog.DialogCode: Rejected so no unrequested action proceeds.
        """
        del dialog
        report['prompt_count'] = int(report['prompt_count']) + 1
        failures.append('Unexpected Qt recovery dialog.')
        return QDialog.DialogCode.Rejected

    def read_saved_state() -> tuple[dict[str, JsonValue], bool]:
        """Read exact queue and terminal SessionPlan off the GUI thread.

        Returns:
            tuple[dict[str, JsonValue], bool]: Durable queue and plan completion.
        """
        queue = scene.read_queue()
        completed = (
            SessionPlan.load(scene.directory).completed
            if queue.get('completed') is True else False
        )
        return queue, completed

    def finish_child() -> None:
        """Quit through Qt's regular shutdown path after terminal proof.

        Returns:
            None: Requests event-loop termination after a completed owner.
        """
        application = QApplication.instance()
        if application is not None:
            application.quit()
            if diagnostics is not None:
                diagnostics.observed['quit_requested'] = True

    def fail_child(reason: str, error: Exception | None = None) -> None:
        """Stop promptly after retaining one redacted fixture failure.

        Args:
            reason (str): Fixed local diagnostic without profile paths or tokens.
            error (Exception | None): Original observation error when available.
        Returns:
            None: Records the failure and quits the native event loop.
        """
        nonlocal observation_error
        observation_error = error
        print(reason, file=sys.stderr, flush=True)
        failures.append(reason)
        if diagnostics is not None:
            diagnostics.observed.update({
                'phase': stage['name'], 'failure_reason': reason,
                'window_published': bool(window_holder),
                'qt_ready_callback': bool(timer_holder),
                'journal_restored': report['restored_exact_bytes'],
                'exact_finish_attached': report['finish_candidate_exact'],
                'quit_next': True,
            })
            if error is not None:
                diagnostics.primary_failure = restart_error(error)
            diagnostics.save()
            if startup_owner:
                try:
                    health = startup_owner[0].watcher_health()
                    diagnostics.observed['worker_health'] = None if health is None else {
                        'reason': health.reason_id, 'phase': health.lifecycle_phase,
                        'pending_count': health.pending_count, 'retry_at_wall': health.retry_at_wall,
                        'transport_state': health.transport_state, 'transport_phase': health.transport_phase,
                        'transport_phase_age_seconds': health.transport_phase_age_seconds,
                        'physical_transport_active': health.physical_transport_active,
                    }
                except Exception as diagnostic_error:
                    diagnostics.observed['worker_health_error'] = type(diagnostic_error).__name__
                diagnostics.save()
        finish_child()

    def observe() -> None:
        """Probe restricted pages, restore the journal, and observe exact Finish.

        Returns:
            None: Advances one timed native GUI or durable-state observation.
        """
        nonlocal queue_future, phase_ticks, finalizer
        if failures:
            finish_child()
            return
        if time.monotonic() >= deadline:
            fail_child(f'Late Qt recovery deadline expired in {stage["name"]}.')
            return
        try:
            if not window_holder:
                windows = tuple(
                    widget for widget in QApplication.topLevelWidgets()
                    if isinstance(widget, QtWindow)
                )
                if not windows:
                    return
                window_holder.append(windows[0])
            window = window_holder[0]
            if not window.isVisible():
                if diagnostics is not None:
                    diagnostics.condition = 'qt_window_visible'
                    diagnostics.observed['window_visible'] = False
                return
            if diagnostics is not None:
                diagnostics.observed['window_visible'] = True
            live_windows = tuple(
                widget for widget in QApplication.topLevelWidgets()
                if isinstance(widget, QtWindow) and widget.isVisible()
            )
            if live_windows != (window,):
                fail_child('The original Qt window was replaced during late recovery.')
                return
            if stage['name'] == 'waiting_for_window':
                if window.capture is not None or window._watcher_notice is None:
                    fail_child('Qt did not open the restricted Watcher shell.')
                    return
                report['restricted_shell_observed'] = True
                report['window_identity'] = id(window)
                button = window.findChild(QPushButton, 'rail-photos')
                if button is None or not button.isEnabled():
                    fail_child('Native Photos navigation is unavailable.')
                    return
                button.click()
                report['probe_actions'].append('photos')
                stage['name'] = 'probing_photos'
                if diagnostics is not None:
                    diagnostics.mark('restricted_shell_opened_photos', 'photos_responsive')
                phase_ticks = 0
                return
            if stage['name'] == 'probing_photos':
                photos = window._pages['photos']
                if (window.tabs.currentWidget() is not photos
                        or not photos.isVisible()):
                    return
                phase_ticks += 1
                report['photos_probe_count'] = phase_ticks
                if phase_ticks < LATE_PAGE_RESPONSIVE_TICKS:
                    return
                report['photos_responsive'] = True
                button = window.findChild(QPushButton, 'rail-activity')
                if button is None or not button.isEnabled():
                    fail_child('Native Activity navigation is unavailable.')
                    return
                button.click()
                report['probe_actions'].append('activity')
                stage['name'] = 'probing_activity'
                if diagnostics is not None:
                    diagnostics.mark('photos_responsive_and_activity_opened', 'activity_responsive')
                phase_ticks = 0
                return
            if stage['name'] == 'probing_activity':
                activity = window.operator.activity
                if (window.tabs.currentWidget() is not activity
                        or not activity.isVisible() or not activity.table.isVisible()):
                    return
                phase_ticks += 1
                report['activity_probe_count'] = phase_ticks
                if phase_ticks < LATE_PAGE_RESPONSIVE_TICKS:
                    return
                report['activity_responsive'] = True
                held_path.replace(journal_path)
                restored = journal_path.read_bytes()
                report['restored_exact_bytes'] = (
                    hashlib.sha256(restored).hexdigest() == original_digest
                    and restored == original_bytes
                )
                if not report['restored_exact_bytes']:
                    fail_child('GUI-triggered journal restoration changed exact bytes.')
                    return
                report['restored_from_gui_after_responsive_pages'] = True
                stage['name'] = 'waiting_for_late_finish'
                if diagnostics is not None:
                    diagnostics.mark('activity_responsive_and_journal_restored', 'exact_finish_attachment')
                return
            if stage['name'] == 'waiting_for_late_finish':
                if window.capture is None:
                    return
                if not startup_owner or not startup_finish_calls:
                    return
                if len(startup_finish_calls) != 1 or not startup_finish_calls[0]:
                    fail_child('Late recovery did not admit the exact Finish once.')
                    return
                if finalizer is None:
                    finalizer = startup_owner[0].finalizer
                    if finalizer is None:
                        return
                report['finish_call_count'] = len(startup_finish_calls)
                report['finish_candidate_exact'] = True
                stage['name'] = 'waiting_for_terminal'
                if diagnostics is not None:
                    diagnostics.mark('exact_finish_attached', 'capture_present_idle_and_owner_stopped')
            if stage['name'] == 'waiting_for_terminal':
                capture = window.capture
                owner = startup_owner[0]
                if capture is None:
                    if diagnostics is not None:
                        diagnostics.condition = 'capture_present'
                        diagnostics.observed['capture_present'] = False
                    return
                busy = capture.busy()
                if diagnostics is not None:
                    diagnostics.observed.update(capture_present=True, capture_busy=busy)
                if busy:
                    if diagnostics is not None:
                        diagnostics.condition = 'capture_command_idle'
                    return
                state = owner.snapshot()
                if diagnostics is not None:
                    diagnostics.observed.update(owner_alive=state.alive, owner_phase=state.phase,
                                                watcher_worker_active=state.watcher_worker_active)
                    diagnostics.condition = (
                        'finish_owner_stopped' if state.alive else 'queue_and_plan_read_completed'
                    )
                if state.alive:
                    return
                if queue_future is None:
                    queue_future = queue_reader.submit(read_saved_state)
                    if diagnostics is not None:
                        diagnostics.observed['queue_read'] = 'pending'
                        diagnostics.mark('finish_owner_stopped', 'queue_and_plan_read_completed')
                    return
                if not queue_future.done():
                    return
                if diagnostics is not None:
                    diagnostics.observed['queue_read'] = 'finished'
                queue, plan_completed = queue_future.result()
                if diagnostics is not None:
                    diagnostics.condition = 'queue_and_plan_complete'
                    diagnostics.observed.update(queue_completed=queue.get('completed') is True,
                                                plan_completed=plan_completed)
                if queue.get('completed') is not True or not plan_completed:
                    fail_child('Late Qt Finish left an incomplete saved queue or plan.')
                    return
                items = queue.get('items')
                if (not isinstance(items, list)
                        or len(items) != len(PROJECTION_SOURCE_NAMES)
                        or any(not isinstance(item, dict) for item in items)):
                    fail_child('Late Qt Finish changed the saved queue item count.')
                    return
                if owner.finalizer is not finalizer:
                    fail_child('Late recovery replaced the original Finish finalizer.')
                    return
                if window_holder[0] is not window or not window.isVisible():
                    fail_child('Late recovery replaced or hid the Qt window.')
                    return
                if window.tabs.currentWidget() is not window.operator.activity:
                    fail_child('Late recovery changed the current Qt page.')
                    return
                report['same_window'] = True
                report['same_page_after_recovery'] = True
                report['same_startup_finalizer'] = True
                report['terminal_items'] = len(items)
                report['terminal_states'] = [item.get('state') for item in items]
                if any(item.get('state') != 'acknowledged' for item in items):
                    fail_child('Late Qt Finish did not preserve the exact acknowledged FIFO.')
                    return
                if diagnostics is not None:
                    diagnostics.mark('terminal_fifo_verified', 'qt_exit')
                finish_child()
        except Exception as error:
            fail_child(f'Late Qt recovery observation failed: {type(error).__name__}.', error)

    def ready() -> None:
        """Start real page probes only after Qt published its first frame.

        Returns:
            None: Adds one bounded observation timer to this same application.
        """
        if diagnostics is not None:
            diagnostics.mark('qt_ready_callback', 'restricted_window_visible')
            diagnostics.save()
        timer = QTimer()
        timer.setInterval(RESTART_QT_OBSERVATION_INTERVAL_MS)
        timer.timeout.connect(observe)
        timer_holder.append(timer)
        timer.start()
        QTimer.singleShot(0, observe)

    try:
        with ExitStack() as patches:
            patches.enter_context(
                patch.object(QMessageBox, 'question', new=staticmethod(reject_question)),
            )
            for name in ('information', 'warning', 'critical'):
                patches.enter_context(
                    patch.object(QMessageBox, name, new=staticmethod(reject_notice)),
                )
            patches.enter_context(
                patch.object(QDialog, 'exec', new=reject_dialog),
            )
            patches.enter_context(
                patch.object(QSystemTrayIcon, 'isSystemTrayAvailable', return_value=False),
            )
            run_qt(
                profile=scene.profile, version=watcher_runtime.APP_VERSION,
                gallery_address=scene.config.gallery_url,
                history_limit=scene.config.activity_history_limit,
                close_to_tray=False, start_minimized=False,
                activation_requested=lambda: False, ready=ready,
                retry_startup_work=verify,
            )
    finally:
        primary = sys.exception()
        if diagnostics is not None:
            diagnostics.observed['qt_runner_exited'] = primary is None
            if primary is not None and not diagnostics.primary_failure:
                diagnostics.primary_failure = restart_error(primary)
            if failures or primary is not None:
                diagnostics.save()
        try:
            queue_reader.shutdown(wait=True, cancel_futures=True)
            if timer_holder and timer_holder[0].isActive():
                timer_holder[0].stop()
            if held_path.exists():
                held_path.replace(journal_path)
        except Exception as cleanup_error:
            if diagnostics is None:
                raise
            diagnostics.secondary.extend(restart_error(cleanup_error))
            diagnostics.save()
            if primary is None and not failures:
                raise
    if failures:
        raise RuntimeError('; '.join(failures)) from observation_error
    if not window_holder or not startup_owner:
        raise RuntimeError('Qt did not adopt the late startup profile.')
    if report['prompt_count'] != 0 or report['actions'] != []:
        raise RuntimeError('Late Qt recovery required a prompt or recovery action.')
    return report
