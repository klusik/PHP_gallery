# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/qt_update.py
# Module Type: Qt update presentation
# Purpose: Discover, verify, download and hand off supported WinApp updates.
# Responsibilities: Present progress, require quiescence and use the existing
#   verified native installer helper without a second lifecycle owner; expose
#   bounded updater stage facts through the existing local Support report.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Present the shared verified updater through native Qt controls."""

import os
from collections import deque
from pathlib import Path
import sys
from threading import Event, Lock
import time
from typing import Callable, Literal

from PySide6.QtCore import Qt, QTimer, QUrl, Signal
from PySide6.QtGui import QDesktopServices
from PySide6.QtWidgets import (
    QDialog, QHBoxLayout, QLabel, QMessageBox, QProgressBar, QVBoxLayout, QWidget,
)

from . import self_update, update_helper
from .config import APP_PROFILE_NAME
from .localization import gettext
from .qt_read_lane import QtReadLane
from .qt_theme import ActionButton
from .self_update import (
    InstallGate, ReleaseAsset, UpdateDiagnostic, capture_update_diagnostics,
    format_update_diagnostic,
)
from .windows_startup import ACTIVATION_POLL_MS

UpdateOperation = Literal['', 'check', 'download', 'install']
UpdateMessage = ReleaseAsset | Path | bool

# Purpose: Bound updater stage history included in one cached Support snapshot.
# Type: int. Units: diagnostic events. Scope: one Qt updater operation.
# Consumers: QtUpdater._diagnostic_recent. Rationale: Retains a concise
# operation trace without allowing repeated metadata pages to grow memory.
QT_UPDATE_DIAGNOSTIC_RECENT_LIMIT = 24


class QtUpdater(QDialog):
    """Keep the operator-visible update state with the shared installer owner."""

    gate_changed = Signal(bool)
    ready_to_exit = Signal()
    release_changed = Signal(str)

    def __init__(
        self, profile: Path, version: str, protected: Callable[[], bool], parent: QWidget,
    ) -> None:
        """Create one native update surface and an independent worker lane.

        Args:
            profile (Path): Current WinApp profile used for source-mode fallback.
            version (str): Current application version.
            protected (Callable[[], bool]): Whether accepted work still has a writer.
            parent (QWidget): Owning native application window.
        Returns:
            None: Assumes no update and performs no automatic request.
        """
        super().__init__(parent)
        self.version = version
        self.protected = protected
        self.installed = bool(getattr(sys, 'frozen', False))
        local = Path(os.environ.get('LOCALAPPDATA') or profile.parent)
        self.directory = local / APP_PROFILE_NAME / 'updates'
        self.gate = InstallGate()
        self.operation: UpdateOperation = ''
        self.asset: ReleaseAsset | None = None
        self.installer: Path | None = None
        self._progress = (0, 0)
        self._download_cancel = Event()
        self._diagnostic_lock = Lock()
        self._diagnostic_generation = 0
        self._diagnostic_recent: deque[UpdateDiagnostic] = deque(
            maxlen=QT_UPDATE_DIAGNOSTIC_RECENT_LIMIT,
        )
        self._diagnostic_last_failure: UpdateDiagnostic | None = None
        self._diagnostic_last_observed: float | None = None
        self._operation_started_monotonic: float | None = None
        self._helper_ready = False
        self._external_opened = False
        self.capture_checkpoint: Callable[[], Callable[[Path], None] | None] = lambda: None
        self._lane = QtReadLane[UpdateMessage](self._receive, self._finished, self)
        self._retirement_lane = QtReadLane[None](lambda _result: None, lambda _failure: None, self)
        self._poll = QTimer(self)
        self._poll.setInterval(ACTIVATION_POLL_MS)
        self._poll.timeout.connect(self._show_progress)
        self.setWindowTitle(gettext('PHP Gallery Uploader updates'))
        layout = QVBoxLayout(self)
        self.status = QLabel()
        self.status.setWordWrap(True)
        self.status.setTextFormat(Qt.TextFormat.PlainText)
        layout.addWidget(self.status)
        self.progress = QProgressBar()
        self.progress.setAccessibleName(gettext('Update'))
        self.progress.hide()
        layout.addWidget(self.progress)
        buttons = QHBoxLayout()
        self.check_button = ActionButton(gettext('Check for updates'), self.check)
        self.download_button = ActionButton(gettext('Download update'), self.download, primary=True)
        self.install_button = ActionButton(
            gettext('Install update') if self.installed else gettext('Open installer'),
            self.install, primary=True,
        )
        self.cancel_button = ActionButton(gettext('Cancel download'), self.cancel_download)
        for control in (self.check_button, self.download_button, self.install_button, self.cancel_button):
            buttons.addWidget(control)
        layout.addLayout(buttons)
        self._controls()

    def busy(self) -> bool:
        """Keep the owner alive while its update operation is still in progress.

        Returns:
            bool: A request, download or prepared handoff owns work.
        """
        return bool(self.operation)

    def support_snapshot(self) -> str:
        """Return cached, redacted updater phase and stage facts without I/O.

        Returns:
            str: Current operation age and bounded allowlisted updater events;
                no URLs, local paths, response text or credentials.
        """
        with self._diagnostic_lock:
            recent = tuple(self._diagnostic_recent)
            last_failure = self._diagnostic_last_failure
            observed = self._diagnostic_last_observed
            started = self._operation_started_monotonic
        lines: list[str] = []
        operation = self.operation
        now = time.monotonic()
        if operation and started is not None:
            age = max(0.0, now - started)
            lines.extend((
                f'Updater phase: {operation}',
                f'Updater phase age seconds: {age:.1f}',
            ))
        if observed is not None:
            age = max(0.0, now - observed)
            lines.append(f'Updater last observation age seconds: {age:.1f}')
        if recent:
            lines.append('Updater latest: ' + format_update_diagnostic(recent[-1]))
        if last_failure is not None:
            lines.append('Updater last failure: ' + format_update_diagnostic(last_failure))
        if recent:
            lines.append('Updater recent phases:')
            lines.extend(
                '  ' + format_update_diagnostic(item) for item in recent
            )
        return '\n'.join(lines)

    def _begin_diagnostic_operation(self) -> int:
        """Start a new generation of cached updater observations.

        Returns:
            int: Exact generation accepted by this operation's diagnostic sink.
        """
        with self._diagnostic_lock:
            self._diagnostic_generation += 1
            self._diagnostic_recent.clear()
            self._diagnostic_last_observed = None
            self._operation_started_monotonic = time.monotonic()
            return self._diagnostic_generation

    def _retain_diagnostic(
        self, generation: int, diagnostic: UpdateDiagnostic,
    ) -> None:
        """Retain only safe events from the current updater generation.

        Args:
            generation (int): Operation generation captured before worker start.
            diagnostic (UpdateDiagnostic): Immutable sanitized updater fact.
        Returns:
            None: Current events enter the bounded cache; stale events are ignored.
        """
        with self._diagnostic_lock:
            if generation == self._diagnostic_generation:
                self._diagnostic_recent.append(diagnostic)
                self._diagnostic_last_observed = time.monotonic()
                if diagnostic.outcome == 'failed':
                    self._diagnostic_last_failure = diagnostic

    def _run_diagnosed(
        self, generation: int, operation: Callable[[], UpdateMessage],
    ) -> UpdateMessage:
        """Capture existing self-update events into this operation's cache.

        Args:
            generation (int): Exact operation generation.
            operation (Callable[[], UpdateMessage]): Existing updater action.
        Returns:
            UpdateMessage: The unchanged action result.
        """
        with capture_update_diagnostics(
            lambda diagnostic: self._retain_diagnostic(generation, diagnostic),
        ):
            return operation()

    def present(self) -> None:
        """Show current status and start discovery when no offer is present.

        Returns:
            None: Reveals the single persistent update surface.
        """
        self.show()
        self.raise_()
        if not self.busy() and self.asset is None:
            self.check()

    def _controls(self) -> None:
        """Reflect readiness in the actionable update controls.

        Returns:
            None: Exposes only actions that the current stage can admit.
        """
        idle = not self.busy()
        self.check_button.setEnabled(idle)
        self.download_button.setVisible(self.asset is not None and self.installer is None)
        self.download_button.setEnabled(idle)
        self.install_button.setVisible(self.installer is not None)
        self.install_button.setEnabled(idle)
        self.cancel_button.setVisible(self.operation == 'download')
        self.cancel_button.setEnabled(not self._download_cancel.is_set())

    def check(self) -> None:
        """Discover the latest eligible release for the executing installation.

        Returns:
            None: Fetches bounded public metadata using the existing client.
        """
        if self.busy():
            return
        self.operation = 'check'
        generation = self._begin_diagnostic_operation()
        self.status.setText(gettext('Checking for updates…'))
        self._controls()
        version = self.version

        def run(cancelled: Event, publish: Callable[[UpdateMessage], None]) -> None:
            """Perform one captured discovery without changing its result.

            Args:
                cancelled (Event): Read-lane lifetime fence.
                publish (Callable[[UpdateMessage], None]): Current UI result sink.
            Returns:
                None: Publishes only while this check remains live.
            """
            if not cancelled.is_set():
                result = self._run_diagnosed(
                    generation, lambda: self_update.find_update(version) or False,
                )
                publish(result)

        self._lane.submit(run)

    def download(self) -> None:
        """Download only the current validated release into an owned session.

        Returns:
            None: Leaves a verified installer path or retires a failed partial.
        """
        asset = self.asset
        if asset is None or self.busy() or self.installer is not None:
            return
        self.operation = 'download'
        generation = self._begin_diagnostic_operation()
        self._download_cancel.clear()
        self._progress = (0, asset.size)
        self.progress.show()
        self._show_progress()
        self._poll.start()
        self._controls()

        def run(_cancelled: Event, publish: Callable[[UpdateMessage], None]) -> None:
            """Stream and verify a downloaded installer off the event loop.

            Args:
                _cancelled (Event): Lane lifecycle fence.
                publish (Callable[[UpdateMessage], None]): Exact verified path sink.
            Returns:
                None: Transfers ownership of a verified download to this view.
            """
            def download_owned() -> UpdateMessage:
                """Create and retire one download session around the transfer.

                Returns:
                    UpdateMessage: Verified installer path after successful transfer.
                """
                self_update.cleanup_old_download_sessions(self.directory, time.time())
                directory = self_update.create_download_session(self.directory)
                try:
                    return self_update.download_update(
                        asset, directory, self._store_progress, self._download_cancel,
                    )
                except Exception:
                    self_update.retire_download_session(directory, self.directory)
                    raise

            publish(self._run_diagnosed(generation, download_owned))

        self._lane.submit(run)

    def _store_progress(self, done: int, total: int) -> None:
        """Coalesce replaceable network byte progress on the worker thread.

        Args:
            done (int): Verified transfer bytes currently written.
            total (int): Published installer byte count.
        Returns:
            None: Replaces one immutable scalar sample without GUI access.
        """
        self._progress = (done, total)

    def _show_progress(self) -> None:
        """Display the latest transfer sample using the existing byte caption.

        Returns:
            None: Updates Qt controls on their owning GUI thread.
        """
        done, total = self._progress
        self.progress.setRange(0, total)
        self.progress.setValue(done)
        self.status.setText(gettext('Downloading installer: {done:,} / {total:,} bytes').format(
            done=done, total=total,
        ))

    def cancel_download(self) -> None:
        """Request cancellation before the verified artifact is published.

        Returns:
            None: Leaves cleanup with the worker that owns the partial download.
        """
        if self.operation == 'download':
            self._download_cancel.set()
            self.cancel_button.setEnabled(False)

    def install(self) -> None:
        """Verify and hand off the downloaded installer under a real work gate.

        Returns:
            None: Starts the installed helper or explicitly opens Setup from source.
        """
        if self.installer is None or self.asset is None or self.busy():
            return
        if self.protected():
            self.status.setText(gettext('Wait for the current operation to finish.'))
            return
        caption = self.install_button.text()
        if QMessageBox.question(
            self, caption, self.status.text(), QMessageBox.StandardButton.Yes | QMessageBox.StandardButton.No,
            QMessageBox.StandardButton.No,
        ) != QMessageBox.StandardButton.Yes or self.protected():
            return
        checkpoint = self.capture_checkpoint() if self.installed else None
        self.operation = 'install'
        generation = self._begin_diagnostic_operation()
        self.gate.begin()
        self.gate_changed.emit(True)
        self._controls()
        self._set_preparing_indicator(True)
        self.status.setText(gettext('Preparing installation…'))
        installer, asset = self.installer, self.asset

        def run(_cancelled: Event, publish: Callable[[UpdateMessage], None]) -> None:
            """Revalidate the download and let the stable native helper install.

            Args:
                _cancelled (Event): Exact action lifetime.
                publish (Callable[[UpdateMessage], None]): Confirmed handoff sink.
            Returns:
                None: The helper is ready, or the source dialog can open Setup.
            """
            def handoff() -> UpdateMessage:
                """Verify the selected installer before the existing handoff.

                Returns:
                    UpdateMessage: Ready flag or source-mode installer path.
                """
                self_update.verify_installer(installer, asset)
                source = 'qt_update.QtUpdater.install'
                if checkpoint is not None:
                    ticket = self_update.run_update_handoff_step(
                        'helper_prepare', lambda: update_helper.prepare_helper(
                            installer, asset.version, asset.sha256, asset.size,
                        ), source=source,
                    )
                    self_update.run_update_handoff_step(
                        'helper_bind', lambda: checkpoint(ticket), source=source,
                    )
                    self_update.run_update_handoff_step(
                        'helper_launch', lambda: update_helper.launch_helper(ticket), source=source,
                    )
                    return True
                if self.installed:
                    self_update.run_update_handoff_step(
                        'helper_handoff', lambda: update_helper.launch_update(installer, asset),
                        source=source,
                    )
                    return True
                return installer

            publish(self._run_diagnosed(generation, handoff))

        self._lane.submit(run)

    def _set_preparing_indicator(self, active: bool) -> None:
        """Use the native Qt bar as an indeterminate handoff indicator.

        Args:
            active (bool): Whether the installed updater is preparing its
                checkpoint and verified helper handoff.
        Returns:
            None: Restores the hidden byte-progress presentation after a
                terminal success or failure.
        """
        if active:
            self.progress.setRange(0, 0)
            self.progress.show()
            return
        self.progress.setRange(0, 100)
        self.progress.setValue(0)
        self.progress.hide()

    def _receive(self, result: UpdateMessage) -> None:
        """Admit only the current release, verified file or helper completion.

        Args:
            result (UpdateMessage): Release, installer, or stage completion flag.
        Returns:
            None: Presents the next eligible explicit update action.
        """
        if isinstance(result, ReleaseAsset):
            if result != self.asset:
                self._retire_download()
            self.asset = result
            self.status.setText(gettext('Update available: {version}').format(version=result.version))
            self.release_changed.emit(result.version)
        elif result is False:
            self._retire_download()
            self.asset = None
            self.status.setText(gettext('WinApp is up to date.'))
            self.release_changed.emit('')
        elif result is True:
            self._helper_ready = True
        elif self.operation == 'install':
            self._external_opened = QDesktopServices.openUrl(QUrl.fromLocalFile(str(result)))
        else:
            self.installer = result

    def _finished(self, failure: str) -> None:
        """Reopen commands after the current phase has definitively settled.

        Args:
            failure (str): Safe exception category or empty on success.
        Returns:
            None: Reports status, restores gating, or initiates normal exit.
        """
        operation, self.operation = self.operation, ''
        self._poll.stop()
        self._set_preparing_indicator(False)
        if failure:
            if operation == 'download' and self._download_cancel.is_set():
                self.status.setText(gettext('Update canceled before installation.'))
            elif operation == 'download' and failure == self_update.InstallerDownloadTimedOut.__name__:
                self.status.setText(gettext('The installer download timed out.'))
            else:
                self.status.setText(gettext('Could not check for updates.') if operation == 'check'
                                    else gettext('Update stopped: {detail}').format(detail=failure))
        elif operation == 'download' and self.installer is not None:
            self.status.setText(gettext('Installer verified.\nUpdate closes, installs and restarts the app.')
                                if self.installed else gettext(
                                    'Installer verified. Open installer starts manual installation; this source application remains open.',
                                ))
        if self.gate.active:
            self.gate.cancel()
            self.gate_changed.emit(False)
        self._controls()
        if self._helper_ready:
            self.hide()
            self.ready_to_exit.emit()

    def shutdown(self) -> None:
        """Withdraw the updater after admitted work has completed.

        Returns:
            None: Leaves an external installer intact and retires owned downloads.
        """
        self._set_preparing_indicator(False)
        self._poll.stop()
        self._download_cancel.set()
        self._lane.close()
        self._retire_download()
        self._retirement_lane.close()
        self.hide()

    def _retire_download(self) -> None:
        """Retire only a superseded or consumed session still owned by Qt.

        Returns:
            None: A manually opened installer keeps its path through launch.
        """
        installer, self.installer = self.installer, None
        if installer is not None and not self._external_opened:
            session, root = installer.parent, self.directory

            def retire(
                _cancelled: Event, _publish: Callable[[None], None],
            ) -> None:
                """Retire only the exact captured session off the GUI thread.

                Args:
                    _cancelled (Event): Lane replacement signal; the exact
                        captured cleanup remains safe after this view closes.
                    _publish (Callable[[None], None]): Unused result sink.
                Returns:
                    None: Removes the marked private session or leaves it for
                        the existing validated age-bounded cleanup sweep.
                """
                try:
                    self_update.retire_download_session(session, root)
                except (OSError, RuntimeError, ValueError):
                    # The next download checks for older marked private sessions.
                    pass

            self._retirement_lane.submit(retire)
        self._external_opened = False
