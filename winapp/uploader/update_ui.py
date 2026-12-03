# Project: PHP Gallery
# Module Type: Windows Tooling
# Purpose: Coordinate the self-update interface and external installer handoff.
# Responsibilities:
#   - Keep update scheduling separate from gallery credentials and saved settings.
#   - Stop new work before installer handoff and wait without blocking Tk.
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/update_ui.py
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Tk update coordinator; network and installer mechanics have separate owners."""

import json
import math
import os
from collections import deque
from pathlib import Path
import queue
from dataclasses import asdict
import sys
import subprocess
import threading
import time
from typing import Callable, Optional, Protocol, cast

import tkinter as tk
from tkinter import ttk

from uploader import self_update, update_helper
from uploader.ui_theme import Button
from uploader.localization import gettext, gettext_noop
from uploader.state_store import atomic_write_json
from uploader.ui_shell import EmbeddedWindow
from uploader.self_update import (
    InstallGate,
    ReleaseAsset,
    UpdateCancelled,
    UpdateDiagnostic,
    UpdateError,
    capture_update_diagnostics,
    format_update_diagnostic,
    report_update_diagnostic,
)

class UpdateApplication(Protocol):
    """Minimal host interface, with worker fields inspected only for shutdown."""
    root: "tk.Tk"
    exiting: bool
    tray_thread: Optional[threading.Thread]
    ai_worker_stop_requested: bool

    def write_log(self, message: str, level: str = "info") -> None:
        """Append a user-visible status message.

        Args:
            message (str): Status text or source-language diagnostic.
            level (str): Severity label used by the application log.

        Returns:
            None: Appends the message to the application log.
        """
        ...

    def stop_tray_icon(self) -> None:
        """Remove the tray icon before complete process shutdown.

        Returns:
            None: Stops the tray icon when one is active.
        """
        ...

    def open_local_path(self, path: Path) -> None:
        """Open an explicitly selected installer using the Windows shell.

        Args:
            path (Path): Installer path selected by the user.

        Returns:
            None: Requests that the operating system open the selected path.
        """
        ...

    def close(self, *, for_update: bool = False) -> None:
        """Close the application, immediately after verified update handoff.

        Args:
            for_update (bool): Terminate the app after helper readiness when True.
        Returns:
            None: Closes normally or exits the process for installation.
        """
        ...

    def set_update_available(self, version: Optional[str]) -> None:
        """Persist the visible version indicator, or clear it after a clean check.

        Args:
            version (Optional[str]): Offered release version, or None to clear.
        Returns:
            None: Updates the application's persistent header and tray state.
        """
        ...

    def prepare_update_checkpoint(self, target_version: str) -> None:
        """Pause new dispatch without interrupting a returning upload.

        Args:
            target_version (str): Verified installer version selected by the user.

        Returns:
            None: Captures existing work and requests a safe pause without
                touching Tk controls.
        """
        ...

    def wait_for_update_checkpoint(self) -> None:
        """Wait off Tk for acknowledged work and durable continuation state.

        Returns:
            None: Existing workers released ownership and state is durable.
        """
        ...

    def bind_update_checkpoint(self, ticket: Path) -> None:
        """Bind the saved continuation to the helper that owns this update.

        Args:
            ticket (Path): Already validated private helper ticket.

        Returns:
            None: Publishes the helper nonce before installation can proceed.
        """
        ...

    def cancel_update_checkpoint(self) -> None:
        """Resume the same safe paused capture after a handoff failure.

        Returns:
            None: Restores work or leaves its concrete recovery reason visible.
        """
        ...


# Purpose: Throttle automatic updater checks between completed attempts.
# Type: int. Units: seconds. Scope: persisted automatic update-check schedule.
# Consumers: check_due and UpdateController. Rationale: retain hourly checks
# while allowing manual checks to run without the automatic cadence gate.
UPDATE_CHECK_INTERVAL_SECONDS = 3600
# Purpose: Retain enough recent updater phase boundaries to locate a failure.
# Type: int. Units: diagnostic events. Scope: one UpdateController lifetime.
# Consumers: UpdateController._diagnostic_recent.
# Rationale: Keep copied support data useful while bounding memory and output.
UPDATE_DIAGNOSTIC_RECENT_LIMIT = 24
# Purpose: Bound how many persisted state bytes are read before cache validation.
# Type: int. Units: bytes. Scope: one updater state file.
# Consumers: read_update_state.
# Rationale: Preserve the existing 16 KiB metadata cap against malformed local data.
UPDATE_STATE_MAX_BYTES = 16384

# Purpose: Fit the update status, progress and controls into a centered card.
# Type: tuple[int, int]. Units: Tk pixels. Scope: one update dialog.
# Consumers: UpdateController.show.
# Rationale: 620 by 250 fits the translated installer handoff and action row.
_UPDATE_DIALOG_SIZE = (620, 250)


def read_update_state(state_path: Path) -> dict[str, object]:
    """Read a bounded cache object without allowing oversized local state input.

    Args:
        state_path (Path): Path to the updater's persisted metadata object.
    Returns:
        dict[str, object]: JSON object whose known fields are `last_check` (number
            or numeric string), `version` (string), and `available` (None or a
            mapping with ReleaseAsset fields `version`, `name`, `download_url`,
            `size`, `sha256`, `asset_id`, and `release_id`). Additional fields,
            when present, contain JSON null, boolean, number, string, list, or map.
    """
    with state_path.open("rb") as stream:
        data = stream.read(UPDATE_STATE_MAX_BYTES + 1)
    if len(data) > UPDATE_STATE_MAX_BYTES:
        raise ValueError("Update state exceeds its size limit.")
    payload = json.loads(data)
    if not isinstance(payload, dict):
        raise ValueError("Invalid update state.")
    return payload


def check_due(state_path: Path, now: float) -> bool:
    """Only automatic checks are throttled; malformed or nonfinite state recovers.

    Args:
        state_path (Path): Persisted updater state file to inspect.
        now (float): Current Unix timestamp in seconds.

    Returns:
        bool: True when a check is due or stored state cannot be trusted.
    """
    try:
        previous = float(read_update_state(state_path)["last_check"])
        return not math.isfinite(previous) or now < previous or now - previous >= UPDATE_CHECK_INTERVAL_SECONDS
    except (OSError, ValueError, TypeError, KeyError):
        return True


class UpdateController:
    """Own all Tk-facing transitions; workers communicate exclusively by queue."""

    def __init__(self, app: UpdateApplication, version: str) -> None:
        """Attach background phase scheduling to an existing Tk application.

        Args:
            app (UpdateApplication): Host UI, callbacks, and shutdown state owner.
            version (str): Current uploader version used for release validation.
        Returns:
            None: Initializes worker coordination and schedules Tk polling.
        """
        self.app = app
        self.root = app.root
        self.version = version
        self.gate = InstallGate()
        self.events: "queue.Queue[tuple[str, object]]" = queue.Queue()
        self.cancel = threading.Event()
        self.busy = False
        self.close_pending = False
        self.auto_install = False
        self.check_result_pending = False
        self.asset: Optional[ReleaseAsset] = None
        self.installer: Optional[Path] = None
        self.window: Optional[EmbeddedWindow] = None
        self.worker: Optional[threading.Thread] = None
        self._diagnostic_phase = 'update'
        self._diagnostic_latest: UpdateDiagnostic | None = None
        self._diagnostic_last_failure: UpdateDiagnostic | None = None
        self._checkpoint_prepare_started = False
        self._preparing_indicator_active = False
        self._diagnostic_recent: deque[UpdateDiagnostic] = deque(
            maxlen=UPDATE_DIAGNOSTIC_RECENT_LIMIT,
        )
        local = Path(os.environ.get("LOCALAPPDATA", str(Path.home() / "AppData" / "Local")))
        self.state_path = local / "PHPGalleryUploader" / "updates" / "state.json"
        try:
            previous = read_update_state(self.state_path).get('version', '')
            self.previous_version = previous if isinstance(previous, str) else ''
        except (OSError, ValueError, TypeError):
            self.previous_version = ''
        self.root.after(200, self.poll)
        self.cached_offer_loaded = False
        self.root.after(1500, self.automatic_check)

    def automatic_check(self) -> None:
        """Restore a verified cached offer, then check at startup and hourly.

        Returns:
            None: Restores or schedules updater state and its next cadence callback.
        """
        if self.app.exiting or self.close_pending:
            return
        if not self.cached_offer_loaded and not self.busy and not self.gate.active:
            self.restore_cached_offer()
        self.check(automatic=True)
        self.root.after(60000, self.automatic_check)

    def restore_cached_offer(self) -> None:
        """Restore only a cached offer that passes the current release validator.

        Returns:
            None: Publishes a verified current-version offer or clears stale state.
        """
        if self.busy or self.gate.active:
            return
        self.cached_offer_loaded = True
        try:
            payload = read_update_state(self.state_path)
        except (OSError, ValueError, TypeError):
            return
        if payload.get("version") != self.version:
            if payload.get("available") is not None:
                try:
                    atomic_write_json(self.state_path, {
                        "last_check": payload.get("last_check"),
                        "version": self.version,
                        "available": None,
                    })
                except OSError:
                    pass
            self.asset = None
            self.app.set_update_available(None)
            return
        available = payload.get("available")
        if available is None:
            self.asset = None
            self.app.set_update_available(None)
            return
        try:
            asset = self_update.validated_release_asset(available, self.version)
        except (ValueError, TypeError, KeyError, RuntimeError):
            self.asset = None
            self.app.set_update_available(None)
            return
        self.asset = asset
        self.app.set_update_available(asset.version)
        if self.window is not None:
            self._restore_notice_state()

    def request_close(self) -> bool:
        """Decide whether shutdown may proceed or must wait for updater work.

        Returns:
            bool: True when shutdown must wait or installation is gated; otherwise
                False so the caller can continue its remaining shutdown checks.
                This decision does not change the update indicator.
        """
        if self.gate.active:
            self.show()
            return True
        if self.busy:
            self.cancel.set()
            self.close_pending = True
            self.set_status(gettext_noop("Closing after the update operation stops..."))
            return True
        return False

    def blocked(self) -> bool:
        """Check whether update preparation has paused new work.

        Returns:
            bool: True and logs a notice during preparation, otherwise False.
        """
        if not self.gate.active:
            return False
        self.app.write_log("Update is preparing installation; new work is paused.", "system")
        return True

    def show(self) -> None:
        """Show a reusable centered update card while background work continues.

        Returns:
            None: Raises the existing card or creates its status and controls.
        """
        if self.window is not None and self.window.winfo_exists():
            self.window.deiconify()
            self.window.lift()
            return
        self.window = EmbeddedWindow(self.root, size=_UPDATE_DIALOG_SIZE)
        self.window.withdraw()
        self.window.title(gettext("PHP Gallery Uploader updates"))
        self.window.protocol("WM_DELETE_WINDOW", self.later)
        self.status = tk.StringVar(value=gettext("Checking for updates..."))
        body = ttk.Frame(self.window, padding=(18, 8), style="Card.TFrame")
        body.pack(fill="both", expand=True)
        status_label = ttk.Label(
            body,
            textvariable=self.status,
            style="Card.TLabel",
            justify="left",
            anchor="nw",
        )
        status_label.pack(fill="both", expand=True, pady=(0, 8))
        wrap_width: int | None = None

        def fit_status(event: tk.Event) -> None:
            """Wrap the message on actual width changes within the card.

            Args:
                event (tk.Event): Configure event for the status label.
            Returns:
                None: Repeated height-only events leave wrapping unchanged.
            """
            nonlocal wrap_width
            if event.width != wrap_width:
                status_label.configure(wraplength=event.width)
                wrap_width = event.width

        status_label.bind("<Configure>", fit_status, add="+")
        self.progress = ttk.Progressbar(
            body, style="Progress.Horizontal.TProgressbar", maximum=100,
        )
        self.progress.pack(fill="x", pady=8)
        buttons = ttk.Frame(body, style="Card.TFrame")
        buttons.pack(anchor="e", pady=(8, 0))
        self.action = Button(
            buttons,
            text=gettext("Update"),
            command=self.download,
            state="disabled",
            style="Primary.TButton",
        )
        self.action.pack(side="left", padx=5)
        self.cancel_button = Button(buttons, text=gettext("Cancel download"), command=self.cancel.set, state="disabled")
        self.cancel_button.pack(side="left", padx=5)
        Button(buttons, text=gettext("Later"), command=self.later).pack(side="left", padx=5)
        self._restore_notice_state()
        self.window.deiconify()

    def _restore_notice_state(self) -> None:
        """Render persisted offer, installer, or installation-gate state in a new notice.

        Returns:
            None: Enables only the action supported by the restored coordinator state.
        """
        if self.status is None or self.action is None:
            return
        if self.gate.active:
            self.status.set(gettext("Preparing installation: stopping new work and waiting for active operations..."))
            self.action.configure(state="disabled")
            return
        if self.busy:
            self.status.set(gettext("An update operation is still in progress."))
            self.action.configure(state="disabled")
            return
        if self.installer is not None:
            if getattr(sys, "frozen", False):
                self.status.set(
                    gettext(
                        "Installer verified.\n"
                        "Update closes, installs and restarts the app."
                    )
                )
                self.action.configure(state="normal", text=gettext("Update"), command=self.install)
            else:
                self.status.set(gettext("Installer verified. Open installer starts manual installation; this source application remains open."))
                self.action.configure(state="normal", text=gettext("Open installer"), command=self.install)
            return
        if self.asset is not None:
            self.status.set(self._offer_status())
            self.action.configure(state="normal", text=gettext("Update"), command=self.download)

    def _offer_status(self, *, for_display: bool = True) -> str:
        """Build the mode-specific text for a validated available release.

        Args:
            for_display (bool): Apply the app locale when rendering an offer.

        Returns:
            str: Localized offer caption or stable diagnostic text.
        """
        if getattr(sys, "frozen", False):
            message = gettext_noop(
                "Version {version} is available (installed: {current}). "
                "Update downloads and verifies Setup, closes this app "
                "and restarts it after installation. Windows may request administrator approval."
            )
        else:
            message = gettext_noop(
                "Version {version} is available (current: {current}). "
                "Update downloads and verifies Setup for manual installation; this source "
                "folder remains intact."
            )
        return (gettext(message) if for_display else message).format(
            version=self.asset.version, current=self.version,
        )

    def open_updates(self) -> None:
        """Open current updater state or start a manual check when idle.

        Returns:
            None: Displays existing progress/offer or schedules one manual check.
        """
        self.show()
        if (self.busy or self.asset is not None or self.installer is not None
                or self.gate.active):
            return
        self.check(automatic=False)

    def later(self) -> None:
        """Hide the notice; a running download remains cancellable when reopened.

        Returns:
            None: Withdraws the updater notice when its window exists.
        """
        if self.window is not None:
            self.window.withdraw()

    def set_status(self, message: str, **fields: str) -> None:
        """Localize the notice while logging the corresponding stable detail.

        Args:
            message (str): Source-language status template or opaque detail.
            **fields (str): Named values interpolated into both representations.

        Returns:
            None: Updates the notice and submits the source text to the log.
        """
        if self.window is not None:
            caption = gettext(message)
            self.status.set(caption.format_map(fields) if fields else caption)
        self.app.write_log(message.format_map(fields) if fields else message, "system")

    def _queue_diagnostic(
        self, phase: str, stage: str, outcome: str, *,
        category: str | None = None, error: BaseException | None = None,
        source: str,
    ) -> None:
        """Queue one safe diagnostic for a failure observed on the Tk thread.

        Args:
            phase (str): Fixed updater operation label.
            stage (str): Fixed owner step label.
            outcome (str): Fixed result such as failed or cancelled.
            category (str | None): Fixed safe category, when known.
            error (BaseException | None): Exception classified without text.
            source (str): Fixed owner method label.

        Returns:
            None: The ordinary poller receives an immutable safe event.
        """
        started = time.monotonic()
        with capture_update_diagnostics(
            lambda diagnostic: self.events.put(('diagnostic', diagnostic)),
        ):
            report_update_diagnostic(
                phase, stage, 'local', 'local', outcome,
                category=category, error=error, source=source, started=started,
            )

    def _retain_diagnostic(self, diagnostic: UpdateDiagnostic) -> None:
        """Keep bounded safe updater evidence for the copy-diagnostics action.

        Args:
            diagnostic (UpdateDiagnostic): Already sanitized immutable phase data.

        Returns:
            None: Latest, last failed, and recent events are retained in memory.
        """
        recent = getattr(self, '_diagnostic_recent', None)
        if not isinstance(recent, deque):
            recent = deque(maxlen=UPDATE_DIAGNOSTIC_RECENT_LIMIT)
            self._diagnostic_recent = recent
        self._diagnostic_latest = diagnostic
        recent.append(diagnostic)
        if diagnostic.outcome == 'failed':
            self._diagnostic_last_failure = diagnostic

    def diagnostics_snapshot(self) -> str:
        """Return bounded updater history without URLs, paths, or exception text.

        Returns:
            str: Latest event, last failure, and recent sanitized phase events;
                an empty-history message when no updater event has occurred.
        """
        latest = getattr(self, '_diagnostic_latest', None)
        if latest is None:
            return 'No updater diagnostic event recorded.'
        last_failure = getattr(self, '_diagnostic_last_failure', None)
        recent = tuple(getattr(self, '_diagnostic_recent', ()))
        lines = ['Latest: ' + format_update_diagnostic(latest)]
        if last_failure is not None:
            lines.append(
                'Last failure: ' + format_update_diagnostic(last_failure),
            )
        lines.append('Recent phases:')
        lines.extend(
            '  ' + format_update_diagnostic(item) for item in recent
        )
        return '\n'.join(lines)

    def run_worker(self, operation: Callable[[], None]) -> None:
        """Run one updater phase off Tk and queue safe diagnostics.

        Args:
            operation (Callable[[], None]): Existing updater operation executed
                by a daemon worker without direct Tk calls.

        Returns:
            None: Queues bounded diagnostics and completion, including failure
                before worker admission. The Tk poller also terminalizes a
                physically ended worker that published no result.
        """
        self.busy = True
        # The target and failed-start path compete only for entry, never for
        # a lock covering updater I/O, continuation or result delivery.
        admission_lock = threading.Lock()
        entered = False
        rejected = False

        def run() -> None:
            """Capture one admitted operation's diagnostics and terminal result.

            Returns:
                None: Queues all events for the Tk poller, or ignores a late
                    target whose entry was already withdrawn.
            """
            nonlocal entered
            with admission_lock:
                if rejected:
                    return
                entered = True
            phase = getattr(self, '_diagnostic_phase', 'update')
            started = time.monotonic()
            with capture_update_diagnostics(
                lambda diagnostic: self.events.put(('diagnostic', diagnostic)),
            ):
                report_update_diagnostic(
                    phase, 'worker_operation', 'local', 'local', 'started',
                    source='update_ui.UpdateController.run_worker',
                    started=started,
                )
                try:
                    operation()
                except Exception as exc:
                    cancelled = isinstance(exc, UpdateCancelled)
                    download_timed_out = isinstance(exc, self_update.InstallerDownloadTimedOut)
                    report_update_diagnostic(
                        phase, 'worker_operation', 'local', 'local',
                        'cancelled' if cancelled else 'failed',
                        category=(
                            'cancelled' if cancelled else 'timeout' if download_timed_out else
                            'transport_failure' if phase in {'discovery', 'download'}
                            and type(exc) not in {UpdateError, UpdateCancelled} else None
                        ),
                        error=exc,
                        source='update_ui.UpdateController.run_worker',
                        started=started,
                    )
                    message = (
                        str(exc) if type(exc) in {UpdateError, UpdateCancelled}
                        else 'Update operation failed. See diagnostics.'
                    )
                    if download_timed_out:
                        self.events.put(('download_timed_out', None))
                    else:
                        self.events.put(('error', message))
                except BaseException as exc:
                    # A worker-thread SystemExit or other BaseException must
                    # still produce a failed terminal, without escaping into
                    # Tk's auto-install continuation.
                    report_update_diagnostic(
                        phase, 'worker_operation', 'local', 'local', 'failed',
                        error=exc,
                        source='update_ui.UpdateController.run_worker',
                        started=started,
                    )
                    self.events.put((
                        'error', 'Update operation failed. See diagnostics.',
                    ))
                else:
                    report_update_diagnostic(
                        phase, 'worker_operation', 'local', 'local', 'succeeded',
                        source='update_ui.UpdateController.run_worker',
                        started=started,
                    )
                finally:
                    self.events.put(('done', None))
        worker: threading.Thread | None = None
        self.worker = None
        try:
            worker = threading.Thread(
                target=run, name="PHPGalleryUpdate", daemon=True,
            )
            self.worker = worker
            worker.start()
        except Exception as exc:
            with admission_lock:
                admitted = entered
                if not admitted:
                    rejected = True
            self._queue_diagnostic(
                getattr(self, '_diagnostic_phase', 'update'),
                'worker_start', 'failed', error=exc,
                source='update_ui.UpdateController.run_worker',
            )
            # The target's own entry is the witness, not Thread.ident or
            # is_alive(). Only an admitted target owns its terminal result.
            if admitted:
                return
            self.worker = None
            self.auto_install = False
            # No operation was admitted. Reuse the ordered Tk error/cleanup
            # and completion path, including any prepared continuation.
            self.events.put(('error', 'Update operation failed. See diagnostics.'))
            self.events.put(('done', None))

    def check(self, automatic: bool = False) -> None:
        """Throttle automatic checks and preserve cached offers until success.

        Args:
            automatic (bool): Whether the hourly cadence may suppress this check.
        Returns:
            None: Schedules a network check or leaves current state unchanged.
        """
        if self.app.exiting or self.close_pending or self.gate.active:
            return
        if not automatic:
            self.show()
        if self.busy:
            return
        now = time.time()
        if automatic and not check_due(self.state_path, now):
            if self.cached_offer_loaded:
                return
            self.cached_offer_loaded = True
            try:
                payload = read_update_state(self.state_path)
                if payload.get("version") == self.version and payload.get("available"):
                    self.events.put(("checked", self_update.validated_release_asset(payload["available"], self.version)))
            except (OSError, ValueError, TypeError, KeyError, RuntimeError):
                pass
            return
        previous_installer = self.installer
        self._diagnostic_phase = 'discovery'
        if self.window is not None:
            if self.asset is None and self.installer is None:
                self.action.configure(state="disabled", text=gettext("Update"), command=self.download)
        def work() -> None:
            """Reserve the attempt and replace cache only after a successful check.

            Returns:
                None: Queues a validated offer/no-offer result after successful I/O.
            """
            try:
                previous_state = read_update_state(self.state_path)
            except (OSError, ValueError, TypeError):
                previous_state = {}
            reserved_state = dict(previous_state)
            reserved_state["last_check"] = now
            atomic_write_json(self.state_path, reserved_state)
            asset = self_update.find_update(self.version)
            atomic_write_json(self.state_path, {"last_check": now, "version": self.version, "available": asdict(asset) if asset else None})
            if previous_installer is not None:
                try:
                    self_update.retire_download_session(previous_installer.parent, self.state_path.parent)
                except (OSError, RuntimeError) as exc:
                    # Updater-owned housekeeping cannot revoke a validated check;
                    # refusing unsafe cleanup preserves unknown bytes in the session.
                    self._queue_diagnostic(
                        'cleanup', 'previous_installer_cleanup', 'failed',
                        category='cleanup_refused', error=exc,
                        source='update_ui.UpdateController.check',
                    )
                    self.events.put(("cleanup_warning", None))
            self.events.put(("checked", asset))
        self.run_worker(work)

    def download(self) -> None:
        """Download in a worker while upload workers remain active.

        Returns:
            None: Schedules the download and verification phase, or leaves the
                current offer unchanged when another operation owns the gate.
        """
        if self.busy or self.asset is None or self.gate.active:
            return
        self.cancel.clear()
        self.action.configure(state="disabled")
        self.cancel_button.configure(state="normal")
        self.set_status(gettext_noop("Downloading installer..."))
        self._diagnostic_phase = 'download'
        asset = self.asset
        def work() -> None:
            """Own a local download session and retire it after failure.

            Returns:
                None: Queues a verified installer or re-raises the primary
                    download failure after best-effort safe cleanup.
            """
            self_update.cleanup_old_download_sessions(self.state_path.parent, time.time())
            directory = self_update.create_download_session(self.state_path.parent)
            def progress(done: int, total: int) -> None:
                """Queue actual streamed byte progress without touching Tk.

                Args:
                    done (int): Bytes written and hashed so far.
                    total (int): Published installer size in bytes.

                Returns:
                    None: Appends a progress event for the Tk poller.
                """
                self.events.put(("progress", (done, total)))
            try:
                path = self_update.download_update(asset, directory, progress, self.cancel)
                self.events.put(("verifying", None))
                self_update.verify_installer(path, asset)
                if self.cancel.is_set():
                    raise UpdateCancelled("Update download canceled before installation.")
                self.events.put(("downloaded", path))
            except Exception:
                try:
                    self_update.retire_download_session(directory, self.state_path.parent)
                except (OSError, RuntimeError) as cleanup_error:
                    self._queue_diagnostic(
                        'cleanup', 'download_session_cleanup', 'failed',
                        category='cleanup_refused', error=cleanup_error,
                        source='update_ui.UpdateController.download',
                    )
                raise
        self.run_worker(work)

    def install(self) -> None:
        """Admit background preparation before handing off the verified installer.

        Returns:
            None: Starts the bounded checkpoint/helper handoff, postpones
                unsafe work, or schedules the verified installer to open manually.
                An ordinary exit already draining workers retains admission.
        """
        if (getattr(self.app, 'exiting', False) is True or self.busy
                or self.installer is None or self.asset is None or self.gate.active):
            return
        self._checkpoint_prepare_started = False
        self.gate.begin()
        self.action.configure(state="disabled")
        self._set_preparing_indicator(True)
        self.set_status(gettext_noop("Finishing current uploads and saving Watcher state…"))
        self._diagnostic_phase = 'handoff'
        self.run_worker(self.prepare_handoff)

    def _set_preparing_indicator(self, active: bool) -> None:
        """Animate only while the verified installer handoff is preparing.

        Args:
            active (bool): Whether the existing native progress bar should
                show indeterminate checkpoint and helper preparation.
        Returns:
            None: Restores the existing determinate download presentation when
                preparation reaches a failure, fallback or terminal result.
        """
        progress = getattr(self, 'progress', None)
        if progress is None:
            self._preparing_indicator_active = False
            return
        if active:
            progress.configure(mode='indeterminate', value=0)
            progress.start()
            self._preparing_indicator_active = True
            return
        if not getattr(self, '_preparing_indicator_active', False):
            return
        progress.stop()
        progress.configure(mode='determinate', value=0)
        self._preparing_indicator_active = False

    def prepare_handoff(self) -> None:
        """Prepare the exact Watcher checkpoint before the existing handoff.

        Returns:
            None: Queues GUI presentation of the accepted pause, then waits for
                actual owner drain before helper staging and launch.
        """
        try:
            self._run_handoff_step(
                'installed_identity', update_helper.installed_identity,
            )
        except (OSError, RuntimeError):
            self.events.put(('source_mode_installer', self.installer))
            return
        self._checkpoint_prepare_started = True
        self._run_handoff_step(
            'checkpoint_prepare',
            lambda: self.app.prepare_update_checkpoint(self.asset.version),
        )
        self.events.put(('checkpoint_prepared', None))
        self.handoff()

    def handoff(self) -> None:
        """Checkpoint accepted work before the helper may install or exit.

        Returns:
            None: Queues helper readiness only after a durable exact-session
                checkpoint and its helper binding; errors retain the app.
        """
        self._run_handoff_step(
            'checkpoint_wait', self.app.wait_for_update_checkpoint,
        )
        ticket = cast(
            Path,
            self._run_handoff_step(
                'helper_prepare',
                lambda: update_helper.prepare_helper(
                    self.installer, self.asset.version, self.asset.sha256,
                    self.asset.size,
                ),
            ),
        )
        self._run_handoff_step(
            'helper_bind', lambda: self.app.bind_update_checkpoint(ticket),
        )
        self._run_handoff_step('helper_launch', lambda: update_helper.launch_helper(ticket))
        if self.installer is not None:
            try:
                self_update.retire_download_session(self.installer.parent, self.state_path.parent)
            except (OSError, RuntimeError) as exc:
                # A refused cleanup never revokes an already-ready helper handoff.
                self._queue_diagnostic(
                    'cleanup', 'download_session_cleanup', 'failed',
                    category='cleanup_refused', error=exc,
                    source='update_ui.UpdateController.handoff',
                )
        self.events.put(("handoff_ready", None))

    def _run_handoff_step(
        self, stage: str,
        operation: Callable[[], Path | subprocess.Popen[bytes] | None],
    ) -> Path | subprocess.Popen[bytes] | None:
        """Run one fixed helper handoff step with measured safe diagnostics.

        Args:
            stage (str): Fixed handoff stage from the controller's allowlist.
            operation (Callable[[], Path | subprocess.Popen[bytes] | None]):
                Existing step callback; preparation returns its ticket path,
                launch returns a byte-stream subprocess, and wait/bind return
                None.

        Returns:
            Path | subprocess.Popen[bytes] | None: The callback's actual result,
                preserving its original return value.

        Raises:
            Exception: Re-raises the operation failure after queuing safe facts.
        """
        return self_update.run_update_handoff_step(
            stage, operation, source='update_ui.UpdateController.handoff',
        )

    def _present_download_progress(self, done: int, total: int) -> None:
        """Publish the newest byte count for one contiguous progress burst.

        Args:
            done (int): Bytes written and hashed by the updater.
            total (int): Published installer size in bytes.
        Returns:
            None: Updates changed display values on the existing card.
        """
        percent = 100 * done / total if total else 0  # Standard percentage scale.
        if percent != float(self.progress["value"]):
            self.progress["value"] = percent
        caption = gettext(
            "Downloading installer: {done:,} / {total:,} bytes",
        ).format(done=done, total=total)
        if self.status.get() != caption:
            self.status.set(caption)

    def poll(self) -> None:
        """Apply queued phase transitions and app-wide indicators on Tk only.

        Returns:
            None: Applies ordered phase events and one byte update per
                intervening progress burst, then schedules the next poll.
        """
        if self.app.exiting:
            return
        worker = getattr(self, 'worker', None)
        if self.busy and worker is not None:
            try:
                worker_ended = not worker.is_alive()
            except (AttributeError, RuntimeError):
                worker_ended = False
            if worker_ended and self.events.empty():
                # A normally started Thread always calls its target. If a
                # platform/runtime owner exits without publishing a terminal,
                # physical death plus an empty queue is the safe recovery proof.
                self._queue_diagnostic(
                    getattr(self, '_diagnostic_phase', 'update'),
                    'worker_operation', 'failed',
                    source='update_ui.UpdateController.poll',
                )
                self.events.put((
                    'error', 'Update operation failed. See diagnostics.',
                ))
                self.events.put(('done', None))
        pending_progress: tuple[int, int] | None = None
        while True:
            try:
                kind, value = self.events.get_nowait()
            except queue.Empty:
                if pending_progress is not None:
                    self._present_download_progress(*pending_progress)
                break
            if kind == "progress":
                pending_progress = value
                continue
            if pending_progress is not None:
                self._present_download_progress(*pending_progress)
                pending_progress = None
            if kind == "checked":
                self.asset = value
                self.installer = None
                self.check_result_pending = self.busy
                self.app.set_update_available(value.version if value is not None else None)
                if value is not None:
                    self.show()
                    if not self.busy:
                        self._restore_notice_state()
                    self.app.write_log(self._offer_status(for_display=False), "system")
                elif self.window is not None:
                    self.set_status(gettext_noop("No newer Windows uploader installer is available."))
                    self.action.configure(state="disabled", text=gettext("Update"), command=self.download)
            elif kind == "verifying":
                self.cancel_button.configure(state="disabled")
                self.set_status(gettext_noop("Verifying installer size and SHA-256..."))
            elif kind == "downloaded":
                if self.cancel.is_set() or self.close_pending:
                    try:
                        self_update.retire_download_session(value.parent, self.state_path.parent)
                    except (OSError, RuntimeError) as exc:
                        self._queue_diagnostic(
                            'cleanup', 'download_session_cleanup', 'failed',
                            category='cleanup_refused', error=exc,
                            source='update_ui.UpdateController.poll',
                        )
                        self.app.write_log(
                            "Update cleanup refused; see updater diagnostics.",
                            "warning",
                        )
                    self.auto_install = False
                    self.set_status(gettext_noop("Update canceled before installation."))
                    self.action.configure(state="normal", text=gettext("Update"), command=self.download)
                    self.cancel_button.configure(state="disabled")
                    continue
                self.installer = value
                if getattr(sys, "frozen", False):
                    self.set_status(
                        gettext_noop(
                            "Installer verified.\n"
                            "Update closes, installs and restarts the app.\n"
                            "Windows may request administrator approval."
                        )
                    )
                    self.auto_install = True
                else:
                    self.set_status(gettext_noop("Installer verified. Open installer starts manual installation; this source application and source folder remain open and intact."))
                    self.action.configure(text=gettext("Open installer"), command=self.install, state="normal")
                self.cancel_button.configure(state="disabled")
            elif kind in ('error', 'download_timed_out'):
                self._set_preparing_indicator(False)
                self.auto_install = False
                self.gate.cancel()
                if (getattr(self, '_diagnostic_phase', 'update') != 'handoff'
                        or getattr(self, '_checkpoint_prepare_started', False)):
                    try:
                        self.app.cancel_update_checkpoint()
                    except (OSError, ValueError, RuntimeError) as exc:
                        self._queue_diagnostic(
                            'cleanup', 'checkpoint_cancel', 'failed',
                            category='checkpoint_refused', error=exc,
                            source='update_ui.UpdateController.poll',
                        )
                        self.app.write_log(
                            "Update checkpoint cleanup needs review; see updater diagnostics.",
                            "warning",
                        )
                if kind == 'download_timed_out':
                    self.set_status(gettext_noop('The installer download timed out.'))
                else:
                    self.set_status(gettext_noop("Update stopped: {detail}"), detail=value)
                if self.window is not None:
                    self.action.configure(
                        state="disabled" if self.busy else "normal" if self.asset else "disabled"
                    )
                    self.cancel_button.configure(state="disabled")
            elif kind == 'checkpoint_prepared':
                set_recording = getattr(self.app, '_set_watcher_recording', None)
                if callable(set_recording):
                    set_recording(False)
            elif kind == 'source_mode_installer':
                self._set_preparing_indicator(False)
                self.gate.cancel()
                self.set_status(
                    gettext_noop(
                        "The installed application could not be verified. "
                        "Open the downloaded installer manually to install this application."
                    )
                )
                if isinstance(value, Path) and not self.close_pending:
                    self.app.open_local_path(value)
            elif kind == "cleanup_warning":
                self.app.write_log(
                    "Previous installer cleanup refused; see updater diagnostics.",
                    "warning",
                )
            elif kind == 'diagnostic' and isinstance(value, UpdateDiagnostic):
                self._retain_diagnostic(value)
                level = 'warning' if value.outcome in {'failed', 'cancelled'} else 'info'
                self.app.write_log(format_update_diagnostic(value), level)
            elif kind == "done":
                self._set_preparing_indicator(False)
                self.busy = False
                if self.check_result_pending:
                    self.check_result_pending = False
                    if self.asset is not None and not self.gate.active:
                        self._restore_notice_state()
                    elif self.window is not None:
                        self.action.configure(state="disabled", text=gettext("Update"), command=self.download)
                elif self.installer is not None and not self.gate.active:
                    if self.window is not None:
                        label = gettext("Update") if getattr(sys, "frozen", False) else gettext("Open installer")
                        self.action.configure(
                            state="normal", text=label, command=self.install
                        )
                elif self.asset is not None and self.installer is None and not self.gate.active:
                    # Keep any preceding failure status while making the retained offer usable.
                    if self.window is not None:
                        self.action.configure(state="normal", text=gettext("Update"), command=self.download)
                if self.close_pending:
                    self.close_pending = False
                    self.app.close()
                    return
                if self.auto_install and not self.cancel.is_set():
                    self.auto_install = False
                    self.install()
            elif kind == "handoff_ready":
                self._set_preparing_indicator(False)
                self.app.close(for_update=True)
                return
        self.root.after(200, self.poll)
