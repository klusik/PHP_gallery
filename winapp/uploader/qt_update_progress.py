# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/qt_update_progress.py
# Module Type: Qt presentation
# Purpose: Present the standalone Windows updater's real progress and recovery.
# Responsibilities: Render localized states, elapsed time and explicit Force Quit.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Native Qt progress dialog for the verified Windows self-update."""

from collections.abc import Callable

from PySide6.QtCore import QElapsedTimer, Qt, QTimer
from PySide6.QtGui import QCloseEvent, QFont, QPalette, QResizeEvent
from PySide6.QtWidgets import (
    QDialog, QFrame, QHBoxLayout, QLabel, QProgressBar, QPushButton,
    QVBoxLayout,
)

from .localization import gettext, gettext_noop
from .qt_theme import qt_icon

# Purpose: Keep translated copy legible at narrow desktop widths.
# Type: int. Units: logical pixels. Scope: standalone updater.
# Consumers: UpdateProgressDialog. Rationale: 330 fits a narrow window.
DIALOG_NARROW_WIDTH = 330
# Purpose: Set the initial size of the standalone updater.
# Type: int. Units: logical pixels. Scope: initial dialog width.
# Consumers: UpdateProgressDialog. Rationale: 456 fits two-line status copy.
DIALOG_WIDTH = 456
# Purpose: Align dialog content with the comfortable desktop gutter.
# Type: int. Units: logical pixels. Scope: updater dialog margins.
# Consumers: UpdateProgressDialog. Rationale: 24 separates text from the frame.
DIALOG_INSET = 24
# Purpose: Space related updater controls and text.
# Type: int. Units: logical pixels. Scope: dialog and recovery layout.
# Consumers: UpdateProgressDialog. Rationale: 12 makes adjacent rows distinct.
DIALOG_GAP = 12
# Purpose: Size the shared WinApp update icon beside the current phase.
# Type: int. Units: logical pixels. Scope: updater status icon.
# Consumers: UpdateProgressDialog. Rationale: 30 fits the heading and gutter.
STATUS_ICON_SIZE = 30
# Purpose: Show an activity track with room for its native animation.
# Type: int. Units: logical pixels. Scope: the updater progress control.
# Consumers: UpdateProgressDialog. Rationale: 10 supports a compact dialog.
PROGRESS_HEIGHT = 10
# Purpose: Establish a prominent status heading in the current system font.
# Type: float. Units: font size multiplier. Scope: updater phase title.
# Consumers: UpdateProgressDialog. Rationale: 1.35 distinguishes phase from help copy.
HEADING_SCALE = 1.35

# Purpose: Update elapsed time at its displayed precision.
# Type: int. Units: milliseconds. Scope: one updater dialog.
# Consumers: UpdateProgressDialog. Rationale: Retain whole-second readability.
ELAPSED_REFRESH_MS = 1000
# Purpose: Name Setup's measured file-copy phase in the numeric status protocol.
# Type: int. Units: phase code. Scope: Inno Setup update status.
# Consumers: UpdateProgressDialog.show_progress. Rationale: Only phase 2
# carries ongoing measured progress from CurInstallProgressChanged.
SETUP_COPY_PHASE = 2

SETUP_PHASE_LABELS = (
    gettext_noop("Preparing setup…"),
    gettext_noop("Preparing installation…"),
    gettext_noop("Installing…"),
    gettext_noop("Finishing setup…"),
    gettext_noop("Verifying installation…"),
)


class UpdateProgressDialog(QDialog):
    """Project the current installer work and offer recovery only when admitted."""

    def __init__(self, request_force: Callable[[], None]) -> None:
        """Create a system-themed progress window with a contextual action area.

        Args:
            request_force (Callable[[], None]): Queue one consent to force the
                verified old process to exit.
        Returns:
            None: Initializes the dialog and its elapsed timer.
        """
        super().__init__()
        self._request_force = request_force
        self._terminal = False
        self.setObjectName("updateProgressDialog")
        self.setWindowTitle(gettext("PHP Gallery Uploader update"))
        self.setMinimumWidth(DIALOG_NARROW_WIDTH)
        self.setWindowFlag(Qt.WindowType.WindowContextHelpButtonHint, False)

        layout = QVBoxLayout(self)
        layout.setContentsMargins(DIALOG_INSET, DIALOG_INSET, DIALOG_INSET, DIALOG_INSET)
        layout.setSpacing(DIALOG_GAP)
        header = QHBoxLayout()
        header.setSpacing(DIALOG_GAP)
        icon = QLabel(self)
        background = self.palette().color(QPalette.ColorRole.Window)
        tone = "focus" if background.lightnessF() < 0.5 else "primary_pressed"
        icon.setPixmap(qt_icon("refresh", size=STATUS_ICON_SIZE, tone=tone).pixmap(STATUS_ICON_SIZE))
        header.addWidget(icon, 0, Qt.AlignmentFlag.AlignTop)

        heading_layout = QVBoxLayout()
        self._heading = QLabel(gettext("Preparing update…"), self)
        self._heading.setObjectName("updateHeading")
        self._heading.setWordWrap(True)
        heading_font = self._heading.font()
        heading_font.setWeight(QFont.Weight.DemiBold)
        heading_font.setPointSizeF(heading_font.pointSizeF() * HEADING_SCALE)
        self._heading.setFont(heading_font)
        self._message = QLabel(self)
        self._message.setObjectName("updateMessage")
        self._message.setWordWrap(True)
        self._message.setTextFormat(Qt.TextFormat.PlainText)
        heading_layout.addWidget(self._heading)
        heading_layout.addWidget(self._message)
        header.addLayout(heading_layout, 1)
        layout.addLayout(header)

        self._progress = QProgressBar(self)
        self._progress.setObjectName("updateProgress")
        self._progress.setAccessibleName(gettext("Installation progress"))
        self._progress.setTextVisible(False)
        self._progress.setFixedHeight(PROGRESS_HEIGHT)
        self._progress.setRange(0, 0)
        layout.addWidget(self._progress)

        footer = QHBoxLayout()
        self._duration = QLabel(self)
        self._duration.setObjectName("updateDuration")
        self._percent = QLabel(self)
        self._percent.setObjectName("updatePercent")
        self._percent.hide()
        footer.addWidget(self._duration)
        footer.addStretch()
        footer.addWidget(self._percent)
        layout.addLayout(footer)

        self._recovery = QFrame(self)
        self._recovery.setObjectName("forceQuitPanel")
        self._recovery.setStyleSheet("""
            QFrame#forceQuitPanel {
                background: palette(base);
                border: 1px solid palette(midlight);
                border-radius: 8px;
            }
        """)
        recovery = QVBoxLayout(self._recovery)
        recovery.setContentsMargins(DIALOG_GAP, DIALOG_GAP, DIALOG_GAP, DIALOG_GAP)
        recovery.setSpacing(DIALOG_GAP)
        self._notice = QLabel(self._recovery)
        self._notice.setObjectName("forceQuitNotice")
        self._notice.setWordWrap(True)
        self._force = QPushButton(gettext("Force Quit"), self._recovery)
        self._force.setObjectName("forceQuitButton")
        self._force.setAutoDefault(False)
        self._force.clicked.connect(self._force_clicked)
        recovery.addWidget(self._notice)
        recovery.addWidget(self._force, 0, Qt.AlignmentFlag.AlignRight)
        self._recovery.hide()
        layout.addWidget(self._recovery)

        self._close = QPushButton(gettext("Close"), self)
        self._close.setObjectName("updateCloseButton")
        self._close.clicked.connect(self.accept)
        self._close.hide()
        layout.addWidget(self._close, 0, Qt.AlignmentFlag.AlignRight)

        self._elapsed = QElapsedTimer()
        self._elapsed.start()
        self._timer = QTimer(self)
        self._timer.setInterval(ELAPSED_REFRESH_MS)
        self._timer.timeout.connect(self._show_elapsed)
        self._show_elapsed()
        self._timer.start()
        self.resize(DIALOG_WIDTH, self.sizeHint().height())
        self._fit_content()

    def _fit_content(self) -> None:
        """Reserve the full word-wrapped height at the current dialog width.

        Returns:
            None: Keeps translated captions and recovery actions fully visible.
        """
        layout = self.layout()
        layout.invalidate()
        self.setMinimumHeight(max(layout.minimumSize().height(), layout.heightForWidth(self.width())))

    def resizeEvent(self, event: QResizeEvent) -> None:  # noqa: N802
        """Refresh wrapped heights when the dialog moves to a narrower width.

        Args:
            event (QResizeEvent): New and previous logical dimensions from Qt.
        Returns:
            None: Recomputes vertical requirements when the width changes.
        """
        super().resizeEvent(event)
        if event.size().width() != event.oldSize().width():
            self._fit_content()

    def _show_elapsed(self) -> None:
        """Display monotonic elapsed time independently of progress events.

        Returns:
            None: Updates the elapsed time caption in minutes and seconds.
        """
        seconds = self._elapsed.elapsed() // ELAPSED_REFRESH_MS
        minutes, seconds = divmod(seconds, 60)
        self._duration.setText(gettext("Elapsed time: {time}").format(
            time=f"{minutes}:{seconds:02d}",
        ))

    def _force_clicked(self) -> None:
        """Acknowledge the explicit action before handing off to the worker.

        Returns:
            None: Disables the button until native feedback admits another attempt.
        """
        self._force.setEnabled(False)
        self._request_force()

    def show_shutdown(
        self, state: str, force_available: bool, forcing: bool, force_failed: bool,
    ) -> None:
        """Display the current wait and explain the consequence before consent.

        Args:
            state (str): Upper-case RUNNING, EXITING, EXITED or UNKNOWN.
            force_available (bool): Whether the worker can take a force request.
            forcing (bool): Whether an admitted attempt is still in progress.
            force_failed (bool): Whether the latest request was refused or stalled.
        Returns:
            None: Updates the passive wait and the contextual Force Quit panel.
        """
        if state == "EXITED":
            self.show_progress(None)
            return
        heading = (
            gettext("Waiting for Windows to release the uploader process…")
            if state == "UNKNOWN" else gettext("Waiting for the uploader to close…")
        )
        self._heading.setText(heading)
        self._message.setText(gettext("Installation starts automatically when the uploader closes."))
        self._message.show()
        self._progress.setRange(0, 0)
        self._percent.hide()
        self._recovery.setVisible(force_available or forcing)
        self._force.setEnabled(force_available and not forcing)
        if forcing:
            notice = gettext("Closing the uploader…")
        elif force_failed:
            notice = gettext(
                "Windows could not close the uploader. Close it from its window or tray, or try Force Quit again."
            )
        else:
            notice = gettext("Force Quit can interrupt work that is still in progress.")
        self._notice.setText(notice)
        self._force.setAccessibleDescription(notice)
        self._fit_content()

    def show_progress(self, value: tuple[int, int] | None) -> None:
        """Render measured Setup file copy progress or an indeterminate phase.

        Args:
            value (tuple[int, int] | None): Setup phase and percent, or None
                before any measured sample.
        Returns:
            None: Hides shutdown actions and displays the actual Setup feedback.
        """
        phase, percent = value if value is not None else (0, 0)
        measured = phase == SETUP_COPY_PHASE
        self._recovery.hide()
        self._heading.setText(gettext(SETUP_PHASE_LABELS[phase]))
        self._message.hide()
        self._progress.setRange(0, 100 if measured else 0)
        if measured:
            self._progress.setValue(percent)
            self._percent.setText(f"{percent}%")
        self._percent.setVisible(measured)
        self._fit_content()

    def show_result(self, text: str, *, needs_restart: bool = False) -> None:
        """Display the terminal outcome with a keyboard-accessible Close button.

        Args:
            text (str): Localized outcome supplied by the update worker.
            needs_restart (bool): Whether Windows requested a reboot to finish.
        Returns:
            None: Stops busy feedback and enables dismissal.
        """
        self._terminal = True
        self._show_elapsed()
        self._timer.stop()
        self._heading.setText(
            gettext("Restart required") if needs_restart else gettext("Update stopped")
        )
        self._message.setText(text)
        self._message.show()
        self._progress.hide()
        self._percent.hide()
        self._recovery.hide()
        self._close.show()
        self._close.setFocus()
        self._fit_content()

    def closeEvent(self, event: QCloseEvent) -> None:  # noqa: N802
        """Keep the live update visible when Windows receives a close request.

        Args:
            event (QCloseEvent): Native window close request.
        Returns:
            None: Accepts dismissal only after this helper owns a terminal result.
        """
        if self._terminal:
            event.accept()
        else:
            event.ignore()

    def reject(self) -> None:
        """Handle Escape with the same lifetime rule as the title-bar control.

        Returns:
            None: A terminal message can be dismissed. An active update continues.
        """
        if self._terminal:
            super().reject()

    def finish(self) -> None:
        """Close the helper after verified installation and restart admission.

        Returns:
            None: Stops the elapsed timer and accepts the dialog's native loop.
        """
        self._terminal = True
        self._timer.stop()
        self.accept()
