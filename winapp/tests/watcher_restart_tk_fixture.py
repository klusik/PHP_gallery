# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/watcher_restart_tk_fixture.py
# Module Type: Isolated native Tk restart fixture
# Purpose: Exercise actual Watcher startup and recovery controls after a restart.
# Responsibilities:
#   - Observe automatic Finish admission against the exact saved queue.
#   - Exercise Review and Skip only for an ambiguous FIFO head.
#   - Hold an accepted upload across actual tray Exit and observe Tk retirement.
#   - Count unexpected modal prompts and retain measured UI actions.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Drive the native Tk half of a shared Watcher restart scene."""

import hashlib
import time
from pathlib import Path
from typing import TYPE_CHECKING, Callable
from unittest import mock

from uploader import ui_shell
from uploader.flight_jobs import SessionPlan
from uploader.gui_backend_profile import inspect_gui_profile_work
from uploader.models import JsonValue
from uploader.watcher import runtime as watcher_runtime
from uploader.watcher.ui import app as watcher_app
from uploader.watcher.ui import watcher as watcher_ui
from uploader.watcher.workers import watcher as watcher_worker

if TYPE_CHECKING:
    from watcher_restart_fixture import RestartScene

# Purpose: Bound native startup, review and terminal reconciliation in one child.
# Type: float. Units: seconds. Scope: one isolated Tk restart adapter invocation.
# Consumers: run_tk_restart and pump_tk_until.
# Rationale: A 22-second shared deadline leaves margin under the 23-second child cap.
TK_RESTART_WAIT_SECONDS = 22.0
# Purpose: Yield between native Tk progress observations without busy polling.
# Type: float. Units: seconds. Scope: one Tk event-loop observation turn.
# Consumers: pump_tk_until.
# Rationale: Ten milliseconds keeps UI callbacks responsive and polling bounded.
TK_RESTART_POLL_SECONDS = 0.01
# Purpose: Bound owner retirement after the scenario's controlled response release.
# Type: float. Units: seconds. Scope: one adapter cleanup attempt.
# Consumers: run_tk_restart cleanup.
# Rationale: Two seconds covers local thread teardown without extending child limits.
TK_RESTART_CLEANUP_SECONDS = 2.0
# Purpose: Keep the initial missing-journal discovery window short in this case.
# Type: float. Units: seconds. Scope: one isolated late Tk Finish test process.
# Consumers: run_tk_restart. Rationale: Four seconds forces the real event
# loop across the initial window while leaving time for page probes and the
# actual loopback retry. No later retry policy or clock is patched.
TK_LATE_FINISH_WINDOW_SECONDS = 4.0
# Purpose: Require multiple independent Tk event turns on each responsive page.
# Type: int. Units: heartbeats. Scope: Photos and Activity while journal is absent.
# Consumers: run_tk_restart. Rationale: Two callbacks prove both navigation
# and continued processing, independently of the zero Finish actions.
TK_LATE_PAGE_HEARTBEATS = 2


def pump_tk_until(
    root: watcher_runtime.tk.Tk,
    predicate: Callable[[], bool],
    label: str,
    deadline: float,
) -> None:
    """Pump native Tk until one restart condition becomes observable.

    Args:
        root (tk.Tk): Application interpreter owning the current callbacks.
        predicate (Callable[[], bool]): Passive condition to observe.
        label (str): Short phase label included in timeout failures.
        deadline (float): Shared monotonic deadline for this child scenario.

    Returns:
        None: Tk has delivered the requested state transition.

    Raises:
        AssertionError: The condition did not arrive before the child deadline.
    """
    while not predicate() and time.monotonic() < deadline:
        try:
            root.update()
        except watcher_runtime.tk.TclError:
            break
        time.sleep(TK_RESTART_POLL_SECONDS)
    if not predicate():
        raise AssertionError(f"Tk restart did not reach {label}.")


def run_tk_restart(
    scene: 'RestartScene', *, tray_exit_while_held: bool = False,
    late_recovery: bool = False,
) -> dict[str, JsonValue]:
    """Run Tk startup Finish, optional Review/Skip, or held tray Exit.

    Args:
        scene (RestartScene): Reconstructed exact queue, profile, config,
            linked target and synthetic saved mode owner from the shared runner.
        tray_exit_while_held (bool): Exercise tray Exit while the fixture's
            exact final upload response is held by the parent process.
        late_recovery (bool): Hold the exact armed journal missing through the
            shortened initial inspection window and restore it after page probes.

    Returns:
        dict[str, JsonValue]: UI actions, prompt counts, recovery facts and
            measured scope for the parent fixture's persisted report.

    Raises:
        AssertionError: Native startup, requested interaction, or terminal
            queue and session evidence is missing.
    """
    prompt_calls: list[str] = []
    confirmation_calls: list[str] = []
    actions: list[str] = []
    app = None
    decision_started_at: float | None = None
    retained_before_review = False
    receipt_confirmation_available = False
    activity_reachable = False
    probe_actions: list[str] = []
    begin_calls: list[str] = []
    late_original_bytes: bytes | None = None
    late_original_digest = ''
    late_held_path: Path | None = None
    late_restored_at: float | None = None
    late_shell_visible = False
    initial_window_deadline: float | None = None
    late_page_probe_counts: dict[str, int] = {}
    deadline = time.monotonic() + TK_RESTART_WAIT_SECONDS
    initial_queue = scene.read_queue()
    session_id = initial_queue.get('session_id')
    if not isinstance(session_id, str) or not session_id:
        raise AssertionError('Restart scene has no exact queue session identity.')

    modal_names = (
        'askyesno', 'askyesnocancel', 'showerror', 'showinfo', 'showwarning',
    )
    # Supply verified linked authority on the real manager inside this child.
    linked_patches = (
        mock.patch.object(
            watcher_app.LinkingManager, 'linked_upload_mode_selected', return_value=True,
        ),
        mock.patch.object(
            watcher_app.LinkingManager, 'selected_upload_target', return_value=scene.target,
        ),
        mock.patch.object(
            watcher_app.LinkingManager, 'linked_upload_binding',
            return_value=scene.target.binding(),
        ),
    )
    mode_patch = mock.patch.object(
        watcher_app, 'GuiModeOwner', return_value=scene.mode,
    )
    mode_start_patch = mock.patch.object(
        watcher_app.WatcherApp, '_initialize_gui_mode', return_value=None,
    )
    startup_patch = mock.patch.object(watcher_app, 'synchronize_startup')
    tray_patch = mock.patch.object(
        watcher_app.WatcherApp, 'start_tray_icon', return_value=None,
    )
    icon_patch = mock.patch.object(
        watcher_app.WatcherApp, 'configure_window_icon', return_value=None,
    )
    presence_patch = mock.patch.object(
        watcher_app.GamePresence, 'start', return_value=None,
    )
    update_patch = mock.patch.object(watcher_app.UpdateController, 'automatic_check')
    camera_patch = mock.patch.object(
        watcher_worker, 'SimConnectCameraClient', return_value=mock.Mock(),
    )
    notice_patch = mock.patch.object(
        ui_shell, '_show_notice',
        side_effect=lambda *_args, **_kwargs: prompt_calls.append('notice'),
    )
    prompt_patch = mock.patch.object(
        ui_shell, '_prompt',
        side_effect=lambda *_args, **_kwargs: prompt_calls.append('decision'),
    )
    modal_patches = [
        mock.patch.object(
            watcher_runtime.messagebox, name,
            side_effect=lambda *_args, _name=name, **_kwargs: (
                (prompt_calls.append(_name),
                 confirmation_calls.append(_name)
                 if _name.startswith('ask') else None)
                and False
            ),
        )
        for name in modal_names
    ]
    started_patches = []
    try:
        if late_recovery:
            if scene.expect_review:
                raise ValueError(
                    'Late Tk Finish recovery requires the known-safe retry case.',
                )
            journal_path = scene.directory / 'watch-drain.json'
            held_path = scene.directory.parent / 'watch-drain.fixture-held'
            late_original_bytes = journal_path.read_bytes()
            if held_path.exists():
                raise RuntimeError('The private late-recovery marker already exists.')
            late_held_path = held_path
            journal_path.replace(late_held_path)
            late_original_digest = hashlib.sha256(late_original_bytes).hexdigest()
            initial = inspect_gui_profile_work(
                scene.profile, capture_binding=scene.target.binding(),
                capture_scope=scene.target.session.approved_scope(),
                restart_version=watcher_runtime.APP_VERSION,
                linked_history_recovery=True,
            )
            retry_target = initial.retry_target
            if (not initial.blocked or retry_target is None
                    or retry_target.session_directory != scene.directory):
                raise RuntimeError(
                    'The absent armed journal did not retain its exact retry target.',
                )
        for patcher in (
            *linked_patches, mode_patch, mode_start_patch, startup_patch,
            tray_patch, icon_patch, presence_patch, camera_patch, update_patch,
            notice_patch, prompt_patch,
            *([mock.patch.object(
                watcher_ui, 'FINISH_INSPECTION_WINDOW_SECONDS',
                TK_LATE_FINISH_WINDOW_SECONDS,
            )] if late_recovery else []),
            *modal_patches,
        ):
            patcher.start()
            started_patches.append(patcher)

        app = watcher_app.WatcherApp(config_store=scene.store)
        app._gui_mode_ready = True
        if late_recovery:
            original_begin = app.flights.begin

            def tracked_begin(
                revoke: bool = False, *, automatic: bool = False,
                photos_only: bool = False, explicit_retry: bool = False,
                continue_pending: bool = False,
                startup_session_id: str | None = None,
            ) -> None:
                """Count the actual shared FlightUI Finish admission exactly.

                Args:
                    revoke (bool): Existing explicit final revoke request.
                    automatic (bool): Existing no-prompt Finish authorization.
                    photos_only (bool): Existing contextual photos-only policy.
                    explicit_retry (bool): Existing explicit retry selection.
                    continue_pending (bool): Existing continuation selection.
                    startup_session_id (str | None): Exact inspected startup session.
                Returns:
                    None: Delegates unchanged arguments to the real FlightUI owner.
                """
                if startup_session_id is not None:
                    begin_calls.append(startup_session_id)
                original_begin(
                    revoke, automatic=automatic, photos_only=photos_only,
                    explicit_retry=explicit_retry,
                    continue_pending=continue_pending,
                    startup_session_id=startup_session_id,
                )

            app.flights.begin = tracked_begin
        app.root.geometry('960x640+10+10')
        app.root.deiconify()

        if late_recovery:
            pump_tk_until(
                app.root,
                lambda: (app._finish_resume_generation >= 1
                         and not app._finish_resume_inspecting),
                'first automatic inspection while the primary journal is absent',
                deadline,
            )
            if (late_held_path is None
                    or (scene.directory / 'watch-drain.json').exists()
                    or not late_held_path.is_file()
                    or app.flights.operation is not None or begin_calls
                    or session_id in app._finish_resume_attempted_sessions):
                raise AssertionError(
                    'Tk started or admitted Finish while its primary was absent.',
                )
            initial_window_deadline = app._finish_resume_retry_until
            if (type(initial_window_deadline) not in (int, float)
                    or initial_window_deadline <= time.monotonic()):
                raise AssertionError(
                    'Tk did not retain a future initial inspection window.',
                )
            pump_tk_until(
                app.root,
                lambda: time.monotonic() >= initial_window_deadline,
                'expiry of the patched initial Finish inspection window', deadline,
            )
            if (app.flights.operation is not None or begin_calls
                    or session_id in app._finish_resume_attempted_sessions):
                raise AssertionError(
                    'Tk attempted Finish after the initial window expired.',
                )
            for name in ('photos', 'activity'):
                button = app.navigation_buttons.get(name)
                if button is None or str(button['state']) == 'disabled':
                    raise AssertionError(
                        f'Native Tk {name.title()} navigation is unavailable.',
                    )
                button.invoke()
                probe_actions.append(name)
                tab_index = app.tab_indices[name]
                pump_tk_until(
                    app.root,
                    lambda index=tab_index, page=name: (
                        app.notebook.index('current') == index
                        and app.tab_hosts[page].winfo_viewable()
                    ),
                    f'visible native {name.title()} page while the journal is absent',
                    deadline,
                )
                for _turn in range(TK_LATE_PAGE_HEARTBEATS):
                    pulsed = [False]
                    app.root.after_idle(lambda: pulsed.__setitem__(0, True))
                    pump_tk_until(
                        app.root, lambda: pulsed[0],
                        f'a responsive {name.title()} event turn with the journal absent',
                        deadline,
                    )
                    if (app.flights.operation is not None or begin_calls
                            or session_id in app._finish_resume_attempted_sessions):
                        raise AssertionError(
                            f'Tk admitted Finish during the absent-journal {name.title()} probe.',
                        )
                late_page_probe_counts[name] = TK_LATE_PAGE_HEARTBEATS
            assert late_held_path is not None and late_original_bytes is not None
            late_shell_visible = bool(app.root.winfo_viewable())
            late_held_path.replace(scene.directory / 'watch-drain.json')
            restored = (scene.directory / 'watch-drain.json').read_bytes()
            if (restored != late_original_bytes
                    or hashlib.sha256(restored).hexdigest() != late_original_digest):
                raise AssertionError(
                    'Tk recovery fixture did not restore the exact original bytes.',
                )
            late_restored_at = time.monotonic()
            pump_tk_until(
                app.root,
                lambda: (begin_calls == [session_id]
                         and session_id in app._finish_resume_attempted_sessions
                         and app.flights.operation is not None),
                'automatic original-session Finish after exact journal restoration',
                deadline,
            )
        else:
            pump_tk_until(
                app.root,
                lambda: (
                    session_id in app._finish_resume_attempted_sessions
                    and app.flights.operation is not None
                ),
                'automatic startup Finish admission', deadline,
            )
        finalizer = app.flights.operation
        if scene.expect_review:
            pump_tk_until(
                app.root,
                lambda: (
                    app.worker is not None and app.worker.is_alive()
                    and app.watch_review_action_button.winfo_manager() == 'pack'
                ),
                'live uncertain-head Review action', deadline,
            )
            worker = app.worker
            if worker is None or worker._queue is None:
                raise AssertionError('The live Review action lost its verified queue.')
            before_review = worker._queue.committed_snapshot()
            before_items = before_review.get('items')
            before_head = (
                before_items[0]
                if isinstance(before_items, list) and before_items
                and isinstance(before_items[0], dict) else None
            )
            retained_before_review = bool(
                before_head is not None
                and before_head.get('state') == 'uncertain'
                and app.worker is not None and app.worker.is_alive()
            )
            if not retained_before_review:
                raise AssertionError('Ambiguous FIFO head was not retained before Review.')

            app.navigation_buttons['activity'].invoke()
            actions.append('activity')
            app.root.update()
            activity_reachable = (
                app.notebook.index('current') == app.tab_indices['activity']
            )
            if not activity_reachable:
                raise AssertionError('Native Activity navigation did not complete.')
            app.navigation_buttons['watch'].invoke()
            actions.append('watcher')
            app.root.update()

            app.watch_review_action_button.invoke()
            actions.append('review')
            pump_tk_until(
                app.root,
                lambda: (
                    getattr(app, '_watch_recovery_dialog', None) is not None
                    and not app._watch_recovery_dialog._snapshot_pending
                ),
                'loaded Watcher Review dialog with exact uncertain head', deadline,
            )
            dialog = app._watch_recovery_dialog
            receipt_confirmation_available = dialog.confirm_button.instate(
                ['!disabled'],
            )
            if receipt_confirmation_available:
                raise AssertionError(
                    'Receipt confirmation was offered without an exact saved receipt.',
                )
            if (dialog.snapshot is None
                    or dialog.snapshot.state != 'uncertain'
                    or not dialog.status_label.winfo_viewable()
                    or not dialog.skip_button.winfo_viewable()
                    or not dialog.skip_button.instate(['!disabled'])):
                raise AssertionError(
                    'Review did not display an actionable exact uncertain head.',
                )

            decision_started_at = time.monotonic()
            dialog.skip_button.invoke()
            actions.append('skip')

        tray_exit_evidence = False
        tray_exit_responsive = False
        held_owner_alive = False
        if tray_exit_while_held:
            held_marker = scene.profile.parent / 'tray-exit-request-held'
            pump_tk_until(
                app.root, held_marker.is_file,
                'exact accepted loopback upload hold', deadline,
            )
            if not finalizer.is_alive():
                raise AssertionError('The held upload has no live startup Finish owner.')
            held_owner_alive = True
            pulse = [False]
            app.root.after(0, lambda: pulse.__setitem__(0, True))
            app.tray_exit_application()
            actions.append('tray_exit')

            def close_admitted() -> bool:
                """Observe an accepted Exit for the same held Finish owner.

                Returns:
                    bool: Tk processed its callback and either entered ordinary
                        teardown or retained Exit for this exact verified Finish.
                """
                deferred = (
                    getattr(app, '_deferred_close_active', False) is True
                    and app._deferred_close_finish_identity == id(finalizer)
                    and app._deferred_close_restart is False
                )
                return pulse[0] and (app.exiting or deferred)

            pump_tk_until(
                app.root, close_admitted,
                'Tk callback delivery during tray Exit', deadline,
            )
            tray_exit_responsive = True
            if not finalizer.is_alive():
                raise AssertionError('Tray Exit did not retain the held physical owner.')
            try:
                if not app.root.winfo_exists():
                    raise AssertionError('Tray Exit destroyed Tk before response release.')
            except watcher_runtime.tk.TclError as exc:
                raise AssertionError(
                    'Tray Exit destroyed Tk before response release.',
                ) from exc
            (scene.profile.parent / 'tray-exit-observed').write_text(
                'held-owner-live-and-responsive', encoding='ascii',
            )

            def shutdown_finished() -> bool:
                """Observe root teardown only after physical Finish release.

                Returns:
                    bool: Tk is destroyed and the original Finish is stopped.
                """
                try:
                    root_destroyed = not app.root.winfo_exists()
                except watcher_runtime.tk.TclError:
                    root_destroyed = True
                return root_destroyed and not finalizer.is_alive()

            pump_tk_until(
                app.root, shutdown_finished,
                'Tk teardown after held response release', deadline,
            )
            tray_exit_evidence = True
        else:
            pump_tk_until(
                app.root,
                lambda: (
                    not finalizer.is_alive()
                    and (app.worker is None or not app.worker.is_alive())
                ),
                'physical startup watcher and finalizer exit', deadline,
            )
        terminal_queue = scene.read_queue()
        if (terminal_queue.get('completed') is not True
                or not SessionPlan.load(scene.directory).completed):
            raise AssertionError('The retired finalizer left an incomplete queue or plan.')
        if prompt_calls:
            raise AssertionError(
                'Unexpected modal prompt(s): ' + ', '.join(prompt_calls),
            )
        if finalizer is not app.flights.operation:
            raise AssertionError('The original startup Finish had to be replaced.')
        evidence: dict[str, JsonValue] = {
            'actions': actions,
            'prompt_count': len(prompt_calls),
            'confirmation_count': len(confirmation_calls),
            'retained_before_review': retained_before_review,
            'receipt_confirmation_available': receipt_confirmation_available,
            'activity_reachable': activity_reachable,
            'decision_started_at': decision_started_at,
            'same_startup_finalizer': True,
            'tray_exit_while_held': tray_exit_evidence,
            'tray_exit_responsive': tray_exit_responsive,
            'held_owner_alive': held_owner_alive,
            'held_owner_retired': tray_exit_evidence,
            'scope_notes': (
                'Actual Tk Watcher startup and queue; synthetic saved authorization '
                'and controlled loopback; no physical MSFS path.'
            ),
        }
        if late_recovery:
            items = terminal_queue.get('items')
            if (not isinstance(items, list)
                    or any(not isinstance(item, dict) for item in items)):
                raise AssertionError('Tk late Finish lost its exact terminal queue items.')
            evidence.update({
                'probe_actions': probe_actions,
                'photos_probe_count': late_page_probe_counts['photos'],
                'activity_probe_count': late_page_probe_counts['activity'],
                'photos_responsive': True,
                'activity_responsive': True,
                'shell_visible_while_missing': late_shell_visible,
                'restored_exact_bytes': True,
                'restored_from_gui_after_responsive_pages': True,
                'journal_restored_monotonic': late_restored_at,
                'initial_window_expired_while_missing': (
                    initial_window_deadline is not None
                    and time.monotonic() >= initial_window_deadline
                ),
                'no_finish_while_journal_absent': True,
                'same_window': bool(app.root.winfo_exists()),
                'same_page_after_recovery': (
                    app.notebook.index('current') == app.tab_indices['activity']
                ),
                'finish_call_count': len(begin_calls),
                'finish_candidate_exact': (
                    len(finalizer.plans) == 1
                    and finalizer.plans[0].session_id == session_id
                ),
                'terminal_items': len(items),
                'terminal_states': [item.get('state') for item in items],
            })
        return evidence
    finally:
        if late_held_path is not None and late_held_path.exists():
            late_held_path.replace(scene.directory / 'watch-drain.json')
        if app is not None:
            dialog = getattr(app, '_watch_recovery_dialog', None)
            if dialog is not None:
                try:
                    if dialog.window.winfo_exists():
                        dialog.close()
                except watcher_runtime.tk.TclError:
                    pass
            worker = app.worker
            if worker is not None and worker.is_alive():
                worker.stop()
                worker._producer_wake.set()
                worker._consumer_wake.set()
                worker.join(TK_RESTART_CLEANUP_SECONDS)
            operation = getattr(app.flights, 'operation', None)
            if operation is not None and operation.is_alive():
                operation.cancel.set()
                operation.join(TK_RESTART_CLEANUP_SECONDS)
            try:
                app.simulator_presence.stop()
            except (AttributeError, RuntimeError):
                pass
            try:
                app.utc_sync.stop()
            except (AttributeError, RuntimeError):
                pass
            try:
                app.activity_writer.close(TK_RESTART_CLEANUP_SECONDS)
            except (AttributeError, RuntimeError):
                pass
            try:
                app.stop_tray_icon()
            except (AttributeError, RuntimeError):
                pass
            try:
                app.root.destroy()
            except watcher_runtime.tk.TclError:
                pass
            lease = getattr(app.flights, 'lease', None)
            if lease is not None:
                lease.release()
        for patcher in reversed(started_patches):
            patcher.stop()
