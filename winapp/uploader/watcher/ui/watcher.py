# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/watcher/ui/watcher.py
# Module Type: Windows Client UI behavior
# Purpose: Own the watcher interactions for WatcherApp.
# Responsibilities: Preserve the existing Watcher UI lifecycle and callbacks.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Watcher watcher behavior owner."""

from contextlib import ExitStack

from uploader.watcher import runtime
from uploader.watcher.recovery import WatchRecoveryCoordinator
from uploader.watcher import state as watcher_state
from uploader.localization import gettext, gettext_noop
from .support import (
    WATCH_QUEUE_STATUS_WRAP_PIXELS,
    WINDOW_SUMMARY_WRAP,
    _publish_watcher_text,
    _publish_watcher_value,
    parse_worker_choice,
    tr,
    utc_status_caption,
)
from .event_delivery import (
    WATCHER_EVENT_IDLE_POLL_MS,
)
from uploader.ai.dependencies import install_semantic_ai_dependencies_for_current_runtime
from uploader.ai.worker import create_ai_worker
from uploader.watcher.capture_session import (
    PendingFinishCaptureWitness,
    inspect_finish_plan,
    inspect_pending_finish_capture,
    persist_retained_capture_closure,
)
from uploader.config import BYTES_PER_GIB
from uploader.config import ai_backend_labels
from uploader.diagnostics import format_watch_recovery_diagnostic
from uploader.discovery import discover_folder
from uploader.flight_jobs import FlightPreferences
from uploader.flight_jobs import SessionPlan
from uploader.flight_jobs import WatcherContinuation
from uploader.flight_jobs import WorkspaceLease
from uploader.flight_jobs import connection_binding
from uploader.flight_jobs import read_document
from uploader.flight_report_translations import recovery_text
from uploader.linked_upload import UploadPipelineLease
from uploader.linking import LinkedGallery, LinkingSession
from uploader.mode_admission import LEGACY_UPLOAD_STATES, ModeView
from uploader.models import RECOVERABLE_ITEM_STATES
from uploader.ui_shell import help_button
from uploader.ui_theme import Button
from uploader.ui_theme import GalleryIdentityLabel
from uploader.ui_theme import GlassCard
from uploader.ui_theme import METRIC_ICON_SIZE
from uploader.ui_theme import attach_inline_tooltip
from uploader.ui_theme import create_smooth_icon
from uploader.ui_theme import icon_button
from uploader.watcher.queue import WatchQueueStore
from uploader.watcher.queue import WatchRecoveryError
from uploader.watcher.recovery_ui import WatchRecoveryReviewDialog
from uploader.watcher.health import project_watch_health
from uploader.watcher.workers.watcher import WatcherThread
from uploader.watcher.workers.watcher import watch_recovery_owner_held
from uploader.watcher.workers.watcher import WATCHER_CONTINUATION_ADMISSION_TIMEOUT_SECONDS
from uploader.watcher.profile import WATCHER_ONCE_LOCK
from uploader.watcher.profile import WATCHER_PREFERENCE_TYPES
from uploader.watcher.profile import WatcherProfile
from uploader.watcher.utc_preference import UtcPreference
from uploader.watcher.profile import capacity_handoff_overlaps
from uploader.watcher.startup import WatcherStartPayload
from uploader.watcher.update_policy import FINISH_INSPECTION_WINDOW_SECONDS
from uploader.watcher.profile import discard_capture_queues
from uploader.watcher.profile import discard_once_queues
import logging
from typing import Callable, Dict, Optional

class WatcherPageMixin:
    """Own this cohesive WatcherApp UI behavior domain."""

    def open_watcher_rail_context(self, event: "tk.Event") -> str | None:
        """Open the same selected-gallery card beside the Watcher rail button.

        Args:
            event (tk.Event): Secondary pointer action on the Watcher trigger.

        Returns:
            str | None: Tk break for a handled Photos context, otherwise None.
        """
        if self.notebook.index("current") == self.tab_indices["photos"]:
            return self.photos_workspace.open_selected_watcher_context(event)
        return None


    def build_watch_tab(self, parent: "tk.Misc") -> None:
        """
        Build controls dedicated to watch-folder uploading.

        Args:
            parent (tk.Misc): Tkinter frame that receives the controls.

        Returns:
            None: Adds a wrapping gallery name with hierarchy help, offline
                abandonment, folder, UTC and flight controls, retaining
                SimBrief widgets for contextual visibility.
        """
        parent.columnconfigure(0, weight=1)
        hero = GlassCard(parent, padding=(14, 8))
        hero.grid(row=0, column=0, sticky="ew", padx=6, pady=(4, 4))
        hero.columnconfigure(0, weight=1)
        target = runtime.ttk.Frame(hero, style="Card.TFrame")
        target.grid(row=0, column=0, sticky="ew")
        target.columnconfigure(0, weight=1)
        GalleryIdentityLabel(
            target, self.watcher_gallery_label_var, self.watcher_gallery_title_var,
        ).grid(
            row=0, column=0, sticky="ew"
        )
        icon_button(
            target, "settings", self.open_connection_dialog,
            gettext("Upload via API key"),
        ).grid(row=0, column=1, padx=(8, 0))
        connection = runtime.ttk.Frame(hero, style="Card.TFrame")
        connection.grid(row=0, column=1, sticky="e", padx=(16, 0))
        runtime.ttk.Label(
            connection, textvariable=self.watcher_connection_status_var,
            style="Muted.TLabel",
        ).grid(row=0, column=0)
        self.watcher_capture_label = runtime.ttk.Label(
            connection, text=gettext("● REC"), style="Watcher.Active.TLabel",
        )
        self.watcher_capture_label.grid(row=0, column=1, padx=(8, 0))
        self.watcher_capture_label.grid_remove()
        flight_actions = runtime.ttk.Frame(hero, style="Card.TFrame")
        flight_actions.grid(row=1, column=0, columnspan=2, sticky="w", pady=(6, 0))
        self.finish_flight_button = Button(
            flight_actions, text=self.flights.text("finish_flight"),
            command=self.flight_action,
        )
        self.finish_flight_button.grid(row=0, column=0, sticky="w")
        self.simbrief_button = Button(
            flight_actions, textvariable=self.flights.simbrief_button_var,
            command=self.flights.toggle_simbrief,
        )
        self.simbrief_button.grid(row=0, column=1, padx=(6, 0))
        self.simbrief_settings_button = icon_button(
            flight_actions, "settings",
            lambda: self.flights.load_simbrief(change_identity=True),
            self.flights.text("simbrief_identity"),
        )
        self.simbrief_settings_button.grid(row=0, column=2, padx=(4, 0))
        self.abandon_flight_button = Button(
            flight_actions, text=self.flights.text("abandon"),
            command=self.abandon_flight,
        )
        self.abandon_flight_button.grid(row=0, column=3, padx=(6, 0))
        self.simbrief_status_label = runtime.ttk.Label(
            flight_actions, textvariable=self.flights.simbrief_status_var,
            style="Muted.TLabel",
        )
        self.simbrief_status_label.grid(
            row=1, column=1, sticky="w", pady=(4, 0)
        )

        card = GlassCard(parent, padding=(14, 10))
        card.grid(row=1, column=0, sticky="ew", padx=6, pady=4)
        card.columnconfigure(0, weight=1)
        heading = runtime.ttk.Frame(card, style="Card.TFrame")
        heading.grid(row=0, column=0, sticky="ew")
        heading.columnconfigure(4, weight=1)
        runtime.ttk.Label(heading, text=gettext("WATCH FOLDER"), style="Eyebrow.TLabel").grid(
            row=0, column=0, sticky="w"
        )
        Button(
            heading, text=gettext("Choose folder…"), command=self.browse_folder,
            style="Compact.TButton",
        ).grid(row=0, column=1, padx=(8, 0))
        icon_button(
            heading,
            "settings",
            self.open_watcher_settings,
            gettext("Watcher settings"),
        ).grid(row=0, column=2, padx=(4, 0))
        help_button(
            heading,
            gettext("Watcher behavior"),
            gettext("Files already present at startup are ignored. New files wait until their size and modified time remain unchanged. Subfolders are excluded unless enabled in Watcher settings."),
        ).grid(row=0, column=3, padx=(4, 0))
        runtime.ttk.Label(
            card, textvariable=self.watch_folder_display_var,
            style="Muted.TLabel", wraplength=WINDOW_SUMMARY_WRAP,
        ).grid(row=1, column=0, sticky="w", pady=(1, 4))
        startup_status = runtime.ttk.Frame(card, style="Card.TFrame")
        startup_status.grid(row=2, column=0, sticky="ew", pady=(1, 3))
        startup_status.columnconfigure(0, weight=1)
        runtime.ttk.Label(
            startup_status, textvariable=self.status_var, style="Status.TLabel",
            wraplength=WINDOW_SUMMARY_WRAP,
        ).grid(row=0, column=0, sticky="w")
        self.watch_start_progress = runtime.ttk.Progressbar(
            startup_status, mode="indeterminate",
        )
        self.watch_start_progress.grid(
            row=1, column=0, sticky="ew", pady=(4, 4),
        )
        self.watch_start_progress.grid_remove()
        state = runtime.ttk.Frame(card, style="Card.TFrame")
        state.grid(row=3, column=0, sticky="ew", pady=(0, 5))
        runtime.ttk.Label(state, textvariable=self.watch_ignored_var, style="Muted.TLabel").pack(side="left")
        runtime.ttk.Label(state, textvariable=self.watch_last_scan_var, style="Muted.TLabel").pack(side="left", padx=(18, 0))
        actions = runtime.ttk.Frame(card, style="Card.TFrame")
        actions.grid(row=4, column=0, sticky="ew")
        self.watcher_action_button = Button(
            actions,
            text=gettext("▶  Start Watcher"),
            command=self.toggle_watcher,
            style="Primary.TButton",
            takefocus=True,
        )
        self.watcher_action_button.pack(side="left")
        icon_button(
            actions, '↻', self.refresh_upload_queue,
            tr(self.flights.ui_language.get(), 'watch_queue_refresh_hint'),
        ).pack(side='left', padx=(8, 0))
        Button(
            actions,
            text=recovery_text(
                self.flights.ui_language.get(), 'watch_inspection_title',
            ),
            command=self.dry_run_watch_folder,
        ).pack(side='left', padx=(8, 0))
        self.watch_review_action_button = Button(
            actions,
            text=self.flights.text('review_pending_uploads'),
            command=lambda: self.open_watch_recovery_review(live_only=True),
        )
        self.watch_review_action_button.pack_forget()
        queue_status_label = runtime.ttk.Label(
            card, textvariable=self.watch_queue_status_var, style='Muted.TLabel',
            wraplength=WATCH_QUEUE_STATUS_WRAP_PIXELS, justify='left',
        )
        queue_status_label.grid(row=6, column=0, sticky='w', pady=(4, 0))
        attach_inline_tooltip(
            queue_status_label, self._watcher_health_detail_var, card,
        )
        self.watch_recovery_action_button = Button(
            actions, text=recovery_text(self.flights.ui_language.get(), 'force_stop_watch'),
            command=self.flights.force_stop_watch,
        )
        utc = runtime.ttk.Frame(card, style="Card.TFrame")
        self.watcher_utc_row = utc
        utc.grid(row=5, column=0, sticky="w", pady=(6, 0))
        runtime.ttk.Checkbutton(
            utc,
            text=gettext("Sync UTC time"),
            variable=self.sync_utc_time_var,
            command=self.toggle_utc_sync,
        ).pack(side="left")
        help_button(
            utc,
            gettext("UTC sync"),
            gettext("Keeps Flight Simulator in sync with real-world UTC while the watcher runs. Off by default. Your choice is remembered."),
        ).pack(side="left", padx=(2, 0))
        runtime.ttk.Label(
            utc, textvariable=self.utc_sync_status_var, style="Muted.TLabel",
        ).pack(side="left", padx=(14, 0))
        self.watch_delete_warning = runtime.ttk.Label(
            card,
            text="",
            style="Warning.TLabel",
            wraplength=760,
        )
        self.watch_delete_warning.grid(row=8, column=0, sticky="ew", pady=(14, 0))
        reset_icon = create_smooth_icon(heading, 'refresh', METRIC_ICON_SIZE)
        self.watcher_reset_button = Button(
            heading, text=gettext('Watcher factory reset…'), image=reset_icon or '',
            compound='left', style='Compact.TButton', takefocus=True,
            command=self.request_watcher_reset,
        )
        self.watcher_reset_button.reset_icon = reset_icon
        self.watcher_reset_button.grid(row=0, column=5, sticky='e', padx=(8, 0))
        self.refresh_watch_delete_warning()
        self.flights.controls(card)


    def _saved_watcher_config(self) -> watcher_state.WatcherConfig:
        """Read effective Watcher preferences over the shared uploader config.

        Returns:
            WatcherConfig: Dedicated Watcher fields after a reset, or the
                existing shared configuration before a reset.
        """
        profile = getattr(self, '_watcher_profile', None)
        if isinstance(profile, WatcherProfile):
            return watcher_state.replace(self.config, **profile.preferences)
        return self.config


    def _save_watcher_preferences(
        self, config: watcher_state.WatcherConfig, *, first_setup: bool = True,
    ) -> None:
        """Write Watcher settings to their current persistence owner.

        Args:
            config (WatcherConfig): Current form values or one changed preference.
            first_setup (bool): Permit creating a missing legacy settings file
                for an explicit folder or settings commit.
        Returns:
            None: Saves and verifies only the selected configuration owner.
        Raises:
            OSError: The reset, shared settings owner or profile prevents a save.
        """
        if type(self).watcher_reset_blocked(self):
            raise OSError('Complete the Watcher factory reset first.')
        profile = getattr(self, '_watcher_profile', None)
        if not isinstance(profile, WatcherProfile):
            self.config = self._save_owned_config(config, first_setup=first_setup)
            return
        lease = self.flights.lease
        if lease is None:
            raise OSError('Watcher profile is unavailable.')
        values = config.to_dict()
        proposed = watcher_state.replace(profile, preferences={
            key: values[key] for key in WATCHER_PREFERENCE_TYPES
        })
        if proposed != profile:
            proposed.save(lease)
            self._watcher_profile = proposed


    def _watcher_connection_selected(self) -> bool:
        """Check whether the current shared destination was selected for Watcher.

        Returns:
            bool: True for older profiles or an exact post-reset binding.
        """
        if type(self).watcher_reset_blocked(self):
            return False
        profile = getattr(self, '_watcher_profile', None)
        if not isinstance(profile, WatcherProfile):
            return True
        try:
            return bool(profile.binding and self.flights.binding() == profile.binding)
        except (ValueError, watcher_state.ModeCoordinatorError):
            return False


    def _remember_watcher_connection(self, binding: str) -> None:
        """Save an explicit choice of already verified upload authority.

        Args:
            binding (str): Exact non-secret fingerprint of the selected gallery.
        Returns:
            None: Records the choice for the post-reset Watcher profile.
        Raises:
            OSError: The reset or lost profile ownership prevents selection.
        """
        if type(self).watcher_reset_blocked(self):
            raise OSError('Complete the Watcher factory reset first.')
        profile = getattr(self, '_watcher_profile', None)
        if not isinstance(profile, WatcherProfile) or profile.binding == binding:
            return
        lease = self.flights.lease
        if lease is None:
            raise OSError('Watcher profile is unavailable.')
        proposed = watcher_state.replace(profile, binding=binding)
        proposed.save(lease)
        self._watcher_profile = proposed


    def connect_watcher(self) -> None:
        """Ask to use the current upload connection for the reset Watcher.

        Returns:
            None: Opens connection setup or explicitly remembers its exact binding.
        """
        if type(self).watcher_reset_blocked(self) or self.updates.blocked():
            return
        if self.linking_manager.linked_upload_mode_selected():
            target = self.linking_manager.selected_upload_target()
            if target is None:
                self.reconnect_upload_gallery()
                return
            binding = target.binding()
            question = 'Use this upload gallery for Watcher?\n\n' + target.title
        else:
            if not watcher_state.normalize_upload_url(self.config.gallery_url) or not self.config.api_key.strip():
                self.open_connection_dialog()
                return
            binding = self.flights.binding()
            question = 'Use the saved gallery API key for Watcher?'
        if not runtime.messagebox.askyesno(gettext('Connect Watcher'), question, parent=self.root):
            return
        try:
            if binding != self.flights.binding():
                raise OSError('The upload gallery changed.')
            type(self)._remember_watcher_connection(self, binding)
        except (OSError, ValueError, watcher_state.ModeCoordinatorError):
            self.write_log(format_watch_recovery_diagnostic(
                'factory_reset', 'new_connection_unconfirmed',
            ), 'warning')
            runtime.messagebox.showwarning(
                gettext('Connect Watcher'), gettext('The Watcher connection could not be saved. Try again.'),
                parent=self.root,
            )
            return
        self.status_var.set(gettext('Watcher gallery selected.'))
        self.refresh_watcher_action()


    def request_watcher_reset(self) -> None:
        """Require explicit confirmation before forgetting any Watcher state.

        Returns:
            None: Cancel leaves the current capture and settings untouched.
        """
        if self._watcher_reset_running or self.exiting:
            return
        if (getattr(self, '_settings_save_pending', False) is True
                or getattr(self, '_thumbnail_batch_save_pending', False) is True):
            self.status_var.set(gettext('Settings are still saving'))
            return
        if getattr(self, '_watch_start_pending', False) is True:
            self.cancel_watcher_start()
            self.status_var.set(gettext('Wait for the current Watcher operation to finish.'))
            return
        if not runtime.messagebox.askyesno(
            gettext('Watcher factory reset'),
            gettext(
                "Stop Watcher and permanently forget its upload gallery, watched "
                "folder, queued work, and restart history? Watcher preferences "
                "will return to their defaults.\n\n"
                "You will keep your screenshots, local reports, logs, and other "
                "tabs' settings. An upload already sent may still reach the gallery."
            ),
            default='no', parent=self.watcher_reset_button,
        ):
            return
        self._begin_watcher_reset()


    def _begin_watcher_reset(self) -> None:
        """Persist confirmed local reset intent before stopping capture.

        Returns:
            None: Starts release of Watcher writers or logs why intent failed.
        """
        if (self._watcher_reset_running or self.exiting
                or getattr(self, '_watch_start_pending', False) is True
                or getattr(self, '_watch_start_mode_work', None) is not None
                or bool(getattr(self, '_watch_start_stale_results', {}))):
            self.status_var.set(gettext(
                'Wait for the current Watcher operation to finish.',
            ))
            return
        if (getattr(self, '_settings_save_pending', False) is True
                or getattr(self, '_thumbnail_batch_save_pending', False) is True):
            self.status_var.set(gettext('Settings are still saving'))
            return
        if self.updates.blocked():
            self.write_log(format_watch_recovery_diagnostic(
                'factory_reset', 'update_in_progress',
            ), 'warning')
            self.status_var.set(gettext('Complete the app update before resetting Watcher.'))
            return
        worker = self.worker
        self.write_log(
            format_watch_recovery_diagnostic('factory_reset', 'confirmed')
            + f'; worker_running={str(bool(worker and worker.is_alive())).lower()}',
        )
        lease = self.flights.lease
        values = watcher_state.WatcherConfig().to_dict()
        profile = WatcherProfile(True, '', {
            key: values[key] for key in WATCHER_PREFERENCE_TYPES
        })
        try:
            if lease is None:
                raise OSError('Watcher workspace lease is unavailable.')
            profile.save(lease)
        except (OSError, ValueError, RuntimeError) as exc:
            # A failed readback is not proof that the pending write rolled back.
            self._watcher_profile_invalid = True
            self.write_log(format_watch_recovery_diagnostic(
                'factory_reset', 'reset_intent_write_unconfirmed', error=exc,
            ), 'error')
            self.status_var.set(gettext('Watcher reset could not be saved. Retry factory reset.'))
            self.refresh_watcher_action()
            return
        self._watcher_profile = profile
        self._watcher_profile_invalid = False
        self._watcher_reset_running = True
        preference = getattr(self, 'utc_preference', None)
        if isinstance(preference, UtcPreference):
            preference.reset()
            self.sync_utc_time_var.set(preference.enabled)
        self._watcher_reset_waiting = ''
        self._update_resume_cancelled = True
        self._update_resume_generation += 1
        self._resume_continuation = None
        self._resume_retry_available = False
        self._finish_resume_generation += 1
        self._queue_recovery_finish_requested = False
        self._set_watch_start_activity(False)
        self._set_watcher_recording(False)
        self.utc_sync.stop()
        self.flights.stop_for_watcher_reset()
        self.watch_queue_status_var.set(gettext('Stopping Watcher for factory reset…'))
        self.refresh_watcher_action()
        self._continue_watcher_reset()


    def _continue_watcher_reset(self) -> None:
        """Wait for Watcher-owned writers before removing any durable queue.

        Returns:
            None: Polls without blocking Tk, then schedules the offline reset.
        """
        if not self._watcher_reset_running or self.exiting:
            return
        flights = self.flights
        live = []
        for worker in (self.worker, *flights.resume_workers, *self._force_finished_workers):
            if isinstance(worker, WatcherThread) and worker.is_alive():
                worker.request_factory_reset_stop()
                live.append(worker)
        if live:
            has_transport = any(
                worker._transport_active.is_set()
                or worker._pending_transport is not None
                and not worker._pending_transport.is_set() for worker in live
            )
            waiting = (
                'waiting_for_dispatched_upload' if has_transport
                else 'waiting_for_watcher_worker'
            )
        elif flights.watcher_reset_writers_active() or any(
            operation.is_alive() for operation in self._force_finished_operations
        ):
            waiting = 'capture_finalization_or_recorder'
        elif self._queue_recovery_pending or self._force_finish_callbacks:
            waiting = 'queue_recovery_publication'
        elif (self._ordinary_restart_thread is not None
              and self._ordinary_restart_thread.is_alive()):
            waiting = 'restart_checkpoint'
        else:
            waiting = ''
        if waiting:
            if waiting != self._watcher_reset_waiting:
                self._watcher_reset_waiting = waiting
                self.write_log(format_watch_recovery_diagnostic('factory_reset', waiting))
                self.watch_queue_status_var.set(
                    gettext(
                        "Reset pending. Waiting for Watcher work to stop. "
                        "You can exit and reopen WinApp to retry an interrupted reset."
                    ),
                )
            self.root.after(WATCHER_EVENT_IDLE_POLL_MS, self._continue_watcher_reset)
            return
        profile = self._watcher_profile
        lease = flights.lease
        self.watch_queue_status_var.set(gettext('Restoring Watcher defaults…'))
        if profile is None or lease is None:
            self._complete_watcher_reset(None, format_watch_recovery_diagnostic(
                'factory_reset', 'workspace_unavailable',
            ))
            return

        def publish() -> None:
            """Remove only Watcher journals and verify the default profile.

            Returns:
                None: Delivers the verified result or a bounded failure to Tk.
            """
            completed = None
            step = 'once_queue_lease'
            try:
                once = WorkspaceLease(watcher_state.CONFIG_DIR, lock_name=WATCHER_ONCE_LOCK)
                try:
                    step = 'once_queue_cleanup'
                    once_count = discard_once_queues(watcher_state.CONFIG_DIR)
                finally:
                    once.release()
                step = 'capture_queue_cleanup'
                closed, removed = discard_capture_queues(lease)
                step = 'default_profile_readback'
                candidate = watcher_state.replace(profile, pending=False)
                candidate.save(lease)
                completed = candidate
                settings = candidate.preferences
                diagnostic = format_watch_recovery_diagnostic(
                    'factory_reset', 'completed', sessions=closed, pending=0,
                ) + (
                    '; watcher=stopped; connection=unset; folder=unset'
                    f'; journals_removed={removed}; once_journals_removed={once_count}'
                    f'; scan_interval_seconds={settings["scan_interval_seconds"]}'
                    f'; stable_seconds={settings["stable_seconds"]}'
                    f'; recursive={str(settings["watch_recursive"]).lower()}'
                    f'; simulator_location={str(settings["attach_sim_camera_metadata"]).lower()}'
                    f'; delete_after_upload={str(settings["delete_uploaded_files"]).lower()}'
                    f'; utc_sync={str(settings["sync_utc_time"]).lower()}'
                    f'; record_activity={str(FlightPreferences().recording).lower()}'
                )
            except (OSError, ValueError, RuntimeError) as exc:
                diagnostic = format_watch_recovery_diagnostic(
                    'factory_reset', f'{step}_failed', error=exc,
                ) + '; reset_pending=true'
            self.events.put({'kind': 'watcher_factory_reset', 'payload': {
                'profile': completed, 'diagnostic': diagnostic,
            }})

        try:
            self._watcher_reset_thread = watcher_state.threading.Thread(
                target=publish, name='PHPGalleryWatcherFactoryReset', daemon=True,
            )
            self._watcher_reset_thread.start()
        except RuntimeError as exc:
            self._complete_watcher_reset(None, format_watch_recovery_diagnostic(
                'factory_reset', 'publisher_start_failed', error=exc,
            ))


    def _complete_watcher_reset(
        self, profile: WatcherProfile | None, diagnostic: str,
    ) -> None:
        """Publish the reset outcome and re-render Watcher-only controls.

        Args:
            profile (WatcherProfile | None): Verified defaults, or None on failure.
            diagnostic (str): Safe stage, outcome and outcome-specific evidence.
        Returns:
            None: Applied settings or a visible retry with admission still fenced.
        """
        self._watcher_reset_running = False
        self._watcher_reset_thread = None
        self._watcher_reset_latest = diagnostic
        self.write_log(diagnostic, 'success' if profile is not None else 'error')
        if profile is None:
            self.watch_queue_status_var.set(
                gettext('Watcher reset could not finish. Retry factory reset or see Support diagnostics.'),
            )
            self.refresh_watcher_action()
            return
        self._watcher_profile = profile
        preference = getattr(self, 'utc_preference', None)
        if isinstance(preference, UtcPreference):
            preference.reset()
        self.worker = None
        self._update_continuation = None
        self._update_resume_preparing = False
        self._update_resume_inspecting = False
        self._ordinary_restart_prepared = False
        self._ordinary_restart_closing = False
        self._finish_resume_checked = None
        self._finish_resume_checked_mode = None
        self._finish_resume_inspecting = False
        self._finish_resume_retry_at = None
        self._finish_resume_waiting_witness = None
        self._finish_resume_attempted_sessions.clear()
        self._watcher_key_closing = False
        self._contextual_watch_is_flight = False
        for target in (self._contextual_watch_target, self._update_resume_context_target):
            if isinstance(target, watcher_state.LinkedUploadTarget):
                self.linking_manager.discard_photos_watcher_target(target)
        self._contextual_watch_target = None
        self._update_resume_context_target = None
        self.flights.complete_watcher_reset()
        settings = profile.preferences
        self.watched_folder_var.set(settings['watched_folder'])
        self.interval_var.set(str(settings['scan_interval_seconds']))
        self.stable_var.set(str(settings['stable_seconds']))
        self.watch_recursive_var.set(settings['watch_recursive'])
        self.attach_sim_camera_metadata_var.set(settings['attach_sim_camera_metadata'])
        self.delete_uploaded_files_var.set(settings['delete_uploaded_files'])
        self.sync_utc_time_var.set(settings['sync_utc_time'])
        self.watch_ignored_var.set(gettext('Ignored at startup: -'))
        self.watch_last_scan_var.set(gettext('Last scan: -'))
        self.watch_queue_status_var.set('')
        self.watcher_activity_var.set('Watch: stopped')
        self.status_var.set(gettext('Watcher reset complete. Choose a connection and folder to start.'))
        self.refresh_watch_delete_warning()
        self.refresh_activity_monitor_state()
        self.refresh_connection_controls()


    def current_watcher_config(self) -> watcher_state.WatcherConfig:
        """Read the watcher settings without selecting a connection.

        Returns:
            WatcherConfig: Saved settings with the current Watcher fields.

        Raises:
            ValueError: The scan interval or file stability value is invalid.
        """
        try:
            interval = max(
                watcher_state.MIN_INTERVAL_SECONDS,
                float(self.interval_var.get().strip() or watcher_state.DEFAULT_INTERVAL_SECONDS),
            )
            stable = max(
                watcher_state.MIN_STABLE_SECONDS,
                float(self.stable_var.get().strip() or watcher_state.DEFAULT_STABLE_SECONDS),
            )
        except ValueError as exc:
            raise ValueError(gettext_noop("Enter a valid scan interval and file stability time.")) from exc
        return watcher_state.replace(
            type(self)._saved_watcher_config(self),
            watched_folder=self.watched_folder_var.get().strip(),
            scan_interval_seconds=interval,
            stable_seconds=stable,
            attach_sim_camera_metadata=bool(self.attach_sim_camera_metadata_var.get()),
            delete_uploaded_files=bool(self.delete_uploaded_files_var.get()),
            watch_recursive=bool(self.watch_recursive_var.get()),
        )


    def current_config(
        self, connection_override: tuple[str, str] | None = None,
    ) -> watcher_state.WatcherConfig:
        """
        Read and validate the current UI values.

        Args:
            connection_override (tuple[str, str] | None): Exact canonical URL
                and API key captured by the protected credential editor. Other
                fields still come from the current primary form.

        Returns:
            WatcherConfig: WatcherConfig built from the current form state.

        Raises:
            ValueError: Raised when numeric settings cannot be parsed.
        """
        # Reset-isolated Watcher settings never reenter the shared config.
        isolated = isinstance(getattr(self, '_watcher_profile', None), WatcherProfile)
        watcher = self.config if isolated else self.current_watcher_config()
        try:
            thumbnail_workers = parse_worker_choice(self.manual_thumbnail_workers_var.get())
            upload_workers = parse_worker_choice(self.manual_upload_workers_var.get())
            inventory_refresh = max(
                watcher_state.MIN_INVENTORY_REFRESH_SECONDS, float(self.inventory_refresh_var.get().strip() or watcher_state.DEFAULT_INVENTORY_REFRESH_SECONDS),
            )
            archive_max_entries = watcher_state.clamp_int(
                int(self.archive_max_entries_var.get().strip() or watcher_state.REDESIGN_CONFIG_DEFAULTS["archive_max_entries"]),
                *watcher_state.ZIP_ENTRY_RANGE,
            )
            archive_max_total = int(max(watcher_state.ZIP_TOTAL_RANGE[0], min(
                watcher_state.ZIP_TOTAL_RANGE[1], float(self.archive_max_total_gib_var.get().strip() or 16.0),
            )) * BYTES_PER_GIB)
            archive_max_file = int(max(watcher_state.ZIP_FILE_RANGE[0], min(
                watcher_state.ZIP_FILE_RANGE[1], float(self.archive_max_file_gib_var.get().strip() or 2.0),
            )) * BYTES_PER_GIB)
            archive_max_ratio = max(watcher_state.ZIP_EXPANSION_RANGE[0], min(
                watcher_state.ZIP_EXPANSION_RANGE[1], float(self.archive_max_ratio_var.get().strip() or 250.0),
            ))
            staging_cleanup_hours = max(watcher_state.STAGING_RETENTION_RANGE[0], min(
                watcher_state.STAGING_RETENTION_RANGE[1], float(self.staging_cleanup_hours_var.get().strip() or 24.0),
            ))
            ai_worker_poll = max(watcher_state.AI_WORKER_MIN_POLL_SECONDS, float(self.ai_worker_poll_var.get().strip() or watcher_state.DEFAULT_AI_WORKER_POLL_SECONDS))
            ai_worker_lease = watcher_state.clamp_int(
                int(self.ai_worker_lease_var.get().strip() or watcher_state.DEFAULT_AI_WORKER_LEASE_SECONDS),
                watcher_state.AI_WORKER_MIN_LEASE_SECONDS, watcher_state.AI_WORKER_MAX_LEASE_SECONDS,
            )
            ai_transformers_detection_threshold = max(watcher_state.AI_DETECTION_RANGE[0], min(
                watcher_state.AI_DETECTION_RANGE[1],
                float(self.ai_transformers_detection_threshold_var.get().strip() or watcher_state.AI_TRANSFORMERS_DETECTION_THRESHOLD_DEFAULT),
            ))
        except ValueError as exc:
            raise ValueError(gettext_noop(
                "Timing, worker, archive-safety, and AI numeric settings must contain valid numbers."
            )) from exc

        gallery_url = (
            connection_override[0] if connection_override is not None
            else self.gallery_url_var.get().strip()
        )
        if gallery_url:
            gallery_url = watcher_state.normalize_upload_url(gallery_url)
            if not gallery_url:
                raise ValueError(gettext_noop("Gallery URL must use HTTP or HTTPS and contain a valid host."))

        return watcher_state.replace(
            watcher,
            schema_version=watcher_state.CONFIG_SCHEMA_VERSION,
            gallery_url=gallery_url,
            api_key=(
                connection_override[1] if connection_override is not None
                else self.api_key_var.get().strip()
            ),
            create_thumbnails=bool(self.create_thumbnails_var.get()),
            simconnect_dll_path=self.simconnect_dll_path_var.get().strip(),
            manual_thumbnail_mode="local" if self.manual_local_thumbnails_var.get() else "server",
            manual_thumbnail_workers=thumbnail_workers,
            manual_upload_workers=upload_workers,
            inventory_refresh_seconds=inventory_refresh,
            archive_max_entries=archive_max_entries,
            archive_max_uncompressed_bytes=archive_max_total,
            archive_max_file_bytes=archive_max_file,
            archive_max_compression_ratio=archive_max_ratio,
            staging_cleanup_age_hours=staging_cleanup_hours,
            close_to_tray=bool(self.close_to_tray_var.get()),
            start_with_windows=bool(self.start_with_windows_var.get()),
            experimental_canvas_gallery_renderer=(
                self.experimental_canvas_gallery_renderer_var.get() is True
            ),
            activity_history_limit=self.config.activity_history_limit,
            ai_worker_enabled=bool(self.ai_worker_enabled_var.get()),
            ai_worker_poll_seconds=ai_worker_poll,
            ai_worker_lease_seconds=ai_worker_lease,
            ai_model_name=self.ai_model_name_var.get().strip() or watcher_state.AI_MODEL_NAME_DEFAULT,
            ai_model_version=self.ai_model_version_var.get().strip() or watcher_state.AI_MODEL_VERSION_DEFAULT,
            ai_external_command=self.ai_external_command_var.get().strip(),
            ai_vision_backend=next(
                (code for code, label in ai_backend_labels().items()
                 if label == self.ai_vision_backend_var.get()),
                watcher_state.normalize_ai_vision_backend(self.ai_vision_backend_var.get()),
            ),
            ai_transformers_caption_model=self.ai_transformers_caption_model_var.get().strip() or watcher_state.AI_TRANSFORMERS_CAPTION_MODEL_DEFAULT,
            ai_transformers_detector_model=self.ai_transformers_detector_model_var.get().strip() or watcher_state.AI_TRANSFORMERS_DETECTOR_MODEL_DEFAULT,
            ai_transformers_object_labels=self.ai_transformers_object_labels_var.get().strip() or watcher_state.AI_TRANSFORMERS_OBJECT_LABELS_DEFAULT,
            ai_transformers_detection_threshold=ai_transformers_detection_threshold,
            ai_ollama_url=self.ai_ollama_url_var.get().strip() or watcher_state.AI_OLLAMA_URL_DEFAULT,
            ai_ollama_model=self.ai_ollama_model_var.get().strip() or watcher_state.AI_OLLAMA_MODEL_DEFAULT,
            ai_semantic_prompt=self.ai_semantic_prompt_var.get().strip() or watcher_state.AI_SEMANTIC_PROMPT_DEFAULT,
        )


    def update_watch_folder_display(self, *_trace_info: str) -> None:
        """Refresh the read-only folder label as its edit field changes.

        Args:
            *_trace_info (str): Tk variable name, index, and write operation.

        Returns:
            None: Shows the selected path or a concise empty-state label.
        """
        self._watch_folder_open_generation = (
            getattr(self, '_watch_folder_open_generation', 0) + 1
        )
        cancel = getattr(self, '_watch_folder_open_cancel', None)
        if cancel is not None:
            cancel.set()
        folder = self.watched_folder_var.get().strip()
        self.watch_folder_display_var.set(folder or gettext("No folder selected"))


    def browse_folder(self, *, parent: Optional["tk.Misc"] = None) -> None:
        """
        Open a native directory picker for the stopped Watcher.

        Args:
            parent (Optional[tk.Misc]): Settings dialog for an unsaved edit,
                or None to save the folder directly from the main window.

        Returns:
            None: Updates the folder after a successful pick and any required
                save. Cancel or a failed save leaves the existing folder.
        """
        if (type(self).watcher_reset_blocked(self)
                or getattr(self, "updates", None) is not None and self.updates.blocked()):
            return
        if self.worker is not None and self.worker.is_alive():
            runtime.messagebox.showinfo(
                gettext("Watch folder"), gettext("Stop Watcher before changing its folder."),
                parent=parent or self.root,
            )
            return
        selected = runtime.filedialog.askdirectory(
            initialdir=self.watched_folder_var.get() or str(watcher_state.Path.home()),
            parent=parent or self.root, mustexist=True,
        )
        if not selected:
            return
        if parent is None:
            try:
                saved = type(self)._saved_watcher_config(self)
                type(self)._save_watcher_preferences(
                    self, watcher_state.replace(saved, watched_folder=selected),
                )
            except (OSError, watcher_state.ModeCoordinatorError) as exc:
                runtime.messagebox.showerror(gettext("Watch folder"), str(exc), parent=self.root)
                return
        self.watched_folder_var.set(selected)
        self.watch_ignored_var.set(gettext("Ignored at startup: not scanned yet"))
        self.watch_last_scan_var.set(gettext("Last scan: -"))


    def browse_simconnect_dll(self) -> None:
        """
        Open a file picker for the optional SimConnect client DLL.

        Returns:
            None: Sets the draft override when a file is selected.
        """
        selected = runtime.filedialog.askopenfilename(
            title=gettext("Select SimConnect.dll"),
            initialdir=str(watcher_state.Path(self.simconnect_dll_path_var.get()).parent) if self.simconnect_dll_path_var.get().strip() else str(watcher_state.Path.home()),
            filetypes=[(gettext("SimConnect DLL"), "SimConnect.dll"), (gettext("DLL files"), "*.dll"), (gettext("All files"), "*.*")],
        )
        if selected:
            self.simconnect_dll_path_var.set(selected)


    def contextual_watcher_is_flight(self) -> bool:
        """Latch observed simulator evidence for the current contextual capture.

        Returns:
            bool: True after simulator detection or any retained flight sample,
                including after the simulator closes.
        """
        if self._contextual_watch_is_flight:
            return True
        if self.simbrief_available():
            self._contextual_watch_is_flight = True
        else:
            recorder = self.flights.recorder
            samples = (
                recorder.diagnostics_snapshot().get("sample_count")
                if recorder is not None else None
            )
            self._contextual_watch_is_flight = type(samples) is int and samples > 0
        return self._contextual_watch_is_flight


    def _set_watch_start_activity(self, active: bool, message: str = "") -> None:
        """Paint explicit startup feedback without admitting screenshot work.

        Args:
            active (bool): Whether linking or the initial folder scan is pending.
            message (str): Current preparation phase, or empty to retain status.

        Returns:
            None: Shows activity and prevents repeated Start actions until ready.
        """
        self._watch_start_pending = active
        if message:
            self.status_var.set(message)
        progress = getattr(self, "watch_start_progress", None)
        if progress is not None:
            if active:
                progress.grid()
                progress.start(watcher_state.WATCHER_START_ACTIVITY_MS)
            else:
                progress.stop()
                progress.grid_remove()
        button = getattr(self, "watcher_action_button", None)
        if button is not None:
            caption = gettext("Cancel") if active else "▶  Start Watcher"
            state = "normal"
            _publish_watcher_value(
                self, "watch_action", button, (caption, state),
                lambda: button.configure(text=caption, state=state),
            )
        self.refresh_watcher_header()
        if active:
            # Paint cancellable preparation before starting its background owner.
            self.root.update_idletasks()


    def _watch_start_failed(self, message: str) -> None:
        """End the original Photos startup request with its safe refusal.

        Args:
            message (str): Fixed user-facing refusal supplied by the link owner.

        Returns:
            None: Restores the idle action and leaves the reason in Watcher.
        """
        self._set_watch_start_activity(False, message)


    def _show_watch_start_blocker(self, message: str) -> None:
        """Show a refused-start reason without clearing another owner's activity.

        Args:
            message (str): Localized reason the Watcher cannot start yet.

        Returns:
            None: Keeps existing startup admission and activity flags intact.
        """
        status = getattr(self, 'status_var', None)
        if status is not None:
            status.set(message)


    def open_gallery_watcher(
        self, session: LinkingSession, gallery: LinkedGallery,
    ) -> None:
        """Start Watcher for the selected gallery while retaining the Photos view.

        Args:
            session (LinkingSession): Current explicitly approved Photos link.
            gallery (LinkedGallery): Physical gallery selected for screenshots.

        Returns:
            None: Requests temporary Watcher authority without changing tabs;
                retained captures open their recovery view with visible status.
        """
        if type(self).watcher_reset_blocked(self):
            type(self)._show_watch_start_blocker(
                self, gettext('Wait for the current Watcher operation to finish.'),
            )
            return
        if self.updates.blocked():
            type(self)._show_watch_start_blocker(
                self, gettext(
                    'Wait for the update operation to finish before starting capture.',
                ),
            )
            return
        if getattr(self, "_watch_start_pending", False) is True:
            type(self)._show_watch_start_blocker(
                self, gettext('Wait for the current Watcher operation to finish.'),
            )
            return
        self._watch_start_generation = getattr(self, '_watch_start_generation', 0) + 1
        generation = self._watch_start_generation
        cancel = watcher_state.threading.Event()
        self._watch_start_cancel = cancel
        self._set_watch_start_activity(True, "Checking the Watcher connection…")
        state = self.flights.session_state()
        if state == "working":
            self._watch_start_cancel = None
            self._set_watch_start_activity(False)
            self.flights.show_progress()
            return
        if state in ("pending", "blocked"):
            self._watch_start_cancel = None
            self.write_log(format_watch_recovery_diagnostic(
                'photos_watcher', 'retained_capture_pending' if state == 'pending'
                else 'local_capture_state_unverified',
            ), 'info' if state == 'pending' else 'warning')
            self._set_watch_start_activity(
                False, self.flights.text('capture_recovery_paused'),
            )
            self.flights.show_recovery()
            return
        if state == "active":
            self._watch_start_cancel = None
            self._set_watch_start_activity(
                False, gettext('Wait for the current Watcher operation to finish.'),
            )
            return
        if state not in ("idle", "unverified"):
            self._watch_start_cancel = None
            self._set_watch_start_activity(False)
            return
        if self._contextual_watch_target is not None:
            self._watch_start_cancel = None
            self._set_watch_start_activity(False)
            self.release_contextual_watcher()
            self.status_var.set(gettext("Closing previous Watcher access. Try again when it finishes."))
            return
        folder = self.watched_folder_var.get().strip()
        if not folder:
            self.browse_folder()
            folder = self.watched_folder_var.get().strip()
            if not folder:
                self._watch_start_cancel = None
                self._set_watch_start_activity(False)
                return
        self.status_var.set(gettext("Preparing the Watcher connection…"))

        def allowed() -> bool:
            """Identify the same capture request after asynchronous approval.

            Returns:
                bool: False if a reset or another capture action invalidated it.
            """
            return (not cancel.is_set()
                    and not type(self).watcher_reset_blocked(self)
                    and getattr(self, '_watch_start_generation', 0) == generation)

        def failed(message: str) -> None:
            """End the same Photos start or cancellation request on Tk.

            Args:
                message (str): Generic safe refusal from the link owner.
            Returns:
                None: Clears only the still-current startup request.
            """
            if generation != getattr(self, '_watch_start_generation', 0):
                return
            self._watch_start_cancel = None
            if cancel.is_set():
                self._set_watch_start_activity(
                    False, gettext('Watcher start cancelled.'),
                )
            else:
                self._watch_start_failed(message)

        self.linking_manager.start_photos_watcher(
            session, gallery, self._start_contextual_watcher,
            failed,
            still_requested=allowed,
        )


    def _start_contextual_watcher(self, target: watcher_state.LinkedUploadTarget) -> bool:
        """Start the existing Watcher with one freshly issued temporary key.

        Args:
            target (LinkedUploadTarget): Verified gallery and in-memory Watcher key.

        Returns:
            bool: True when the accepted capture owns the temporary credential.
        """
        try:
            self.start(contextual_target=target)
        except Exception:  # noqa: BLE001
            self._watch_start_failed("Watcher could not start.")
        return self._contextual_watch_target is target


    def release_contextual_watcher(self) -> None:
        """Revoke one temporary key after the existing finalization completed.

        Returns:
            None: Starts bounded cleanup or preserves unfinished capture authority.
        """
        target = getattr(self, "_contextual_watch_target", None)
        if (not isinstance(target, watcher_state.LinkedUploadTarget)
                or target.watch_key is None or self._watcher_key_closing):
            return
        state = self.flights.session_state()
        if state == 'unverified':
            if getattr(self, '_watcher_key_checking', False):
                return
            try:
                binding = self.flights.binding()
                if binding != target.binding():
                    return
            except (ValueError, watcher_state.ModeCoordinatorError):
                return
            self._watcher_key_check_generation = (
                getattr(self, '_watcher_key_check_generation', 0) + 1
            )
            generation = self._watcher_key_check_generation
            self._watcher_key_checking = True

            def verify_idle() -> None:
                """Verify exact target has no retained capture before revoke.

                Returns:
                    None: Queues pending, idle or blocked evidence for Tk.
                """
                try:
                    plans = self.flights.pending(binding=binding)
                    verified_state = 'pending' if plans else 'idle'
                except (OSError, ValueError, watcher_state.ModeCoordinatorError):
                    verified_state = 'blocked'
                self.events.put({
                    'kind': 'photos_watch_key_state_checked',
                    'payload': {
                        'target': target, 'binding': binding,
                        'state': verified_state, 'generation': generation,
                    },
                })

            try:
                watcher_state.threading.Thread(
                    target=verify_idle, name='PhotosWatcherKeyState', daemon=True,
                ).start()
            except RuntimeError:
                self._watcher_key_checking = False
            return
        if state != 'idle':
            return
        key = target.watch_key
        self._watcher_key_closing = True

        def revoke() -> None:
            """Revoke the exact captured credential off the Tk thread.

            Returns:
                None: Queues a confirmation or retryable failure without the key text.
            """
            try:
                target.session.close_watch_key(target.gallery_id, key)
                closed = True
            except Exception:  # noqa: BLE001
                closed = False
            self.events.put({
                "kind": "photos_watch_key_closed",
                "payload": {"target": target, "closed": closed},
            })

        try:
            watcher_state.threading.Thread(target=revoke, name="PhotosWatcherKeyClose", daemon=True).start()
        except RuntimeError:
            self._watcher_key_closing = False
        self.refresh_watcher_action()


    def start(self, *, contextual_target: watcher_state.LinkedUploadTarget | None = None) -> None:
        """Show startup activity before preparing the shared Watcher worker.

        Args:
            contextual_target (LinkedUploadTarget | None): Exact temporary
                Photos authority, or None for ordinary Watcher startup.

        Returns:
            None: Accepts startup once; REC waits for the initial folder boundary.
        """
        if type(self).watcher_reset_blocked(self):
            type(self)._show_watch_start_blocker(
                self, gettext('Wait for the current Watcher operation to finish.'),
            )
            return
        if getattr(self, '_ordinary_restart_closing', False) is True:
            type(self)._show_watch_start_blocker(
                self, gettext('Wait for the Watcher restart checkpoint to finish.'),
            )
            return
        if getattr(self, "updates", None) is not None and self.updates.blocked():
            type(self)._show_watch_start_blocker(
                self, gettext('Wait for the update operation to finish before starting capture.'),
            )
            return
        if (getattr(self, '_watch_start_pending', False) is True
                and contextual_target is None):
            type(self)._show_watch_start_blocker(
                self, gettext('Wait for the current Watcher operation to finish.'),
            )
            return
        if getattr(self, '_watch_start_cleanup_owner', None) is not None:
            type(self)._show_watch_start_blocker(
                self, gettext('Wait for the current Watcher operation to finish.'),
            )
            return
        if self.worker is not None and self.worker.is_alive():
            type(self)._show_watch_start_blocker(
                self, gettext('Wait for the current Watcher operation to finish.'),
            )
            return
        self._set_watch_start_activity(True, "Checking the Watcher settings…")
        self._watch_start_dispatching = True
        try:
            type(self)._start_watcher(self, contextual_target=contextual_target)
        finally:
            self._watch_start_dispatching = False
            if ((self.worker is None or not self.worker.is_alive())
                    and getattr(self, '_watch_start_thread', None) is None):
                self._set_watch_start_activity(False)


    def _start_watcher(self, *, contextual_target: watcher_state.LinkedUploadTarget | None = None) -> None:
        """
        Start the watcher worker using the current form values.

        Files already present at start are intentionally counted and ignored.

        Args:
            contextual_target (LinkedUploadTarget | None): Verified ephemeral
                authority for this Photos capture, or None for ordinary Watcher.

        Returns:
            None: Starts watching and admits UTC work only when selected.
        """
        if type(self).watcher_reset_blocked(self):
            type(self)._show_watch_start_blocker(
                self, gettext('Wait for the current Watcher operation to finish.'),
            )
            return
        if getattr(self, '_ordinary_restart_closing', False) is True:
            type(self)._show_watch_start_blocker(
                self, gettext('Wait for the Watcher restart checkpoint to finish.'),
            )
            return
        if getattr(self, "updates", None) is not None and self.updates.blocked():
            type(self)._show_watch_start_blocker(
                self, gettext('Wait for the update operation to finish before starting capture.'),
            )
            return
        if (getattr(self, '_watch_start_pending', False) is True
                and getattr(self, '_watch_start_dispatching', False) is not True
                and contextual_target is None):
            type(self)._show_watch_start_blocker(
                self, gettext('Wait for the current Watcher operation to finish.'),
            )
            return
        if getattr(self, '_watch_start_cleanup_owner', None) is not None:
            type(self)._show_watch_start_blocker(
                self, gettext('Wait for the current Watcher operation to finish.'),
            )
            return
        if self.api_key_revoke_running:
            self.flights.show_progress()
            return
        if self.worker and self.worker.is_alive():
            type(self)._show_watch_start_blocker(
                self, gettext('Wait for the current Watcher operation to finish.'),
            )
            return
        previous_worker = self.worker
        if (previous_worker is not None
                and getattr(previous_worker, '_linked_lease', None) is not None):
            self._watch_start_failed(
                gettext(
                    "The previous Watcher target cleanup is incomplete. "
                    "Review Watcher status before retrying."
                ),
            )
            return

        selected = self.watched_folder_var.get().strip()
        if not selected:
            runtime.messagebox.showinfo(
                gettext("Watch folder"), gettext("Choose a folder to watch before starting."),
                parent=self.root,
            )
            return

        try:
            watcher_config = self.current_watcher_config()
            legacy_config: watcher_state.WatcherConfig | None
            legacy_config_error = ''
            try:
                legacy_config = self.current_config()
            except ValueError as exc:
                legacy_config = None
                legacy_config_error = str(exc)
            preferences = self.flights.capture_watcher_start_inputs()
            dispatch = self.flights.dispatch
            ui_language = self.flights.ui_language.get()
            simbrief_available = (
                self.simbrief_available() if contextual_target is not None else False
            )
            profile_snapshot = getattr(self, '_watcher_profile', None)
            base_config = watcher_state.replace(self.config)
            mode_owner = self.mode_owner
            config_store = self.config_store
            presentation_view = getattr(mode_owner, 'presentation_view', None)
            expected_mode = presentation_view() if callable(presentation_view) else None
            expected_target = getattr(
                self.linking_manager, '_active_upload_target', None,
            )
        except Exception as exc:  # noqa: BLE001
            runtime.messagebox.showerror(gettext("Configuration error"), str(exc))
            return

        self._watch_start_generation = getattr(self, '_watch_start_generation', 0) + 1
        generation = self._watch_start_generation
        cancel = watcher_state.threading.Event()
        self._watch_start_cancel = cancel
        self._watch_start_target = contextual_target
        if contextual_target is not None:
            self._contextual_watch_target = contextual_target
            self._contextual_watch_is_flight = simbrief_available
        self._set_watch_start_activity(True, gettext("Preparing the Watcher connection…"))
        self.watch_ignored_var.set(gettext("Ignored at startup: checking existing files…"))
        self.watch_last_scan_var.set(gettext("Last scan: preparing"))

        def prepare() -> None:
            """Prepare durable startup inputs without touching Tk controls.

            Returns:
                None: Queues one exact generation result for Tk admission.
            """
            payload: WatcherStartPayload = {
                'generation': generation, 'cancelled': False, 'worker': None,
                'binding': '',
                'config': None, 'config_port': None, 'profile': None,
                'preferences': preferences, 'dispatch': None, 'recorder': None,
                'plan': None, 'contextual_flight': False, 'error': '',
                'error_kind': '', 'queue_ready': False,
                'mode_work': None,
                'contextual_target': contextual_target,
                'lease_released': False, 'lease_cleanup_error': '',
            }
            mode_work = None
            worker: WatcherThread | None = None

            def retire_prestart_lease() -> None:
                """Release only this unstarted worker's acquired target lease.

                Returns:
                    None: Records release success or a retained cleanup error.
                """
                if not isinstance(worker, WatcherThread):
                    return
                lease = getattr(worker, '_linked_lease', None)
                if (lease is None or worker.ident is not None
                        or payload['lease_released']):
                    return
                try:
                    lease.release()
                    worker._linked_lease = None
                    payload['lease_released'] = True
                except Exception as exc:  # noqa: BLE001
                    payload['lease_cleanup_error'] = str(exc)
                    payload['error_kind'] = 'lease_cleanup'

            try:
                linked_target = self.capture_linked_target_for_watcher_start(
                    expected_mode, expected_target, ui_language,
                )
                if cancel.is_set():
                    payload['cancelled'] = True
                    return
                if contextual_target is not None:
                    if (linked_target is None
                            or contextual_target.watch_key is None
                            or linked_target.session is not contextual_target.session
                            or linked_target.issuer != contextual_target.issuer
                            or linked_target.user_id != contextual_target.user_id
                            or linked_target.gallery_id != contextual_target.gallery_id
                            or linked_target.binding() != contextual_target.binding()
                            or linked_target.session.approved_scope()
                            != contextual_target.session.approved_scope()):
                        raise ValueError(gettext(
                            'The upload connection changed while Watcher was preparing. '
                            'Retry Start after reconnecting.',
                        ))
                    linked_target = contextual_target
                elif isinstance(
                    getattr(self, '_contextual_watch_target', None),
                    watcher_state.LinkedUploadTarget,
                ):
                    payload['error_kind'] = 'contextual_target_closing'
                    raise ValueError('Close the previous Photos Watcher access before retrying.')

                isolated = isinstance(profile_snapshot, WatcherProfile)
                old_binding = self.flights.binding()
                if (linked_target is not None
                        and old_binding != linked_target.binding()):
                    raise ValueError('The linked Watcher target changed before capture.')
                if (contextual_target is None and isolated and (
                    not profile_snapshot.binding
                    or old_binding != profile_snapshot.binding
                )):
                    payload['binding'] = old_binding
                    payload['error_kind'] = 'profile_binding_unselected'
                    return
                if linked_target is not None or isolated:
                    prepared_config = watcher_config
                else:
                    if legacy_config is None:
                        raise ValueError(legacy_config_error)
                    prepared_config = legacy_config
                target_binding = (
                    linked_target.binding() if linked_target is not None
                    else connection_binding(
                        watcher_state.normalize_upload_url(prepared_config.gallery_url),
                        prepared_config.api_key,
                    )
                )
                payload['binding'] = target_binding
                gallery = (
                    linked_target.issuer + ' #' + str(linked_target.gallery_id)
                    if linked_target is not None
                    else watcher_state.normalize_upload_url(prepared_config.gallery_url)
                )
                photos_only = contextual_target is not None and not simbrief_available
                if (linked_target is None
                        and (not watcher_state.normalize_upload_url(prepared_config.gallery_url)
                             or not prepared_config.api_key.strip())):
                    payload['error_kind'] = 'connection'
                    raise ValueError(
                        gettext(
                            'Gallery URL and API key are required before starting the watcher.',
                        ),
                    )
                if (linked_target is not None and self.manual_worker
                        and self.manual_worker.is_alive()):
                    raise ValueError('Wait for the linked import to finish first.')
                folder = watcher_state.Path(selected)
                if not folder.is_dir():
                    payload['error_kind'] = 'folder'
                    raise ValueError('Choose an existing folder to watch.')
                if cancel.is_set():
                    payload['cancelled'] = True
                    return
                if self.flights.load_error or self.flights.lease is None:
                    payload['error_kind'] = 'flight_workspace'
                    raise ValueError(self.flights.load_error or 'Flight workspace unavailable.')
                if self.flights.pending(binding=old_binding):
                    payload['error_kind'] = 'pending_flight'
                    raise ValueError('Review the pending flight session before starting Watcher.')
                if capacity_handoff_overlaps(
                    watcher_state.CONFIG_DIR, folder,
                    prepared_config.watch_recursive,
                ):
                    payload['error_kind'] = 'capacity_overlap'
                    raise ValueError(gettext(
                        'This folder overlaps an earlier Watcher capture. Review that exact '
                        'session first. Use ordinary Import only for photos confirmed absent '
                        'from its accepted FIFO, or start Watcher in a separate empty folder, '
                        'wait for its initial scan to finish, then add only those photos. '
                        'Keep the original session and photos for review.',
                    ))
                if not self.connection_change_allowed(
                    prepared_config, show_feedback=False,
                    ignore_watcher_start=True,
                ):
                    payload['error_kind'] = 'connection_busy'
                    raise ValueError(
                        'Finish or explicitly resolve current work before replacing its gallery connection.',
                    )
                if cancel.is_set():
                    payload['cancelled'] = True
                    return
                profile = profile_snapshot
                if isinstance(profile, WatcherProfile):
                    config_values = prepared_config.to_dict()
                    profile_changes = {
                        'preferences': {
                            key: config_values[key] for key in WATCHER_PREFERENCE_TYPES
                        },
                    }
                    if contextual_target is not None:
                        profile_changes['binding'] = contextual_target.binding()
                    proposed = watcher_state.replace(profile, **profile_changes)
                    if proposed != profile:
                        lease = self.flights.lease
                        if lease is None:
                            raise OSError('Watcher profile is unavailable.')
                        proposed.save(lease)
                    payload['profile'] = proposed
                    prepared_config = watcher_state.replace(
                        base_config, **proposed.preferences,
                    )
                elif prepared_config.to_dict() != base_config.to_dict():
                    def save_config() -> watcher_state._ConfigModePort:
                        """Persist the captured config through mode ownership.

                        Returns:
                            _ConfigModePort: Port bound to the exact saved values.
                        """
                        config_store.save(prepared_config)
                        return config_store.mode_port(prepared_config)

                    mode_owner.save(save_config)
                payload['config'] = prepared_config
                if cancel.is_set():
                    payload['cancelled'] = True
                    return
                captured = watcher_state.capture_worker_config(prepared_config)
                config_port = config_store.mode_port(
                    watcher_state.capture_worker_config(base_config)
                    if isinstance(profile, WatcherProfile) else captured,
                )
                payload['config_port'] = config_port
                kind = 'linked' if linked_target is not None else 'legacy'
                mode_work = mode_owner.acquire(kind, config_port)
                flight_dispatch = dispatch
                payload['dispatch'] = flight_dispatch
                recorder, plan = self.flights.prepare_watcher_start_session(
                    preferences, target_binding, gallery,
                    prepared_config.simconnect_dll_path,
                    flight_dispatch, photos_only=photos_only,
                )
                payload['recorder'] = recorder
                payload['plan'] = plan
                payload['contextual_flight'] = (
                    contextual_target is not None and not photos_only
                )
                worker = WatcherThread(
                    captured, self.events, linked_target,
                    gui_admission=(mode_owner, config_port),
                )
                payload['worker'] = worker
                worker.configure_drain(plan.directory, None)
                payload['queue_ready'] = True
                payload['cancelled'] = cancel.is_set()
                if payload['cancelled']:
                    retire_prestart_lease()
            except Exception as exc:  # noqa: BLE001
                if (expected_mode is not None
                        and expected_mode.state == 'first_setup'):
                    payload['error_kind'] = 'profile_binding_unselected'
                else:
                    payload['error'] = str(exc)
                retire_prestart_lease()
            finally:
                if mode_work is not None:
                    try:
                        mode_work.close()
                    except (OSError, RuntimeError) as exc:
                        payload['error'] = str(exc)
                        payload['error_kind'] = 'mode_release'
                        payload['mode_work'] = mode_work
                with self._watch_start_result_lock:
                    self._watch_start_result = payload
                self.events.put({
                    'kind': 'watch_start_prepared', 'payload': payload,
                })

        start_thread = watcher_state.threading.Thread(
            target=prepare, name='PHPGalleryWatcherStartPreparation', daemon=True,
        )
        self._watch_start_thread = start_thread
        try:
            start_thread.start()
        except RuntimeError as exc:
            if start_thread.ident is not None:
                self.cancel_watcher_start()
                self.write_log(
                    'Watcher preparation start reported an error after its owner entered; '
                    'the operation remains supervised.', 'warning',
                )
                self.status_var.set(gettext(
                    'Cancellation requested. Waiting for the current local operation to finish.',
                ))
                return
            self._watch_start_thread = None
            self._watch_start_cancel = None
            if contextual_target is not None:
                self.linking_manager.discard_photos_watcher_target(contextual_target)
                self._contextual_watch_target = None
                self._watch_start_target = None
            self._set_watch_start_activity(False, gettext('Watcher could not start preparation.'))
            runtime.messagebox.showerror(gettext('Watcher state'), str(exc))


    def cancel_watcher_start(self) -> None:
        """Request cancellation and retain the startup owner until it settles.

        Returns:
            None: Signals only the current preparation; physical file owners
                remain supervised until their terminal event is delivered.
        """
        cancel = getattr(self, '_watch_start_cancel', None)
        if cancel is None:
            if getattr(self, '_watch_start_cleanup_owner', None) is not None:
                self.status_var.set(gettext(
                    'Wait for the current Watcher operation to finish.',
                ))
            return
        cancel.set()
        cancel_linking = getattr(
            self.linking_manager, 'cancel_photos_watcher_start', None,
        )
        if callable(cancel_linking):
            cancel_linking()
        self.status_var.set(gettext(
            'Cancellation requested. Waiting for the current local operation to finish.',
        ))
        self.refresh_watcher_header()


    def _schedule_unstarted_watcher_cleanup(
        self, worker: WatcherThread, generation: int,
        target: watcher_state.LinkedUploadTarget | None,
    ) -> None:
        """Release an acquired linked lease off Tk for a truly unstarted worker.

        Args:
            worker (WatcherThread): Prepared owner whose thread never entered.
            generation (int): Startup generation retaining this cleanup owner.
            target (LinkedUploadTarget | None): Exact temporary target to discard
                only after its lease release is confirmed.
        Returns:
            None: Retains a cleanup owner until a terminal event is applied.
        """
        if worker.ident is not None:
            return
        lease = getattr(worker, '_linked_lease', None)
        if lease is None:
            if target is not None:
                self.linking_manager.discard_photos_watcher_target(target)
            return
        owner = {'worker': worker, 'generation': generation, 'target': target}
        self._watch_start_cleanup_owner = owner
        self.worker = worker
        self.status_var.set(gettext(
            'Wait for the current Watcher operation to finish.',
        ))

        def release() -> None:
            """Release the exact lease without blocking Tk shutdown controls.

            Returns:
                None: Queues confirmed release or retained failure evidence.
            """
            error = ''
            try:
                lease.release()
                worker._linked_lease = None
            except Exception as exc:  # noqa: BLE001
                error = str(exc)
            result = {
                'kind': 'watch_start_lease_cleanup',
                'payload': {
                    'worker': worker, 'generation': generation,
                    'target': target, 'error': error,
                },
            }
            with self._watch_start_result_lock:
                self._watch_start_cleanup_result = result
            self.events.put(result)

        thread = watcher_state.threading.Thread(
            target=release, name='PHPGalleryWatcherLeaseCleanup', daemon=True,
        )
        owner['thread'] = thread
        try:
            thread.start()
        except RuntimeError as exc:
            if thread.ident is not None:
                self.write_log(
                    'Watcher lease cleanup start raised after entering its owner; '
                    'the lease remains supervised.', 'warning',
                )
            else:
                owner['error'] = str(exc)
                self.write_log(
                    'Watcher lease cleanup could not start; its owner remains retained.',
                    'error',
                )
        self.refresh_watcher_action()


    def finish_watcher_start(self, payload: WatcherStartPayload) -> None:
        """Apply one completed background startup preparation on the Tk thread.

        Args:
            payload (WatcherStartPayload): Prepared generation, captured worker,
                profile, Flight references, and a bounded error state.
        Returns:
            None: Admits only the current generation and retains physical owners.
        """
        generation = payload['generation']
        with self._watch_start_result_lock:
            if self._watch_start_result is payload:
                self._watch_start_result = None
        if generation <= getattr(self, '_watch_start_completed_generation', -1):
            return
        if generation != getattr(self, '_watch_start_generation', -1):
            self._watch_start_stale_results[generation] = payload
            self.write_log(
                'A stale Watcher startup result remains retained for recovery.',
                'warning',
            )
            return
        self._watch_start_completed_generation = generation
        self._watch_start_thread = None
        cancel = self._watch_start_cancel
        cancelled = payload['cancelled'] or bool(cancel and cancel.is_set())
        self._watch_start_cancel = None
        profile = payload.get('profile')
        if isinstance(profile, WatcherProfile):
            self._watcher_profile = profile
        config = payload.get('config')
        if isinstance(config, watcher_state.WatcherConfig):
            self.config = config
        recorder = payload['recorder']
        plan = payload['plan']
        preferences = payload['preferences']
        dispatch = payload['dispatch']
        error = payload['error']
        error_kind = payload['error_kind']
        mode_work = payload['mode_work']
        if (isinstance(recorder, watcher_state.threading.Thread)
                and isinstance(plan, SessionPlan)
                and isinstance(preferences, FlightPreferences)):
            self.flights.accept_watcher_start_session(
                preferences, dispatch, recorder, plan,
                start_recorder=(
                    payload.get('queue_ready') is True
                    and not cancelled
                    and not error
                ),
            )
        worker = payload.get('worker')
        if mode_work is not None:
            self._watch_start_mode_work = mode_work
        if (isinstance(worker, WatcherThread) and worker.ident is None
                and getattr(worker, '_linked_lease', None) is not None
                and (cancelled or payload.get('queue_ready') is not True or error)):
            self._schedule_unstarted_watcher_cleanup(
                worker, generation, getattr(self, '_watch_start_target', None),
            )
            self._set_watch_start_activity(False)
            self.write_log(
                payload.get('lease_cleanup_error') or error
                or 'Cancelled Watcher preparation retained its linked lease for cleanup.',
                'warning',
            )
            return
        if (not isinstance(worker, WatcherThread)
                or payload.get('queue_ready') is not True or error):
            binding = payload.get('binding')
            if isinstance(plan, SessionPlan) and isinstance(binding, str):
                self.flights.remember_session_state(binding, 'pending')
            if isinstance(worker, WatcherThread) and worker.ident is None:
                if mode_work is not None:
                    self.worker = worker
            self._set_watch_start_activity(False)
            if error_kind == 'pending_flight':
                self.write_log(error, 'warning')
                self.flights.show_recovery()
            elif error_kind == 'folder':
                runtime.messagebox.showinfo(
                    gettext('Watch folder'), gettext('Choose a folder to watch before starting.'),
                    parent=self.root,
                )
            elif error_kind == 'capacity_overlap':
                self._watch_start_failed(error)
                runtime.messagebox.showwarning(
                    gettext('Watch folder'), error, parent=self.root,
                )
            elif error_kind == 'contextual_target_closing':
                self.release_contextual_watcher()
                self.status_var.set(gettext(
                    'Closing previous Watcher access. Try again when it finishes.',
                ))
            elif error:
                self._watch_start_failed(error)
                runtime.messagebox.showerror(gettext('Watcher state'), error)
            elif cancelled:
                self.status_var.set(gettext('Watcher preparation cancelled.'))
            target = getattr(self, '_watch_start_target', None)
            if isinstance(target, watcher_state.LinkedUploadTarget):
                self.linking_manager.discard_photos_watcher_target(target)
                self._watch_start_target = None
            self.refresh_watcher_action()
            if error_kind == 'profile_binding_unselected' and not cancelled:
                self.connect_watcher()
            return

        if cancelled:
            binding = payload.get('binding')
            if isinstance(binding, str):
                self.flights.remember_session_state(binding, 'pending')
            self._set_watch_start_activity(False, gettext(
                'Watcher start cancelled. The prepared session remains available for review.',
            ))
            target = getattr(self, '_watch_start_target', None)
            if isinstance(target, watcher_state.LinkedUploadTarget):
                self.linking_manager.discard_photos_watcher_target(target)
                self._watch_start_target = None
            self.refresh_watcher_action()
            return

        config_port = payload.get('config_port')
        if config_port is None:
            self._set_watch_start_activity(False)
            self._watch_start_failed(gettext('Watcher configuration could not be verified.'))
            return
        captured_target = getattr(self, '_watch_start_target', None)
        if isinstance(captured_target, watcher_state.LinkedUploadTarget):
            self._contextual_watch_target = captured_target
            self._contextual_watch_is_flight = payload.get('contextual_flight') is True
        self._watch_start_target = None
        self.worker = worker
        late_start_warning = ''
        try:
            worker.start()
        except (OSError, RuntimeError) as exc:
            worker_live = worker.is_alive()
            worker_was_started = worker.ident is not None
            if worker_was_started:
                message = gettext(
                    'Watcher stopped after a startup error. Review its final status '
                    'before retrying.'
                )
                if worker_live:
                    message = gettext(
                        'Watcher is still running after a startup error. Its current '
                        'work is retained; check its status before retrying.'
                    )
                late_start_warning = message
                self.write_log(message, 'warning')
            else:
                self._schedule_unstarted_watcher_cleanup(
                    worker, generation, captured_target,
                )
                self._watch_start_failed(
                    'Watcher could not prepare its local queue. Check the error and retry.',
                )
                runtime.messagebox.showerror(gettext('Watcher state'), str(exc))
                return
        self._set_watch_start_activity(
            False, late_start_warning or gettext('Watcher preparation started.'),
        )
        self.refresh_utc_sync()
        self.refresh_activity_monitor_state()
        self.refresh_revoke_button_state()


    def stop(self) -> None:
        """Stop observation and finish accepted photographs and flight reports.

        Returns:
            None: Routes ordinary and contextual captures through shared drain.
        """
        if getattr(self, '_watch_start_pending', False) is True:
            self.cancel_watcher_start()
            return
        if (type(self).watcher_reset_blocked(self)
                or getattr(self, '_ordinary_restart_closing', False) is True):
            return
        self.utc_sync.stop()
        self._cancel_ordinary_restart_for_action()
        self._resume_retry_available = False
        self._set_watcher_recording(False)
        if not isinstance(getattr(self, "_contextual_watch_target", None), watcher_state.LinkedUploadTarget):
            self.flights.begin(False)
        elif self.contextual_watcher_is_flight():
            self.flights.finish_report()
        else:
            self.flights.begin(False, photos_only=True)


    def _cancel_ordinary_restart_intent(self) -> None:
        """Revoke ordinary restart consent without changing retained queue data.

        Returns:
            None: Marks only this profile's alternate restart record cancelled.
        """
        # Like finalization admission, this bounded local metadata cancellation
        # completes before returning to Tk: a queued resume callback must never
        # observe still-active consent after the user has pressed Stop.
        try:
            lease = self.flights.lease
            if lease is None:
                return
            record = WatcherContinuation.load(lease, ordinary_restart=True)
            if record is not None and record.phase in (
                    'preparing', 'prepared', 'claimed'):
                watcher_state.replace(record, phase='cancelled').save(
                    lease, ordinary_restart=True,
                )
        except (OSError, ValueError, RuntimeError):
            self.write_log(
                '[watcher-resume] stage=stop; reason=ordinary_consent_cancel_failed',
                'warning',
            )


    def _cancel_ordinary_restart_for_action(self) -> None:
        """Cancel both restart records before an explicit Stop, Finish or unlink.

        Returns:
            None: Revokes automatic startup continuations and preserves data.
        """
        self._finish_resume_cancelled = True
        self._finish_resume_checked_mode = None
        self._finish_resume_waiting_witness = None
        self._update_resume_cancelled = True
        self._update_resume_generation += 1
        self._discard_update_resume_intent(explicit=True)
        self._resume_continuation = None
        self._resume_retry_available = False
        try:
            lease = self.flights.lease
            ordinary = (WatcherContinuation.load(lease, ordinary_restart=True)
                        if lease is not None else None)
        except (OSError, ValueError, RuntimeError):
            ordinary = None
        if ordinary is not None and ordinary.phase in (
                'preparing', 'prepared', 'claimed'):
            self._discard_update_resume_intent(explicit=True)
        self._cancel_ordinary_restart_intent()


    def resume_flight_photos(
        self, directory: watcher_state.Path, *, review_only: bool = False,
        continue_retained: bool = False,
    ) -> Optional[WatcherThread]:
        """Resume only unfinished photographs from the bound session queue.

        Args:
            directory (Path): Owned, connection-matching flight session folder.
            review_only (bool): Hold network admission until explicit review action.
            continue_retained (bool): Release a retained stop for safe work
                after the user's explicit Continue action.

        Returns:
            Optional[WatcherThread]: Started recoverable drain worker, or None
                when no queue exists or its durable session was force-finished.

        Raises:
            WatchRecoveryError: A durable queue or its binding cannot be
                interpreted safely.
        """
        if not type(self)._watcher_connection_selected(self):
            return None
        path = directory / "watch-drain.json"
        try:
            row = WatchQueueStore.read_journal(path)
        except FileNotFoundError:
            return None
        except (OSError, ValueError) as exc:
            raise WatchRecoveryError(
                'journal_read_failed', 'The saved photo journal could not be read.',
            ) from exc
        pending, frozen = row.get("pending"), row.get("frozen")
        if not isinstance(pending, list) or not isinstance(frozen, bool):
            raise WatchRecoveryError(
                'journal_malformed', 'Pending photograph queue is malformed.',
            )
        if row.get('force_finished') is True:
            if continue_retained:
                # The journal may have closed just before a crash prevented
                # the parent plan write. Keep that plan in explicit recovery.
                raise WatchRecoveryError(
                    'local_close_incomplete', 'Finish closing the retained capture locally.',
                )
            return None
        if not pending and frozen and (row.get('schema_version') == 1
                                      or row.get('completed') is True):
            return None
        if row.get('initial_captured', True) is not True:
            raise WatchRecoveryError(
                'initial_scan_incomplete', 'The original startup scan was interrupted.',
            )
        # A persisted Stop can precede the final scan while a new screenshot
        # is still being copied. Reconcile that cutoff even with no queued path.
        shared = watcher_state.capture_worker_config(self.config)
        config = (watcher_state.capture_worker_config(type(self)._saved_watcher_config(self))
                  if isinstance(getattr(self, '_watcher_profile', None), WatcherProfile)
                  else shared)
        config_port = self.config_store.mode_port(shared)
        folder, recursive = row.get("folder"), row.get("recursive")
        if not isinstance(folder, str) or not isinstance(recursive, bool):
            raise WatchRecoveryError(
                'folder_boundary_invalid', 'The original Watcher folder could not be verified.',
            )
        drain_folder = watcher_state.Path(folder)
        if not drain_folder.is_absolute():
            raise WatchRecoveryError(
                'folder_boundary_invalid', 'The original Watcher folder could not be verified.',
            )
        linked_target = self.capture_linked_target()
        contextual_target = getattr(self, "_contextual_watch_target", None)
        if isinstance(contextual_target, watcher_state.LinkedUploadTarget):
            if (linked_target is None or contextual_target.session is not linked_target.session
                    or contextual_target.binding() != linked_target.binding()):
                raise WatchRecoveryError(
                    'contextual_target_changed', 'The accepted Watcher gallery changed before recovery.',
                )
            linked_target = contextual_target
        if (linked_target is not None and row.get('schema_version') == 2
                and row.get('scope', '') != linked_target.session.approved_scope()):
            raise WatchRecoveryError(
                'approval_scope_changed', 'Reconnect with the original Watcher upload permissions.',
            )
        # Resume only a queue admitted under the current exact connection.
        if not any(plan.directory.resolve() == directory.resolve()
                   for plan in self.flights.pending()):
            raise WatchRecoveryError(
                'binding_changed', 'Pending photographs belong to another gallery connection.',
            )
        worker = WatcherThread(
            config, self.events, linked_target,
            gui_admission=(self.mode_owner, config_port),
            watch_folder_override=drain_folder,
            watch_recursive_override=recursive,
        )
        try:
            worker.configure_drain(directory, (), resume=True)
            worker._recovery_review_only = review_only
            worker._continue_retained = continue_retained
            worker.request_drain()
            worker.start()
        except Exception:
            if worker._linked_lease is not None:
                worker._linked_lease.release()
            raise
        return worker


    def emit_utc_activity(self, level: str, message: str) -> None:
        """Queue UTC activity without accessing Tk from a native worker.

        Args:
            level (str): Existing activity severity, info or warning.
            message (str): Bounded clock state/correction diagnostic.

        Returns:
            None: Sends the message to the existing log/activity consumer.
        """
        self.events.put((level, message))
        getattr(logging, level)(message)


    def toggle_utc_sync(self) -> None:
        """Apply the checkbox immediately and queue its durable preference.

        Returns:
            None: Keeps the runtime choice authoritative while persistence retries.
        """
        preference = self.utc_preference
        enabled = bool(self.sync_utc_time_var.get())
        if enabled and (
            self.exiting or self.updates.blocked()
            or type(self).watcher_reset_blocked(self)
        ):
            self.sync_utc_time_var.set(preference.enabled)
            return
        preference.set_enabled(enabled)
        if enabled:
            self.refresh_utc_sync()
        else:
            self.utc_sync.stop()
            if not self.exiting:
                self.refresh_contextual_watcher_copy()


    def refresh_utc_sync(self) -> None:
        """Bind UTC admission to this exact watcher, including tray starts.

        Returns:
            None: Starts selected work or cancels all prior UTC admission.
        """
        worker = self.worker
        preference = getattr(self, 'utc_preference', None)

        def allowed() -> bool:
            """Check cached UTC intent and published Watcher lifecycle facts.

            Returns:
                bool: True while the exact Watcher can still correct UTC.
            """
            return (
                worker is not None and self.worker is worker and worker.is_alive()
                and isinstance(preference, UtcPreference) and preference.enabled
                and not worker.stop_event.is_set() and not worker.drain_event.is_set()
                and not worker._update_pause_requested()
                and not self.exiting and not type(self).watcher_reset_blocked(self)
                and getattr(self, '_ordinary_restart_closing', False) is not True
                and self.updates.gate.active is not True
            )

        if worker is not None and allowed():
            self.utc_sync.start(
                worker.config.simconnect_dll_path, allowed, owner=worker,
            )
        else:
            self.utc_sync.stop()
        self.refresh_contextual_watcher_copy()


    def refresh_contextual_watcher_copy(self) -> None:
        """Hide simulator-only controls outside a detected flight context.

        Returns:
            None: Synchronizes the contextual row and UTC status when their
                rendered values change, preserving the saved preference.
        """
        flight_detected = self.simulator_presence.flight_detected
        self.flights.refresh_contextual_labels()
        row = self.watcher_utc_row
        _publish_watcher_value(
            self, "watch_utc_visible", row, flight_detected,
            row.grid if flight_detected else row.grid_remove,
        )
        preference = getattr(self, 'utc_preference', None)
        if isinstance(preference, UtcPreference):
            preference.poll()
        status = self.utc_sync.status()
        if (not flight_detected
                and status.startswith("UTC sync awaiting simulator:")):
            status = ""
        caption = (
            gettext('UTC preference save pending')
            if isinstance(preference, UtcPreference) and preference.pending
            else utc_status_caption(status)
        )
        _publish_watcher_text(self, "utc_sync_status_var", caption)


    def start_manual_upload(self) -> None:
        """
        Start the explicitly reviewed import plan.


        Returns:
            None: Applies this action only after lifecycle admission succeeds.
        """
        if getattr(self, '_ordinary_restart_closing', False) is True:
            self.manual_status_var.set(gettext(
                'Wait for the Watcher restart checkpoint to finish.',
            ))
            return
        if getattr(self, "updates", None) is not None and self.updates.blocked():
            self.manual_status_var.set(gettext(
                'An update operation is still in progress.',
            ))
            return
        if self.api_key_revoke_running:
            runtime.messagebox.showwarning(gettext("Connection"), gettext("Wait for API-key revocation to finish before starting manual import."))
            return
        if self.manual_worker and self.manual_worker.is_alive():
            self.write_log("Manual import is already running.")
            return
        if self.preflight_worker and self.preflight_worker.is_alive():
            runtime.messagebox.showwarning(gettext("Import"), gettext("Preflight is still running. Review the result before starting the import."))
            return
        pending_detail = getattr(self, "_import_detail_request", None)
        if pending_detail is not None:
            self.manual_status_var.set(gettext(
                'Import details are still loading. Wait for them to finish before starting the upload.',
            ))
            return
        if self.current_job is None:
            runtime.messagebox.showwarning(gettext("Import"), gettext("Choose a source and complete preflight first."))
            return

        try:
            config = self.current_config()
            linked_target = self.capture_linked_target()
            if not self.connection_change_allowed(config):
                return
            config = self._save_owned_config(config)
            self.config = config
        except Exception as exc:  # noqa: BLE001
            runtime.messagebox.showerror(gettext("Configuration error"), str(exc))
            return
        if (linked_target is None
                and (not watcher_state.normalize_upload_url(config.gallery_url) or not config.api_key.strip())):
            runtime.messagebox.showerror(gettext("Connection"), gettext("Gallery URL and API key are required before starting an import."))
            return

        paths = [
            watcher_state.Path(item.path)
            for item in self.current_job.items
            if item.state in RECOVERABLE_ITEM_STATES
        ]
        if not paths:
            runtime.messagebox.showinfo(gettext("Import"), gettext("This job has no queued or recoverable files to upload."))
            self.render_preflight_plan(self.manual_plan) if self.manual_plan is not None else None
            return
        self.launch_manual_job(self.current_job, paths, config, linked_target)


    def stop_manual_upload(self) -> None:
        """
        Request cancellation of the current manual import.

        Returns:
            None: Signals cancellation and refreshes the visible controls.
        """
        if self.manual_worker and self.manual_worker.is_alive():
            self.manual_worker.stop()
            self.manual_status_var.set(gettext("Cancelling after in-flight requests"))
            self.import_activity_var.set("Import: cancelling")
            self.cancel_import_button.configure(state="disabled")
            self.write_log("Manual import cancellation requested.", "warning")
            self.record_activity(
                "warning", gettext_noop("Manual import cancellation requested."),
                "import", job_id=self.current_job.id if self.current_job else "",
            )
        self.refresh_revoke_button_state()


    def repair_semantic_ai_dependencies(self) -> None:
        """
        Install optional in-process AI packages without freezing the tray UI.

        PyTorch and Transformers are large packages and may also cause model
        downloads later. Installation is therefore explicit and confirmed.

        Returns:
            None: Starts confirmed installation or shows the current result.
        """
        if getattr(self, "updates", None) is not None and self.updates.blocked():
            return
        if getattr(runtime.sys, "frozen", False):
            _ok, output = install_semantic_ai_dependencies_for_current_runtime()
            runtime.messagebox.showinfo(gettext("Local AI module"), gettext(output))
            return
        if self.semantic_ai_install_running:
            self.write_log("Optional local AI module dependency installation is already running.")
            return
        if not runtime.messagebox.askyesno(
            gettext("Install local AI module"),
            gettext(
                "This installs large optional Python packages such as PyTorch and Transformers into the current Python runtime. "
                "Using those backends can later download large model files. Continue?"
            ),
        ):
            return

        self.semantic_ai_install_running = True
        if self.semantic_ai_install_button is not None:
            self.semantic_ai_install_button.configure(state="disabled")
        self.write_log("Installing optional local AI module dependencies into the current Python runtime...")

        def installer() -> None:
            """Run pip installation away from the Tkinter event loop.

            Returns:
                None: Publishes the installation result to the UI event queue.
            """
            ok, output = install_semantic_ai_dependencies_for_current_runtime()
            safe_output = output.strip() if output else "pip produced no output"
            if ok:
                self.events.put(("info", "Optional local AI module dependency installation finished successfully. Restart the app before running the Transformers backend for the first time."))
            else:
                self.events.put(("error", "Optional local AI module dependency installation finished with errors: " + safe_output[:4000]))

        watcher_state.threading.Thread(target=installer, daemon=True).start()


    def start_ai_worker(self) -> None:
        """Start AI after the current Settings owner accepts the connection.

        Returns:
            None: Queues changed settings off Tk and starts only the verified
                generation. An unchanged saved config goes directly to the
                worker's fresh mode admission.
        """
        if (getattr(self, '_ordinary_restart_closing', False) is True
                or getattr(self, '_deferred_close_active', False) is True
                or getattr(self, '_ai_waiting_for_settings', False) is True):
            return
        if getattr(self, "updates", None) is not None and self.updates.blocked():
            return
        if self.linking_manager.linked_upload_mode_selected():
            runtime.messagebox.showwarning(
                gettext("AI metadata worker"),
                gettext(
                    "Linked gallery upload does not grant AI access. Switch "
                    "explicitly to the saved API-key connection to use this worker."
                ),
            )
            return
        if self.api_key_revoke_running:
            runtime.messagebox.showwarning(gettext("Connection"), gettext("Wait for API-key revocation to finish before starting the AI metadata worker."))
            return
        if self.ai_worker and self.ai_worker.is_alive():
            self.write_log("AI metadata worker is already running.")
            return

        if getattr(self, "_settings_save_pending", False) is True:
            self.ai_status_var.set(gettext("Settings are still saving"))
            return
        try:
            config = self.current_config()
        except Exception as exc:  # noqa: BLE001
            runtime.messagebox.showerror(gettext("Configuration error"), str(exc))
            return
        if not config.ai_worker_enabled:
            runtime.messagebox.showwarning(gettext("AI metadata worker"), gettext("Enable the AI metadata worker before starting it."))
            return
        if not watcher_state.normalize_upload_url(config.gallery_url) or not config.api_key.strip():
            runtime.messagebox.showerror(gettext("Connection"), gettext("Gallery URL and API key are required before starting the AI worker."))
            return
        if config == self.config:
            self._launch_ai_worker(self.config)
            return

        def start_saved_worker() -> None:
            """Start the AI worker after the captured settings are saved.

            Returns:
                None: Starts only while lifecycle and connection choices remain
                    eligible after asynchronous persistence completes.
            """
            if not self._ai_waiting_for_settings:
                return
            self._ai_waiting_for_settings = False
            if (self.config is not config
                    or getattr(self, '_ordinary_restart_closing', False) is True
                    or getattr(self, '_deferred_close_active', False) is True
                    or self.linking_manager.linked_upload_mode_selected()
                    or self.api_key_revoke_running
                    or (self.ai_worker and self.ai_worker.is_alive())
                    or (getattr(self, 'updates', None) is not None
                        and self.updates.blocked())):
                return
            self._launch_ai_worker(self.config)

        def finish_failed_save(error: str) -> None:
            """Report one failure while the AI start still owns its request.

            Args:
                error (str): Settings worker's failure for this exact draft.
            Returns:
                None: Releases AI startup and keeps the existing draft available.
            """
            if not self._ai_waiting_for_settings:
                return
            self._ai_waiting_for_settings = False
            runtime.messagebox.showerror(
                gettext('Configuration error'), gettext(error), parent=self.root,
            )

        self._ai_waiting_for_settings = True
        if not type(self)._start_settings_save(
            self, config, check_connection=True,
            on_success=start_saved_worker, on_failure=finish_failed_save,
        ):
            self._ai_waiting_for_settings = False

    def _launch_ai_worker(self, config: watcher_state.WatcherConfig) -> None:
        """Start one AI metadata worker from verified saved settings.

        Args:
            config (WatcherConfig): Exact settings object accepted by the save
                owner before this callback runs.

        Returns:
            None: Starts the worker and publishes its running state to Tk.
        """

        self.ai_worker_stop_requested = False
        self.ai_worker = create_ai_worker(
            self.config_store, config, self.mode_owner, self.events,
        )
        self.ai_worker.start()
        self.ai_status_var.set(gettext("AI metadata worker running"))
        self.ai_activity_var.set("AI: running")
        self.write_log("AI metadata worker started.", "success")
        self.record_activity("success", gettext_noop("AI metadata worker started."), "ai")
        self.refresh_activity_monitor_state()
        self.refresh_revoke_button_state()


    def stop_ai_worker(self) -> None:
        """Withdraw AI startup or stop the running worker after its owned work.

        Returns:
            None: Cancels a pending launch without discarding the Settings save,
                or leaves the active request with its existing AI owner.
        """
        self._ai_waiting_for_settings = False
        if self.ai_worker and self.ai_worker.is_alive():
            self.ai_worker.stop()
            self.ai_worker_stop_requested = True
            self.ai_status_var.set(gettext("AI metadata worker stopping"))
            self.ai_activity_var.set("AI: stopping")
        else:
            self.ai_activity_var.set("AI: stopped")
        self.refresh_activity_monitor_state()
        self.refresh_revoke_button_state()


    def refresh_watch_delete_warning(self) -> None:
        """Explain the active source-deletion policy in the Watcher card.

        Returns:
            None: Explains exact-byte deletion only when the preference is on.
        """
        if not hasattr(self, "watch_delete_warning"):
            return
        if self.delete_uploaded_files_var.get():
            self.watch_delete_warning.grid()
            self.watch_delete_warning.configure(
                text=gettext("Uploaded photos will be deleted from this PC."),
                style="Muted.TLabel",
            )
        else:
            self.watch_delete_warning.grid_remove()


    def resume_pending_finish(self) -> None:
        """Recover durable screenshot Finish intent after verified startup binding.

        Returns:
            None: Checks unfinished Finish sessions for the exact saved binding.
                A pinned active capture may continue read-only observation
                after the normal window. Explicitly interrupted or uncertain
                work remains retained.
        """
        if (self.exiting or getattr(self, '_finish_resume_cancelled', False) is True
                or getattr(self, '_ordinary_restart_closing', False) is True
                or getattr(self, '_settings_save_pending', False) is True
                or type(self).watcher_reset_blocked(self)
                or self.updates.gate.active is True or self.flights.busy()
                or self.worker is not None and self.worker.is_alive()
                or getattr(self, '_finish_resume_inspecting', False)):
            return
        now = watcher_state.time.monotonic()
        checked = getattr(self, '_finish_resume_checked', None)
        retry_at = getattr(self, '_finish_resume_retry_at', None)
        if checked is not None and retry_at is None:
            return
        if retry_at is not None and now < retry_at:
            return
        if not type(self)._watcher_connection_selected(self):
            return
        try:
            binding = self.flights.binding()
        except (ValueError, watcher_state.ModeCoordinatorError):
            return
        authority = self._finish_resume_current_authority(binding)
        if authority is None:
            return
        mode_view, scope = authority
        waiting_witness = getattr(
            self, '_finish_resume_waiting_witness', None,
        )
        if not isinstance(waiting_witness, PendingFinishCaptureWitness):
            waiting_witness = None
        if checked is not None:
            if checked != binding:
                self._finish_resume_retry_at = None
                self._finish_resume_waiting_witness = None
                self._finish_resume_checked_mode = None
                return
            if getattr(self, '_finish_resume_checked_mode', None) is not mode_view:
                self._finish_resume_retry_at = None
                self._finish_resume_waiting_witness = None
                self.write_log(gettext(
                    'Pending Finish inspection could not verify retained work.',
                ), 'warning')
                return
            if (isinstance(waiting_witness, PendingFinishCaptureWitness)
                    and waiting_witness.active_capture.scope != scope):
                self._finish_resume_retry_at = None
                self._finish_resume_waiting_witness = None
                self.write_log(gettext(
                    'Pending Finish inspection could not verify retained work.',
                ), 'warning')
                return
            if (now >= self._finish_resume_retry_until
                    and not isinstance(
                        waiting_witness, PendingFinishCaptureWitness,
                    )):
                self._finish_resume_retry_at = None
                self.write_log(gettext(
                    'Pending Finish inspection could not verify retained work.',
                ), 'warning')
                return
        else:
            self._finish_resume_retry_until = now + FINISH_INSPECTION_WINDOW_SECONDS
            self._finish_resume_checked_mode = mode_view
        self._finish_resume_checked = binding
        self._finish_resume_inspecting = True
        self._finish_resume_generation += 1
        generation = self._finish_resume_generation
        lock = watcher_state.threading.Lock()
        entered = False
        rejected = False

        def inspect() -> None:
            """Observe only the pinned same-session Finish without HTTP.

            Returns:
                None: Queues a frozen-journal candidate or exact missing-journal
                    witness for paced read-only observation.
            """
            nonlocal entered
            with lock:
                if rejected:
                    return
                entered = True
            try:
                plans = self.flights.pending(binding=binding)
                candidate = None
                observed_waiting = None
                if len(plans) == 1:
                    plan = plans[0]
                    try:
                        candidate = inspect_finish_plan(plan, binding)
                    except FileNotFoundError:
                        observed_waiting = inspect_pending_finish_capture(
                            plan, binding,
                        )
                        if observed_waiting is None:
                            raise OSError(
                                'Active capture witness changed during Finish inspection.',
                            )
                    if (observed_waiting is not None
                            and (observed_waiting.active_capture.scope != scope
                                 or (waiting_witness is not None
                                     and observed_waiting != waiting_witness))):
                        observed_waiting = None
                    if candidate is not None:
                        if candidate.scope != scope:
                            candidate = None
                        elif waiting_witness is not None:
                            observed_waiting = inspect_pending_finish_capture(
                                plan, binding,
                            )
                            if (observed_waiting != waiting_witness
                                    or candidate.binding != binding
                                    or candidate.session_id
                                    != waiting_witness.plan.session_id
                                    or candidate.scope
                                    != waiting_witness.active_capture.scope):
                                candidate = None
                                observed_waiting = None
                is_waiting = candidate is None and observed_waiting is not None
                result_kind = (
                    'watch_finish_resume_failed'
                    if is_waiting
                    else 'watch_finish_resume_ready'
                )
                payload = {
                    'binding': binding,
                    'sessions': [] if candidate is None else [candidate.session_id],
                    'unambiguous': len(plans) == 1,
                    'candidate_scope': (
                        None if candidate is None else candidate.scope
                    ),
                    'waiting_witness': observed_waiting,
                    'retryable': is_waiting,
                    'generation': generation,
                }
                self.events.put({'kind': result_kind, 'payload': payload})
            except FileNotFoundError:
                self.events.put({'kind': 'watch_finish_resume_failed', 'payload': {
                    'binding': binding,
                    'generation': generation,
                    'retryable': True,
                    'waiting_witness': None,
                }})
            except (OSError, ValueError, RuntimeError) as error:
                self.events.put({'kind': 'watch_finish_resume_failed', 'payload': {
                    'binding': binding,
                    'generation': generation,
                    'retryable': isinstance(error, OSError) or (
                        isinstance(error, ValueError)
                        and isinstance(error.__cause__, OSError)
                    ),
                    'waiting_witness': None,
                }})

        try:
            watcher_state.threading.Thread(
                target=inspect, name='PHPGalleryFinishRecovery', daemon=True,
            ).start()
        except Exception:
            with lock:
                if entered:
                    return
                rejected = True
            self.events.put({'kind': 'watch_finish_resume_failed', 'payload': {
                'binding': binding, 'generation': generation, 'retryable': True,
                'waiting_witness': None,
            }})


    def _finish_resume_current_authority(
        self, binding: str,
    ) -> tuple[ModeView, str] | None:
        """Return the exact current mode view and same-binding Finish scope.

        Args:
            binding (str): Captured saved destination fingerprint.
        Returns:
            tuple[ModeView, str] | None: Exact owner-issued mode view and its
                legacy or linked scope, or None when either is unconfirmed.
        """
        try:
            if self.flights.binding() != binding:
                return None
            mode = self.mode_owner.view()
            if mode.state in LEGACY_UPLOAD_STATES:
                return mode, ''
            if mode.state != 'linked_active':
                return None
            target = self.linking_manager.selected_upload_target()
            if target is None or target.binding() != binding:
                return None
            scope = target.session.approved_scope()
        except (
            AttributeError, OSError, RuntimeError, ValueError,
            watcher_state.ModeCoordinatorError,
        ):
            return None
        if not isinstance(scope, str) or not scope:
            return None
        return mode, scope


    def refresh_upload_queue(self) -> None:
        """Rescan the original queue and safely wake or replace its stopped owner.

        Returns:
            None: Coalesces same-session scans, or shows passive saved recovery
                when a restarted Watcher has no in-memory queue owner.
        """
        if not type(self)._watcher_connection_selected(self):
            return
        original = self.worker
        if original is None or original.drain_manifest is None:
            state = self.flights.session_state()
            if state in ('pending', 'blocked'):
                self.write_log(format_watch_recovery_diagnostic(
                    'refresh', 'inspecting_saved_capture',
                ), 'info')
                self.flights.show_recovery()
            else:
                self.write_log(
                    format_watch_recovery_diagnostic(
                        'refresh', 'operation_in_progress' if state == 'working'
                        else 'no_saved_queue_for_current_binding',
                    ), 'info',
                )
            return
        if original._queue is not None and original._queue.force_finished:
            self.write_log(
                'Force-finished session remains retained; refresh cannot reopen it.',
                'warning',
            )
            return
        if original.is_alive():
            original.request_refresh()
            return
        for worker in self.flights.resume_workers:
            if worker.is_alive() and worker.drain_manifest == original.drain_manifest:
                worker.request_refresh()
                return
        if self._queue_recovery_pending or self.flights.busy() or self.updates.blocked():
            self.write_log('Queue refresh merged with existing recovery/finalization.', 'info')
            return
        pending = original._pending_transport
        if pending is not None and not pending.is_set():
            self.write_log('Original transport still owns the queue; refresh cannot replace it.', 'warning')
            return
        self._queue_recovery_pending = True
        self.write_log('Queue refresh is checking the original session owner.', 'info')
        shared = watcher_state.capture_worker_config(self.config)
        config = (watcher_state.capture_worker_config(type(self)._saved_watcher_config(self))
                  if isinstance(getattr(self, '_watcher_profile', None), WatcherProfile)
                  else shared)
        admission = (self.mode_owner, self.config_store.mode_port(shared))
        target = original.linked_target
        if target is not None:
            selected = self.linking_manager.selected_upload_target()
            if (selected is not None and selected.binding() == original._queue.binding
                    and selected.session.approved_scope() == original._queue.scope):
                target = selected
        directory = original.drain_manifest.parent
        folder = original._queue.folder
        recursive = original._queue.recursive

        def prepare() -> None:
            """Prepare same-session recovery off Tk while holding original target locks.

            Returns:
                None: Queues a verified replacement or a safe failure for the UI owner.
            """
            replacement = None
            try:
                replacement = WatcherThread(
                    config, self.events, target, gui_admission=admission,
                    watch_folder_override=folder, watch_recursive_override=recursive,
                )
                replacement.configure_drain(directory, (), resume=True)
                if replacement._queue.force_finished:
                    raise ValueError('A closed Watcher queue cannot be refreshed.')
                self.events.put({'kind': 'watch_queue_recovered', 'payload': {
                    'original': original, 'worker': replacement,
                }})
            except (OSError, ValueError, RuntimeError):
                if replacement is not None and replacement._linked_lease is not None:
                    replacement._linked_lease.release()
                self.events.put({'kind': 'watch_queue_recovery_failed', 'payload': {
                    'original': original,
                }})

        watcher_state.threading.Thread(target=prepare, name='PHPGalleryQueueRecovery', daemon=True).start()


    def close_retained_watch(
        self, plan: SessionPlan, on_result: Callable[[bool], None],
    ) -> None:
        """Close an inactive Watcher capture using its original local ownership.

        Args:
            plan (SessionPlan): Exact unfinished session confirmed in recovery.
            on_result (Callable[[bool], None]): Tk callback receiving whether
                durable journal and plan closure were confirmed.
        Returns:
            None: Keeps files and receipts while closing the matching local
                session and logs the phase of any refused or failed closure.
        """
        if (type(self).watcher_reset_blocked(self) or self.exiting
                or self.updates.blocked() or self._queue_recovery_pending
                or self.background_work_active() or self.flights.is_alive()
                or (self.worker is not None and self.worker.is_alive())
                or any(worker.is_alive() for worker in self.flights.resume_workers)):
            self.write_log(format_watch_recovery_diagnostic(
                'local_close', 'work_or_shutdown_in_progress',
            ), 'warning')
            on_result(False)
            return
        lease = self.flights.lease
        workspace = self.flights.directory
        try:
            if (lease is None or plan.completed or plan.directory.parent != workspace
                    or self.flights.binding() != plan.binding):
                self.write_log(format_watch_recovery_diagnostic(
                    'local_close', 'retained_plan_not_current',
                ), 'warning')
                on_result(False)
                return
        except ValueError as exc:
            self.write_log(format_watch_recovery_diagnostic(
                'local_close', 'saved_binding_unverified', error=exc,
            ), 'warning')
            on_result(False)
            return
        linked = self.linking_manager.linked_upload_mode_selected()
        cutoff = watcher_state.time.time()
        self._finish_resume_generation += 1
        self._cancel_ordinary_restart_for_action()

        def close() -> None:
            """Publish the original capture closure under existing writer fences.

            Returns:
                None: Queues the verified close result for the Tk event owner.
            """
            error_type = ''
            step = 'pipeline_lease'
            diagnostic = ''

            def observe(stage: str) -> None:
                """Keep the exact failure stage for existing recovery diagnostics.

                Args:
                    stage (str): Fixed closure service step.
                Returns:
                    None: Updates only the running close's diagnostic state.
                """
                nonlocal step
                step = stage

            try:
                persist_retained_capture_closure(watcher_state.CONFIG_DIR, lease, plan, linked, cutoff, observe)
            except Exception as exc:  # noqa: BLE001
                error_type = type(exc).__name__
                diagnostic = format_watch_recovery_diagnostic(
                    'local_close', f'{step}_failed', error=exc,
                )
            self.events.put({
                'kind': 'retained_watch_closed',
                'payload': {
                    'plan': plan, 'error_type': error_type, 'on_result': on_result,
                    'diagnostic': diagnostic,
                },
            })

        try:
            watcher_state.threading.Thread(
                target=close, name='PHPGalleryCloseRetainedWatch', daemon=True,
            ).start()
        except RuntimeError as exc:
            self.write_log(format_watch_recovery_diagnostic(
                'local_close', 'publisher_start_failed', error=exc,
            ), 'warning')
            on_result(False)


    def dry_run_watch_folder(self) -> None:
        """Inspect a selected watch folder on a background thread.

        Returns:
            None: Queues separate findings without changing Watcher state.
        """
        if type(self).watcher_reset_blocked(self):
            return
        selected = self.watched_folder_var.get().strip()
        folder = watcher_state.Path(selected)
        recursive = bool(self.watch_recursive_var.get())

        def inspect() -> None:
            """Collect read-only findings without touching the active queue.

            Returns:
                None: Publishes findings or a bounded inspection error.
            """
            try:
                if not selected or not folder.is_dir():
                    error = 'missing'
                    supported = 0
                    unsupported = 0
                else:
                    result = discover_folder(
                        folder, watcher_state.SUPPORTED_SUFFIXES, recursive,
                    )
                    error = ''
                    supported = len(result.items)
                    unsupported = sum(result.unsupported.values())
            except (OSError, ValueError, RuntimeError):
                error = 'failed'
                supported = 0
                unsupported = 0
            self.events.put({
                'kind': 'watch_folder_inspection_complete',
                'payload': {
                    'folder': selected, 'supported': supported,
                    'unsupported': unsupported, 'error': error,
                },
            })

        watcher_state.threading.Thread(
            target=inspect, name='PHPGalleryFolderInspection', daemon=True,
        ).start()


    def open_watch_recovery_review(self, live_only: bool = False) -> None:
        """Open recovery for the worker that still owns the exact session.

        Args:
            live_only (bool): Restrict this action to the current live worker,
                without attempting to restore a retained session.

        Returns:
            None: Presents an immutable queue head only when its leases are held.
                The live-only action never falls back to retained-session lookup.
        """
        worker = self.worker
        coordinator = (getattr(worker, 'recovery_coordinator', None)
                       if worker is not None else None)
        if worker is not None and not self._watch_recovery_owner_held(worker):
            # run() releases both leases before a dead worker can be reviewed.
            coordinator = None
        if live_only and (
                worker is None or not worker.is_alive()
                or getattr(worker, '_queue', None) is None
                or coordinator is None):
            return
        if coordinator is None:
            if worker is not None and worker.is_alive():
                self.root.after(
                    WATCHER_EVENT_IDLE_POLL_MS,
                    lambda: self._open_recovery_when_ready(worker),
                )
                return
            directory = (worker.drain_manifest.parent
                         if worker is not None and worker.drain_manifest is not None
                         else None)
            if directory is None:
                try:
                    plans = self.flights.pending(binding=self.flights.binding())
                except (OSError, ValueError, RuntimeError):
                    plans = []
                if len(plans) == 1:
                    directory = plans[0].directory
            if directory is None:
                self.write_log('No unambiguous pending Watcher session is available.', 'warning')
                return
            try:
                resumed = self.resume_flight_photos(directory, review_only=True)
            except (OSError, ValueError, RuntimeError) as exc:
                self.write_log('Pending Watcher session needs review: ' + str(exc), 'warning')
                return
            if resumed is None:
                self.write_log('No pending uploads remain in the original session.', 'info')
                return
            self.worker = resumed
            self.write_log('Resumed the exact pending Watcher session for review.', 'info')
            self.root.after(
                WATCHER_EVENT_IDLE_POLL_MS,
                lambda: self._open_recovery_when_ready(resumed),
            )
            return
        self._show_watch_recovery_dialog(worker, coordinator)


    def _open_recovery_when_ready(
        self, worker: WatcherThread, deadline: float | None = None,
    ) -> None:
        """Wait for restored worker ownership before presenting its review.

        Args:
            worker (WatcherThread): Exact resumed session requiring review.
            deadline (float | None): Monotonic deadline shared across polls.

        Returns:
            None: Opens review only with live ownership; timeout leaves the
                worker untouched and asks the user to retry observation.
        """
        if self.worker is not worker or self.exiting:
            return
        if deadline is None:
            deadline = (
                watcher_state.time.monotonic()
                + WATCHER_CONTINUATION_ADMISSION_TIMEOUT_SECONDS
            )
        coordinator = worker.recovery_coordinator
        if coordinator is None or not self._watch_recovery_owner_held(worker):
            if worker.is_alive():
                if watcher_state.time.monotonic() < deadline:
                    self.root.after(
                        WATCHER_EVENT_IDLE_POLL_MS,
                        lambda: self._open_recovery_when_ready(worker, deadline),
                    )
                else:
                    self.write_log(
                        'Watcher review is still waiting for its live owner. '
                        'Use Review pending uploads again to retry observation.',
                        'warning',
                    )
            else:
                self.write_log(
                    'Watcher review owner finished before it became available. '
                    'Use Review pending uploads again to restore the saved session.',
                    'warning',
                )
            return
        self._show_watch_recovery_dialog(worker, coordinator)


    @staticmethod
    def _watch_recovery_owner_held(worker: WatcherThread) -> bool:
        """Check whether the worker still owns every required recovery lease.

        Args:
            worker (WatcherThread): Current worker associated with a coordinator.

        Returns:
            bool: True while its pipeline and any linked target lock remain held.
        """
        return watch_recovery_owner_held(worker)


    def _show_watch_recovery_dialog(
        self, worker: WatcherThread, coordinator: WatchRecoveryCoordinator,
    ) -> None:
        """Present a recovery dialog for one exact worker-owned queue.

        Args:
            worker (WatcherThread): Session currently owning both local leases.
            coordinator (WatchRecoveryCoordinator): Lease-bound decision service.

        Returns:
            None: Opens the localized dialog and binds its wake callback.
        """
        target = worker.linked_target
        target_label = ('Linked gallery' if target is not None else 'Configured gallery')
        if target is not None:
            target_label = str(target.title)
        language = self.flights.ui_language.get()
        facts = worker.health_snapshot()
        health_snapshot = project_watch_health(
            facts, now_monotonic=watcher_state.time.monotonic(),
            now_wall=watcher_state.time.time(),
        )
        self._watch_recovery_dialog = WatchRecoveryReviewDialog(
            self.root, coordinator, language, target_label,
            on_resolved=lambda: self._watch_recovery_resolved(worker),
            remote_loader=worker.load_watch_recovery_remote,
            health_snapshot=health_snapshot,
        )


    def _watch_recovery_resolved(self, worker: WatcherThread) -> None:
        """Refresh queue state and wake only the reviewed original consumer.

        Args:
            worker (WatcherThread): Exact session owner shown in the dialog.

        Returns:
            None: Updates compact status and wakes its FIFO consumer.
        """
        if self.worker is not worker or worker._queue is None:
            return
        if not worker.is_alive() or worker.stop_event.is_set():
            return
        worker.apply_recovery_decision()
        if (not worker._recovery_review_only
                and getattr(self, '_queue_recovery_finish_requested', False)):
            self._queue_recovery_finish_requested = False
            self._next_finish_trigger_reason = 'recovery_resolved_finish'
            self.flights.begin(
                False, automatic=True,
                photos_only=(worker.linked_target is not None
                             and not self.contextual_watcher_is_flight()),
            )


    def stop_and_keep_watch_pending(
        self, on_persisted: Callable[[bool], None] | None = None,
    ) -> bool:
        """Persist cutoff and cancellation while retaining any live transport.

        Args:
            on_persisted (Callable[[bool], None] | None): UI callback receiving
                the durable readback result after background publication.

        Returns:
            bool: True when publication was scheduled for the active session.
        """
        worker = self.worker
        if worker is None or worker._queue is None:
            if on_persisted is not None:
                on_persisted(False)
            return False
        if (not worker.is_alive()
                or not self._watch_recovery_owner_held(worker)):
            if on_persisted is not None:
                on_persisted(False)
            return False
        if not hasattr(self, '_watch_retained_stop_pending'):
            self._watch_retained_stop_pending = {}
        worker_key = id(worker)
        pending = self._watch_retained_stop_pending.get(worker_key)
        if pending is not None:
            callbacks = pending[1]
            notify_callbacks = pending[2]
        else:
            callbacks = []

            def notify_callbacks(persisted: bool) -> None:
                """Notify every caller sharing this one admitted publication.

                Args:
                    persisted (bool): Whether the retained cutoff passed readback.

                Returns:
                    None: Isolates each optional UI callback from the owner result.
                """
                for callback in tuple(callbacks):
                    try:
                        callback(persisted)
                    except Exception:  # noqa: BLE001
                        try:
                            self.write_log(
                                'Retained Stop UI notification failed after publication.',
                                'error',
                            )
                        except Exception:  # noqa: BLE001
                            pass

            self._watch_retained_stop_pending[worker_key] = (
                worker, callbacks, notify_callbacks,
            )
        if on_persisted is not None:
            callbacks.append(on_persisted)

        if (worker._retained_stop_publishing.is_set()
                or worker._retained_stop_publication_done.is_set()
                and pending is not None):
            return True
        lifecycle = worker.lifecycle_snapshot()
        if lifecycle.retained_stop_durable:
            pending = self._watch_retained_stop_pending.get(worker_key)
            if pending is not None and pending[2] is notify_callbacks:
                self._watch_retained_stop_pending.pop(worker_key, None)
            notify_callbacks(True)
            return True
        self.utc_sync.stop()
        self._set_watcher_recording(False)
        self.status_var.set(recovery_text(
            self.flights.ui_language.get(), 'watch_stop_stopping',
        ))
        started = worker.start_retained_stop_publication(notify_callbacks)
        if not started:
            pending = self._watch_retained_stop_pending.get(worker_key)
            if pending is not None and pending[2] is notify_callbacks:
                self._watch_retained_stop_pending.pop(worker_key, None)
        if not started and on_persisted is None:
            self.status_var.set(recovery_text(
                self.flights.ui_language.get(), 'watch_stop_not_persisted',
            ))
        return started


    def force_finish_flight(
        self, on_result: Callable[[str], None],
    ) -> bool:
        """Persist captured Finish abandonment while retaining transport ownership.

        Args:
            on_result (Callable[[str], None]): Tk callback receiving persisted,
                pending_transport or failed after exact durable session readback.

        Returns:
            bool: True when this exact operation's abandonment was scheduled;
                False only when the finalization operation is unavailable.
        """
        operation = self.flights.operation
        if operation is None:
            on_result('failed')
            return False
        self._prune_force_finished_workers()
        cutoff = float(getattr(operation, '_force_finish_cutoff', 0.0) or 0.0)
        if cutoff <= 0:
            cutoff = watcher_state.time.time()
            operation._force_finish_cutoff = cutoff
        plans = list(operation.plans)
        current_plan = getattr(self.flights, 'plan', None)
        if current_plan is not None and all(
                plan.directory != current_plan.directory for plan in plans):
            plans.append(current_plan)
        unique_plans = {
            plan.directory.resolve(): plan for plan in plans
        }
        plan_rows = list(unique_plans.values())
        flight_lease = self.flights.lease
        current_worker = self.worker
        resume_workers = [
            worker for worker in self.flights.resume_workers
            if worker is not None and worker.drain_manifest is not None
            and worker.drain_manifest.parent.resolve() in unique_plans
        ]
        capture_workers = list(dict.fromkeys(
            worker for worker in (current_worker, *resume_workers)
            if worker is not None
        ))
        workers_by_directory = {
            worker.drain_manifest.parent.resolve(): worker
            for worker in capture_workers
            if worker.drain_manifest is not None and worker._queue is not None
        }
        session_workers = [
            worker for worker in capture_workers
            if worker.drain_manifest is not None and worker._queue is not None
        ]
        callbacks = self._force_finish_callbacks.setdefault(id(operation), [])
        admission_failed = False
        with ExitStack() as stack:
            for worker in sorted(capture_workers, key=id):
                stack.enter_context(worker._force_finish_lease_lock)
            publishing_workers = [
                worker for worker in capture_workers
                if worker._force_finish_publishing.is_set()
            ]
            if publishing_workers:
                if all(worker._force_finish_operation_id == id(operation)
                       for worker in publishing_workers):
                    callbacks.append(on_result)
                    return True
                self._force_finish_callbacks.pop(id(operation), None)
                admission_failed = True
            elif any(worker._retained_stop_publishing.is_set()
                     or worker.is_alive() and worker._lease_release_started
                     for worker in capture_workers):
                self._force_finish_callbacks.pop(id(operation), None)
                admission_failed = True
            else:
                callbacks.append(on_result)
                for worker in capture_workers:
                    worker._force_finish_publishing.set()
                    worker._force_finish_publication_done.clear()
                    worker._force_finish_operation_id = id(operation)
                    worker._force_finish_requested.set()
                    worker._force_stop_requested.set()
                    worker._keep_sources_after_stop = True
                    worker._producer_stop.set()
                    worker._producer_wake.set()
                    worker._diagnostic_phase = 'force_finish_persisting'
        if admission_failed:
            on_result('failed')
            return False
        if capture_workers:
            self.utc_sync.stop()
            self._set_watcher_recording(False)
        self._queue_recovery_finish_requested = False
        self._finish_resume_generation += 1
        self._cancel_ordinary_restart_for_action()
        self.flights.stop()
        self.status_var.set(recovery_text(
            self.flights.ui_language.get(), 'force_finish_saving',
        ))

        def persist_force_finish() -> None:
            """Publish queue and parent flight abandonment off Tk.

            Returns:
                None: Acquires missing writer fences, then reports after every
                    captured queue and parent plan verifies.
            """
            error = ''
            error_type = ''
            temporary_pipeline: UploadPipelineLease | None = None
            temporary_linked: list[watcher_state.LinkedTargetLease] = []
            try:
                queue_targets: Dict[watcher_state.Path, tuple[str, str]] = {}
                queue_rows: Dict[watcher_state.Path, Dict[str, JsonValue]] = {}
                for worker in session_workers:
                    if worker.drain_manifest is None or worker._queue is None:
                        continue
                    queue_path = worker.drain_manifest.parent.resolve()
                    queue_targets[queue_path] = (
                        worker._queue.binding, worker._queue.scope,
                    )
                handled_queues: set[watcher_state.Path] = set()
                for plan in plan_rows:
                    manifest = plan.directory / 'watch-drain.json'
                    queue_path = plan.directory.resolve()
                    if manifest.exists() and queue_path not in queue_targets:
                        row = read_document(manifest)
                        folder = row.get('folder')
                        recursive = row.get('recursive')
                        scope = row.get('scope', '')
                        if (row.get('binding') != plan.binding
                                or not isinstance(folder, str)
                                or not watcher_state.Path(folder).is_absolute()
                                or not isinstance(recursive, bool)
                                or not isinstance(scope, str)):
                            raise ValueError('Force Finish queue identity changed.')
                        queue_rows[queue_path] = row
                        queue_targets[queue_path] = (plan.binding, scope)
                if queue_targets:
                    pipeline_held = False
                    for worker in capture_workers:
                        native = getattr(
                            getattr(worker, '_pipeline_lease', None),
                            '_native', None,
                        )
                        if native is not None:
                            native.verify()
                            pipeline_held = True
                    if not pipeline_held:
                        temporary_pipeline = UploadPipelineLease(watcher_state.CONFIG_DIR)
                        temporary_pipeline.acquire()
                    held_linked: set[str] = set()
                    for worker in capture_workers:
                        if worker.linked_target is None:
                            continue
                        native = getattr(
                            getattr(worker, '_linked_lease', None),
                            '_native', None,
                        )
                        if native is not None:
                            native.verify()
                            held_linked.add(worker.linked_target.binding())
                    for binding, scope in queue_targets.values():
                        if scope and binding not in held_linked:
                            lease = watcher_state.LinkedTargetLease(watcher_state.CONFIG_DIR, binding)
                            lease.acquire()
                            temporary_linked.append(lease)
                            held_linked.add(binding)
                for worker in session_workers:
                    manifest = worker.drain_manifest
                    store = worker._queue
                    if manifest is None or store is None:
                        continue
                    store.force_finish(cutoff)
                    if (not store.force_finished
                            and store.data.get('completed') is not True):
                        raise OSError('Force-finished queue marker did not read back.')
                    if store.force_finished:
                        worker.mark_force_finish_durable()
                    handled_queues.add(manifest.parent.resolve())
                for plan in plan_rows:
                    manifest = plan.directory / 'watch-drain.json'
                    queue_path = plan.directory.resolve()
                    if manifest.exists() and queue_path not in handled_queues:
                        owner = workers_by_directory.get(queue_path)
                        if owner is not None:
                            store = owner._queue
                        else:
                            row = queue_rows[queue_path]
                            store = WatchQueueStore(
                                manifest, plan.binding, watcher_state.Path(str(row['folder'])),
                                row['recursive'] is True,
                                scope=str(row.get('scope', '')),
                            )
                            store.restore()
                        store.force_finish(cutoff)
                        if (not store.force_finished
                                and store.data.get('completed') is not True):
                            raise OSError('Force-finished queue marker did not read back.')
                        if owner is not None and store.force_finished:
                            owner.mark_force_finish_durable()
                        handled_queues.add(queue_path)
                for directory in {
                    worker.drain_manifest.parent.resolve()
                    for worker in session_workers
                    if worker.drain_manifest is not None
                }:
                    if any(plan.directory.resolve() == directory
                           for plan in plan_rows):
                        continue
                    completion = directory / 'completion.json'
                    if not completion.exists():
                        continue
                    plan = SessionPlan.load(directory)
                    worker = workers_by_directory.get(directory)
                    if (worker is None or worker._queue is None
                            or plan.binding != worker._queue.binding):
                        raise ValueError('Force Finish flight identity changed.')
                    if flight_lease is None:
                        raise ValueError('Force Finish flight workspace is not owned.')
                    plan.persist_abandoned(flight_lease)
                for plan in plan_rows:
                    if flight_lease is None:
                        raise ValueError('Force Finish flight workspace is not owned.')
                    plan.persist_abandoned(flight_lease)
            except Exception as exc:  # noqa: BLE001
                error = 'Force Finish could not be durably recorded.'
                error_type = type(exc).__name__
            finally:
                for lease in reversed(temporary_linked):
                    try:
                        lease.release()
                    except Exception as exc:  # noqa: BLE001
                        error = 'Force Finish could not release its recovery fence safely.'
                        error_type = type(exc).__name__
                if temporary_pipeline is not None:
                    try:
                        temporary_pipeline.release()
                    except Exception as exc:  # noqa: BLE001
                        error = 'Force Finish could not release its recovery fence safely.'
                        error_type = type(exc).__name__
                for worker in capture_workers:
                    worker.complete_force_finish_publication(
                        error_type if error else '',
                    )
            pending = any(
                worker._transport_active.is_set()
                or worker._pending_transport is not None
                and not worker._pending_transport.is_set()
                for worker in capture_workers
            )
            if not error:
                for worker in capture_workers:
                    worker._diagnostic_phase = 'force_finished'
                    worker.stop()
            result_key = object()
            terminal_event = {
                'kind': 'watch_force_finished',
                'payload': {
                    'worker': capture_workers[0] if capture_workers else None,
                    'workers': capture_workers, 'operation': operation,
                    'error': error, 'pending_transport': pending,
                    'error_type': error_type,
                    'cutoff': cutoff,
                    'plan_sessions': [plan.session_id for plan in plan_rows],
                    'operation_generation': getattr(
                        operation, 'flight_generation', id(operation),
                    ),
                    'operation_trigger': getattr(
                        operation, 'trigger_reason', 'unknown',
                    ),
                    'result_key': result_key,
                },
            }
            with self._watch_publication_results_lock:
                self._watch_force_finish_results[result_key] = terminal_event
            self.events.put(terminal_event)

        try:
            watcher_state.threading.Thread(
                target=persist_force_finish,
                name='PHPGalleryForceFinish', daemon=True,
            ).start()
        except RuntimeError:
            for worker in capture_workers:
                worker.complete_force_finish_publication('publisher_start_failed')
            failed_callbacks = self._force_finish_callbacks.pop(
                id(operation), [],
            )
            for callback in failed_callbacks:
                callback('failed')
            return False
        return True
