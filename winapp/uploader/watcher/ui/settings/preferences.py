# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/watcher/ui/settings/preferences.py
# Module Type: Windows Watcher Settings UI
# Purpose: Own Watcher and desktop preferences and connection controls.
# Responsibilities:
#   - Render and persist preferences through the shared mode/configuration owners.
#   - Keep settings actions bound to their exact current connection and profile.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Own Watcher settings preferences and connection controls."""

from uploader.watcher import runtime
from uploader.watcher import state as watcher_state
from typing import Callable, Optional, Tuple
from uploader.mode_coordinator import CoordinatedWork, GuiModeOwner, ModeConfigPort
from uploader.watcher.state import WatcherConfig
from uploader.localization import gettext, gettext_noop
from threading import Event
from ..support import ScrollableFrame, WATCHER_SETTINGS_FALLBACK_SIZE, WATCHER_SETTINGS_SCREEN_MARGIN, WINDOW_SUMMARY_WRAP, current_language, worker_choice_values
from uploader.config import THUMBNAIL_BATCH_CHOICES
from uploader.config import ai_backend_labels
from uploader.config import save_ui_language
from uploader.thumbnail_batch_preference import ThumbnailBatchPreferenceWorker
from uploader.flight_jobs import connection_binding
from uploader.flight_jobs import WorkspaceLease
from uploader.flight_workflow import WatchedReportTarget
from uploader.localization import LANGUAGE_NAMES
from uploader.tk_backend_settings import TkBackendSettings
from uploader.ui_layout import WATCHER_SETTINGS_MINIMUM
from uploader.ui_shell import EmbeddedWindow
from uploader.ui_theme import Button
from uploader.ui_theme import GlassCard
from uploader.ui_theme import icon_button
from uploader.watcher.profile import WATCHER_PREFERENCE_TYPES, WatcherProfile
from uploader.windows_startup import startup_supported
from uploader.windows_startup import synchronize_startup
from uploader.http_transport import post_json_resolved

# Purpose: Keep explanatory runtime-setting text inside the compact settings card.
# Type: int.
# Units: logical Tk pixels.
# Scope: runtime preference helper labels.
# Consumers: WatcherApp.build_settings_tab.
# Rationale: 650 logical pixels keeps runtime help inside its settings card.

WATCHER_RUNTIME_HELP_WRAP_PIXELS = 650
# Purpose: Observe complete release of the thumbnail preference worker.
# Type: int. Units: milliseconds. Scope: Tk event-loop owner release checks.
# Consumers: WatcherPreferencesMixin.finish_thumbnail_batch_preference.
# Rationale: One short event-loop turn lets Thread.run return before another
# write is admitted, without joining or blocking Settings.
THUMBNAIL_OWNER_RELEASE_POLL_MS = 10

class WatcherPreferencesMixin:
    """Own this focused Watcher UI lifecycle responsibility."""

    def open_watcher_settings(self) -> None:
        """Open focused watcher preferences with explicit save or cancel.

        Returns:
            None: Shows folder, scan interval, stability and upload policy
            controls without leaving the primary Watcher workflow.
        """
        if (type(self).watcher_reset_blocked(self)
                or getattr(self, "updates", None) is not None and self.updates.blocked()):
            return
        if self.worker is not None and self.worker.is_alive():
            runtime.messagebox.showinfo(
                gettext("Watcher settings"),
                gettext("Stop the watcher before changing its folder or upload policy. Changes apply when the next watcher starts."),
                parent=self.root,
            )
            return
        dialog = EmbeddedWindow(self.root)
        dialog.title(gettext("Watcher settings"))
        dialog.transient(self.root)
        dialog.resizable(True, True)
        dialog.columnconfigure(0, weight=1)
        dialog.rowconfigure(0, weight=1)

        previous = {
            "folder": self.watched_folder_var.get(),
            "ignored": self.watch_ignored_var.get(),
            "last_scan": self.watch_last_scan_var.get(),
            "interval": self.interval_var.get(),
            "recursive": self.watch_recursive_var.get(),
            "stable": self.stable_var.get(),
            "sim_location": self.attach_sim_camera_metadata_var.get(),
            "delete": self.delete_uploaded_files_var.get(),
        }
        scroller = ScrollableFrame(dialog)
        scroller.grid(row=0, column=0, sticky="nsew")
        scroller.content.columnconfigure(0, weight=1)
        panel = GlassCard(scroller.content, padding=(20, 18))
        panel.grid(row=0, column=0, sticky="ew", padx=12, pady=12)
        panel.columnconfigure(0, weight=1)
        runtime.ttk.Label(panel, text=gettext("WATCHER PREFERENCES"), style="Eyebrow.TLabel").grid(
            row=0, column=0, sticky="w"
        )
        runtime.ttk.Label(panel, text=gettext("Watch folder")).grid(row=1, column=0, sticky="w", pady=(12, 5))
        folder_row = runtime.ttk.Frame(panel, style="Card.TFrame")
        folder_row.grid(row=2, column=0, sticky="ew")
        folder_row.columnconfigure(0, weight=1)
        folder_entry = runtime.ttk.Entry(
            folder_row,
            textvariable=self.watched_folder_var,
            style="Large.TEntry",
        )
        folder_entry.grid(row=0, column=0, sticky="ew")
        icon_button(
            folder_row, "add", lambda: self.browse_folder(parent=dialog),
            gettext("Choose watched folder"),
        ).grid(row=0, column=1, padx=(7, 0))
        icon_button(
            folder_row, "↗", self.open_watched_folder, gettext("Open watched folder"),
        ).grid(row=0, column=2, padx=(4, 0))
        runtime.ttk.Checkbutton(
            panel,
            text=gettext("Include subfolders"),
            variable=self.watch_recursive_var,
        ).grid(row=3, column=0, sticky="w", pady=(10, 0))
        interval_row = runtime.ttk.Frame(panel, style="Card.TFrame")
        interval_row.grid(row=4, column=0, sticky="w", pady=(8, 0))
        runtime.ttk.Label(interval_row, text=gettext("Scan folder every")).pack(side="left")
        runtime.ttk.Entry(interval_row, textvariable=self.interval_var, width=8).pack(
            side="left", padx=7
        )
        runtime.ttk.Label(interval_row, text=gettext("seconds")).pack(side="left")
        stable_row = runtime.ttk.Frame(panel, style="Card.TFrame")
        stable_row.grid(row=5, column=0, sticky="w", pady=(5, 0))
        runtime.ttk.Label(stable_row, text=gettext("File stable for")).pack(side="left")
        runtime.ttk.Entry(stable_row, textvariable=self.stable_var, width=8).pack(side="left", padx=7)
        runtime.ttk.Label(stable_row, text=gettext("seconds")).pack(side="left")
        runtime.ttk.Checkbutton(
            panel,
            text=gettext("Attach simulator location"),
            variable=self.attach_sim_camera_metadata_var,
        ).grid(row=6, column=0, sticky="w", pady=(8, 0))
        runtime.ttk.Checkbutton(
            panel,
            text=gettext("Delete uploaded photos from this PC"),
            variable=self.delete_uploaded_files_var,
            command=self.refresh_watch_delete_warning,
        ).grid(row=7, column=0, sticky="w", pady=(6, 0))
        runtime.ttk.Label(
            panel,
            text=gettext("After confirmed upload. Existing and changed files are kept."),
            style="Muted.TLabel",
            wraplength=WINDOW_SUMMARY_WRAP,
        ).grid(row=8, column=0, sticky="w", padx=(24, 0), pady=(1, 0))
        footer = GlassCard(dialog, padding=(14, 10))
        footer.grid(row=1, column=0, sticky="ew", padx=12, pady=(0, 12))

        def cancel_changes() -> None:
            """Restore saved form values and close without saving.

            Returns:
                None: Restores the opening snapshot of watcher preferences.
            """
            if getattr(self, "_settings_save_pending", False):
                runtime.messagebox.showinfo(
                    gettext("Settings are still saving"),
                    gettext("Wait for the current settings save to finish before closing."),
                    parent=dialog,
                )
                return
            self.watched_folder_var.set(previous["folder"])
            self.watch_ignored_var.set(previous["ignored"])
            self.watch_last_scan_var.set(previous["last_scan"])
            self.interval_var.set(previous["interval"])
            self.watch_recursive_var.set(previous["recursive"])
            self.stable_var.set(previous["stable"])
            self.attach_sim_camera_metadata_var.set(previous["sim_location"])
            self.delete_uploaded_files_var.set(previous["delete"])
            self.refresh_watch_delete_warning()
            dialog.destroy()

        def save_changes() -> None:
            """Persist watcher preferences and close after a successful save.

            Returns:
                None: Closes the sheet only when the configuration is saved.
            """
            try:
                type(self)._request_watcher_preferences_save(
                    self, self.current_watcher_config(),
                    on_success=dialog.destroy,
                    on_failure=lambda message: runtime.messagebox.showerror(
                        gettext("Watcher settings"), gettext(message), parent=dialog,
                    ),
                )
            except (OSError, ValueError, watcher_state.ModeCoordinatorError) as exc:
                runtime.messagebox.showerror(
                    gettext("Watcher settings"), gettext(str(exc)), parent=dialog,
                )

        Button(footer, text=gettext("Cancel"), command=cancel_changes).pack(side="right")
        Button(
            footer,
            text=gettext("Save watcher settings"),
            command=save_changes,
            style="Primary.TButton",
        ).pack(side="right", padx=(0, 8))
        self.refresh_watch_delete_warning()
        dialog.protocol("WM_DELETE_WINDOW", cancel_changes)
        dialog.bind("<Escape>", lambda _event: cancel_changes())
        dialog.update_idletasks()
        screen_width = dialog.winfo_screenwidth()
        screen_height = dialog.winfo_screenheight()
        margin_width, margin_height = WATCHER_SETTINGS_SCREEN_MARGIN
        fallback_width, fallback_height = WATCHER_SETTINGS_FALLBACK_SIZE
        minimum_width, minimum_height = WATCHER_SETTINGS_MINIMUM
        content_height = (
            scroller.content.winfo_reqheight()
            + footer.winfo_reqheight()
            + 20
        )
        width = min(
            max(dialog.winfo_reqwidth(), minimum_width),
            max(fallback_width, screen_width - margin_width),
        )
        height = min(
            max(content_height, minimum_height),
            max(fallback_height, screen_height - margin_height),
        )
        dialog.geometry(f"{width}x{height}")
        dialog.update_idletasks()
        parent_x = self.root.winfo_rootx()
        parent_y = self.root.winfo_rooty()
        parent_width = self.root.winfo_width()
        parent_height = self.root.winfo_height()
        x = min(
            max(0, parent_x + (parent_width - width) // 2),
            max(0, screen_width - width - margin_width),
        )
        y = min(
            max(0, parent_y + (parent_height - height) // 2),
            max(0, screen_height - height - margin_height),
        )
        dialog.geometry(f"{width}x{height}+{x}+{y}")
        dialog.grab_set()
        folder_entry.focus_set()

    def build_settings_tab(self, parent: "tk.Misc") -> None:
        """Build compact connection and operator preferences sections.

        Args:
            parent (tk.Misc): Scrollable Settings page receiving the controls.

        Returns:
            None: Creates connection, interface, runtime and advanced controls
                including the independently saved gallery download setting.
        """
        parent.columnconfigure(0, weight=1)
        connection = GlassCard(parent, padding=(14, 10))
        connection.grid(row=0, column=0, sticky="ew", padx=6, pady=4)
        connection.columnconfigure(1, weight=1)
        runtime.ttk.Label(connection, text=gettext("GALLERY CONNECTION"), style="Eyebrow.TLabel").grid(
            row=0, column=0, sticky="w", pady=(0, 8)
        )
        runtime.ttk.Label(connection, text=gettext("Gallery URL")).grid(row=1, column=0, sticky="w", padx=(0, 10), pady=5)
        self.gallery_url_entry = runtime.ttk.Entry(connection, textvariable=self.gallery_url_var)
        self.gallery_url_entry.grid(row=1, column=1, columnspan=3, sticky="ew", pady=5)
        runtime.ttk.Label(connection, text=gettext("API key")).grid(row=2, column=0, sticky="w", padx=(0, 10), pady=5)
        self.api_key_entry = runtime.ttk.Entry(connection, textvariable=self.api_key_var, show="*")
        self.api_key_entry.grid(row=2, column=1, sticky="ew", pady=5)
        icon_button(connection, "info", self.toggle_api_key_visibility, gettext("Reveal or mask API key")).grid(row=2, column=2, padx=(6, 2), pady=5)
        icon_button(connection, "add", self.paste_api_key_from_clipboard, gettext("Paste API key")).grid(row=2, column=3, padx=(2, 0), pady=5)
        runtime.ttk.Label(connection, textvariable=self.api_key_status_var, style="Muted.TLabel").grid(
            row=3, column=1, sticky="w", pady=(1, 0)
        )
        runtime.ttk.Label(connection, textvariable=self.connection_detail_var, style="Muted.TLabel", wraplength=760).grid(
            row=4, column=1, columnspan=3, sticky="w", pady=(5, 0)
        )
        actions = runtime.ttk.Frame(connection, style="Card.TFrame")
        actions.grid(row=5, column=1, columnspan=3, sticky="ew", pady=(10, 0))
        Button(actions, text=gettext("✓  Save & Test"), command=self.save_and_test_connection, style="Primary.TButton").pack(side="left")
        icon_button(actions, "add", self.open_connection_dialog, gettext("Open protected credential editor")).pack(side="left", padx=(7, 0))
        self.revoke_button = Button(actions, text=gettext("Revoke key…"), command=self.revoke_api_key)
        self.revoke_button.pack(side="left", padx=(7, 0))
        Button(
            actions, text=gettext("Manage link…"), command=self.manage_gallery_link,
        ).pack(side="left", padx=(7, 0))
        runtime.ttk.Label(connection, textvariable=self.revoke_blocker_var, style="Muted.TLabel", wraplength=WINDOW_SUMMARY_WRAP).grid(
            row=6, column=1, columnspan=3, sticky="w", pady=(6, 0)
        )

        runtime_card = GlassCard(parent, padding=(14, 10))
        runtime_card.grid(row=1, column=0, sticky="ew", padx=6, pady=4)
        runtime_card.columnconfigure(1, weight=1)
        runtime.ttk.Label(runtime_card, text=gettext("APP & INTEGRATIONS"), style="Eyebrow.TLabel").grid(
            row=0, column=0, columnspan=3, sticky="w", pady=(0, 7)
        )
        runtime.ttk.Label(runtime_card, text=gettext("Language")).grid(
            row=1, column=0, sticky="w", pady=5,
        )
        self.interface_language_var = runtime.tk.StringVar(
            self.root, value=LANGUAGE_NAMES[self._saved_ui_language],
        )
        language_picker = runtime.ttk.Combobox(
            runtime_card, state="readonly", textvariable=self.interface_language_var,
            values=tuple(LANGUAGE_NAMES.values()),
        )
        language_picker.grid(row=1, column=1, sticky="w", padx=8, pady=5)
        language_picker.bind("<<ComboboxSelected>>", self.save_interface_language)
        self.interface_language_pending = runtime.ttk.Frame(runtime_card, style="Card.TFrame")
        self.interface_language_pending.grid(
            row=2, column=1, columnspan=2, sticky="w", padx=8,
        )
        runtime.ttk.Label(
            self.interface_language_pending,
            text=gettext("Restart to apply the selected language."),
            style="Muted.TLabel",
        ).pack(side="left")
        Button(
            self.interface_language_pending,
            text=gettext("Restart WinApp"),
            command=lambda: self.close(restart=True),
        ).pack(side="left", padx=(8, 0))
        self.refresh_interface_restart()
        runtime.ttk.Label(runtime_card, text=gettext("Server thumbnails per request")).grid(
            row=3, column=0, sticky="w", pady=5,
        )
        self.thumbnail_batch_size_var = runtime.tk.StringVar(
            self.root, value=str(self._thumbnail_batch_size),
        )
        self.thumbnail_batch_status_var = runtime.tk.StringVar(self.root, value="")
        thumbnail_batch_picker = runtime.ttk.Combobox(
            runtime_card, state="readonly", textvariable=self.thumbnail_batch_size_var,
            values=THUMBNAIL_BATCH_CHOICES, width=8,
        )
        thumbnail_batch_picker.grid(row=3, column=1, sticky="w", padx=8, pady=5)
        thumbnail_batch_picker.bind(
            "<<ComboboxSelected>>", self.save_gallery_thumbnail_batch_size,
        )
        runtime.ttk.Label(
            runtime_card, textvariable=self.thumbnail_batch_status_var,
            style="Muted.TLabel",
        ).grid(row=3, column=2, sticky="w", padx=8, pady=5)
        runtime.ttk.Label(
            runtime_card,
            text=gettext("Saves immediately. The first thumbnail request stays small."),
            style="Muted.TLabel", wraplength=WATCHER_RUNTIME_HELP_WRAP_PIXELS,
        ).grid(row=4, column=1, columnspan=2, sticky="w", padx=8)
        runtime.ttk.Label(runtime_card, textvariable=self.thumbnail_runtime_var, style="Muted.TLabel", wraplength=WINDOW_SUMMARY_WRAP).grid(
            row=5, column=0, columnspan=2, sticky="w", pady=5
        )
        Button(runtime_card, text=gettext("Repair dependencies"), command=self.repair_dependencies).grid(row=5, column=2, padx=(8, 0), pady=5)
        runtime.ttk.Label(runtime_card, text=gettext("Custom SimConnect.dll")).grid(
            row=6, column=0, sticky="w", pady=5,
        )
        runtime.ttk.Entry(runtime_card, textvariable=self.simconnect_dll_path_var).grid(row=6, column=1, sticky="ew", padx=8, pady=5)
        Button(runtime_card, text=gettext("Choose"), command=self.browse_simconnect_dll).grid(row=6, column=2, pady=5)
        runtime.ttk.Checkbutton(runtime_card, text=gettext("Keep working in the system tray when the window closes"), variable=self.close_to_tray_var).grid(
            row=7, column=1, columnspan=2, sticky="w", pady=(5, 0)
        )
        startup_switch = runtime.ttk.Checkbutton(
            runtime_card,
            text=gettext("Start with Windows (minimized to tray)"),
            variable=self.start_with_windows_var,
            command=self.save_startup_preference,
        )
        startup_switch.grid(
            row=8, column=1, columnspan=2, sticky="w", pady=(5, 0),
        )
        if not startup_supported():
            startup_switch.state(["disabled"])
        runtime.ttk.Label(
            runtime_card,
            text=gettext("Installed Windows app only. This switch saves immediately."),
            style="Muted.TLabel",
        ).grid(row=9, column=1, columnspan=2, sticky="w", pady=(3, 0))
        # Grid row indices keep the immediate option, its help, save and
        # advanced controls in that order inside the runtime preferences card.
        self._canvas_renderer_switch = runtime.ttk.Checkbutton(
            runtime_card,
            text=gettext("Experimental Canvas gallery renderer"),
            variable=self.experimental_canvas_gallery_renderer_var,
            command=self.save_canvas_renderer_preference,
        )
        self._canvas_renderer_switch.grid(
            row=10, column=1, columnspan=2, sticky="w", pady=(8, 0),
        )
        runtime.ttk.Label(
            runtime_card,
            text=(
                gettext(
                    "Use experimental virtualized Canvas rendering for photo "
                    "galleries. Requires application restart."
                )
            ),
            style="Muted.TLabel",
            wraplength=WATCHER_RUNTIME_HELP_WRAP_PIXELS,
        ).grid(row=11, column=1, columnspan=2, sticky="w", pady=(2, 0))
        Button(
            runtime_card,
            text=gettext("✓  Save settings"),
            command=self.request_settings_save,
            style="Primary.TButton",
        ).grid(row=12, column=1, sticky="w", pady=(10, 0))

        advanced_toggle = runtime.ttk.Checkbutton(
            runtime_card,
            text=gettext("Advanced import and archive settings"),
            variable=self.settings_advanced_visible_var,
            command=self.toggle_settings_advanced,
        )
        advanced_toggle.grid(
            row=13, column=0, columnspan=3, sticky="w", pady=(8, 0),
        )
        interface = GlassCard(parent, padding=(14, 10))
        # Row two is the independent interface card above advanced settings.
        interface.grid(row=2, column=0, sticky="ew", padx=6, pady=4)
        runtime.ttk.Label(
            interface, text=gettext("Interface"), style="Eyebrow.TLabel",
        ).pack(anchor="w", pady=(0, 7))
        self._gui_backend_settings = TkBackendSettings(
            interface, watcher_state.CONFIG_DIR, lambda: self.close(restart=True),
            WINDOW_SUMMARY_WRAP, True,
        )
        self._gui_backend_settings.pack(fill="x")
        advanced = GlassCard(parent, padding=(14, 10))
        self.settings_advanced_frame = advanced
        advanced.columnconfigure(1, weight=1)
        rows = [
            (gettext("Remote inventory reconnect seconds"), self.inventory_refresh_var),
            (gettext("ZIP max entries"), self.archive_max_entries_var),
            (gettext("ZIP max total uncompressed GiB"), self.archive_max_total_gib_var),
            (gettext("ZIP max single file GiB"), self.archive_max_file_gib_var),
            (gettext("ZIP max compression ratio"), self.archive_max_ratio_var),
            (gettext("Staging cleanup age hours"), self.staging_cleanup_hours_var),
        ]
        for row, (label, variable) in enumerate(rows):
            runtime.ttk.Label(advanced, text=label).grid(row=row, column=0, sticky="w", padx=(0, 14), pady=4)
            runtime.ttk.Entry(advanced, textvariable=variable, width=18).grid(row=row, column=1, sticky="w", pady=4)
        workers_row = len(rows)
        runtime.ttk.Label(advanced, text=gettext("Local thumbnail processes")).grid(row=workers_row, column=0, sticky="w", padx=(0, 14), pady=4)
        runtime.ttk.Combobox(advanced, textvariable=self.manual_thumbnail_workers_var, values=worker_choice_values(watcher_state.MAX_THUMBNAIL_WORKERS), width=10, state="readonly").grid(row=workers_row, column=1, sticky="w", pady=4)
        runtime.ttk.Label(advanced, text=gettext("Upload threads")).grid(row=workers_row + 1, column=0, sticky="w", padx=(0, 14), pady=4)
        runtime.ttk.Combobox(advanced, textvariable=self.manual_upload_workers_var, values=worker_choice_values(watcher_state.MAX_UPLOAD_WORKERS), width=10, state="readonly").grid(row=workers_row + 1, column=1, sticky="w", pady=4)
        Button(
            advanced,
            text=gettext("✓  Save settings"),
            command=self.request_settings_save,
            style="Primary.TButton",
        ).grid(row=workers_row + 2, column=0, columnspan=2, sticky="w", pady=(10, 0))
        self.toggle_settings_advanced()

    def build_ai_tab(self, parent: "tk.Misc") -> None:
        """
        Build controls for the optional AI metadata worker.

        The tab intentionally keeps the normal operator view small. The common
        workflow is enable, choose the local backend, install dependencies if
        needed, and start the worker. Low-level tuning fields stay available in
        a collapsible advanced section, but they do not dominate the UI.

        Args:
            parent (tk.Misc): Tk container receiving the AI worker controls.

        Returns:
            None: Build controls for the optional AI metadata worker.
        """
        parent.columnconfigure(0, weight=1)
        quick = GlassCard(parent, padding=(14, 10))
        quick.grid(row=0, column=0, sticky="ew", padx=6, pady=4)
        quick.columnconfigure(1, weight=1)
        runtime.ttk.Label(quick, text=gettext("AI METADATA"), style="Eyebrow.TLabel").grid(
            row=0, column=0, columnspan=3, sticky="w"
        )
        runtime.ttk.Label(
            quick,
            text=gettext("Optional, server-assigned image analysis."),
            style="Section.TLabel",
        ).grid(row=1, column=0, columnspan=3, sticky="w", pady=(3, 2))
        runtime.ttk.Label(
            quick,
            text=gettext("The gallery assigns one job at a time; this PC returns internal search metadata."),
            style="Muted.TLabel",
            wraplength=780,
        ).grid(row=2, column=0, columnspan=3, sticky="w")
        runtime.ttk.Checkbutton(
            quick,
            text=gettext("Enable AI metadata worker on this PC"),
            variable=self.ai_worker_enabled_var,
        ).grid(row=3, column=0, columnspan=3, sticky="w", pady=(11, 6))
        runtime.ttk.Label(quick, text=gettext("Backend")).grid(row=4, column=0, sticky="w", pady=5)
        runtime.ttk.OptionMenu(
            quick,
            self.ai_vision_backend_var,
            self.ai_vision_backend_var.get(),
            *ai_backend_labels().values(),
        ).grid(row=4, column=1, sticky="w", padx=8, pady=5)
        runtime.ttk.Label(quick, text=gettext("Model version")).grid(row=5, column=0, sticky="w", pady=5)
        runtime.ttk.Entry(quick, textvariable=self.ai_model_version_var, width=24).grid(
            row=5, column=1, sticky="w", padx=8, pady=5
        )
        runtime.ttk.Label(quick, textvariable=self.ai_status_var, style="Status.TLabel").grid(
            row=6, column=0, columnspan=2, sticky="w", pady=(8, 0)
        )
        runtime_row = runtime.ttk.Frame(quick, style="Card.TFrame")
        runtime_row.grid(row=7, column=0, columnspan=3, sticky="ew", pady=(10, 0))
        runtime_row.columnconfigure(0, weight=1)
        runtime.ttk.Label(
            runtime_row,
            textvariable=self.thumbnail_runtime_var,
            style="Muted.TLabel",
            wraplength=550,
        ).grid(row=0, column=0, sticky="w")
        self.semantic_ai_install_button = Button(
            runtime_row,
            text=gettext("Install local AI module"),
            command=self.repair_semantic_ai_dependencies,
        )
        self.semantic_ai_install_button.grid(row=0, column=1, sticky="e", padx=(8, 0))
        Button(
            runtime_row,
            text=gettext("Repair dependencies"),
            command=self.repair_dependencies,
        ).grid(row=0, column=2, sticky="e", padx=(6, 0))
        actions = runtime.ttk.Frame(quick, style="Card.TFrame")
        actions.grid(row=8, column=0, columnspan=3, sticky="ew", pady=(12, 0))
        Button(
            actions,
            text=gettext("▶  Start AI worker"),
            command=self.start_ai_worker,
            style="Primary.TButton",
        ).pack(side="left")
        icon_button(actions, "stop", self.stop_ai_worker, gettext("Stop AI metadata worker")).pack(
            side="left", padx=(7, 0)
        )

        advanced_toggle = runtime.ttk.Checkbutton(
            quick,
            text=gettext("Advanced AI settings"),
            variable=self.ai_advanced_visible_var,
            command=self.toggle_ai_advanced_settings,
        )
        advanced_toggle.grid(
            row=9, column=0, columnspan=3, sticky="w", pady=(8, 0),
        )

        advanced = GlassCard(parent, padding=(14, 10))
        self.ai_advanced_frame = advanced
        advanced.columnconfigure(1, weight=1)

        runtime.ttk.Label(advanced, text=gettext("Poll seconds when idle")).grid(row=0, column=0, sticky="w", padx=8, pady=5)
        runtime.ttk.Entry(advanced, textvariable=self.ai_worker_poll_var, width=12).grid(row=0, column=1, sticky="w", padx=8, pady=5)
        runtime.ttk.Label(advanced, text=gettext("Default 60. Larger values keep the server quieter."), foreground="#AABCCB").grid(row=0, column=2, sticky="w", padx=8, pady=5)

        runtime.ttk.Label(advanced, text=gettext("Lease seconds per job")).grid(row=1, column=0, sticky="w", padx=8, pady=5)
        runtime.ttk.Entry(advanced, textvariable=self.ai_worker_lease_var, width=12).grid(row=1, column=1, sticky="w", padx=8, pady=5)
        runtime.ttk.Label(advanced, text=gettext("Default 600. Heartbeats extend the lease while analysis runs."), foreground="#AABCCB").grid(row=1, column=2, sticky="w", padx=8, pady=5)

        runtime.ttk.Label(advanced, text=gettext("Model or analyzer name")).grid(row=2, column=0, sticky="w", padx=8, pady=5)
        runtime.ttk.Entry(advanced, textvariable=self.ai_model_name_var).grid(row=2, column=1, sticky="ew", padx=8, pady=5)

        runtime.ttk.Label(advanced, text=gettext("Transformers caption model")).grid(row=3, column=0, sticky="w", padx=8, pady=5)
        runtime.ttk.Entry(advanced, textvariable=self.ai_transformers_caption_model_var).grid(row=3, column=1, sticky="ew", padx=8, pady=5)
        runtime.ttk.Label(advanced, text=gettext("First use may download model files locally."), foreground="#AABCCB", wraplength=360).grid(row=3, column=2, sticky="w", padx=8, pady=5)

        runtime.ttk.Label(advanced, text=gettext("Transformers object detector")).grid(row=4, column=0, sticky="w", padx=8, pady=5)
        runtime.ttk.Entry(advanced, textvariable=self.ai_transformers_detector_model_var).grid(row=4, column=1, sticky="ew", padx=8, pady=5)
        runtime.ttk.Label(advanced, text=gettext("Zero-shot object labels such as person, bridge, guitar, house."), foreground="#AABCCB").grid(row=4, column=2, sticky="w", padx=8, pady=5)

        runtime.ttk.Label(advanced, text=gettext("Detector threshold")).grid(row=5, column=0, sticky="w", padx=8, pady=5)
        runtime.ttk.Entry(advanced, textvariable=self.ai_transformers_detection_threshold_var, width=12).grid(row=5, column=1, sticky="w", padx=8, pady=5)
        runtime.ttk.Label(advanced, text=gettext("Default 0.18. Lower sees more objects but may add noise."), foreground="#AABCCB").grid(row=5, column=2, sticky="w", padx=8, pady=5)

        runtime.ttk.Label(advanced, text=gettext("Object labels")).grid(row=6, column=0, sticky="nw", padx=8, pady=5)
        runtime.ttk.Entry(advanced, textvariable=self.ai_transformers_object_labels_var).grid(row=6, column=1, columnspan=2, sticky="ew", padx=8, pady=5)

        runtime.ttk.Label(advanced, text=gettext("Local Ollama URL")).grid(row=7, column=0, sticky="w", padx=8, pady=5)
        runtime.ttk.Entry(advanced, textvariable=self.ai_ollama_url_var).grid(row=7, column=1, sticky="ew", padx=8, pady=5)
        runtime.ttk.Label(advanced, text=gettext("Optional fallback when you intentionally run Ollama."), foreground="#AABCCB").grid(row=7, column=2, sticky="w", padx=8, pady=5)

        runtime.ttk.Label(advanced, text=gettext("Ollama vision model")).grid(row=8, column=0, sticky="w", padx=8, pady=5)
        runtime.ttk.Entry(advanced, textvariable=self.ai_ollama_model_var, width=32).grid(row=8, column=1, sticky="w", padx=8, pady=5)
        runtime.ttk.Label(advanced, text=gettext("Examples: llava:latest or llama3.2-vision:latest."), foreground="#AABCCB").grid(row=8, column=2, sticky="w", padx=8, pady=5)

        runtime.ttk.Label(advanced, text=gettext("Semantic prompt")).grid(row=9, column=0, sticky="nw", padx=8, pady=5)
        runtime.ttk.Entry(advanced, textvariable=self.ai_semantic_prompt_var).grid(row=9, column=1, columnspan=2, sticky="ew", padx=8, pady=5)

        runtime.ttk.Label(advanced, text=gettext("External analyzer command")).grid(row=10, column=0, sticky="w", padx=8, pady=5)
        runtime.ttk.Entry(advanced, textvariable=self.ai_external_command_var).grid(row=10, column=1, columnspan=2, sticky="ew", padx=8, pady=5)
        runtime.ttk.Label(
            advanced,
            text=gettext("Optional. Use {image_path}, {filename}, and {job_id}. External analyzer output is treated as untrusted JSON and validated before use. Leave blank unless you use your own local analyzer."),
            foreground="#AABCCB",
            wraplength=820,
        ).grid(row=11, column=1, columnspan=2, sticky="w", padx=8, pady=(0, 6))

        self.toggle_ai_advanced_settings()

    def toggle_ai_advanced_settings(self) -> None:
        """
        Show or hide low-level AI worker tuning controls.

        Returns:
            None: Keeps advanced AI fields collapsed until requested.
        """
        if not self.ai_advanced_frame:
            return
        if self.ai_advanced_visible_var.get():
            self.ai_advanced_frame.grid(row=2, column=0, sticky="ew", padx=6, pady=4)
        else:
            self.ai_advanced_frame.grid_remove()

    def refresh_thumbnail_controls(self) -> None:
        """
        Refresh local thumbnail availability in the manual upload tab.

        Returns:
            None: Shows the localized runtime status and available thumbnail mode.
        """
        self.thumbnail_runtime_var.set(runtime.thumbnail_runtime_status(for_display=True))
        if runtime.local_thumbnail_supported():
            self.thumbnail_check.state(["!disabled"])
        else:
            self.thumbnail_check.state(["disabled"])
            self.manual_local_thumbnails_var.set(False)

    def repair_dependencies(self) -> None:
        """
        Install WinApp dependencies into the current Python interpreter.

        Returns:
            None: Reports installation or bundled dependency availability.
        """
        if getattr(self, "updates", None) is not None and self.updates.blocked():
            return
        if getattr(runtime.sys, "frozen", False):
            ok, output = runtime.install_dependencies_for_current_runtime()
            show = runtime.messagebox.showinfo if ok else runtime.messagebox.showerror
            show(gettext("Bundled dependencies"), gettext(output))
            return
        self.write_log("Installing or repairing Python dependencies for the current runtime...")
        ok, output = runtime.install_dependencies_for_current_runtime()
        for line in output.splitlines()[-12:]:
            self.write_log(line)
        if ok:
            if not self.tray_icon:
                self.start_tray_icon()
            runtime.messagebox.showinfo(gettext("Dependency repair"), gettext("Required dependencies are available for this Python runtime."))
        else:
            runtime.messagebox.showerror(gettext("Dependency repair failed"), output[-1200:] if output else gettext("pip failed without output"))
        self.refresh_thumbnail_controls()

    def watcher_reset_blocked(self) -> bool:
        """Report a Watcher-only admission fence from confirmed or invalid state.

        Returns:
            bool: True until the pending reset finishes and its result verifies.
        """
        profile = getattr(self, '_watcher_profile', None)
        return (
            getattr(self, '_watcher_reset_running', False) is True
            or getattr(self, '_watcher_profile_invalid', False) is True
            or isinstance(profile, WatcherProfile) and profile.pending
        )

    def _save_owned_config(self, config: WatcherConfig, *,
                           first_setup: bool = False,
                           completed_work: Optional[CoordinatedWork] = None) -> WatcherConfig:
        """Save one host configuration under exclusive mode admission.

        Args:
            config (WatcherConfig): Proposed complete settings with owner token.
            first_setup (bool): True only for an explicit first settings save.
            completed_work (Optional[CoordinatedWork]): Exact server-confirmed
                revoke lifetime to exchange atomically for this config save.

        Returns:
            WatcherConfig: The accepted host object, retaining no-op identity.

        Raises:
            ModeCoordinatorError: Active work or uncertain mode blocks saving.
            OSError: The original config owner cannot persist the settings.
        """
        if not first_setup and config.to_dict() == self.config.to_dict():
            return self.config

        def save() -> watcher_state._ConfigModePort:
            """Write only through the current ConfigStore and return its port.

            Returns:
                _ConfigModePort: Mode port bound to the saved config object.
            """
            self.config_store.save(config)
            return self.config_store.mode_port(config)

        options = {'completed_work': completed_work} if completed_work is not None else {}
        self.mode_owner.save(save, first_setup=first_setup, **options)
        return config

    def capture_flight_admission(self) -> Tuple[GuiModeOwner, ModeConfigPort, str, str]:
        """Capture the exact saved legacy connection for a flight worker.

        Returns:
            Tuple[GuiModeOwner, ModeConfigPort, str, str]: GUI owner, port
                bound to sealed settings, canonical endpoint and private API
                key. The caller passes these directly to the worker only.

        Raises:
            ValueError: The saved settings cannot be captured safely.
            OSError: The ConfigStore path cannot be verified.
        """
        captured = watcher_state.capture_worker_config(self.config)
        port = self.config_store.mode_port(captured)
        return (self.mode_owner, port, watcher_state.normalize_upload_url(captured.gallery_url),
                captured.api_key)

    def watched_report_target(self) -> WatchedReportTarget | None:
        """Read the exact running Watcher's target without changing its state.

        Returns:
            WatchedReportTarget | None: Capture-owned authority for an
                independent archive upload, or None before active observation,
                during drain/review, or after upload scope becomes unavailable.
        """
        worker = self.worker
        if (worker is None or not worker.is_alive() or not worker.initial_captured
                or self._watch_start_pending or worker.drain_only
                or worker.drain_event.is_set() or worker.stop_event.is_set()
                or worker.update_pause_event.is_set() or worker._recovery_review_only
                or worker._force_finish_requested.is_set()):
            return None
        target = worker.linked_target
        if target is not None:
            if not target.session.can_upload():
                return None
            return WatchedReportTarget(
                target.title or f"{target.issuer} #{target.gallery_id}",
                linked_target=target,
            )
        url = watcher_state.normalize_upload_url(worker.config.gallery_url)
        key = worker.config.api_key.strip()
        if not (url and key and worker._gui_admission is not None):
            return None
        verified = self._verified_legacy_gallery
        if verified is not None and verified[1] == connection_binding(url, key):
            folder, title = verified[2], verified[3]
        else:
            folder, title = None, ""
        return WatchedReportTarget(
            title or folder or url, upload_url=url, api_key=key,
            gallery_folder=folder, gui_admission=worker._gui_admission,
        )

    def connection_change_allowed(
        self, config: WatcherConfig, *, show_feedback: bool = True,
        ignore_watcher_start: bool = False,
    ) -> bool:
        """Preserve captured connection ownership while accepted work is pending.

        Args:
            config (WatcherConfig): Proposed saved settings from current UI fields.
            show_feedback (bool): Whether to show refusal feedback immediately;
                background admission passes False and reports on the Tk thread.
            ignore_watcher_start (bool): Exclude the current startup owner from
                broad activity fences; defaults to False.

        Returns:
            bool: True for the same connection or an idle resolved connection.
        """
        if (
            watcher_state.normalize_upload_url(config.gallery_url)
            == watcher_state.normalize_upload_url(self.config.gallery_url)
            and config.api_key == self.config.api_key
        ):
            return True
        try:
            unresolved = bool(self.flights.pending())
            proposed_binding = connection_binding(
                watcher_state.normalize_upload_url(config.gallery_url), config.api_key,
            )
            with watcher_state.accepted_work_owner(watcher_state.CONFIG_DIR):
                # Every accepted job and binding must be reloaded strictly
                # after ownership. An orphan or damaged row blocks edits even
                # when its old binding is not the currently displayed key.
                bindings = self.flights.import_bindings.entries()
                if not self.job_store.admitted_imports_match_target(
                    bindings, proposed_binding,
                ):
                    unresolved = True
        except (OSError, ValueError, RuntimeError):
            unresolved = True
        if (self.background_work_active(
                ignore_watcher_start=ignore_watcher_start,
            ) or unresolved or self.flights.is_alive()):
            if show_feedback:
                runtime.messagebox.showwarning(
                    gettext("Connection"),
                    gettext(
                        "Finish or explicitly resolve current work before replacing "
                        "its gallery connection."
                    ),
                )
            return False
        return True

    def save_interface_language(self, _event: "tk.Event") -> None:
        """Remember a language choice for the next WinApp session.

        Args:
            _event (tk.Event): Selection event from the Settings language field.

        Returns:
            None: Persists the selection and offers a safe restart, or restores
                the last saved choice after a write failure.
        """
        selection = self.interface_language_var.get()
        previous = self._saved_ui_language
        language = next(
            (code for code, name in LANGUAGE_NAMES.items() if name == selection),
            previous,
        )
        if language == previous:
            return
        try:
            save_ui_language(watcher_state.CONFIG_DIR, language)
        except OSError:
            self.interface_language_var.set(LANGUAGE_NAMES[previous])
            runtime.messagebox.showerror(
                gettext("Settings"),
                gettext("Could not save the interface language."),
                parent=self.root,
            )
            return
        self._saved_ui_language = language
        self.refresh_interface_restart()
        if language == current_language():
            return
        if runtime.messagebox.askyesno(
            gettext("Restart WinApp"),
            gettext("The language was saved. Restart WinApp now to apply it?"),
            parent=self.root,
            yes_label=gettext("Restart now"),
            no_label=gettext("Later"),
        ):
            self.close(restart=True)

    def refresh_interface_restart(self) -> None:
        """Expose the retry action while the saved choice differs from the UI.

        Returns:
            None: Shows or hides the pending restart controls in Settings.
        """
        if self._saved_ui_language != current_language():
            self.interface_language_pending.grid()
        else:
            self.interface_language_pending.grid_remove()

    def save_gallery_thumbnail_batch_size(self, _event: "tk.Event") -> None:
        """Apply a persisted thumbnail request limit to upcoming viewer work.

        Args:
            _event (tk.Event): Settings combobox selection event.
        Returns:
            None: Retains the selected draft until its exact write is verified.
        """
        try:
            size = int(self.thumbnail_batch_size_var.get())
        except ValueError:
            return
        if getattr(self, "_thumbnail_batch_save_pending", False):
            pending_size = getattr(self, "_thumbnail_batch_pending_size", None)
            pending_cancel = getattr(self, "_thumbnail_batch_pending_cancel", None)
            if size != pending_size and isinstance(pending_cancel, Event):
                pending_cancel.set()
                self._thumbnail_batch_superseded = True
            self._thumbnail_batch_latest_size = size
            return
        if size == self._thumbnail_batch_size:
            return
        cancel = Event()
        self._thumbnail_batch_pending_size = size
        self._thumbnail_batch_pending_cancel = cancel
        self._thumbnail_batch_latest_size = size
        self._thumbnail_batch_superseded = False
        self._thumbnail_batch_release_poll_pending = False
        self.thumbnail_batch_status_var.set(gettext("Saving settings…"))
        generation = getattr(self, "_thumbnail_batch_generation", 0) + 1
        self._thumbnail_batch_generation = generation
        worker = ThumbnailBatchPreferenceWorker(
            watcher_state.CONFIG_DIR, size, cancel, self.events, generation,
        )
        self._thumbnail_batch_worker = worker
        self._thumbnail_batch_save_pending = True
        try:
            worker.start()
        except Exception:
            if not worker.withdraw_before_entry():
                return
            self._thumbnail_batch_worker = None
            self._thumbnail_batch_save_pending = False
            self._thumbnail_batch_latest_size = None
            self.thumbnail_batch_status_var.set(
                gettext("Could not save the thumbnail request size."),
            )
            resume_close = getattr(self, "_resume_deferred_close_if_ready", None)
            if callable(resume_close):
                resume_close()

    def finish_thumbnail_batch_preference(
        self, payload: dict[str, int | str],
    ) -> None:
        """Apply one current worker result or admit the latest retained draft.

        Args:
            payload (dict[str, int | str]): Worker event with generation, size
                and safe failure category.
        Returns:
            None: Updates future thumbnail work only after verified persistence.
        """
        generation = payload.get("generation")
        worker = getattr(self, "_thumbnail_batch_worker", None)
        if (not getattr(self, "_thumbnail_batch_save_pending", False)
                or generation != getattr(self, "_thumbnail_batch_generation", None)
                or not isinstance(worker, ThumbnailBatchPreferenceWorker)):
            return
        size = payload.get("size")
        if type(size) is not int or size != worker.size:
            return
        if worker.is_alive():
            if not getattr(self, "_thumbnail_batch_release_poll_pending", False):
                self._thumbnail_batch_release_poll_pending = True
                self.root.after(
                    THUMBNAIL_OWNER_RELEASE_POLL_MS,
                    lambda result=dict(payload): type(self)._poll_thumbnail_batch_release(
                        self, result,
                    ),
                )
            return
        self._thumbnail_batch_release_poll_pending = False
        failure = payload.get("failure")
        cancelled = worker.cancelled.is_set()
        superseded = getattr(self, "_thumbnail_batch_superseded", False)
        self._thumbnail_batch_worker = None
        self._thumbnail_batch_save_pending = False
        if not isinstance(failure, str):
            failure = "InvalidResult"
        if not failure:
            self._thumbnail_batch_size = size
        latest = getattr(self, "_thumbnail_batch_latest_size", size)
        if (superseded and type(latest) is int
                and latest != self._thumbnail_batch_size):
            self._thumbnail_batch_superseded = False
            self.save_gallery_thumbnail_batch_size(None)
            return
        self._thumbnail_batch_superseded = False
        self._thumbnail_batch_latest_size = None
        if failure and not cancelled:
            self.thumbnail_batch_status_var.set(
                gettext("Could not save the thumbnail request size."),
            )
        else:
            self.thumbnail_batch_status_var.set("")
        resume_close = getattr(self, "_resume_deferred_close_if_ready", None)
        if callable(resume_close):
            resume_close()

    def _poll_thumbnail_batch_release(
        self, payload: dict[str, int | str],
    ) -> None:
        """Recheck one captured result after yielding to the Tk event loop.

        Args:
            payload (dict[str, int | str]): Exact worker result awaiting release.
        Returns:
            None: Admits no replacement until the original thread is dead.
        """
        self._thumbnail_batch_release_poll_pending = False
        self.finish_thumbnail_batch_preference(payload)

    def save_startup_preference(self) -> None:
        """Save only the startup switch without blocking the Tk event loop.

        Returns:
            None: Restores the prior switch when saving is refused; after a
                verified save, applies Windows registration on a worker.
        """
        if getattr(self, "updates", None) is not None and self.updates.blocked():
            self.start_with_windows_var.set(self.config.start_with_windows)
            return
        if (self.api_key_revoke_running
                or getattr(self, '_ordinary_restart_closing', False) is True):
            self.start_with_windows_var.set(self.config.start_with_windows)
            return
        config = watcher_state.replace(
            self.config, start_with_windows=self.start_with_windows_var.get(),
        )

        def restore_saved_preference(error: str) -> None:
            """Restore the switch after its config write was refused.

            Args:
                error (str): Settings writer failure for the current request.
            Returns:
                None: Updates the switch and reports the failed settings write.
            """
            self.start_with_windows_var.set(self.config.start_with_windows)
            runtime.messagebox.showerror(
                gettext("Configuration error"), gettext(error), parent=self.root,
            )

        def reflect_saved_preference() -> None:
            """Reflect the verified settings outcome after worker completion.

            Returns:
                None: Publishes the saved switch after its serialized writer
                    completes registry synchronization.
            """
            self.start_with_windows_var.set(self.config.start_with_windows)

        admitted = self._start_settings_save(
            config, sync_startup=True, on_success=reflect_saved_preference,
            on_failure=restore_saved_preference,
        )
        if not admitted:
            self.start_with_windows_var.set(self.config.start_with_windows)

    def save_canvas_renderer_preference(self) -> None:
        """Queue a verified renderer choice for the next process start.

        Returns:
            None: Saves only this preference via the Settings owner and shows a
                restart notice after readback. A refused write restores the
                saved switch and leaves the current renderer available.
        """
        previous = self.config.experimental_canvas_gallery_renderer
        requested = self.experimental_canvas_gallery_renderer_var.get() is True
        if requested == previous:
            return
        if getattr(self, "updates", None) is not None and self.updates.blocked():
            self.experimental_canvas_gallery_renderer_var.set(previous)
            self.status_var.set(gettext(
                "Finish the active update before changing this setting.",
            ))
            return
        if self.api_key_revoke_running:
            self.experimental_canvas_gallery_renderer_var.set(previous)
            self.status_var.set(gettext(
                "Wait for API-key revocation to finish before changing this setting.",
            ))
            return
        if getattr(self, '_ordinary_restart_closing', False) is True:
            self.experimental_canvas_gallery_renderer_var.set(previous)
            return
        if getattr(self, '_settings_save_pending', False) is True:
            self.experimental_canvas_gallery_renderer_var.set(previous)
            self.status_var.set(gettext("Settings are still saving"))
            return
        switch = getattr(self, '_canvas_renderer_switch', None)
        if switch is not None:
            switch.state(['disabled'])

        def reflect_saved_choice() -> None:
            """Release the switch and display the last verified choice.

            Returns:
                None: Controls the pending preference for the next restart.
            """
            self.experimental_canvas_gallery_renderer_var.set(
                self.config.experimental_canvas_gallery_renderer,
            )
            if switch is not None and switch.winfo_exists():
                switch.state(['!disabled'])

        def confirm_saved_choice() -> None:
            """Show a passive restart hint after the exact save completes.

            Returns:
                None: Keeps the current renderer and confirms the preference.
            """
            reflect_saved_choice()
            self.write_log(
                "Experimental Canvas gallery renderer setting saved for the next restart.",
                "success",
            )
            self.status_var.set(gettext(
                "The setting was saved. Restart the application for the "
                "experimental Canvas gallery renderer to take effect.",
            ))

        def report_save_failure(error: str) -> None:
            """Show the refused renderer setting and retain its diagnostic.

            Args:
                error (str): Exact Settings worker error for this preference.
            Returns:
                None: Keeps the verified choice and permits another change.
            """
            reflect_saved_choice()
            self.write_log(error, 'warning')
            self.status_var.set(gettext("The photo renderer setting could not be saved."))

        admitted = self._start_settings_save(
            watcher_state.replace(self.config, experimental_canvas_gallery_renderer=requested),
            on_success=confirm_saved_choice, on_failure=report_save_failure,
        )
        if not admitted:
            reflect_saved_choice()

    def apply_startup_registration(self) -> None:
        """Apply registration for the older synchronous configuration entry.

        Returns:
            None: Keeps saved preferences after a registry failure and reports
                the failure; saving again retries the same desired state.
        """
        try:
            synchronize_startup(self.config.start_with_windows)
        except OSError as error:
            self._show_startup_registration_failure(str(error))

    def _show_startup_registration_failure(self, error: str) -> None:
        """Show a Windows registration failure on the Tk thread.

        Args:
            error (str): Details of the operating system's refusal.
        Returns:
            None: Leaves the saved preference intact and exposes retry guidance.
        """
        self.write_log(
            "Windows startup registration failed: " + error, "warning",
        )
        runtime.messagebox.showwarning(
            gettext("Windows startup"),
            gettext(
                "Settings were saved, but Windows startup could not be "
                "updated. Save settings again to retry.\n\n"
            ) + error,
            parent=self.root,
        )

    def request_settings_save(
        self, *, draft: Optional[WatcherConfig] = None,
        on_success: Optional[Callable[[], None]] = None,
        on_failure: Optional[Callable[[str], None]] = None,
    ) -> bool:
        """Admit the primary Settings form save without blocking Tk.

        Args:
            on_success (Optional[Callable[[], None]]): Tk continuation after
                the saved settings have been read back.
            draft (Optional[WatcherConfig]): Captured form snapshot
                by a modal editor, or None to read the primary form on Tk.
            on_failure (Optional[Callable[[str], None]]): Tk recovery while
                retaining the caller's unsaved draft.

        Returns:
            bool: True when one exact save request was admitted. The later
                completion event owns presentation and dependent actions.
        """
        if getattr(self, "updates", None) is not None and self.updates.blocked():
            return False
        if (getattr(self, '_ordinary_restart_closing', False) is True
                or getattr(self, '_settings_save_pending', False) is True):
            return False
        if self.api_key_revoke_running:
            runtime.messagebox.showwarning(
                gettext("Configuration"), gettext(
                    "Wait for API-key revocation to finish before changing connection credentials."
                ), parent=self.root,
            )
            return False
        try:
            if draft is not None and not isinstance(draft, WatcherConfig):
                raise ValueError(gettext_noop('Configuration draft is invalid.'))
            config = (
                watcher_state.replace(draft) if draft is not None
                else self.current_config()
            )
            return type(self)._start_settings_save(
                self, config, first_setup=True,
                check_connection=True, sync_startup=True,
                on_success=(on_success if on_success is not None
                            else self._settings_save_succeeded),
                on_failure=on_failure,
            )
        except Exception as exc:  # noqa: BLE001
            runtime.messagebox.showerror(
                gettext("Configuration error"), gettext(str(exc)), parent=self.root,
            )
            return False

    def _start_settings_save(
        self, config: WatcherConfig, *, first_setup: bool = False,
        check_connection: bool = False,
        sync_startup: bool = False,
        profile: Optional[WatcherProfile] = None,
        lease: Optional[WorkspaceLease] = None,
        command: Optional[Callable[[], None]] = None,
        on_success: Optional[Callable[[], None]] = None,
        on_failure: Optional[Callable[[str], None]] = None,
    ) -> bool:
        """Start one captured configuration or profile write on a worker.

        Args:
            config (WatcherConfig): Exact form result selected on Tk.
            first_setup (bool): Permit an explicit first-run config creation.
            check_connection (bool): Inspect durable accepted work before a
                primary settings write that can replace the upload connection.
            sync_startup (bool): Synchronize the saved startup choice before
                acknowledging this write, on the same serialized worker.
            profile (Optional[WatcherProfile]): Captured isolated profile write.
            lease (Optional[WorkspaceLease]): Exact lease for the isolated profile.
            command (Optional[Callable[[], None]]): Command-only operation that
                uses this physical owner without writing configuration.
            on_success (Optional[Callable[[], None]]): Tk-only success action.
            on_failure (Optional[Callable[[str], None]]): Tk-only error action.

        Returns:
            bool: True when a worker was admitted, or False when another save
                already owns this form or thread startup was refused.
        """
        if getattr(self, "_settings_save_pending", False):
            return False
        if (command is not None and (
                first_setup or check_connection or sync_startup
                or profile is not None or lease is not None)):
            return False
        generation = getattr(self, "_settings_save_generation", 0) + 1
        self._settings_save_generation = generation
        self._settings_save_pending = True
        self._settings_save_callbacks = (on_success, on_failure)
        events = self.events
        mode_owner = self.mode_owner
        config_store = self.config_store

        def save_settings() -> None:
            """Persist the captured owner and queue a terminal result.

            Returns:
                None: Performs no Tk calls and publishes one exact result.
            """
            error = None
            registration_error = None
            try:
                if command is not None:
                    command()
                elif check_connection and not self.connection_change_allowed(
                        config, show_feedback=False):
                    raise ValueError(gettext_noop(
                        "Finish or explicitly resolve current work before replacing "
                        "its gallery connection."
                    ))
                if command is None:
                    if profile is not None:
                        if lease is None:
                            raise OSError("Watcher profile is unavailable.")
                        profile.save(lease)
                    else:
                        def save_config() -> watcher_state._ConfigModePort:
                            """Write and bind the selected config in its owner.

                            Returns:
                                _ConfigModePort: Port bound to the saved config.
                            """
                            config_store.save(config)
                            return config_store.mode_port(config)

                        mode_owner.save(save_config, first_setup=first_setup)
                        if sync_startup:
                            try:
                                synchronize_startup(config.start_with_windows)
                            except OSError as exc:
                                registration_error = str(exc)
            except Exception as exc:  # noqa: BLE001
                error = str(exc) or gettext_noop("Configuration error")
            events.put({"kind": "settings_save_result", "payload": {
                "generation": generation, "config": config,
                "profile": profile, "error": error,
                "registration_error": registration_error,
                "command_only": command is not None,
            }})

        gate = watcher_state.threading.Lock()
        admission = {"entered": False, "revoked": False}

        def admitted_save() -> None:
            """Fence worker entry against a refused Thread.start call.

            Returns:
                None: Enters persistence only after recording physical entry.
            """
            with gate:
                if admission["revoked"]:
                    return
                admission["entered"] = True
            save_settings()

        try:
            thread = watcher_state.threading.Thread(
                target=admitted_save, name="PHPGallerySettingsSave", daemon=True,
            )
            self._settings_save_worker = thread
            thread.start()
        except Exception as exc:  # noqa: BLE001
            with gate:
                started = admission["entered"]
                if not started:
                    admission["revoked"] = True
            if not started:
                self._settings_save_pending = False
                self._settings_save_worker = None
                self._settings_save_callbacks = (None, None)
                if on_failure is not None:
                    on_failure(str(exc))
                else:
                    runtime.messagebox.showerror(
                        gettext("Configuration error"), gettext(str(exc)),
                        parent=self.root,
                    )
                return False
        return True

    def _request_watcher_preferences_save(
        self, config: WatcherConfig, *, on_success: Callable[[], None],
        on_failure: Callable[[str], None],
    ) -> bool:
        """Capture the correct shared or isolated Watcher settings owner.

        Args:
            config (WatcherConfig): Exact validated Watcher sheet draft.
            on_success (Callable[[], None]): Close action run only after readback.
            on_failure (Callable[[str], None]): Error action run on the Tk thread.

        Returns:
            bool: True when an asynchronous save was admitted.

        Raises:
            OSError: Update, reset or profile admission prevents a save.
        """
        updates = getattr(self, "updates", None)
        if updates is not None and updates.blocked():
            raise OSError("Wait for the update operation to finish first.")
        if type(self).watcher_reset_blocked(self):
            raise OSError("Complete the Watcher factory reset first.")
        profile = getattr(self, "_watcher_profile", None)
        if isinstance(profile, WatcherProfile):
            lease = self.flights.lease
            if lease is None:
                raise OSError("Watcher profile is unavailable.")
            values = config.to_dict()
            proposed = watcher_state.replace(profile, preferences={
                key: values[key] for key in WATCHER_PREFERENCE_TYPES
            })
            return type(self)._start_settings_save(
                self, config, profile=proposed, lease=lease,
                on_success=on_success, on_failure=on_failure,
            )
        return type(self)._start_settings_save(
            self, config, first_setup=True,
            on_success=on_success, on_failure=on_failure,
        )

    def _settings_save_succeeded(self) -> None:
        """Apply a verified primary Settings save on the Tk thread.

        Returns:
            None: Refreshes saved state after writer-owned registration.
        """
        self.write_log("Configuration saved.", "success")
        self.refresh_connection_controls()

    def finish_settings_save(
        self, payload: dict[str, int | WatcherConfig | WatcherProfile | str | None],
    ) -> None:
        """Deliver one exact save result to its owning Tk form.

        Args:
            payload (dict[str, int | WatcherConfig | WatcherProfile | str | None]):
                Queue result with generation, draft, optional profile,
                persistence error and separate registration error.

        Returns:
            None: Publishes only a current verified result and runs its callback.
        """
        generation = payload.get("generation")
        if (not getattr(self, "_settings_save_pending", False)
                or generation != getattr(self, "_settings_save_generation", None)):
            return
        self._settings_save_pending = False
        self._settings_save_worker = None
        callbacks = getattr(self, "_settings_save_callbacks", (None, None))
        self._settings_save_callbacks = (None, None)
        error = payload.get("error")
        if isinstance(error, str):
            on_failure = callbacks[1]
            if on_failure is not None:
                on_failure(error)
            else:
                runtime.messagebox.showerror(
                    gettext("Configuration error"), gettext(error), parent=self.root,
                )
            return
        config = payload.get("config")
        if payload.get("command_only") is True:
            on_success = callbacks[0]
            if on_success is not None:
                on_success()
            return
        if not isinstance(config, WatcherConfig):
            return
        if payload.get('command_only') is not True:
            profile = payload.get("profile")
            if isinstance(profile, WatcherProfile):
                self._watcher_profile = profile
            else:
                self.config = config
        registration_error = payload.get("registration_error")
        if isinstance(registration_error, str):
            self._show_startup_registration_failure(registration_error)
        on_success = callbacks[0]
        if on_success is not None:
            on_success()

    def save_config(self) -> bool:
        """
        Persist current settings to the local config file.

        Returns:
            bool: True when the configuration was saved.
        """
        if getattr(self, "updates", None) is not None and self.updates.blocked():
            return False
        if getattr(self, "_settings_save_pending", False) is True:
            return False
        if self.api_key_revoke_running:
            runtime.messagebox.showwarning(gettext("Configuration"), gettext("Wait for API-key revocation to finish before changing connection credentials."))
            return False
        try:
            config = self.current_config()
            if not self.connection_change_allowed(config):
                return False
            config = self._save_owned_config(config, first_setup=True)
            self.config = config
            self.write_log("Configuration saved.", "success")
            self.apply_startup_registration()
            self.refresh_connection_controls()
            return True
        except Exception as exc:  # noqa: BLE001
            runtime.messagebox.showerror(gettext("Configuration error"), gettext(str(exc)))
            return False

    def save_and_test_connection(self) -> None:
        """Save the Settings connection fields and test authentication.

        Returns:
            None: Saves valid values before starting the existing test worker.
        """
        self.request_settings_save(on_success=self._settings_save_then_test)

    def _remember_verified_legacy_route(
        self, label: str, title: str, *, resolved_url: str = '',
    ) -> None:
        """Present a verified gallery and save its proven route on the Settings worker.

        Args:
            label (str): Verified legacy gallery folder label.
            title (str): Verified gallery display title.
            resolved_url (str): Working endpoint from an explicit test. An
                empty value leaves the saved route as it is.

        Returns:
            None: Uses the current saved binding for presentation until a
                qualified replacement has been read back.
        """
        original = self.config
        saved_url = original.gallery_url.strip()
        saved_key = original.api_key.strip()
        canonical_url = watcher_state.normalize_upload_url(saved_url)
        draft_url = self.gallery_url_var.get().strip()
        draft_key = self.api_key_var.get().strip()
        if (not canonical_url or not saved_key or draft_key != saved_key
                or watcher_state.normalize_upload_url(draft_url) != canonical_url):
            self._verified_legacy_gallery = None
            return
        self._verified_legacy_gallery = (
            original._snapshot_token,
            connection_binding(canonical_url, saved_key), label, title,
        )
        updates = getattr(self, 'updates', None)
        verified_url = watcher_state.normalize_upload_url(resolved_url)
        if (not verified_url or resolved_url == saved_url or draft_url != saved_url
                or getattr(self, '_ordinary_restart_closing', False)
                or (updates is not None and updates.blocked())):
            return

        proposed = watcher_state.replace(original, gallery_url=resolved_url)
        follows_close = (
            getattr(self, '_deferred_close_active', False) is True
            and getattr(self, '_deferred_close_config', None) is original
            and getattr(self, '_deferred_close_save_generation', None)
            == getattr(self, '_settings_save_generation', None)
            and getattr(self, '_deferred_close_finish_identity', None) is None
            and getattr(self, '_deferred_close_watch_start_generation', None) is None
        )

        def accepted() -> None:
            """Update the corresponding form and exact presentation after readback.

            Returns:
                None: Leaves a newer unsubmitted connection draft available.
            """
            if (self.config is proposed
                    and self.gallery_url_var.get().strip() == draft_url
                    and self.api_key_var.get().strip() == draft_key):
                self.gallery_url_var.set(resolved_url)
                self._verified_legacy_gallery = (
                    proposed._snapshot_token,
                    connection_binding(verified_url, saved_key), label, title,
                )
            else:
                self._verified_legacy_gallery = None
            self.write_log('Working Gallery API route verified and saved.', 'system')
            self.refresh_connection_controls()

        def refused(error: str) -> None:
            """Record why the verified connection's optional route save failed.

            Args:
                error (str): Exact guarded Settings write error.
            Returns:
                None: Keeps the connection result and existing form available.
            """
            self.write_log('The working Gallery API route could not be saved: ' + error,
                           'warning')
            self.refresh_connection_controls()

        if self._start_settings_save(
            proposed, check_connection=True, on_success=accepted, on_failure=refused,
        ) and follows_close:
            self._deferred_close_save_generation = self._settings_save_generation

    def _settings_save_then_test(self) -> None:
        """Refresh saved settings and continue with the explicit connection test.

        Returns:
            None: Starts the existing authentication worker after save readback.
        """
        self._settings_save_succeeded()
        self.test_connection()

    def simbrief_available(self) -> bool:
        """Check whether the current game supports the shared SimBrief controls.

        Returns:
            bool: True when the existing game observer reports a flight simulator.
        """
        return self.simulator_presence.flight_detected

    def toggle_settings_advanced(self) -> None:
        """Show or hide low-level import/archive tuning settings.

        Returns:
            None: Keeps detailed settings collapsed until requested.
        """
        if self.settings_advanced_frame is None:
            return
        if self.settings_advanced_visible_var.get():
            self.settings_advanced_frame.grid(row=3, column=0, sticky="ew", padx=6, pady=4)
        else:
            self.settings_advanced_frame.grid_remove()

    def copy_api_key(self) -> None:
        """Copy the configured API key to the clipboard on explicit action.

        Returns:
            None: Copies the key or shows a warning when it is missing.
        """
        value = self.api_key_var.get().strip()
        if not value:
            runtime.messagebox.showwarning(gettext("API key"), gettext("No API key is configured."))
            return
        self.root.clipboard_clear()
        self.root.clipboard_append(value)
        self.write_log("API key copied to clipboard by explicit user action.", "system")

    def test_connection(
        self, *, saved_config: Optional[WatcherConfig] = None,
    ) -> None:
        """Refresh connection status and current gallery metadata.

        Args:
            saved_config (Optional[WatcherConfig]): Exact verified settings
                snapshot carried by an asynchronous credential-editor save.
        Returns:
            None: Starts an authenticated inventory check without uploading
                files, or reports why the request cannot start.
        """
        if getattr(self, "updates", None) is not None and self.updates.blocked():
            return
        if self.linking_manager.linked_upload_mode_selected():
            runtime.messagebox.showinfo(
                gettext('Connection'),
                gettext(
                    "This tests the saved API key. Select the API-key connection "
                    "explicitly before running this test."
                ),
            )
            return
        if self.api_key_revoke_running:
            runtime.messagebox.showwarning(gettext("Connection"), gettext("Wait for API-key revocation to finish before testing the connection."))
            return
        if self.connection_test_running:
            return
        upload_url = watcher_state.normalize_upload_url(
            saved_config.gallery_url if saved_config is not None
            else self.gallery_url_var.get(),
        )
        api_key = (
            saved_config.api_key.strip() if saved_config is not None
            else self.api_key_var.get().strip()
        )
        if not upload_url:
            runtime.messagebox.showerror(gettext("Connection"), gettext("Enter a valid HTTP or HTTPS Gallery URL/endpoint."))
            return
        if not api_key:
            runtime.messagebox.showerror(gettext("Connection"), gettext("Enter an API key before testing the connection."))
            return
        try:
            if saved_config is None:
                current = self.current_config()
                if current.to_dict() != self.config.to_dict():
                    raise ValueError('Save the current settings before testing the connection.')
            else:
                current = saved_config
                if current is not self.config:
                    raise ValueError(gettext_noop(
                        'Saved connection changed before the test could start.',
                    ))
            captured = watcher_state.capture_worker_config(current)
            config_port = self.config_store.mode_port(captured)
        except (ValueError, OSError) as exc:
            runtime.messagebox.showerror(gettext('Connection'), gettext(str(exc)))
            return
        self.connection_test_running = True
        type(self)._publish_connection_text(self, "status", gettext_noop("Testing"))
        type(self)._publish_connection_text(
            self, "detail", gettext_noop(
                "Checking endpoint and API-key authorization without uploading media..."
            ),
        )
        self.refresh_revoke_button_state()

        def tester() -> None:
            """Read current gallery metadata without blocking Tkinter.

            Returns:
                None: Enqueues connection metadata or a connection error.
            """
            try:
                with self.mode_owner.acquire('legacy', config_port) as work:
                    payload, resolved_url = post_json_resolved(
                        upload_url, api_key,
                        {"action": "inventory", "files": [], "deep_check": False},
                        timeout_seconds=20.0, before_request=work.checkpoint,
                    )
                label = str(payload.get("gallery_folder", "") or payload.get("gallery", "") or "gallery").strip()
                self.events.put({"kind": "connection_ready", "payload": {
                    "gallery_label": label,
                    "gallery_title": str(payload.get("gallery_title", "") or "").strip(),
                    "normalized_url": resolved_url,
                    "explicit_test": True,
                    "config_generation": captured._snapshot_token,
                }})
            except Exception as exc:  # noqa: BLE001
                self.events.put({"kind": "connection_error", "payload": {
                    "message": str(exc), "normalized_url": upload_url,
                    "explicit_test": True,
                    "config_generation": captured._snapshot_token,
                }})

        watcher_state.threading.Thread(target=tester, name="PHPGalleryConnectionTest", daemon=True).start()
