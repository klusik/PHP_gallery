# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/watcher/ui/settings/shutdown.py
# Module Type: Windows Watcher Desktop Lifecycle UI
# Purpose: Own Watcher close, restart and tray lifecycle actions.
# Responsibilities:
#   - Preserve close and restart admission around accepted background work.
#   - Keep tray and desktop navigation behavior on the existing Tk owner.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Own Watcher shutdown, restart and tray interactions."""

from uploader.watcher import runtime
from uploader.watcher import state as watcher_state
from uploader.localization import gettext
from uploader.flight_workflow import FinalizationWorker
from ...event_policy import WATCHER_EVENT_IDLE_POLL_MS
from ..support import TRAY_TOOLTIP_MAX_LENGTH
import logging
import multiprocessing
import threading
import webbrowser

# Bound the initial shutdown window for the retained-force path and Activity.
# Type: float. Units: seconds. Scope: one Tk Exit or Restart.
# Consumers: close and _poll_orderly_close. Rationale: Keep the established
# five seconds for optional flushing or explicit force. An ordinary close
# keeps observing live required owners asynchronously after this deadline.
ORDERLY_CLOSE_WAIT_SECONDS = 5.0


class WatcherShutdownMixin:
    """Own this focused Watcher UI lifecycle responsibility."""

    def _defer_ordinary_close(
        self, restart: bool, *, wait_for_start: bool = False,
        finish_identity: int | None = None,
        ai_worker: threading.Thread | None = None,
    ) -> bool:
        """Retain one ordinary close behind a known local preparation owner.

        Args:
            restart (bool): Whether the latest explicit close requests relaunch.
            wait_for_start (bool): Track the exact Watcher startup being cancelled.
            finish_identity (int | None): Track the exact admitted ordinary
                Finish while its dependent physical owners drain.
            ai_worker (threading.Thread | None): Track one exact AI worker
                while its active job and heartbeat release during Restart.

        Returns:
            bool: True when one deferred intent owns this close request.
        """
        watch_start_generation = None
        if wait_for_start:
            watch_start_generation = getattr(self, '_watch_start_generation', None)
            if (type(watch_start_generation) is not int
                    or getattr(self, '_watch_start_cancel', None) is None):
                return False
        contextual_target = (
            getattr(self, '_contextual_watch_target', None)
            if finish_identity is not None else None
        )
        if not self._deferred_close_owners_current(
                allow_start=wait_for_start, finish_identity=finish_identity,
                contextual_target=contextual_target, ai_worker=ai_worker):
            return False
        if getattr(self, '_deferred_close_active', False) is True:
            # The latest explicit ordinary command replaces the pending choice.
            self._deferred_close_restart = restart
            return True
        pending_save = getattr(self, '_settings_save_pending', False) is True
        self._deferred_close_active = True
        self._deferred_close_restart = restart
        self._deferred_close_config = None
        self._deferred_close_mode_view = None
        self._deferred_close_save_generation = (
            getattr(self, '_settings_save_generation', None)
            if pending_save else None
        )
        self._deferred_close_resume_generation = getattr(
            self, '_update_resume_generation', 0,
        )
        self._deferred_close_watch_start_generation = watch_start_generation
        self._deferred_close_finish_identity = finish_identity
        self._deferred_close_contextual_target = contextual_target
        self._deferred_close_ai_worker = ai_worker
        if not pending_save:
            try:
                self._capture_deferred_close_authority()
            except Exception:
                self._cancel_deferred_close()
                return False
        return True

    def _capture_deferred_close_authority(self) -> None:
        """Capture the exact saved config and mode after Settings settles.

        Returns:
            None: Stores config and cached mode identities only as stale-intent
                fences; ordinary checkpoint admission rechecks authority.

        Raises:
            RuntimeError: Current config or verified mode cannot be captured.
        """
        config = getattr(self, 'config', None)
        owner = getattr(self, 'mode_owner', None)
        view = owner.presentation_view() if owner is not None else None
        if config is None or view is None:
            raise RuntimeError('Current Settings authority is unavailable.')
        self._deferred_close_config = config
        self._deferred_close_mode_view = view
        self._deferred_close_save_generation = getattr(
            self, '_settings_save_generation', None,
        )

    def _settle_deferred_close_settings(
        self, generation: int | None, failed: bool,
    ) -> None:
        """Capture only the successful current Settings-save result.

        Args:
            generation (int | None): Exact current save generation from its event.
            failed (bool): Whether the Settings owner reported a save failure.

        Returns:
            None: Captures fresh authority on success or discards the intent.
        """
        if getattr(self, '_deferred_close_active', False) is not True:
            return
        if generation != getattr(self, '_deferred_close_save_generation', None):
            return
        if failed:
            self._cancel_deferred_close()
            return
        try:
            self._capture_deferred_close_authority()
        except Exception:
            self._cancel_deferred_close()

    def _ordinary_finish_owner(
        self, identity: int | None = None,
    ) -> FinalizationWorker | None:
        """Return the exact live or terminal ordinary Finish owner.

        Args:
            identity (int | None): Optional object identity captured at close.

        Returns:
            FinalizationWorker | None: Exact non-revoking Finish, including
                its retained terminal result, or None after owner change.
        """
        flights = getattr(self, 'flights', None)
        operation = getattr(flights, 'operation', None)
        is_ordinary_finish = getattr(operation, 'is_ordinary_finish', None)
        if (operation is None or not callable(is_ordinary_finish)
                or is_ordinary_finish() is not True
                or identity is not None and id(operation) != identity):
            return None
        alive = operation.is_alive()
        phase = operation.snapshot().phase
        if phase in {'error', 'cancelled'}:
            return None
        if not alive and phase != 'completed':
            return None
        return operation

    def _ordinary_finish_owns_watcher(
        self, finish: FinalizationWorker, worker: threading.Thread | None,
    ) -> bool:
        """Match the live Watcher worker to the finalizer's captured plan.

        Args:
            finish (FinalizationWorker): Exact current ordinary Finish owner.
            worker (threading.Thread | None): Current Watcher worker, if any.

        Returns:
            bool: True when no worker is live or its drain witness belongs to
                one of this finalizer's captured session directories.
        """
        if worker is None or not worker.is_alive():
            return True
        stop_event = getattr(worker, 'stop_event', None)
        manifest = getattr(worker, 'drain_manifest', None)
        # The finalizer may still be publishing the cutoff before drain is set.
        return bool(
            stop_event is not None and not stop_event.is_set()
            and manifest is not None
            and any(plan.directory == manifest.parent for plan in finish.plans)
        )

    def _deferred_close_owners_current(
        self, *, allow_start: bool = False,
        finish_identity: int | None = None,
        contextual_target: watcher_state.LinkedUploadTarget | None = None,
        ai_worker: threading.Thread | None = None,
    ) -> bool:
        """Reject deferral when another accepted owner could supersede close.

        Args:
            allow_start (bool): Whether this wait owns the active startup phase.
            finish_identity (int | None): Exact ordinary Finish allowed to own
                its current finalizer and draining Watcher worker.
            contextual_target (LinkedUploadTarget | None): Exact temporary key
                whose cleanup belongs to that Finish.
            ai_worker (threading.Thread | None): Exact AI worker permitted to
                remain live for an ordinary Restart.
        Returns:
            bool: True when only the intended wait or eligible active capture
                owns lifecycle work.
        """
        finish = (
            self._ordinary_finish_owner(finish_identity)
            if finish_identity is not None else None
        )
        if finish_identity is not None and finish is None:
            return False
        revoke_thread = getattr(self, 'api_key_revoke_thread', None)
        revoke_owner_current = bool(
            finish is not None and revoke_thread is finish
        )
        contextual_cleanup_current = bool(
            finish is not None and contextual_target is not None
            and getattr(self, '_contextual_watch_target', None) is contextual_target
        )
        ai_owner_current = bool(
            ai_worker is not None and getattr(self, 'ai_worker', None) is ai_worker
        )
        if ai_worker is not None and not ai_owner_current:
            return False
        watcher_start_retained = (
            type(self)._watcher_start_owner_retained(self, include_key_check=False)
            if contextual_cleanup_current else
            type(self)._watcher_start_owner_retained(self)
        )
        if (getattr(self, 'exiting', False)
                or getattr(self, '_ordinary_restart_closing', False)
                or (getattr(self, 'api_key_revoke_running', False)
                    and not revoke_owner_current)
                or type(self).watcher_reset_blocked(self)
                or (not allow_start and watcher_start_retained)
                or getattr(self, '_watch_start_stale_results', None)):
            return False
        updates = getattr(self, 'updates', None)
        if updates is not None and (updates.busy or updates.gate.active):
            return False
        if any(getattr(self, name, False) for name in (
            '_update_resume_inspecting', '_update_resume_preparing',
            '_resume_retry_available', 'semantic_ai_install_running',
        )):
            return False
        if (getattr(self, '_watcher_key_closing', False)
                and not contextual_cleanup_current):
            return False
        worker = getattr(self, 'worker', None)
        flights = getattr(self, 'flights', None)
        if ai_worker is not None and (
                worker is not None and worker.is_alive()
                or flights is not None and flights.is_alive()):
            return False
        active_capture = bool(
            worker is not None and worker.is_alive()
            and worker.initial_captured and not worker.stop_event.is_set()
            and not worker.drain_event.is_set()
            and getattr(worker, 'drain_only', False) is not True
        )
        if worker is not None and worker.is_alive():
            if finish_identity is not None:
                if not self._ordinary_finish_owns_watcher(finish, worker):
                    return False
            elif not active_capture:
                return False
        if flights is not None and flights.busy():
            if (finish is None or flights.operation is not finish
                    or getattr(flights, '_retained_capture_closing', False)):
                return False
        if any(
            operation is not None and operation.is_alive()
            for operation in (
                getattr(self, 'manual_worker', None),
                getattr(self, 'preflight_worker', None),
                getattr(flights, 'dispatch_worker', None),
            )
        ):
            return False
        current_ai = getattr(self, 'ai_worker', None)
        if (current_ai is not None and current_ai.is_alive()
                and not ai_owner_current):
            return False
        if any(
            operation is not None and operation.is_alive()
            for operation in (
                *(getattr(self, '_force_finished_workers', None) or ()),
                *(getattr(self, '_force_finished_operations', None) or ()),
            )
        ):
            return False
        return True

    def _resume_deferred_close_if_ready(self) -> None:
        """Re-enter ordinary close once the original read/write owner settles.

        Returns:
            None: Keeps waiting through the existing event pump or clears an
                intent whose authority changed or gained a new blocker.
        """
        if (getattr(self, '_deferred_close_active', False) is not True
                or getattr(self, '_settings_save_pending', False)
                or getattr(self, '_thumbnail_batch_save_pending', False)
                or getattr(self, 'connection_test_running', False)):
            return
        if (getattr(self, '_update_resume_generation', 0)
                != getattr(self, '_deferred_close_resume_generation', 0)):
            self._cancel_deferred_close()
            return
        startup = getattr(self, '_deferred_close_watch_start_generation', None)
        if startup is not None:
            if getattr(self, '_watch_start_generation', None) != startup:
                self._cancel_deferred_close()
                return
            if type(self)._watcher_start_owner_retained(self):
                return
        finish_identity = getattr(self, '_deferred_close_finish_identity', None)
        contextual_target = getattr(
            self, '_deferred_close_contextual_target', None,
        )
        ai_worker = getattr(self, '_deferred_close_ai_worker', None)
        waiting_for_context = False
        if finish_identity is not None:
            finish = self._ordinary_finish_owner(finish_identity)
            if finish is None:
                self._cancel_deferred_close()
                return
            current_target = getattr(self, '_contextual_watch_target', None)
            if current_target is not None and current_target is not contextual_target:
                self._cancel_deferred_close()
                return
            waiting_for_context = current_target is not None
            if finish.is_alive():
                return
            if finish.snapshot().phase != 'completed':
                self._cancel_deferred_close()
                return
            worker = getattr(self, 'worker', None)
            if not self._ordinary_finish_owns_watcher(finish, worker):
                self._cancel_deferred_close()
                return
            if worker is not None and worker.is_alive():
                return
            flights = getattr(self, 'flights', None)
            recorder = getattr(flights, 'recorder', None)
            if recorder is not None and recorder.is_alive():
                return
            revoke_thread = getattr(self, 'api_key_revoke_thread', None)
            if (getattr(self, 'api_key_revoke_running', False)
                    or revoke_thread is finish):
                if revoke_thread is not finish:
                    self._cancel_deferred_close()
                return
        if ai_worker is not None:
            if getattr(self, 'ai_worker', None) is not ai_worker:
                self._cancel_deferred_close()
                return
            if ai_worker.is_alive():
                return
        config = getattr(self, 'config', None)
        owner = getattr(self, 'mode_owner', None)
        try:
            view = owner.presentation_view() if owner is not None else None
        except Exception:
            view = None
        if (config is not getattr(self, '_deferred_close_config', None)
                or view is not getattr(self, '_deferred_close_mode_view', None)
                or getattr(self, '_settings_save_generation', None)
                != getattr(self, '_deferred_close_save_generation', None)):
            self._cancel_deferred_close()
            return
        if not self._deferred_close_owners_current(
                finish_identity=finish_identity,
                contextual_target=contextual_target, ai_worker=ai_worker):
            self._cancel_deferred_close()
            return
        if waiting_for_context:
            # The verified cleanup result clears the target. An uncertain reply
            # keeps the close pending and the existing Retry action available.
            return
        restart = getattr(self, '_deferred_close_restart', False) is True
        self._cancel_deferred_close()
        self.close(restart=restart)

    def _show_close_after_finish(self, restart: bool) -> None:
        """Show which ordinary close action will follow successful Finish.

        Args:
            restart (bool): True for Restart, False for Exit.

        Returns:
            None: Replaces the pending close message in the inline status.
        """
        self._deferred_close_notice = (
            gettext('WinApp will restart when the current work is complete.')
            if restart else
            gettext('WinApp will exit when the current work is complete.')
        )
        self.status_var.set(self._deferred_close_notice)

    def _cancel_deferred_close(self) -> None:
        """Withdraw the deferred close and its captured identity witnesses.

        Returns:
            None: Clears this close's message if it remains visible.
        """
        self._deferred_close_active = False
        self._deferred_close_config = None
        self._deferred_close_mode_view = None
        self._deferred_close_save_generation = None
        self._deferred_close_watch_start_generation = None
        self._deferred_close_finish_identity = None
        self._deferred_close_contextual_target = None
        self._deferred_close_ai_worker = None
        notice = getattr(self, '_deferred_close_notice', None)
        self._deferred_close_notice = None
        if notice is not None and self.status_var.get() == notice:
            self.status_var.set('')

    def _watcher_start_owner_retained(self, *, include_key_check: bool = True) -> bool:
        """Check whether Watcher startup still owns physical preparation.

        Args:
            include_key_check (bool): Count the contextual verification unless
                the caller has already bound it to the exact admitted Finish.

        Returns:
            bool: True while preparation, an undelivered terminal result, a
                mode lease, or stale startup cleanup remains supervised.
        """
        thread = getattr(self, '_watch_start_thread', None)
        return bool(
            getattr(self, '_watch_start_pending', False)
            or thread is not None
            or getattr(self, '_watch_start_result', None) is not None
            or getattr(self, '_watch_start_mode_work', None) is not None
            or getattr(self, '_watch_start_cleanup_owner', None) is not None
            or (include_key_check
                and getattr(self, '_watcher_key_checking', False) is True)
            or getattr(self, '_watch_start_stale_results', None)
        )

    def _start_ordinary_restart_checkpoint(self, restart: bool) -> None:
        """Admit one asynchronous ordinary-close checkpoint owner.

        Args:
            restart (bool): Whether the accepted close should relaunch WinApp.

        Returns:
            None: Keeps the close fence until the exact worker publishes a
                current ready or failed result on the Tk event queue.
        """
        if getattr(self, '_ordinary_restart_closing', False) is True:
            return
        self._ordinary_restart_closing = True
        generation = getattr(self, '_ordinary_restart_generation', 0) + 1
        self._ordinary_restart_generation = generation
        admission_lock = watcher_state.threading.Lock()
        entered = False
        rejected = False

        def enter_checkpoint_worker() -> None:
            """Enter only while this close request still owns admission.

            Returns:
                None: Runs the exact generation's checkpoint worker once.
            """
            nonlocal entered
            with admission_lock:
                if rejected:
                    return
                entered = True
            try:
                self._prepare_ordinary_restart_close(
                    restart=restart, generation=generation,
                )
            except Exception as exc:
                logging.warning(
                    '[watcher-resume] stage=close; reason=checkpoint_worker_failed; '
                    'error_type=%s', type(exc).__name__,
                )
                self.events.put({
                    'kind': 'ordinary_restart_failed',
                    'generation': generation,
                })

        try:
            thread = watcher_state.threading.Thread(
                target=enter_checkpoint_worker,
                name='PHPGalleryOrdinaryRestartCheckpoint', daemon=True,
            )
            self._ordinary_restart_thread = thread
            thread.start()
        except Exception as exc:
            with admission_lock:
                admitted = entered
                if not admitted:
                    rejected = True
            if not admitted:
                self._ordinary_restart_closing = False
                self._ordinary_restart_thread = None
                self.write_log(
                    '[watcher-resume] stage=close; reason=checkpoint_worker_unavailable; '
                    f'error_type={type(exc).__name__}',
                    'warning',
                )
                logging.warning(
                    '[watcher-resume] stage=close; reason=checkpoint_worker_unavailable',
                )
                runtime.messagebox.showwarning(
                    gettext("Watcher is still running"),
                    gettext(
                        "The active Watcher could not be safely prepared for restart. "
                        "Keep the app open and finish or stop Watcher first."
                    ),
                )
                return
            # The target owns the terminal result even when a patched or
            # platform Thread.start raises after target entry.
        self.watcher_activity_var.set('Watch: finishing')
        self.status_var.set(gettext('Saving the Watcher session before closing…'))
        self.refresh_watcher_header()
        logging.info(
            '[watcher-process] phase=checkpoint; reason=ordinary_quit; pid=%d',
            watcher_state.os.getpid(),
        )

    def close(self, *, for_update: bool = False, restart: bool = False) -> None:
        """Coordinate shutdown while preserving update and import state.

        Args:
            for_update (bool): Terminate after a durable checkpoint, released
                upload writers and the external helper's readiness acknowledgement.
            restart (bool): Relaunch WinApp only after a safe ordinary shutdown.
        Returns:
            None: Retains the update indicator when shutdown is deferred or
                canceled, and clears it only before confirmed app teardown.
                Confirmed teardown also stops the simulator-presence observer
                and forgets any in-memory linked identity.
                A durably force-finished daemon request may remain referenced
                through bounded process exit; its lease is not released early.
                A clean quit checkpoints an active Watcher asynchronously and
                preserves only its exact profile-bound restart consent.
                Required owners still draining keep an ordinary close pending
                without joining their threads on the Tk event loop.
                One ordinary close may wait for Settings, an explicit connection
                test, or a verified Finish through the existing Tk event owner.
                Update shutdown requires the pre-handoff checkpoint; its existing
                immediate exit happens only after accepted writers have settled.
                Records the process ID and reason before intentional teardown.
        """
        if getattr(self, '_deferred_close_active', False) is True:
            if for_update:
                self._cancel_deferred_close()
            else:
                self._deferred_close_restart = restart
                if (getattr(self, '_deferred_close_finish_identity', None) is not None
                        or getattr(self, '_deferred_close_ai_worker', None) is not None):
                    self._show_close_after_finish(restart)
                self._resume_deferred_close_if_ready()
                return
        if (not for_update and (
                getattr(self, '_settings_save_pending', False) is True
                or getattr(self, '_thumbnail_batch_save_pending', False) is True
                or getattr(self, 'connection_test_running', False) is True
        )):
            if self._defer_ordinary_close(restart):
                return
            message = (
                gettext("Settings are still saving")
                if getattr(self, '_settings_save_pending', False) is True
                else gettext("Saving settings…")
                if getattr(self, '_thumbnail_batch_save_pending', False) is True
                else gettext("Wait for the current operation to finish.")
            )
            runtime.messagebox.showwarning(
                gettext(
                    "Restart WinApp" if restart
                    else "Background work is still stopping"
                ),
                message,
                parent=self.root,
            )
            return
        if (getattr(self, "_settings_save_pending", False)
                or getattr(self, "_thumbnail_batch_save_pending", False)):
            runtime.messagebox.showwarning(
                gettext("Settings are still saving"),
                gettext("Wait for the current settings save to finish before closing."),
                parent=self.root,
            )
            return
        contextual_target = getattr(self, '_contextual_watch_target', None)
        if not for_update and (
                getattr(self, 'api_key_revoke_running', False) is True
                or contextual_target is not None
        ):
            finish = self._ordinary_finish_owner()
            if (finish is not None
                    and (finish.is_alive() or contextual_target is not None)
                    and self._defer_ordinary_close(
                        restart, finish_identity=id(finish),
                    )):
                self._show_close_after_finish(restart)
                return
        if getattr(self, '_ordinary_restart_closing', False) is True:
            return
        self._save_ui_layout_now()
        if type(self)._watcher_start_owner_retained(self):
            retained = not for_update and self._defer_ordinary_close(
                restart, wait_for_start=True,
            )
            self.cancel_watcher_start()
            self.status_var.set(gettext(
                'Cancellation requested. Waiting for the current local operation to finish.',
            ))
            if not retained and (restart or for_update):
                runtime.messagebox.showwarning(
                    gettext('Watcher is still running'),
                    gettext('Wait for the current Watcher operation to finish.'),
                    parent=self.root,
                )
            return
        if for_update:
            if (getattr(self, '_update_checkpoint_ready', False) is not True
                    or any(worker is not None and worker.is_alive()
                           for worker in self._update_checkpoint_workers)):
                self.write_log(
                    'Update shutdown refused: accepted work has not checkpointed.',
                    'error',
                )
                return
            self.exiting = True
            layout = getattr(self, '_ui_layout_writer', None)
            if layout is not None:
                layout.seal()
            try:
                # Children belong to this app; the standalone update helper is
                # a separate subprocess and must survive this process exit.
                for process in multiprocessing.active_children():
                    try:
                        process.terminate()
                    except (OSError, ValueError):
                        pass
            finally:
                # Exit all threads together, including optional observers and
                # non-daemon work. Do not enter Python's thread/atexit joins.
                logging.info(
                    '[watcher-process] phase=teardown; reason=update_checkpointed; pid=%d',
                    watcher_state.os.getpid(),
                )
                watcher_state.os._exit(0)
        updates = getattr(self, "updates", None)
        if updates is not None:
            # A language restart can be retried from Settings. An active
            # updater keeps its own operation and close intent undisturbed.
            if restart and (updates.busy or updates.gate.active):
                runtime.messagebox.showwarning(
                    gettext("Restart WinApp"),
                    gettext("Wait for the update operation to finish before restarting."),
                    parent=self.root,
                )
                return
            if updates.request_close():
                return
        self._prune_force_finished_workers()
        force_shutdown = any(
            worker.is_alive() and worker._queue is not None
            and worker._queue.force_finished
            for worker in self._force_finished_workers
        ) or any(operation.is_alive()
                 for operation in self._force_finished_operations)
        if self.api_key_revoke_running:
            self.flights.show_progress()
            operation = self.flights.operation
            can_interrupt = (
                not self.flights.independent_operation()
                and self.worker is not None and self.worker.is_alive()
                and (operation is None or not operation.server_request_sent)
            )
            runtime.messagebox.showwarning(
                gettext("Finishing current work"),
                gettext("Choose Interrupt in the progress panel to pause uploads.")
                if can_interrupt else gettext("Wait for the current operation to finish."),
            )
            return
        if self.exiting:
            return
        if restart and force_shutdown:
            runtime.messagebox.showwarning(
                gettext("Restart WinApp"),
                gettext("Wait for the remaining work to finish before restarting."),
                parent=self.root,
            )
            return
        active_worker = self.worker
        active_capture = bool(
            active_worker is not None and active_worker.is_alive()
            and active_worker.initial_captured
            and not active_worker.stop_event.is_set()
            and not active_worker.drain_event.is_set()
            and getattr(active_worker, 'drain_only', False) is not True
        )
        ordinary_prepared = (
            getattr(self, '_ordinary_restart_prepared', False) is True
        )
        backend_settings = getattr(self, "_gui_backend_settings", None)
        if (restart and backend_settings is not None
                and backend_settings.qt_available
                and backend_settings.requested == "pyside6"
                and (self.background_work_active(include_watcher=not active_capture)
                     or self.flights.busy()
                     or (not active_capture and self.flights.is_alive())
                     or self.watcher_reset_blocked() or self._ordinary_restart_closing
                     or self._update_resume_inspecting or self._update_resume_preparing
                     or self._resume_retry_available)):
            runtime.messagebox.showwarning(
                gettext("Restart WinApp"),
                gettext("Finish the current work in Legacy Tk before switching to Qt."),
                parent=self.root,
            )
            return
        ai_worker = self.ai_worker
        if (restart and not for_update and not ordinary_prepared
                and ai_worker is not None and ai_worker.is_alive()
                and self._defer_ordinary_close(restart, ai_worker=ai_worker)):
            ai_worker.stop()
            self.ai_worker_stop_requested = True
            self._show_close_after_finish(restart)
            return
        if restart and (
            type(self).watcher_reset_blocked(self)
            or self.flights.busy()
            or any(worker is not None and worker.is_alive() for worker in (
                self.manual_worker, self.preflight_worker, self.ai_worker,
                self.flights.dispatch_worker,
            ))
            or (not ordinary_prepared and not active_capture and (
                (active_worker is not None and active_worker.is_alive())
                or self.flights.is_alive()
            ))
        ):
            runtime.messagebox.showwarning(
                gettext("Restart WinApp"),
                gettext("Wait for the remaining work to finish before restarting."),
                parent=self.root,
            )
            return
        if (not for_update and not ordinary_prepared and active_capture):
            if getattr(self, '_ordinary_restart_closing', False) is True:
                return
            self._start_ordinary_restart_checkpoint(restart)
            return
        self.flights.stop()
        self.utc_sync.stop()
        if (not ordinary_prepared
                and getattr(self, '_ordinary_restart_resuming', False) is not True):
            self._discard_update_resume_intent(explicit=True)
        self.exiting = True
        self._ordinary_restart_closing = True
        self._cancel_event_ui_callbacks()
        self._set_watcher_recording(False)
        self.status_var.set(gettext('Background work is still stopping'))
        logging.info(
            '[watcher-process] phase=shutdown_requested; pid=%d; checkpoint_saved=%s',
            watcher_state.os.getpid(), ordinary_prepared,
        )
        self.write_log("Application shutdown requested. Stopping background work safely.", "system")

        if self.preflight_worker and self.preflight_worker.is_alive():
            self.preflight_worker.stop()
        if self.worker and self.worker.is_alive():
            self.worker.stop()
        if self.manual_worker and self.manual_worker.is_alive():
            self.manual_worker.stop()
        if self.ai_worker and self.ai_worker.is_alive():
            self.ai_worker.stop()
            self.ai_worker_stop_requested = True

        deadline = watcher_state.time.monotonic() + ORDERLY_CLOSE_WAIT_SECONDS
        self._poll_orderly_close(restart, force_shutdown, deadline)

    def _poll_orderly_close(
        self, restart: bool, force_shutdown: bool, deadline: float,
        wait_reported: bool = False,
    ) -> None:
        """Observe required physical owners, then finish the original Tk close.

        Args:
            restart (bool): Whether the exact accepted close relaunches WinApp.
            force_shutdown (bool): Whether explicitly retained transport work
                can remain live through the bounded process exit.
            deadline (float): Monotonic deadline for optional Activity and
                placement writes and for reporting a slow ordinary shutdown.
            wait_reported (bool): Whether this close has already logged its wait.

        Returns:
            None: Keeps one Tk observer while required owners remain live, or
                destroys the root after the applicable shutdown proof.
        """
        if not self.exiting:
            return
        self._orderly_close_tray_after = None
        still_running = [
            label
            for label, worker in (
                ("flight recording", self.flights),
                ("UTC synchronization", self.utc_sync),
                ("preflight", self.preflight_worker),
                ("watcher", self.worker),
                ("import", self.manual_worker),
                ("AI", self.ai_worker),
                ("API-key revocation", self.api_key_revoke_thread),
                ("Watcher key closure", getattr(
                    self, '_update_resume_context_key_worker', None,
                )),
            )
            if not (force_shutdown and (
                    worker in self._force_finished_workers
                    or worker in self._force_finished_operations))
            if worker is not None and worker.is_alive()
        ]
        wait_expired = watcher_state.time.monotonic() >= deadline
        if wait_expired and still_running and not wait_reported:
            self.write_log(
                'Shutdown is waiting for ' + ', '.join(still_running) +
                '. Durable import state is preserved.', 'warning',
            )
            wait_reported = True
        if still_running and not (force_shutdown and wait_expired):
            after_id = self.root.after(
                WATCHER_EVENT_IDLE_POLL_MS, self._poll_orderly_close,
                restart, force_shutdown, deadline, wait_reported,
            )
            if not restart and not force_shutdown:
                self._orderly_close_tray_after = after_id
            return

        writer = getattr(self, 'activity_writer', None)
        activity_closed = True if writer is None else writer.poll_close()
        layout = getattr(self, '_ui_layout_writer', None)
        layout_pending = layout is not None and layout.poll(self._ui_layout_generation) is None
        if (activity_closed is None or layout_pending) and not wait_expired:
            self.root.after(
                WATCHER_EVENT_IDLE_POLL_MS, self._poll_orderly_close,
                restart, force_shutdown, deadline, wait_reported,
            )
            return
        if activity_closed is not True:
            logging.warning("Recent activity history did not finish flushing before exit.")
        if layout is not None:
            layout.seal()
        self.set_update_available(None)
        self.stop_tray_icon()
        self.simulator_presence.stop()
        if not force_shutdown:
            self.linking_manager.close()
        history_reader = getattr(self, "_import_history_reader", None)
        if history_reader is not None:
            history_reader.close()
        self._cancel_event_ui_callbacks()
        reason = ('retained_transport' if force_shutdown else
                  'shutdown_wait_expired' if still_running else 'orderly_shutdown')
        logging.info(
            '[watcher-process] phase=teardown; reason=%s; pid=%d; workers_pending=%d',
            reason, watcher_state.os.getpid(), len(still_running),
        )
        self._restart_requested = restart
        self._ordinary_restart_closing = False
        self.root.destroy()

    def _cancel_orderly_close_for_tray(self) -> None:
        """Keep the app alive when the user explicitly chooses close-to-tray.

        Returns:
            None: Withdraws the ordinary exit while required workers drain.
                Once final Activity flush starts, the close cannot be cancelled.
        """
        after_id = getattr(self, '_orderly_close_tray_after', None)
        if after_id is None:
            return
        self.root.after_cancel(after_id)
        self._orderly_close_tray_after = None
        self._ordinary_restart_closing = False
        self.exiting = False
        self._sync_watcher_recording()
        self._schedule_activity_drawer_refresh()
        self._schedule_event_drain(WATCHER_EVENT_IDLE_POLL_MS)

    def _prepare_ordinary_restart_close(
        self, *, restart: bool = False, generation: int | None = None,
    ) -> None:
        """Persist clean restart consent after the active Watcher checkpoints.

        Args:
            restart (bool): Whether the Settings selection requested relaunch.
            generation (int | None): Current close request identity used to
                reject a late terminal event after a newer request.

        Returns:
            None: Queues either a safe close event or a recoverable failure.
        """
        current_generation = (
            getattr(self, '_ordinary_restart_generation', 0)
            if generation is None else generation
        )
        stage = 'ordinary_checkpoint_prepare'
        try:
            if (getattr(self, "_settings_save_pending", False)
                    or getattr(self, "_thumbnail_batch_save_pending", False)):
                raise RuntimeError("Settings save is still active.")
            self.prepare_update_checkpoint(runtime.APP_VERSION, ordinary=True)
            self.events.put({
                'kind': 'ordinary_restart_pausing',
                'generation': current_generation,
            })
            stage = 'ordinary_checkpoint_wait'
            self.wait_for_update_checkpoint()
            stage = 'ordinary_checkpoint_publish'
            record = self._update_continuation
            lease = self.flights.lease
            if (record is None or lease is None
                    or record.mode not in ('linked', 'legacy')):
                raise ValueError('The Watcher checkpoint is incomplete.')
            prepared = watcher_state.replace(
                record, source_version=runtime.APP_VERSION, target_version=runtime.APP_VERSION,
                update_session=watcher_state.os.urandom(16).hex(), phase='prepared',
            )
            lease.verify()
            # Recovery must retain this exact nonce even if only the first
            # atomic replacement commits before the alternate write fails.
            self._update_continuation = prepared
            prepared.save(lease)
            prepared.save(lease, ordinary_restart=True)
            self.events.put({
                'kind': 'ordinary_restart_ready', 'restart': restart,
                'generation': current_generation,
            })
        except (OSError, RuntimeError, TimeoutError, ValueError):
            logging.warning('[watcher-resume] stage=close; reason=%s', stage)
            self.events.put({
                'kind': 'ordinary_restart_failed',
                'generation': current_generation,
            })

    def open_config_folder(self) -> None:
        """
        Open the folder containing config, state, staging, and log files.

        Returns:
            None: Creates the profile directory and opens it in the platform shell.
        """
        watcher_state.CONFIG_DIR.mkdir(parents=True, exist_ok=True)
        self.open_local_path(watcher_state.CONFIG_DIR)

    def open_local_path(self, path: watcher_state.Path) -> None:
        """Open one local file or folder with the platform shell when possible.

        Args:
            path (Path): Local file or directory the user chose to open.

        Returns:
            None: Opens the target or reports a shell failure in Activity.
        """
        target = watcher_state.Path(path)
        try:
            if hasattr(watcher_state.os, "startfile"):
                watcher_state.os.startfile(str(target))  # type: ignore[attr-defined]
            else:
                webbrowser.open(target.resolve().as_uri())
        except Exception as exc:  # noqa: BLE001
            self.write_log(f"Could not open {target}: {exc}", "warning")

    def open_log_file(self) -> None:
        """Open the rotating uploader log, creating it when necessary.

        Returns:
            None: Creates the log when absent and opens it in the platform shell.
        """
        watcher_state.CONFIG_DIR.mkdir(parents=True, exist_ok=True)
        if not watcher_state.LOG_PATH.exists():
            watcher_state.LOG_PATH.touch()
        self.open_local_path(watcher_state.LOG_PATH)

    def open_watched_folder(self) -> None:
        """Open the selected watch folder without probing it on the Tk thread.

        Returns:
            None: A supervised worker opens or reports the selected folder.
        """
        selected = self.watched_folder_var.get().strip()
        if not selected:
            runtime.messagebox.showwarning(
                gettext("Watch folder"),
                gettext("Choose an existing folder first."),
                parent=self.root,
            )
            return
        owner = getattr(self, '_watch_folder_open_thread', None)
        if owner is not None:
            self.status_var.set(gettext(
                'Wait for the current Watcher operation to finish.',
            ))
            return
        folder = watcher_state.Path(selected)
        self._watch_folder_open_generation = (
            getattr(self, '_watch_folder_open_generation', 0) + 1
        )
        generation = self._watch_folder_open_generation
        cancel = watcher_state.threading.Event()
        self._watch_folder_open_cancel = cancel

        def open_folder() -> None:
            """Validate and open the captured path away from Tk.

            Returns:
                None: Queues one generation-tagged result for GUI presentation.
            """
            error = ''
            missing = False
            try:
                if not folder.is_dir():
                    missing = True
                elif not cancel.is_set():
                    if hasattr(watcher_state.os, 'startfile'):
                        watcher_state.os.startfile(str(folder))  # type: ignore[attr-defined]
                    else:
                        address = folder.resolve().as_uri()
                        if not cancel.is_set():
                            webbrowser.open(address)
            except Exception as exc:  # noqa: BLE001
                error = type(exc).__name__
            self.events.put({
                'kind': 'watch_folder_open_complete',
                'payload': {
                    'generation': generation, 'owner': owner,
                    'missing': missing, 'error': error,
                    'cancelled': cancel.is_set(),
                },
            })

        owner = watcher_state.threading.Thread(
            target=open_folder, name='PHPGalleryOpenWatchFolder', daemon=True,
        )
        self._watch_folder_open_thread = owner
        try:
            owner.start()
        except RuntimeError as exc:
            if owner.ident is None and not owner.is_alive():
                self._watch_folder_open_thread = None
                self._watch_folder_open_cancel = None
                self.status_var.set(gettext('Configuration error'))
            else:
                self.status_var.set(gettext(
                    'Wait for the current Watcher operation to finish.',
                ))
            self.write_log(
                'Could not open watched folder; error=' + type(exc).__name__,
                'warning',
            )

    def open_activity_tab(self) -> None:
        """Restore the main window and show durable Activity history.

        Returns:
            None: Brings the Activity view into the foreground.
        """
        self.restore_from_tray()
        try:
            self.select_tab("activity")
        except Exception:  # noqa: BLE001
            logging.debug("Could not select Activity tab.", exc_info=True)

    def tray_tooltip_text(self) -> str:
        """Return the update version and activity within Windows' tooltip limit.

        Returns:
            str: One-line current update and activity summary capped to the
                documented notification-area character budget.
        """
        watch = 1 if self.worker and self.worker.is_alive() else 0
        importing = 1 if self.manual_worker and self.manual_worker.is_alive() else 0
        ai = 1 if self.ai_worker and self.ai_worker.is_alive() and not self.ai_worker_stop_requested else 0
        view = type(self)._selected_import_view(self)
        if view is not None and view.latest is not None:
            failures = view.latest.counts.failed
        else:
            failures = self.current_job.counts()["failed"] if self.current_job is not None else 0
        update = (
            " | " + gettext("Update {version}").format(version=self.update_available_version)
            if self.update_available_version is not None
            else ""
        )
        summary = gettext(
            "PHP Gallery uploader{update} | watch {watch} | "
            "import {importing} | AI {ai} | failures {failures}"
        ).format(
            update=update, watch=watch, importing=importing, ai=ai, failures=failures,
        )
        return summary[:TRAY_TOOLTIP_MAX_LENGTH]

    def toggle_api_key_visibility(self) -> None:
        """Reveal or remask the API key only on explicit user action.

        Returns:
            None: Updates the entry's masked state to match the visibility control.
        """
        visible = not self.api_key_visible_var.get()
        self.api_key_visible_var.set(visible)
        self.api_key_entry.configure(show="" if visible else "*")
